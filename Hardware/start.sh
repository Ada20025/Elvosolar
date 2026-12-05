#!/bin/bash
# ============================================================
#  ElvoControll CM5 — START (systemd riadi reštarty, žiadne slučky)
# ============================================================

VENV_PYTHON="/home/pi/Hardware/venv/bin/python3"
APP_DIR="/home/pi/Hardware"

# Ak venv neexistuje, vytvor ho
if [ ! -f "$VENV_PYTHON" ]; then
    echo "[SETUP] Vytváram venv..."
    python3 -m venv /home/pi/Hardware/venv
    $VENV_PYTHON -m pip install --quiet fastapi uvicorn pyserial pymodbus requests gpiod paho-mqtt cryptography adafruit-blinka adafruit-circuitpython-neopixel
    echo "[SETUP] Závislosti nainštalované."
fi

# MQTT klient (paho-mqtt) — doinštaluj aj do staršieho existujúceho venv
if ! $VENV_PYTHON -c "import paho.mqtt" >/dev/null 2>&1; then
    $VENV_PYTHON -m pip install --quiet paho-mqtt \
        && echo "[SETUP] paho-mqtt doinštalované." \
        || echo "[SETUP] ⚠️ paho-mqtt sa nepodarilo nainštalovať (MQTT bude vypnuté)"
fi

# Adafruit NeoPixel (Blinka) — driver pre LED, funguje aj bez kernel overlayu
if ! $VENV_PYTHON -c "import board, neopixel" >/dev/null 2>&1; then
    $VENV_PYTHON -m pip install --quiet adafruit-blinka adafruit-circuitpython-neopixel \
        && echo "[SETUP] adafruit neopixel doinštalované (LED cez Blinka)." \
        || echo "[SETUP] ⚠️ adafruit neopixel sa nepodarilo nainštalovať (LED cez kernel overlay ostávajú)"
fi

# ============================================================
# CLEANUP: žiadna iná inštancia nesmie bežať (jedna práca = systemd)
# ============================================================
echo "[CLEANUP] Upratujem staré procesy..."
pkill -9 -f "python3.*app.py" 2>/dev/null
# Zabi cudzie start.sh (mimo systemd - napr. ručné nohup)
MY_PID=$$
for pid in $(pgrep -f "bash.*start.sh"); do
    if [ "$pid" != "$MY_PID" ] && [ "$pid" != "$PPID" ]; then
        echo "[CLEANUP] Zabíjam cudzí start.sh PID=$pid"
        kill -9 "$pid" 2>/dev/null
    fi
done
sleep 1
for PORT in 80 5020; do
    PIDS=$(fuser $PORT/tcp 2>/dev/null | tr -d ' ')
    if [ -n "$PIDS" ]; then
        echo "[CLEANUP] Port $PORT drží PID: $PIDS - ukončujem..."
        kill -9 $PIDS 2>/dev/null
        sleep 1
    fi
done
echo "[CLEANUP] ✅ Porty 80 + 5020 voľné"

# ============================================================
# NETWORK ROUTE PRE SMARTLOGGER (len host route - internet ostane fungovať)
# ============================================================
if command -v sqlite3 >/dev/null 2>&1; then
    SMARTLOGGER_IP=$(sqlite3 /home/pi/Hardware/database.db "SELECT smartlogger_ip FROM devices WHERE smartlogger_ip IS NOT NULL AND smartlogger_ip != '' LIMIT 1" 2>/dev/null)
    if [ -z "$SMARTLOGGER_IP" ]; then
        SMARTLOGGER_IP=$(sqlite3 /home/pi/Hardware/database.db "SELECT value FROM system_settings WHERE key='smartlogger_ip'" 2>/dev/null)
    fi
    # IP sa pouziva PRESNE ako je v DB (ziadny prepis)
    if [ -n "$SMARTLOGGER_IP" ]; then
        # 1) eth0 MUSI mat adresu v sieti SmartLoggera (napr. 192.168.8.20/24)
        SL_NET=$(echo "$SMARTLOGGER_IP" | cut -d. -f1-3)
        if ! ip -4 addr show dev eth0 2>/dev/null | grep -q "inet $SL_NET."; then
            ip link set eth0 up 2>/dev/null || true
            ip addr add "$SL_NET.20/24" dev eth0 2>/dev/null \
                && echo "[NETWORK] eth0 adresa: $SL_NET.20/24 (siet SmartLoggera)" \
                || echo "[NETWORK] Nepodarilo sa pridat adresu na eth0"
        fi
        # 2) Host route: najprv kabel (eth0), potom WiFi (SmartLogger moze byt na sieti routera)
        # Dostupnost sa testuje na porte 502 (Modbus TCP), NIE pingom —
        # SmartLogger casto ICMP ignoruje, hoci Modbus TCP funguje.
        sl_tcp_ok() {
            timeout 3 bash -c "</dev/tcp/$1/${2:-502}" >/dev/null 2>&1
        }
        ip route replace $SMARTLOGGER_IP/32 dev eth0 2>/dev/null || true
        if sl_tcp_ok $SMARTLOGGER_IP 502; then
            echo "[NETWORK] SmartLogger $SMARTLOGGER_IP dostupny cez eth0 (Modbus TCP :502)"
        else
            ip route replace $SMARTLOGGER_IP/32 dev wlan0 2>/dev/null || true
            if sl_tcp_ok $SMARTLOGGER_IP 502; then
                echo "[NETWORK] SmartLogger $SMARTLOGGER_IP dostupny cez wlan0 (nie cez kabel)"
            else
                ip route del $SMARTLOGGER_IP/32 2>/dev/null || true
                echo "[NETWORK] SmartLogger $SMARTLOGGER_IP neodpoveda na port 502 ani cez eth0, ani cez wlan0 (kabel? Modbus TCP zapnuty?)"
            fi
        fi
    else
        echo "[NETWORK] SmartLogger IP nie je nakonfigurovaná (urob setup káblom)"
    fi
