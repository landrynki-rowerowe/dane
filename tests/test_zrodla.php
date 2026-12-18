<?php
declare(strict_types=1);
// Testy budowy danych wejściowych z otwartych danych ZTP i arkusza (pliki testowe, liczby wymyślone).
// Uruchom: php tests/test_zrodla.php   (najpierw: python3 tests/fixtures/generuj.py)

require __DIR__ . "/../admin/zrodla_ztp.php";
date_default_timezone_set("Europe/Warsaw");

$fx = __DIR__ . "/fixtures";
$tmp = sys_get_temp_dir() . "/dane-test-" . getmypid();
mkdir("$tmp/zrodlo", 0775, true);
foreach (glob("$fx/ztp/*") as $f) copy($f, "$tmp/zrodlo/" . basename($f));

$bledy = 0;
function ok(bool $war, string $opis): void {
  global $bledy;
  echo ($war ? "  ok   " : "  BŁĄD ") . $opis . "\n";
  if (!$war) $bledy++;
}

echo "Synchronizacja\n";
$s = dz_synchronizujZtp("$tmp/zrodlo/index.json", "$tmp/cache");
ok(count($s["godzinowe"]) === 2, "dwa pliki godzinowe");
$s2 = dz_synchronizujZtp("$tmp/zrodlo/index.json", "$tmp/cache");
$m = json_decode(file_get_contents("$tmp/cache/manifest.json"), true);
ok(count($m) === 3, "manifest zna 3 pliki, drugi przebieg nic nie pobiera");
$przed = file_get_contents("$tmp/cache/godzinowe_2026.csv");
file_put_contents("$tmp/zrodlo/godzinowe_2026.csv", "zepsuty plik\n");
$idx = json_decode(file_get_contents("$tmp/zrodlo/index.json"), true);
foreach ($idx["pliki"] as &$p) if ($p["nazwa"] === "godzinowe_2026.csv") $p["sha256"] = str_repeat("0", 64);
unset($p);
file_put_contents("$tmp/zrodlo/index.json", json_encode($idx));
ob_start(); $s3 = dz_synchronizujZtp("$tmp/zrodlo/index.json", "$tmp/cache"); ob_end_clean();
ok(count($s3["godzinowe"]) === 2, "po błędzie nadal dwa pliki godzinowe");
ok(file_get_contents("$tmp/cache/godzinowe_2026.csv") === $przed, "zły plik (sha256) odrzucony, została poprzednia kopia");

echo "Budowa\n";
$map = dz_wczytajMapowanie("$fx/zrodla.csv");
$st = dz_zbudujCsv($map, $s["godzinowe"], "$fx/arkusz.csv", "$tmp/data.csv");
$fh = fopen("$tmp/data.csv", "r");
$h = fgetcsv($fh, 0, ",", "\"", "");
$w = []; $etykiety = [];
while (($r = fgetcsv($fh, 0, ",", "\"", "")) !== false) { $w[$r[0]] = array_combine($h, $r); $etykiety[] = $r[0]; }
$v = fn($d, $k) => $w[$d][$k] ?? "(brak wiersza)";

ok($h === ["date", "aaa", "bbb", "ccc", "tel"], "nagłówek: date + liczniki w kolejności mapowania");
ok(count($etykiety) === count(array_unique($etykiety)), "każda godzina lokalna występuje raz");
ok($v("2025-10-26 02:00", "aaa") === "20", "jesień: dwie godziny 02:00 zsumowane (10 + 10)");
ok(!isset($w["2025-03-30 02:00"]), "wiosna: brak wiersza 02:00");
ok($v("2025-03-30 01:00", "aaa") === "10" && $v("2025-03-30 03:00", "aaa") === "10", "wiosna: 01:00 i 03:00 są");
ok($v("2025-03-30 07:00", "aaa") === "0", "zero zostaje zerem");
ok($v("2025-03-30 08:00", "aaa") === "", "brak wiersza w ZTP = puste pole");
ok($v("2025-03-30 09:00", "bbb") === "7", "IN + OUT = 3 + 4");
ok($v("2025-03-30 10:00", "bbb") === "", "brak jednego kierunku = puste pole, nie połowa");
ok($v("2025-03-29 12:00", "ccc") === "1" && $v("2025-03-30 12:00", "ccc") === "2", "kanał zastępczy od daty z mapowania");
ok($v("2025-10-26 02:00", "tel") === "7", "arkusz: zdublowana godzina 02:00 zsumowana (6 + 1)");
ok($v("2025-10-26 03:00", "tel") === "0" && $v("2025-10-26 04:00", "tel") === "", "arkusz: 0 i puste rozróżnione");
ok($v("2026-01-01 12:00", "aaa") === "10", "drugi plik roczny wczytany");
ok($v("2025-06-15 12:00", "aaa") === "", "przerwa między okresami: puste wiersze");
ok($v("2026-01-01 14:00", "aaa") === "99" && $st["ztp_duplikaty"] === 1, "ta sama godzina kanału dwa razy: liczy się raz, wygrywa późniejszy wiersz");
ok($st["ztp_bledne"] === 1, "błędny wiersz ZTP policzony");
ok($st["ztp_pominiete"] > 0, "kanał spoza mapowania pominięty");

array_map("unlink", array_filter(glob("$tmp/{,*/}*", GLOB_BRACE), "is_file"));
@rmdir("$tmp/cache"); @rmdir("$tmp/zrodlo"); @rmdir($tmp);
echo $bledy ? "\nBŁĘDY: $bledy\n" : "\nWszystkie testy OK\n";
exit($bledy ? 1 : 0);
