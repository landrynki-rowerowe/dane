<?php
declare(strict_types=1);

// Źródła danych godzinowych dla precompute.php (tryb DANE_ZRODLO=zrodla).
//
// Buduje plik w formacie dotychczasowego arkusza: kolumna "date" (czas polski, "RRRR-MM-DD GG:00")
// i jedna kolumna na licznik. Skąd brać dane każdego licznika, mówi data/zrodla.csv:
//   arkusz – kolumna z Arkusza Google (Telraam; Eco-Counter do czasu przełączenia),
//   ztp    – kanał z otwartych danych ZTP (pliki godzinowe w formacie długim, czas w UTC).
//
// Zasady:
//   - brak pomiaru to puste pole, nigdy 0;
//   - licznik z kilkoma kanałami (np. IN + OUT) ma wartość tylko wtedy, gdy są wszystkie aktywne kanały;
//   - jesienna zmiana czasu: dwie godziny UTC o tej samej godzinie lokalnej są sumowane w jeden wiersz;
//   - wiosenna zmiana czasu: godziny 02:00 nie ma, więc nie ma też wiersza.

const DZ_TZ = "Europe/Warsaw";
const DZ_ZTP_KOLUMNY = ["channel_id", "start_utc", "liczba"];
const DZ_WERSJA_FORMATU = 1;

function dz_log(string $s): void {
  if (function_exists("logln")) { logln($s); return; }
  fwrite(STDERR, $s . "\n");
}

function dz_czytajNaglowek($fh): array {
  $h = fgetcsv($fh, 0, ",", "\"", "");
  if (!$h) return [];
  return array_map(fn($x) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$x)), $h);
}

// ===== Mapowanie: data/zrodla.csv =====
function dz_wczytajMapowanie(string $path): array {
  $fh = @fopen($path, "r");
  if (!$fh) throw new RuntimeException("Brak pliku mapowania: $path");
  $h = dz_czytajNaglowek($fh);
  $idx = array_flip($h);
  foreach (["licznik", "zrodlo", "kanal", "od", "do"] as $k) {
    if (!isset($idx[$k])) { fclose($fh); throw new RuntimeException("Mapowanie: brak kolumny $k"); }
  }
  $out = [];
  $line = 1;
  while (($r = fgetcsv($fh, 0, ",", "\"", "")) !== false) {
    $line++;
    if (count($r) === 1 && trim((string)$r[0]) === "") continue;
    $g = fn($k) => trim((string)($r[$idx[$k]] ?? ""));
    $licznik = $g("licznik"); $zrodlo = $g("zrodlo"); $kanal = $g("kanal");
    $od = $g("od"); $do = $g("do");
    if ($licznik === "" || str_starts_with($licznik, "#")) continue;
    if (!in_array($zrodlo, ["arkusz", "ztp"], true)) throw new RuntimeException("Mapowanie, wiersz $line: nieznane zrodlo '$zrodlo'");
    if ($kanal === "") { dz_log("UWAGA: mapowanie, wiersz $line ($licznik): pusty kanal, pomijam."); continue; }
    foreach (["od" => $od, "do" => $do] as $n => $v) {
      if ($v !== "" && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) throw new RuntimeException("Mapowanie, wiersz $line: zła data $n '$v'");
    }
    $out[] = ["licznik" => $licznik, "zrodlo" => $zrodlo, "kanal" => $kanal,
              "od" => $od === "" ? null : $od, "do" => $do === "" ? null : $do];
  }
  fclose($fh);
  if (!$out) throw new RuntimeException("Mapowanie jest puste: $path");
  return $out;
}

// ===== Pobieranie otwartych danych ZTP =====
function dz_pobierz(string $url): string|false {
  if (!preg_match('#^https?://#', $url)) return @file_get_contents($url);   // ścieżka lokalna (testy)
  $ctx = stream_context_create(["http" => [
    "timeout" => 120,
    "user_agent" => "FundacjaOtwartyPlan-DANE/1.0 (+https://rowerowy.otwartyplan.org/dane/)",
  ]]);
  return @file_get_contents($url, false, $ctx);
}

function dz_adresPliku(string $indexUrl, string $url): string {
  // Adres względny (obok index.json) albo pełny adres https (np. Dysk Google ZTP).
  if (preg_match('#^https://#', $url)) return $url;
  if (preg_match('#^[a-z]+:#i', $url)) throw new RuntimeException("Niedozwolony adres pliku: $url");
  return substr($indexUrl, 0, (int)strrpos($indexUrl, "/") + 1) . $url;
}

