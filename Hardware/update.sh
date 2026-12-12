#!/bin/bash
# ============================================================
#  ELVOCONTROLL CM5 — KOMPLETNÝ UPDATE (1 príkaz)
#  Použitie:  bash ~/update.sh
#
#  Vždy ťahá NAJNOVŠIE úložisko: najprv zistí posledný commit
#  na vetve main a zip stiahne pinutý naň (branch zip je
#  ~5 min cachovaný, takto nikdy nepríde stará verzia).
# ============================================================

REPO="Ada20025/Elvosolar"
BRANCH="main"

have() { command -v "$1" >/dev/null 2>&1; }

# Stiahne URL do súboru — curl, wget alebo python3 (niečo z toho na CM5 vždy je)
fetch() {
    if have curl; then
        curl -fsSL --max-time 60 -A "elvocontroll-update" -o "$2" "$1"
    elif have wget; then
        wget -q -O "$2" "$1"
    elif have python3; then
        python3 -c 'import sys, urllib.request; urllib.request.urlretrieve(sys.argv[1], sys.argv[2])' "$1" "$2"
    else
        echo "    ❌ Nenašiel som curl, wget ani python3" >&2
        return 1
    fi
}

echo "=================================================="
echo "   ELVOCONTROLL — UPDATE Z GITHUBU"
echo "=================================================="

# 1. Zisti najnovší commit a stiahni čerstvý zip
echo "[1/6] Sťahujem najnovší kód..."
echo "    Nástroje: curl=$(have curl && echo áno || echo NIE), wget=$(have wget && echo áno || echo NIE), python3=$(have python3 && echo áno || echo NIE)"

COMMIT=""
if fetch "https://api.github.com/repos/${REPO}/commits/${BRANCH}" /tmp/elvosolar_commit.json; then
    COMMIT=$(sed -n 's/^[[:space:]]*"sha": "\([0-9a-f]\{40\}\)".*/\1/p' /tmp/elvosolar_commit.json | head -1)
fi

if [ -n "$COMMIT" ]; then
    ZIP_URL="https://github.com/${REPO}/archive/${COMMIT}.zip"
    echo "    Vetva: ${BRANCH} | Commit: $(echo "$COMMIT" | cut -c1-7)"
else
    ZIP_URL="https://github.com/${REPO}/archive/refs/heads/${BRANCH}.zip"
    echo "    ⚠️  Commit sa nepodarilo zistiť — použijem vetvu ${BRANCH}"
fi

rm -f /tmp/elvosolar_main.zip
if ! fetch "$ZIP_URL" /tmp/elvosolar_main.zip; then
    echo ""
    echo "❌ Sťahovanie zlyhalo. Diagnostika:"
    echo "    systémový čas: $(date)"
    if have getent; then
        HOST=$(getent hosts github.com 2>/dev/null | head -1)
        [ -n "$HOST" ] && echo "    DNS github.com: $HOST" || echo "    DNS github.com: NEFUNGUJE (žiadny internet?)"
    fi
    if have ping; then
        if ping -c1 -W3 1.1.1.1 >/dev/null 2>&1; then
            echo "    internet (ping 1.1.1.1): OK → problém je DNS alebo TLS (zlý čas?)"
        else
            echo "    internet (ping 1.1.1.1): NEDOSTUPNÝ → CM5 nemá internet"
        fi
    fi
    echo "    Skús ručne:  curl -v -o /dev/null https://github.com"
    rm -f /tmp/elvosolar_main.zip /tmp/elvosolar_commit.json
    exit 1
fi

# Over že zip je validný
unzip -t /tmp/elvosolar_main.zip > /dev/null 2>&1 \
    || { echo "❌ Zip je poškodený — skús znova"; rm -f /tmp/elvosolar_main.zip; exit 1; }
echo "    ✅ Zip stiahnutý a overený"

# 2. Rozbaľ
echo "[2/6] Rozbaľujem..."
rm -rf /tmp/elvosolar_extract
mkdir -p /tmp/elvosolar_extract
unzip -q /tmp/elvosolar_main.zip -d /tmp/elvosolar_extract
# Zip pinutý na commit sa rozbaľuje ako Elvosolar-<sha> — zjednoťme cestu
if [ ! -d /tmp/elvosolar_extract/Elvosolar-main ] && [ -d /tmp/elvosolar_extract/Elvosolar-"$COMMIT" ]; then
    mv /tmp/elvosolar_extract/Elvosolar-"$COMMIT" /tmp/elvosolar_extract/Elvosolar-main
