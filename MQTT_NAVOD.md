# MQTT — prevádzkový návod

Ovládanie strojov: web (Ruka) → Mosquitto (Mozog) → CM5 box (Ovládač).

| | |
|---|---|
| Príkazy | `stroje/<serial>/prikazy` (retained, QoS 1) — číta box |
| Stavy | `stroje/<serial>/stav` (retained, QoS 1) — píše box (JSON s telemetriou) |
| Výsledky | `stroje/<serial>/vysledok` (retained, QoS 1) — píše box (JSON) |
| Broker | `elvocontrol.elvosolar.sk:8883`, TLS povinné |
| Účet webu | `ControlUser` (zápis príkazov, čítanie stavov) |
| Účet boxu | meno = serial boxu `CM5-XXXXXX` (ACL `stroje/%u/#`) |

Plaintext zakázaný: `mqtt_client.py` TLS vynúti a `templates/mqtt.html` má TLS
pole zamknuté. Port 1883 neotváraj do internetu.

## Protokol v2 — box vie cez MQTT všetko

Starý holý text (`STROJ_START`) funguje ďalej. Parametre sa posielajú ako JSON:

```json
{"command": "SET_POWER", "value": 50}
```

| Príkaz | Parametre | Význam |
|---|---|---|
| `STROJ_START` / `STROJ_STOP` / `STROJ_AUTO` | — | režim meniča (ON / OFF / AUTO) |
| `STROJ_STATUS` | — | okamžité obnovenie stavu a telemetrie |
| `SET_OVERRIDE` | `value`: `ON`,`OFF`,`AUTO` | to isté ako vyššie, ale cez parametre |
| `SET_POWER` | `value`: 0–100 | zápis výkonu do SmartLoggera (%) |
| `SET_MODEL` | `value` | aktívny model regulácie |
| `SET_NIGHT_SLEEP` | `value`: `true`/`false` | nočný spánok |
| `SET_SETTINGS` | `min_power_w`, `max_power_w`, `min_soc_pct`, `max_soc_pct`, `auto_mode`, `night_sleep` | nastavenia regulácie |
| `SET_LED` | `mode`: `off`,`flashlight`,`white`,`color`; `brightness`; `r`,`g`,`b`,`w` | svetlo na boxe |
| `SET_NAME` | `value` | názov zariadenia |
| `RESTART_SERVICES` | — | reštart RS485/LAN rozhraní |
| `CLEAR_LOGS` | — | vymazanie logov v RAM |
| `REBOOT` | — | reštart CM5 |

`SET_SETTINGS`, `SET_NAME`, `RESTART_SERVICES`, `CLEAR_LOGS` a `REBOOT` smie
poslať len rola **admin**. Ostatné príkazy aj `manazer`. Každý príkaz sa
potvrdí do `stroje/<serial>/vysledok` (`status`, `message`, `ts`) a stav sa
hneď publikuje znova.

**Stav (JSON v2)** obsahuje: `state`, `serial`, `override`, `model`,
`night_sleep`, `power_ac`, `battery_soc`, `temp`, `grid_freq`, `devices[]`
(na úrovni zariadení), `name`, `ts`. Starý web, ktorý čakal holý text, dostane
stav v `state`; web appka tento JSON už parsuje a zobrazí telemetriu.

**Overenie príkazu:**

```bash
mosquitto_pub -h elvocontrol.elvosolar.sk -p 8883 \
  --cafile /etc/letsencrypt/live/elvocontrol.elvosolar.sk/fullchain.pem \
  -u ControlUser -P '<heslo>' -t 'stroje/CM5-A1B2C3/prikazy' \
  -m '{"command":"SET_POWER","value":50}' -q 1 -r
mosquitto_sub -h elvocontrol.elvosolar.sk -p 8883 \
  --cafile /etc/letsencrypt/live/elvocontrol.elvosolar.sk/fullchain.pem \
  -u ControlUser -P '<heslo>' -t 'stroje/+/vysledok' -v -C 1
```

## 1. Server (raz)

```bash
sudo apt install mosquitto mosquitto-clients certbot
sudo cp Software/App/mqtt/server/mosquitto.conf /etc/mosquitto/conf.d/elvo.conf
sudo cp Software/App/mqtt/server/acl.txt      /etc/mosquitto/acl.txt
sudo certbot certonly --standalone -d elvocontrol.elvosolar.sk
sudo mkdir -p /etc/mosquitto/certs
sudo cp /etc/letsencrypt/live/elvocontrol.elvosolar.sk/*.pem /etc/mosquitto/certs/
sudo chown -R mosquitto:mosquitto /etc/mosquitto/certs && sudo chmod 640 /etc/mosquitto/certs/*
sudo mosquitto_passwd -c /etc/mosquitto/passwd webapp
sudo chown root:mosquitto /etc/mosquitto/passwd && sudo chmod 640 /etc/mosquitto/passwd
sudo systemctl restart mosquitto
```