function dz_sprawdzPlik(string $nazwa, string $tresc): void {
  $text = preg_replace('/^\xEF\xBB\xBF/', '', $tresc);
  $nl = strpos($text, "\n");
  $h = array_map("trim", str_getcsv($nl === false ? $text : substr($text, 0, $nl), ",", "\"", ""));
  $wym = str_starts_with($nazwa, "godzinowe_") ? DZ_ZTP_KOLUMNY : ["site_id", "channel_id"];
  foreach ($wym as $k) {
    if (!in_array($k, $h, true)) throw new RuntimeException("$nazwa: brak kolumny $k");
  }
}

// Pobiera index.json i te pliki, które się zmieniły. Przy błędzie zostawia poprzednie kopie.
// Zwraca ["godzinowe" => [ścieżki], "index" => tablica z index.json].
function dz_synchronizujZtp(string $indexUrl, string $dir): array {
  if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException("Nie mogę utworzyć $dir");
  $idxLocal = "$dir/index.json";
  $raw = dz_pobierz($indexUrl);
  $index = $raw === false ? null : json_decode($raw, true);
  if (!is_array($index) || !isset($index["pliki"]) || !is_array($index["pliki"])) {
    if (!is_file($idxLocal)) throw new RuntimeException("Nie udało się pobrać index.json ZTP i nie ma kopii.");
    dz_log("UWAGA: nie udało się pobrać index.json ZTP, używam poprzednich plików.");
    $index = json_decode((string)file_get_contents($idxLocal), true);
    $raw = null;
  }
  $wersja = (int)explode(".", (string)($index["wersja_formatu"] ?? "0"))[0];
  if ($wersja !== DZ_WERSJA_FORMATU) throw new RuntimeException("Nieobsługiwana wersja formatu ZTP: " . ($index["wersja_formatu"] ?? "brak"));

  $manifestPath = "$dir/manifest.json";
  $manifest = is_file($manifestPath) ? (json_decode((string)file_get_contents($manifestPath), true) ?: []) : [];
  $godzinowe = []; $pobrane = 0; $bledy = 0;

  foreach ($index["pliki"] as $p) {
    $nazwa = (string)($p["nazwa"] ?? "");
    if (!preg_match('/^[a-z0-9_.-]+\.csv$/', $nazwa)) { dz_log("UWAGA: pomijam plik o niedozwolonej nazwie: $nazwa"); continue; }
    $lok = "$dir/$nazwa";
    $wersjaPliku = (string)($p["sha256"] ?? ($p["zaktualizowano"] ?? ""));
    $aktualny = is_file($lok) && $wersjaPliku !== "" && ($manifest[$nazwa] ?? null) === $wersjaPliku;
    if ($raw !== null && !$aktualny) {
      try {
        $t = dz_pobierz(dz_adresPliku($indexUrl, (string)($p["url"] ?? $nazwa)));
        if ($t === false || $t === "") throw new RuntimeException("$nazwa: nie udało się pobrać");
        if (!empty($p["sha256"]) && !hash_equals(strtolower((string)$p["sha256"]), hash("sha256", $t))) throw new RuntimeException("$nazwa: suma sha256 się nie zgadza");
        dz_sprawdzPlik($nazwa, $t);
        if (is_file($lok) && str_starts_with($nazwa, "godzinowe_")) {
          $stare = substr_count((string)file_get_contents($lok), "\n");
          $nowe = substr_count($t, "\n");
          if ($stare > 0 && $nowe < 0.95 * $stare) throw new RuntimeException("$nazwa: wyraźnie mniej wierszy ($nowe) niż poprzednio ($stare)");
        }
        $tmp = "$lok.tmp." . getmypid();
        if (file_put_contents($tmp, $t) === false || !rename($tmp, $lok)) throw new RuntimeException("$nazwa: nie mogę zapisać");
        $manifest[$nazwa] = $wersjaPliku;
        $pobrane++;
      } catch (RuntimeException $e) {
        $bledy++;
        dz_log("UWAGA: " . rtrim($e->getMessage(), ".") . "." . (is_file($lok) ? " Zostaje poprzednia kopia." : ""));
      }
    }
    if (is_file($lok) && str_starts_with($nazwa, "godzinowe_")) $godzinowe[] = $lok;
  }
  if ($raw !== null) {
    file_put_contents($idxLocal, $raw);
    file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
  }
  sort($godzinowe);
  dz_log("ZTP: plików godzinowych " . count($godzinowe) . ", pobranych teraz $pobrane, błędów $bledy, zaktualizowano: " . ($index["zaktualizowano"] ?? "?"));
  return ["godzinowe" => $godzinowe, "index" => $index];
}

