# ElvoControll — MANUÁL zariadenia (CM5 + LED pásek)

Tento manuál popisuje **čo znamenajú farby na LED páse zariadenia** a **nastavenia**, ktoré vieš ovládať z appky.

---

## 1. Farby a vzory LED pásku (3 LED, SK6812 RGBW, GPIO 27)

| Farba / vzor | Stav | Čo to znamená |
|---|---|---|
| ⚪ **Vypnuté** (`#000000`) | `off` | Pásek nesvieti. |
| 🔵 **Modrá stále** (`#0000FF`) | `boot` | Systém sa spúšťa (boot). |
| 🔵 **Modrá 2× blik** (`#0000FF`) | `no_data` | Prvé spustenie / v databáze ešte nie sú dáta. |
| 🔵 **Modrá prechádza po LED** (`#0000FF`) | `bus` | Komunikácia so SmartLoggerom / striedačom (Modbus). |
| 🔵 **Modrá postupne rozsvecuje LED 1→3** (`#0000FF`) | `cmd_send` | Odosiela sa príkaz Zap/Vyp. |
| 🩵 **Azúrová 2× blik** (`#00FFFF`) | `setup` | Zariadenie čaká na nastavenie (setup režim). |
| 🩵 **Azúrová rýchlo bliká** (`#00FFFF`) | `ap_mode` | WiFi hotspot pre nastavenie je aktívny. |
| 🟢 **Zelená stále** (`#00FF00`) | `connecting` | Systém sa pripája. |
| 🟢 **Zelená stále** (`#00FF00`) | `ok` | Všetko OK — SmartLogger odpovedá, cloud beží. |
| 🟢 **Zelená stále** (`#00FF00`) | `app` | Komunikácia s aplikáciou / databázou (len ak je zapnutá „LED informácia“). |
| 🌿 **Modrozelená stále** (`#0082FF`) | `cloud` | Komunikácia s cloudom. |
| 🟣 **Fialová behá po 3 LED** (`#9600FF`) | `scanning` | Hľadajú sa zariadenia na zbernici. |
| 🩷 **Ružová 2× blik** (`#FF0078`) | `test` | **Medzikrok:** práve beží skúška 2 (cez web) alebo overenie konfigurácie. |
| 🟡 **Jantárová stále** (`#FF8C00`) | `warn` | Varovanie: vysoká teplota alebo nízke SOC. |
| 🟠 **Jantárová 4× blik** (`#FF8C00`) | `net_error` | Chyba WiFi / internetu. |
| 🔴 **Červená 3× blik** (`#FF0000`) | `bus_error` | SmartLogger / striedač neodpovedá (Modbus TCP/RS485). |
| 🔴 **Červená stále** (`#FF0000`) | `inverter_fault` | Striedač hlási poruchu (fault). |
| 🟠 **Červeno-oranžová 5× rýchlo** (`#FF2800`) | `cmd_error` | Striedač príkaz nevykonal (test/overenie zlyhalo). |
| 🟢 **Zelená 1× blik** (`#00FF00`) | `update_check` | Kontroluje sa nová verzia. |
| 🟢 **Zelená 2× blik** (`#00FF00`) | `update_download` | Sťahuje sa nová verzia. |
| 🟢 **Zelená 3× blik** (`#00FF00`) | `update_install` | Zapisujú sa nové súbory. |
| 🟢 **Zelená stále** (`#00FF00`) | `update_restart` | Reštart aplikácie po update. |
| ⚪ **Čistá biela** (`#FFFFFF`) | `flashlight` | Manuálne svetlo z appky (baterka). |
| ⚪ **Manuálna farba** | `manual` | Manuálna farba nastavená z appky. |

> Poznámka: informačné blikanie (`bus`, `app`) je štandardne **vypnuté**, aby LED ticho svietila zelenou (stav OK). Zapnúť sa dá v appke.

### Pri skúškach SmartLoggera
- **Skúška 1/2 (káblom):** prebieha zápis do SmartLogera.
- **Skúška 2/2 (cez web):** zariadenie začne **ružovo 2× blikať** (`test`) — to je medzikrok, že príkaz prišlo z cloudu a box ho vykonáva.
- **Overenie konfigurácie (Wi-Fi / Ethernet / Sieť):** rovnako **ružová 2× blik**, kým beží kontrola.
- Po úspechu zasvieti **zelená** (`ok`), pri chybe **červeno-oranžová 5×** (`cmd_error`).
- Po dokončení setupu sa box hlási do cloudu každých 5 s → zariadenie v zozname je **Online**.

