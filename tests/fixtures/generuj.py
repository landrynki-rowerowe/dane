"""Generuje sztuczne pliki testowe w formacie publikacji ZTP (liczby wymyślone, kanały fikcyjne).

Uruchom: python3 tests/fixtures/generuj.py
Wartości są stałe, żeby testy mogły je sprawdzać:
  900001 (licznik aaa)      10 na godzinę; 2025-03-30T05Z = 0; 2025-03-30T06Z brak wiersza
  900011/900012 (bbb IN/OUT) 3 i 4;       2025-03-30T08Z brak OUT (pusta liczba)
  900021 -> 900022 (ccc)    1 do 2025-03-29, potem kanał zastępczy 2
  999999                    kanał spoza mapowania (ma być pominięty)
"""
import csv, hashlib, json, os
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo

D = os.path.join(os.path.dirname(__file__), "ztp")
PL = ZoneInfo("Europe/Warsaw")
os.makedirs(D, exist_ok=True)

OKRESY = [  # (od, do) w UTC, pełne godziny
    (datetime(2025, 3, 28, 23, tzinfo=timezone.utc), datetime(2025, 3, 31, 0, tzinfo=timezone.utc)),
    (datetime(2025, 10, 24, 22, tzinfo=timezone.utc), datetime(2025, 10, 27, 0, tzinfo=timezone.utc)),
    (datetime(2026, 1, 1, 0, tzinfo=timezone.utc), datetime(2026, 1, 2, 0, tzinfo=timezone.utc)),
]

def wiersze():
    for od, do in OKRESY:
        t = od
        while t < do:
            yield t
            t += timedelta(hours=1)

def iso(t):
    return t.strftime("%Y-%m-%dT%H:00:00Z")

pliki = {}
for t in wiersze():
    lok = t.astimezone(PL)
    rows = pliki.setdefault(f"godzinowe_{lok.year}.csv", [])
    def add(site, ch, n):
        rows.append([site, ch, iso(t), lok.isoformat(), n])
    if iso(t) != "2025-03-30T06:00:00Z":
        add(100001, 900001, 0 if iso(t) == "2025-03-30T05:00:00Z" else 10)
    add(100002, 900011, 3)
    add(100002, 900012, "" if iso(t) == "2025-03-30T08:00:00Z" else 4)
    if lok.date().isoformat() <= "2025-03-29":
        add(100003, 900021, 1)
    else:
        add(100003, 900022, 2)
    add(100099, 999999, 50)
pliki["godzinowe_2025.csv"].append([100001, 900001, "2025-10-25T10:30:00Z", "", "abc"])  # błędny wiersz
pliki["godzinowe_2026.csv"].append([100001, 900001, "2026-01-01T13:00:00Z", "2026-01-01T14:00:00+01:00", 99])  # duplikat: wygrywa późniejszy

meta = []
for nazwa, rows in sorted(pliki.items()):
    p = os.path.join(D, nazwa)
    with open(p, "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f, lineterminator="\n")
        w.writerow(["site_id", "channel_id", "start_utc", "start_lokalny", "liczba"])
        w.writerows(rows)
    meta.append(nazwa)

with open(os.path.join(D, "liczniki.csv"), "w", newline="", encoding="utf-8") as f:
    w = csv.writer(f, lineterminator="\n")
    w.writerow(["site_id", "channel_id", "nazwa", "kierunek", "lat", "lon", "data_od", "data_do", "uwagi"])
    w.writerow([100001, 900001, "Licznik testowy A", "", 50.06, 19.94, "2016-11-18", "", ""])
    w.writerow([100002, 900011, "Licznik testowy B", "IN", 50.05, 19.95, "2018-07-07", "", ""])
    w.writerow([100002, 900012, "Licznik testowy B", "OUT", 50.05, 19.95, "2018-07-07", "", ""])
    w.writerow([100003, 900021, "Licznik testowy C", "", 50.07, 19.96, "2016-11-18", "2025-03-29", "stary kanał"])
    w.writerow([100003, 900022, "Licznik testowy C", "", 50.07, 19.96, "2025-03-30", "", "kanał zastępczy"])
meta.insert(0, "liczniki.csv")

def sha(n):
    with open(os.path.join(D, n), "rb") as f:
        return hashlib.sha256(f.read()).hexdigest()

index = {
    "wersja_formatu": "1.0",
    "zaktualizowano": "2026-12-18T06:05:00+01:00",
    "licencja": {"nazwa": "CC BY 4.0", "url": "https://creativecommons.org/licenses/by/4.0/deed.pl"},
    "informacja_o_zrodle": "Dane: Zarząd Transportu Publicznego w Krakowie (TEKST TESTOWY)",
    "pliki": [{"nazwa": n, "url": n, "zaktualizowano": "2026-12-18T06:05:00+01:00", "sha256": sha(n)} for n in meta],
    "zmiany": [{"data": "2026-12-18", "opis": "Pliki testowe"}],
}
with open(os.path.join(D, "index.json"), "w", encoding="utf-8") as f:
    json.dump(index, f, ensure_ascii=False, indent=2)
print("OK:", ", ".join(meta))