fi
[ -d /tmp/elvosolar_extract/Elvosolar-main/Hardware ] || { echo "❌ Zip nemá očakávanú štruktúru"; exit 1; }
echo "    ✅ Rozbalené"

# 3. Backup databázy (nikdy nestrácaj dáta!)
echo "[3/6] Backup databázy..."
if [ -f ~/Hardware/database.db ]; then
    cp ~/Hardware/database.db ~/Hardware/database.db.bak.$(date +%Y%m%d_%H%M%S)
    # Nechaj len posledné 3 zálohy
    ls -t ~/Hardware/database.db.bak.* 2>/dev/null | tail -n +4 | xargs rm -f 2>/dev/null
    echo "    ✅ database.db zazálohovaná"
else
    echo "    ⚠️  Database.db nebola nájdená (prvá inštalácia?)"
fi

# 4. Zastav aplikáciu
echo "[4/6] Zastavujem aplikáciu..."
sudo systemctl stop elvosolar 2>/dev/null
sleep 2
echo "    ✅ Zastavené"

# 5. Skopíruj nové súbory (DB ostáva!)
echo "[5/6] Kopírujem nové súbory..."
cp -v /tmp/elvosolar_extract/Elvosolar-main/Hardware/*.py ~/Hardware/ 2>/dev/null
cp -v /tmp/elvosolar_extract/Elvosolar-main/Hardware/*.sh ~/Hardware/ 2>/dev/null
cp -v /tmp/elvosolar_extract/Elvosolar-main/Hardware/*.json ~/Hardware/ 2>/dev/null
cp -v /tmp/elvosolar_extract/Elvosolar-main/Hardware/*.txt ~/Hardware/ 2>/dev/null
cp -v /tmp/elvosolar_extract/Elvosolar-main/Hardware/*.md ~/Hardware/ 2>/dev/null
mkdir -p ~/Hardware/templates
cp -v /tmp/elvosolar_extract/Elvosolar-main/Hardware/templates/* ~/Hardware/templates/ 2>/dev/null
chmod +x ~/Hardware/*.sh 2>/dev/null
# Verzia kódu pre appku a admin menu — dôkaz, ktorý commit box naozaj beží
if [ -n "${COMMIT:-}" ]; then
    printf '%s %s\n' "$(echo "$COMMIT" | cut -c1-7)" "$(date '+%Y-%m-%d')" > ~/Hardware/CODE_BUILD 2>/dev/null
else
    printf 'vetva %s %s\n' "${BRANCH:-main}" "$(date '+%Y-%m-%d')" > ~/Hardware/CODE_BUILD 2>/dev/null
fi
echo "    ✅ Súbory aktualizované (database.db zachovaná)"

# 5b. VYMAŽ __pycache__ (staré skompilované bajtkódy spôsobujú zlé chyby)
echo "[5b] Mažem __pycache__ a staré .pyc..."
find ~/Hardware -name "__pycache__" -type d -exec rm -rf {} + 2>/dev/null
find ~/Hardware -name "*.pyc" -delete 2>/dev/null
echo "    ✅ Cache vyčistená"

# 5c. Inštalácia skrátenia elvo-log (aby fungoval ako príkaz, nie len bash ~/elvo-log)
if [ -f ~/Hardware/elvo-log.sh ]; then
    sudo cp ~/Hardware/elvo-log.sh /usr/local/bin/elvo-log 2>/dev/null && sudo chmod +x /usr/local/bin/elvo-log 2>/dev/null \
        && echo "    ✅ elvo-log príkaz nainštalovaný (funguje všade)" \
        || echo "    ⚠️  elvo-log: spúšťaj ako 'bash ~/Hardware/elvo-log.sh'"
fi

# 6. Spusti aplikáciu
echo "[6/6] Spúšťam aplikáciu..."
sudo systemctl start elvosolar
sleep 3
sudo systemctl is-active elvosolar > /dev/null \
    && echo "    ✅ Aplikácia beží" \
    || echo "    ❌ Aplikácia nejde — pozri: sudo journalctl -u elvosolar -n 20"

# Upratuj
rm -rf /tmp/elvosolar_main.zip /tmp/elvosolar_commit.json /tmp/elvosolar_extract

echo ""
echo "=================================================="
echo "   ✅ UPDATE DOKONČENÝ"
echo "   Logy:  elvo-log   |   Setup logy: elvo-log serial"
echo "=================================================="