---

## 2. Nastavenia LED (jas, baterka, informácia)

LED pásek ovládaš v appke vpravo hore tlačidlom **baterka** (ikona baterky v hlavičke):

1. **Jas LED pásku (%)** — posúvač **5 – 100 %**.
   - Znížením alebo zvýšením posúvača sa zmení **svietivosť celého LED pásku** na zariadení.
   - Platí pre všetky farby a stavy (zelená, modrá, blikanie aj baterka).
   - Nastavenie sa uloží do zariadenia a po reštarte ostane zachované.
2. **Baterka (ZAPNÚŤ / VYPNÚŤ BATERKU)** — rozsvieti LED na čisto bielo (manuálne svetlo).
3. **LED informácia** — zapne/vypne informačné modré a zelené blikanie pri komunikácii so SmartLoggerom a appkou.
4. **Zavrieť** — zatvorí okno. Jas ostáva nastavený.

### Cez API (pre technikov)
- `GET http://<box>:<port>/api/led/status` — aktuálny stav, farba a jas.
- `GET http://<box>:<port>/api/led/legend` — slovník všetkých farieb a významov.
- `POST http://<box>:<port>/api/led` s JSON:
  - `{"mode":"brightness","brightness":40}` — nastaví jas LED pásku na 40 %.
  - `{"mode":"flashlight","brightness":80}` — baterka na 80 %.
  - `{"mode":"off"}` — vypne svetlo.

Na diagnostiku na zariadení:
```
curl -s localhost/api/led/status
cat ~/Hardware/diagnostics/led_last.json
tail -n 20 ~/Hardware/diagnostics/led.log
```

---

## 3. Online stav po konfigurácii

- Po dokončení setupu sa CM5 každých **5 sekúnd** hlási do cloudu (`/api/cm5/poll`).
- Cloud podľa toho nastaví `last_seen` a zariadenie v **Admin menu** a v dashboarde ukáže **Online**.
- Ak box token nemá alebo server nemá v prostredí `CM5_API_TOKEN`, cloud požiadavku odmietne (HTTP 401). Vtedy:
  - nastav rovnaký dlhý token (min. 24 znakov) na serveri aj v boxe, alebo
  - ak token na serveri nie je nastavený, API beží v kompatibilnom režime a box sa pripojí bez tokenu.
- Skontroluj log boxu: `elvo-log` — pri chybe tam je HTTP kód (napr. `HTTP 401 — cloud neprijal telemetriu`).

## Prihlásenie a odhlásenie
- **PC (prehliadač):** po zatvorení karty/okna alebo po prejdení inam sa relácia odhlási.
- **Mobil s odtlačkom / Face ID:** v Nastavenia účtu → Zabezpečenie zapni „Prihlásenie odtlačkom / tvárou“. Na prihlasovacej stránke sa potom zobrazí tlačidlo na prihlásenie bez hesla.
- **Mobil v prehliadači:** pri prejdení inam sa neodhlasuje — vrátiš sa cez odtlačok alebo tvár.

### Častá chyba: `HTTP 401` na telemetrii / `HTTP 403` pri štartovej registrácii
Príčina je nesedžiaci alebo chýbajúci `CM5_API_TOKEN` medzi serverom a boxom.
1. Na serveri (hosting) skontroluj premennú prostredia `CM5_API_TOKEN`.
2. Ak tam token je, nastav **rovnaký** token na boxe, napr. do služby:
   ```
   sudo nano /etc/systemd/system/elvosolar.service
   # do [Service] pridaj riadok:
   Environment=CM5_API_TOKEN=sem_ten_isty_token
   sudo systemctl daemon-reload && sudo systemctl restart elvosolar
   ```
   Alebo ho ulož do lokálnej DB boxu (bez reštartu systemd):
   ```
   sqlite3 ~/Hardware/database.db "INSERT OR REPLACE INTO system_settings(key,value) VALUES('cm5_api_token','sem_ten_isty_token');"
   sudo systemctl restart elvosolar
   ```
3. Ak server token nemá nastavený vôbec, stačí nahrať aktuálny `Software/App/index.php` na hosting — box sa potom pripojí bez tokenu.
4. Po oprave musí v logu zmiznúť `HTTP 401` a v Admin menu musí byť zariadenie **Online** (box sa hlási každých 5 s).