// ===== Budowa pliku wejściowego dla precompute =====
function dz_tsUtc(string $s): ?int {
  // "RRRR-MM-DDTGG:00:00Z" – tylko pełne godziny
  if (strlen($s) !== 20 || $s[10] !== "T" || $s[19] !== "Z" || substr($s, 14, 5) !== "00:00") return null;
  $ts = gmmktime((int)substr($s, 11, 2), 0, 0, (int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4));
  return $ts === false ? null : $ts;
}

function dz_liczba(string $v): ?int {
  $v = trim($v);
  if ($v === "") return null;
  $d = preg_replace('/[^0-9]/', '', $v);   // jak w precompute.php
  return $d === "" ? null : (int)$d;
}

function dz_zbudujCsv(array $map, array $plikiZtp, ?string $arkusz, string $outPath): array {
  $tzPrev = date_default_timezone_get();
  date_default_timezone_set(DZ_TZ);
  try {
    $kanalyZtp = []; $kolumnyArk = []; $liczniki = [];
    foreach ($map as $m) {
      if ($m["zrodlo"] === "ztp") $kanalyZtp[$m["kanal"]] = true; else $kolumnyArk[$m["kanal"]] = true;
      $liczniki[$m["licznik"]][] = $m;
    }
    $stat = ["wiersze" => 0, "liczniki" => count($liczniki), "ztp_wiersze" => 0, "ztp_pominiete" => 0, "ztp_bledne" => 0, "brak_kolumn_arkusza" => []];

    // --- Przebieg 1: zakres czasu
    $tMin = PHP_INT_MAX; $tMax = PHP_INT_MIN;
    if ($kanalyZtp) {
      foreach ($plikiZtp as $p) {
        $fh = fopen($p, "r"); $h = array_flip(dz_czytajNaglowek($fh));
        $iC = $h["channel_id"]; $iT = $h["start_utc"];
        while (($r = fgetcsv($fh, 0, ",", "\"", "")) !== false) {
          if (!isset($kanalyZtp[$r[$iC] ?? ""])) continue;
          $ts = dz_tsUtc((string)($r[$iT] ?? ""));
          if ($ts === null) continue;
          if ($ts < $tMin) $tMin = $ts;
          if ($ts > $tMax) $tMax = $ts;
        }
        fclose($fh);
      }
    }
    $arkFh = null; $arkIdx = [];
    if ($kolumnyArk) {
      if ($arkusz === null || !is_file($arkusz)) throw new RuntimeException("Mapowanie wymaga arkusza, a go nie ma.");
      $arkFh = fopen($arkusz, "r");
      $h = dz_czytajNaglowek($arkFh);
      $hi = array_flip($h);
      if (!isset($hi["date"])) throw new RuntimeException("Arkusz: brak kolumny date.");
      foreach (array_keys($kolumnyArk) as $k) {
        if (isset($hi[$k])) $arkIdx[$k] = $hi[$k]; else $stat["brak_kolumn_arkusza"][] = $k;
      }
      $iD = $hi["date"];
      while (($r = fgetcsv($arkFh, 0, ",", "\"", "")) !== false) {
        $d = trim((string)($r[$iD] ?? ""));
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:00$/', $d)) continue;
        $ts = strtotime($d);
        if ($ts === false) continue;
        if ($ts < $tMin) $tMin = $ts;
        if ($ts > $tMax) $tMax = $ts;
      }
    }
    if ($tMin === PHP_INT_MAX) throw new RuntimeException("Brak danych w źródłach.");
    $tMin -= $tMin % 3600; $tMax -= $tMax % 3600;

    // --- Wiersze: każda godzina UTC -> godzina lokalna (jesienią dwie godziny UTC na jeden wiersz)
    $etykiety = []; $utcDoWiersza = []; $wierszEtykiety = [];
    for ($ts = $tMin; $ts <= $tMax; $ts += 3600) {
      $e = date("Y-m-d H:00", $ts);
      if (!isset($wierszEtykiety[$e])) { $wierszEtykiety[$e] = count($etykiety); $etykiety[] = $e; }
      $utcDoWiersza[] = $wierszEtykiety[$e];
    }
    $n = count($etykiety);
    $wart = [];
    foreach (array_keys($kanalyZtp) as $k) $wart["ztp:$k"] = array_fill(0, $n, null);
    foreach (array_keys($arkIdx) as $k) $wart["arkusz:$k"] = array_fill(0, $n, null);

    // --- Przebieg 2: wartości. ZTP najpierw po godzinach UTC: ta sama godzina kanału w kilku
    // plikach (np. plik roczny i miesięczny) liczy się raz, wygrywa późniejszy plik (kolejność nazw).
    $nUtc = count($utcDoWiersza);
    $utcWart = [];
    foreach (array_keys($kanalyZtp) as $k) $utcWart[$k] = array_fill(0, $nUtc, null);
    $stat["ztp_duplikaty"] = 0;
    foreach ($kanalyZtp ? $plikiZtp : [] as $p) {
      $fh = fopen($p, "r"); $h = array_flip(dz_czytajNaglowek($fh));
      $iC = $h["channel_id"]; $iT = $h["start_utc"]; $iL = $h["liczba"];
      while (($r = fgetcsv($fh, 0, ",", "\"", "")) !== false) {
        $c = (string)($r[$iC] ?? "");
        if (!isset($kanalyZtp[$c])) { $stat["ztp_pominiete"]++; continue; }
        $ts = dz_tsUtc((string)($r[$iT] ?? ""));
        $ls = trim((string)($r[$iL] ?? ""));
        if ($ls === "") continue;                       // brak pomiaru
        if ($ts === null || !ctype_digit($ls)) { $stat["ztp_bledne"]++; continue; }
        $hi = intdiv($ts - $tMin, 3600);
        if ($utcWart[$c][$hi] !== null) $stat["ztp_duplikaty"]++; else $stat["ztp_wiersze"]++;
        $utcWart[$c][$hi] = (int)$ls;
      }
      fclose($fh);
    }
    foreach ($utcWart as $c => $vals) {
      $klucz = "ztp:$c";
      foreach ($vals as $hi => $v) {
        if ($v === null) continue;
        $w = $utcDoWiersza[$hi];                      // jesień: dwie godziny UTC -> jeden wiersz (suma)
        $wart[$klucz][$w] = ($wart[$klucz][$w] ?? 0) + $v;
      }
    }
    unset($utcWart);
    if ($arkFh) {
      rewind($arkFh); dz_czytajNaglowek($arkFh);
      while (($r = fgetcsv($arkFh, 0, ",", "\"", "")) !== false) {
        $d = trim((string)($r[$iD] ?? ""));
        if (!isset($wierszEtykiety[$d])) continue;
        $w = $wierszEtykiety[$d];
        foreach ($arkIdx as $k => $i) {
          $v = dz_liczba((string)($r[$i] ?? ""));
          if ($v === null) continue;
          $klucz = "arkusz:$k";
          $wart[$klucz][$w] = ($wart[$klucz][$w] ?? 0) + $v;
        }
      }
      fclose($arkFh);
    }

    // --- Zapis
    $tmp = $outPath . ".tmp." . getmypid();
    $out = fopen($tmp, "w");
    if (!$out) throw new RuntimeException("Nie mogę zapisać $outPath");
    fwrite($out, "date," . implode(",", array_keys($liczniki)) . "\n");
    for ($w = 0; $w < $n; $w++) {
      $dzien = substr($etykiety[$w], 0, 10);
      $linia = [$etykiety[$w]];
      foreach ($liczniki as $wpisy) {
        $suma = null; $brak = false;
        foreach ($wpisy as $m) {
          if (($m["od"] !== null && $dzien < $m["od"]) || ($m["do"] !== null && $dzien > $m["do"])) continue;
          $v = $wart[$m["zrodlo"] . ":" . $m["kanal"]][$w] ?? null;
          if ($v === null) { $brak = true; break; }
          $suma = ($suma ?? 0) + $v;
        }
        $linia[] = ($brak || $suma === null) ? "" : (string)$suma;
      }
      fwrite($out, implode(",", $linia) . "\n");
    }
    fclose($out);
    if (!rename($tmp, $outPath)) { @unlink($tmp); throw new RuntimeException("Nie mogę podmienić $outPath"); }
    $stat["wiersze"] = $n;
    $stat["od"] = $etykiety[0]; $stat["do"] = $etykiety[$n - 1];
    return $stat;
  } finally {
    date_default_timezone_set($tzPrev);
  }
}