fi

# ============================================================
# WIFI AUTO-RECONNECT (config z DB - prežije reštart aj update)
# ============================================================
if command -v nmcli >/dev/null 2>&1 && command -v sqlite3 >/dev/null 2>&1; then
    WIFI_OK=$(nmcli -t -f GENERAL.STATE device show wlan0 2>/dev/null | grep -c "connected" || true)
    if [ "$WIFI_OK" -eq 0 ]; then
        WIFI_SSID=$(sqlite3 /home/pi/Hardware/database.db "SELECT value FROM system_settings WHERE key='wifi_ssid'" 2>/dev/null)
        WIFI_PASS=$(sqlite3 /home/pi/Hardware/database.db "SELECT value FROM system_settings WHERE key='wifi_pass'" 2>/dev/null)
        if [ -n "$WIFI_SSID" ]; then
            echo "[NETWORK] WiFi nie je pripojené - pokúšam sa o $WIFI_SSID (uložený config)..."
            nmcli dev wifi connect "$WIFI_SSID" password "$WIFI_PASS" >/dev/null 2>&1 \
                && echo "[NETWORK] ✅ WiFi $WIFI_SSID pripojené (z uloženého configu)" \
                || echo "[NETWORK] ⚠️ WiFi sa nepripojilo (pokračujem - LAN/host route funguje)"
        fi
    else
        echo "[NETWORK] ✅ WiFi už pripojené (autoconnect z NetworkManager)"
    fi
fi

# ============================================================
# WIFI POWER SAVE OFF (power_save=on spôsobuje odpojenia a net_error)
# ============================================================
if command -v iw >/dev/null 2>&1; then
    iw dev wlan0 set power_save off >/dev/null 2>&1 && \
        echo "[NETWORK] WiFi power_save vypnuté (stabilita)" || \
        echo "[NETWORK] Nepodarilo sa vypnúť power_save"
fi
if command -v iwconfig >/dev/null 2>&1; then
    iwconfig wlan0 power off >/dev/null 2>&1 || true
fi

# ============================================================
# UPDATER (jedna inštancia, hodinový cyklus)
# ============================================================
pgrep -f "update_service.py" >/dev/null || \
    $VENV_PYTHON $APP_DIR/update_service.py 2>/dev/null &

# ============================================================
# ROLLBACK PO NEÚSPEŠNOM UPDATE
# Ak predošlý update nenabehol (app.py sa nepotvrdil do 180 s), vrátime
# súbory z .bak. CM5 tak nikdy nezostane mŕtvy na pokazenom update.
# ============================================================
if [ -f /tmp/elvo_update_pending.json ]; then
    echo "[UPDATE] Neúplný update — kontrolujem, či treba rollback..."
    $VENV_PYTHON $APP_DIR/update_service.py --rollback-stale 2>&1 || true
fi

# ============================================================
# HLAVNY WEB SERVER - popredie (systemd ho stráži a reštartuje)
# ============================================================
echo "[APLIKÁCIA] >>> Spúšťam app.py <<<"
cd $APP_DIR
exec $VENV_PYTHON $APP_DIR/app.py 2>&1
