#!/usr/bin/env bash
# mqtt_setup.sh — pridanie ďalších CM5 boxov do Mosquitto brokera.
#
# Spúšťa sa NA FIREMNOM SERVERI (tam, kde beží Mosquitto), nie na boxe.
#
#   sudo ./scripts/mqtt_setup.sh CM5-A1B2C3
#   sudo ./scripts/mqtt_setup.sh CM5-A1B2C3 CM5-D4E5F6 CM5-778899
#   sudo FORCE=1 ./scripts/mqtt_setup.sh CM5-A1B2C3     # rotácia hesla
#
# Pre každý serial vygeneruje heslo a pridá používateľa do password_file.
# ACL pattern stroje/%u/# mu dá prístup len na jeho vlastné topic-y.
# Existujúceho používateľa neprepíše (iba s FORCE=1).
#
# Serial musí byť PRESNE taký, aký box hlási na http://<IP>/mqtt (CM5-XXXXXX).
#
# Voliteľné premenné prostredia:
#   PASSWD_FILE  /etc/mosquitto/passwd
#   ACL_FILE     /etc/mosquitto/acl.txt
#   SERVICE      mosquitto
#   MQTT_HOST    elvocontrol.elvosolar.sk  (len pre výpis a test)
#   CAFILE       /etc/letsencrypt/live/<MQTT_HOST>/fullchain.pem
set -euo pipefail

PASSWD_FILE="${PASSWD_FILE:-/etc/mosquitto/passwd}"
ACL_FILE="${ACL_FILE:-/etc/mosquitto/acl.txt}"
SERVICE="${SERVICE:-mosquitto}"
MQTT_HOST="${MQTT_HOST:-elvocontrol.elvosolar.sk}"
CAFILE="${CAFILE:-/etc/letsencrypt/live/$MQTT_HOST/fullchain.pem}"
FORCE="${FORCE:-0}"
SERIAL_RE='^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$'

die()  { printf '❌ %s\n' "$1" >&2; exit 1; }
warn() { printf '⚠️  %s\n' "$1" >&2; }

[ "$#" -gt 0 ] || die "Použitie: sudo $0 CM5-A1B2C3 [CM5-D4E5F6 ...]"
[ "$(id -u)" -eq 0 ] || die "Spusti ako root: sudo $0 $*"
command -v mosquitto_passwd >/dev/null || die "chýba mosquitto_passwd (apt install mosquitto mosquitto-clients)"
command -v openssl >/dev/null || die "chýba openssl (apt install openssl)"

# Presná zhoda prvého poľa — serial môže obsahovať bodku, preto žiadny regex.
user_exists() { awk -F: -v u="$1" '$1 == u { f = 1 } END { exit !f }' "$PASSWD_FILE"; }

if [ ! -f "$ACL_FILE" ]; then
    warn "$ACL_FILE neexistuje — bez ACL dostane každý box prístup ku všetkým topicom."
elif ! grep -Eq 'pattern[[:space:]]+readwrite[[:space:]]+stroje/%u/#' "$ACL_FILE"; then
    warn "V $ACL_FILE chýba 'pattern readwrite stroje/%u/#' — box sa pripojí, ale jeho"
    warn "topic-y broker zamietne. Doplň riadok a restartuj $SERVICE."
fi

if [ ! -f "$PASSWD_FILE" ]; then
    ( umask 077; : > "$PASSWD_FILE" )
    chmod 640 "$PASSWD_FILE"
fi

# Najprv over VŠETKY serialy — nech nezostane polovica pridaná bez reloadu.
for serial in "$@"; do
    printf '%s' "$serial" | grep -Eq "$SERIAL_RE" \
        || die "Neplatný serial '$serial' (písmená, čísla, . _ -; 3–64 znakov)"
done

CA_ARG=""
[ -f "$CAFILE" ] && CA_ARG="--cafile $CAFILE"

added=(); skipped=()
for serial in "$@"; do
    if user_exists "$serial" && [ "$FORCE" != "1" ]; then
        warn "Používateľ '$serial' už existuje — nechávam bez zmeny (FORCE=1 na rotáciu)"
        skipped+=("$serial")
        continue
    fi
    password=$(openssl rand -hex 16)
    mosquitto_passwd -b "$PASSWD_FILE" "$serial" "$password" \
        || die "Nepodarilo sa pridať '$serial' do $PASSWD_FILE"
    added+=("$serial|$password")
done

if [ "${#added[@]}" -gt 0 ]; then
    if getent group mosquitto >/dev/null 2>&1; then
        chown root:mosquitto "$PASSWD_FILE"
        chmod 640 "$PASSWD_FILE"
    else
        warn "Skupina 'mosquitto' neexistuje — nastavujem 644, aby broker súbor prečítal."
        chmod 644 "$PASSWD_FILE"
    fi
    systemctl try-reload-or-restart "$SERVICE" >/dev/null 2>&1 \
        || die "Nepodarilo sa obnoviť $SERVICE — spusti ručne: systemctl restart $SERVICE"
    sleep 1
    systemctl is-active --quiet "$SERVICE" \
        || die "$SERVICE nie je aktívny — journalctl -u $SERVICE -n 50"
    echo "✅ $SERVICE beží s novými heslami"
fi

if [ "${#added[@]}" -eq 0 ]; then
    echo "Žiadny nový box sa nepridal."
else
    echo
    echo "Heslo sa zobrazí LEN TERAZ — hneď ho zadaj na boxe (http://<IP-boxu>/mqtt):"
    for entry in "${added[@]}"; do
        serial="${entry%%|*}"; password="${entry#*|}"
        cat <<EOF

── $serial
   Server:      $MQTT_HOST
   Port:        8883
   TLS:         zaškrtnuté (povinné)
   Používateľ:  $serial
   Heslo:       $password
   Overenie:    mosquitto_pub -h $MQTT_HOST -p 8883 $CA_ARG -u '$serial' -P '$password' -t 'stroje/$serial/stav' -m 'STATUS_AUTO' -q 1 -r
   Zmazanie testovacieho stavu: rovnaký príkaz, ale namiesto -m '…' použi -n
EOF
    done
fi

[ "${#skipped[@]}" -eq 0 ] || { echo; echo "Preskočené (už existujú): ${skipped[*]}"; }
echo
echo "Ak box hlási 'Broker odmietol prihlásenie', používateľ musí byť PRESNE"
echo "serial z boxu (http://<IP-boxu>/mqtt → Serial / ID)."