Firewall: do internetu len **8883** (+ 80/443 kvôli obnove certu).

**Obnova certu** (platí 90 dní) — bez hooku Mosquitto po obnove zostane na starom
certe a spojenia začnú padať:

```bash
sudo tee /etc/letsencrypt/renewal-hooks/deploy/mosquitto.sh >/dev/null <<'EOF'
#!/bin/sh
cp /etc/letsencrypt/live/elvocontrol.elvosolar.sk/*.pem /etc/mosquitto/certs/
chown mosquitto:mosquitto /etc/mosquitto/certs/*
systemctl restart mosquitto
EOF
sudo chmod +x /etc/letsencrypt/renewal-hooks/deploy/mosquitto.sh
```

## 2. Pridanie boxov

Na serveri:

```bash
sudo ./scripts/mqtt_setup.sh CM5-A1B2C3                      # jeden box
sudo ./scripts/mqtt_setup.sh CM5-A1B2C3 CM5-D4E5F6 CM5-7788  # viac naraz, jeden reload
sudo FORCE=1 ./scripts/mqtt_setup.sh CM5-A1B2C3              # rotácia hesla
```

Skript vygeneruje heslá, pridá používateľov, obnoví brokera a vypíše údaje pre
box. Heslo sa zobrazí len raz. Existujúcich používateľov neprepíše. Voliteľné
premenné: `PASSWD_FILE`, `ACL_FILE`, `SERVICE`, `MQTT_HOST`, `CAFILE`.

## 3. Box (kabelem, raz)

1. Serial: `http://<IP-boxu>/mqtt` → **Serial / ID** (`CM5-XXXXXX`). Rovnaký
   serial použi v `mqtt_setup.sh` — musí sa rovnať presne.
2. Na `http://<IP-boxu>/mqtt` vyplň: server `elvocontrol.elvosolar.sk`,
   port `8883`, TLS zapnuté (zamknuté), používateľ = serial, heslo z výpisu.
3. Uložiť — klient sa reštartuje sám.

## 4. Web

Údaje brokera dáva `Software/App/mqtt_config.local.php` (gitignored; pri FTP/zip
nasadení ide so sebou) alebo env premenné:

```
MQTT_BROKER_HOST=elvocontrol.elvosolar.sk
MQTT_BROKER_PORT=8883
MQTT_BROKER_TLS=1
MQTT_WEB_USER=ControlUser
MQTT_WEB_PASS=<heslo webu>
```

CA cert `isrgrootx1.pem` je v `Software/App`. `/mqtt` vidí len rola `admin`
alebo `manazer`.

## 5. Overenie

```bash
mosquitto_sub -h elvocontrol.elvosolar.sk -p 8883 \
  --cafile /etc/letsencrypt/live/elvocontrol.elvosolar.sk/fullchain.pem \
  -u ControlUser -P '<heslo>' -t 'stroje/+/stav' -v
```

Má vypísať riadky `stroje/<serial>/stav`. Na boxe musí diagnostika hlásiť
`✅ Pripojené`, témy `stroje/<serial>/prikazy` a `.../stav`, „bez chýb“.
Potom na webe `/mqtt` klikni Zapnúť/Vypnúť.

## 6. Keď to nefunguje

| Príznak | Príčina | Riešenie |
|---|---|---|
| `Broker odmietol prihlásenie (kód 5)` | zlý používateľ alebo heslo | heslo z `mqtt_setup.sh`, používateľ = serial |
| Pripojené, ale web nič nevidí | serial ≠ používateľ → ACL zamietol | zjednoť serial s používateľom |
| `paho-mqtt nie je nainštalované` | nespustil sa `start.sh` | `./update.sh` |
| `Broker nie je nakonfigurovaný` | prázdne `mqtt_host` v DB | vyplň `/mqtt` na boxe |
| Web: „Broker nedostupný“ | hosting blokuje odchozí 8883 | `Software/App/mqtt/server/http_bridge.py` |
| Stav naskočí až po pár sekundách | `/api/mqtt/states` čaká 2 s, cache 5 s | normálne |
| Po obnove certu spojenia padajú | chýba renew hook | hook v sekcii 1 |

Debug: `sudo tail -f /var/log/mosquitto/mosquitto.log` (hľadaj `denied`).

## 7. Bezpečnosť

- Heslo boxu je v DB boxu v plaintexte (`system_settings.mqtt_password`) — box
  musí byť fyzicky zabezpečený.
- 1883 nikdy neotváraj do internetu; plaintext = čitateľné heslá.
- Príkazy z webu majú CSRF, whitelist, audit (`mqtt_audit`) a limit 30/min.
- Retained príkaz znamená, že box po výpadku vykoná posledný príkaz z cloudu.
