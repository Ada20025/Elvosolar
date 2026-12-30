# -*- coding: utf-8 -*-
"""
ElvoControll CM5 - Serial Config Service
Cita JSON config z USB UART konzoly (kedy pouzivatel posiela setup z web stranky cez WebSerial).

Ako to funguje:
1. Pouzivatel otvori setup na https://app.elvosolar.sk/setup
2. Klikne "🔌 Pripojiť cez USB UART" (Chrome na PC, kabel z PC do CM5)
3. WebSerial posle JSON config cez USB kabel do CM5 konzoly
4. Tento service ho precita a ulozi do database.db (rovnako ako /api/admin/claim)
5. CM5 sa nastavi aj ked NEMA WiFi - vsetko islo cez kabel

Spusta sa automaticky v app.py ako background thread.
"""

import os
import sys
import json
import time
import glob
import threading
import serial
from datetime import datetime

BASE_DIR = os.path.dirname(os.path.abspath(__file__))


def _cloud_headers():
    """Hlavičky pre strojové API: vlastný User-Agent + X-CM5-Token (env CM5_API_TOKEN alebo DB)."""
    h = {"User-Agent": "ElvoControll-CM5/1.0"}
    tok = (os.environ.get("CM5_API_TOKEN") or "").strip()
    if not tok:
        try:
            conn = get_db_connection()
            cur = conn.cursor()
            cur.execute("SELECT value FROM system_settings WHERE key = 'cm5_api_token' LIMIT 1")
            row = cur.fetchone()
            conn.close()
            if row and row[0]:
                tok = str(row[0]).strip()
        except Exception:
            pass
    if tok:
        h["X-CM5-Token"] = tok
    return h
if BASE_DIR not in sys.path:
    sys.path.insert(0, BASE_DIR)

LOG_PREFIX = "[SERIAL-CONFIG]"

# Mozne porty kde moze byt USB konzola (PC -> CM5 kabel)
CANDIDATE_PORTS = [
    '/dev/ttyACM0',   # USB CDC (najcastejsie pre CM5 console)
    '/dev/ttyGS0',    # USB gadget serial (CM5 gadget mode)
    '/dev/ttyAMA0',   # GPIO UART (CM5)
    '/dev/ttyUSB0',   # USB-UART prevodnik
    '/dev/ttyUSB1',
    '/dev/ttyACM1',
    '/dev/serial0',   # GPIO UART fallback
]

# Znacenie zaciatku a konca JSON v raw streame (BYTES - buffer je bytes!)
JSON_START = b'{'
MIN_JSON_LEN = 30


def log(msg):
    print(f"{LOG_PREFIX} {msg}", flush=True)


def get_db_connection():
    from database import get_db_connection as _g
    return _g()


def is_already_configured():
    """Skontroluje ci je zariadenie uz nastavene (is_claimed=1)."""
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT value FROM system_settings WHERE key = 'is_claimed'")
        row = cursor.fetchone()
        conn.close()
        return row and str(row[0]) == '1'
    except Exception:
        return False


def find_console_port():
    """Najde port kde prideju data z PC (USB konzola)."""
    found = sorted(
        glob.glob('/dev/ttyACM*') +
        glob.glob('/dev/ttyUSB*') +
        glob.glob('/dev/ttyGS*') +
        ['/dev/serial0']
    )
    for p in CANDIDATE_PORTS:
        if p in found or os.path.exists(p):
            return p
    return None


def get_box_serial():
    """Stabilny serial boxu odvodeny z MAC adresy - rovnaky cely zivot zariadenia.
    Jedna identita pre: registraciu do cloudu, poll prikazov, telemetriu aj report-ip."""
    try:
        from system_service import SystemService
        mac = SystemService.get_mac_suffix()
        if mac and mac != 'UNKNOWN':
            return f"CM5-{mac}"
    except Exception:
        pass
    return f"CM5-{int(time.time())}"


def apply_config(config):
    """
    Aplikuje JSON config do database.db - rovnako ako /api/admin/claim na CM5.
    config = JSON poslany z setup stranky cez WebSerial.
    """
    try:
        conn = get_db_connection()
        cursor = conn.cursor()

        brand_id = str(config.get('brand_id', 'huawei'))
        category_id = str(config.get('category_id', ''))
        model_id = str(config.get('model_id', ''))
        slave_id = int(config.get('slave_id', 1) or 1)
        device_name = str(config.get('device_name') or config.get('name') or 'Moje zariadenie')
        ssid = str(config.get('ssid') or '')
        password = str(config.get('password') or '')
        has_battery = 1 if config.get('has_battery', True) else 0

        # 0. Self-healing: dopln chybajuce stlpce (hocijaka stara schema)
        dev_cols = [r[1] for r in cursor.execute("PRAGMA table_info(devices)").fetchall()]
        for col, ddl in [
            ('connection_type', "VARCHAR(20) DEFAULT 'modbus_tcp'"),
            ('smartlogger_ip', "VARCHAR(50) DEFAULT ''"),
            ('smartlogger_port', 'INTEGER DEFAULT 502'),
            ('modbus_slave_id', 'INTEGER DEFAULT 205'),
            ('min_okte_price_eur', 'FLOAT DEFAULT 0'),
        ]:
            if col not in dev_cols:
                try:
                    cursor.execute(f"ALTER TABLE devices ADD COLUMN {col} {ddl}")
                except Exception:
                    pass
                dev_cols.append(col)

        # 1. Uloz/zmen hlavne zariadenie + NORMALIZUJ serial na MAC identitu boxu
        # (stary serial moze byt CM5-{timestamp} alebo SN-CM5-... - cloud by ho nespároval)
        box_serial = get_box_serial()
        cursor.execute("SELECT id FROM devices LIMIT 1")
        row = cursor.fetchone()
        if row:
            cursor.execute(
                "UPDATE devices SET serial_number=?, name=?, brand_id=?, category_id=?, model_id=?, sub_type=?, modbus_slave_id=? WHERE id=?",
                (box_serial, device_name, brand_id, category_id, model_id, category_id, 0, row[0])
            )
            keep_id = row[0]
        else:
            cursor.execute(
                "INSERT INTO devices (serial_number, name, brand_id, category_id, model_id, sub_type, modbus_slave_id) VALUES (?,?,?,?,?,?,?)",
                (box_serial, device_name, brand_id, category_id, model_id, category_id, 0)
            )
            keep_id = cursor.lastrowid

        # 1a. PURGE: CM5 riadi JEDNO zariadenie (seba) - vsetky stare/smene riadky
        # (Mdatabase, testy, stary serial) su nepotrebne a robia bordel v telemetrii
        try:
            cursor.execute("DELETE FROM devices WHERE id != ?", (keep_id,))
            removed = cursor.rowcount
            if removed and removed > 0:
                log(f"🧹 Purge: zmazanych {removed} starych zariadeni z lokalnej DB")
        except Exception:
            pass

        # 1b. Komunikacia: TCP (SmartLogger cez LAN) / RTU (RS485) - podla configu
        smart_ip = str(config.get('smartlogger_ip') or config.get('smart_ip') or '').strip()
        smart_port = int(config.get('smartlogger_port') or config.get('smart_port') or 502)
        smart_unit = int(config.get('smartlogger_unit_id') or config.get('unit_id') or 0)
        conn_type_val = str(config.get('connection_type') or '').lower()
        if not conn_type_val:
            # Odvod z kadial prisli udaje: IP pritomna -> tcp inak rtu
            conn_type_val = 'modbus_tcp' if smart_ip else 'modbus_rtu'
        try:
            set_parts, set_vals = [], []
            if 'connection_type' in dev_cols:
                set_parts.append('connection_type=?'); set_vals.append(conn_type_val)
            if smart_ip and 'smartlogger_ip' in dev_cols:
                set_parts.append('smartlogger_ip=?'); set_vals.append(smart_ip)
                set_parts.append('smartlogger_port=?'); set_vals.append(smart_port)
            if smart_ip and 'modbus_slave_id' in dev_cols:
                set_parts.append('modbus_slave_id=?'); set_vals.append(smart_unit)
            if set_parts:
                set_vals.append(row[0] if row else 1)
                cursor.execute(f"UPDATE devices SET {', '.join(set_parts)} WHERE id=?", set_vals)
        except Exception as _econn:
            log(f"⚠️ connection_type skip: {_econn}")

        # 1c. IP aj do system_settings — meraci cyklus ju odtial cita ako fallback.
        # Inak ostala stara IP a box sa pripajal na nu, hoci v devices bola nova.
        if smart_ip:
            try:
                cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('smartlogger_ip', ?)", (smart_ip,))
                cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('smartlogger_port', ?)", (str(smart_port),))
            except Exception:
                pass

        # 2. WiFi ak prisla
        if ssid:
            try:
                cursor.execute(
                    "INSERT OR REPLACE INTO system_settings (key, value) VALUES ('wifi_ssid', ?)",
                    (ssid,)
                )
                try:
                    from database import encrypt_secret
                    _wifi_pw = encrypt_secret(password)
                except Exception:
                    _wifi_pw = password
                cursor.execute(
                    "INSERT OR REPLACE INTO system_settings (key, value) VALUES ('wifi_pass', ?)",
                    (_wifi_pw,)
                )
            except Exception:
                pass

        # 2b. Ostatne nastavenia - vsetko co prislo, CM5 pochopi (univerzalny config)
        extra_settings = {
            'comm_mode': config.get('comm_mode') or 'LOCAL_MODBUS',
            'device_name': device_name,
            'active_cable_cores': str(config.get('active_cable_cores') or ''),
            'meter_mode': 'NONE',
        }
        # cloud_username = e-mail admina, ktory setupoval - cloud podla neho priradi zariadenie SPRVNEMU uctu
        cu = str(config.get('cloud_username') or '').strip()
        if cu:
            extra_settings['cloud_username'] = cu
        sm = config.get('smart_meter') or {}
        if isinstance(sm, dict) and sm.get('enabled'):
            extra_settings['meter_mode'] = str(sm.get('type', 'standalone')).upper()
            for k, v in sm.items():
                if k != 'enabled':
                    extra_settings[f'meter_{k}'] = str(v)
        for k, v in extra_settings.items():
            if v is None or v == '':
                continue
            try:
                cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES (?, ?)", (k, str(v)))
            except Exception:
                pass

        # 3. NEOZNACUJ ako claimed - setup este NIE JE dokonceny.
        #    is_claimed=1 nastavi az prikaz 'setup_complete' z posledneho kroku wizardu.
        try:
            cursor.execute("INSERT OR IGNORE INTO system_settings (key, value) VALUES ('is_claimed', '0')")
        except Exception:
            pass

        conn.commit()
        conn.close()

        log(f"✅ Config aplikovany: name={device_name}, brand={brand_id}, ssid={'***' if ssid else '-'}")
        return True
    except Exception as e:
        log(f"❌ Chyba pri aplikovani configu: {e}")
        return False


def register_to_cloud(config):
    """
    CM5 sa SAM zaregistruje do cloudovej DB.
    Zavola sa po uspesnom aplikovani configu - ked CM5 dostane internet.
    Skusa to opakovane kym sa to nepodari (WiFi moze prist neskor).
    """
    import requests

    CLOUD = os.environ.get("CLOUD_SERVER_URL", "https://app.elvosolar.sk")

    # Serial z lokalnej DB - INAK by sa kazdou registraciou vytvorilo nove zariadenie v cloude
    _serial = get_box_serial()
    try:
        conn2 = get_db_connection()
        cur2 = conn2.cursor()
        cur2.execute("SELECT serial_number FROM devices WHERE serial_number IS NOT NULL LIMIT 1")
        r2 = cur2.fetchone()
        if r2 and r2[0]:
            _serial = str(r2[0])
        conn2.close()
    except Exception:
        pass

    payload = {
        'brand_id': str(config.get('brand_id', 'huawei')),
        'category_id': str(config.get('category_id', '')),
        'model_id': str(config.get('model_id', '')),
        'slave_id': int(config.get('slave_id', 1) or 1),
        'has_battery': bool(config.get('has_battery', True)),
        'name': str(config.get('device_name') or config.get('name') or 'Moje zariadenie'),
        'comm_mode': str(config.get('comm_mode') or 'LOCAL_MODBUS'),
        'serial': _serial,
        # SmartLogger parametre — nech cloud DB drží správny test slave (default 205 -> 0)
        'smartlogger_ip': str(config.get('smartlogger_ip') or config.get('smart_ip') or '').strip(),
        'smartlogger_port': int(config.get('smartlogger_port') or config.get('smart_port') or 502),
        'modbus_slave_id': int(config.get('smartlogger_unit_id') or config.get('unit_id') or 0),
        # E-mail admina, ktory setupoval - cloud priradi zariadenie presne TOMUTO uctu
        'owner_email': str(config.get('cloud_username') or '').strip()
    }

    def _try_register():
        try:
            r = requests.post(f"{CLOUD}/api/user/claim-device", json=payload, headers=_cloud_headers(), timeout=8)
            if r.status_code == 200:
                # Over aj TELo odpovede - HTTP 200 s {"status":"error"} nie je uspech!
                try:
                    body = r.json()
                except Exception:
                    body = {}
                if str(body.get('status', 'success')).lower() == 'error':
                    log(f"⚠️ Cloud odmietol registraciu: {body.get('message', '?')}")
                    return False
                log(f"✅ CM5 sa sam zaregistroval do cloudovej DB ako {_serial}")
                return True
            log(f"⚠️ Cloud registration: HTTP {r.status_code}")
        except Exception as e:
            log(f"⏳ Cloud nedostupny (skusam dalej): {e}")
        return False

    # Vsetko v backgrounde - setup potvrdi OKAMZITE aj ked cloud nie je dostupny.
    # CM5 funguje lokalne (Local Modbus) uplne bez cloudu - registracia je len pre dashboard.
    def _retry():
        # Prvy pokus hned (mozno uz ma internet cez LAN)
        if _try_register():
            return
        # RETRY NEKONECNE kazdych 60s - WiFi/internet moze prist kedykolvek neskorsie
        # (predtym len 20x30s = 10 minut a potom zariadenie nikdy v dashboarde nevzniklo)
        attempt = 0
        while True:
            attempt += 1
            time.sleep(60)
            if _try_register():
                return
            if attempt % 10 == 0:
                log(f"⏳ Cloud registracia: {attempt}. pokus (cakam na internet/WiFi)...")
    threading.Thread(target=_retry, daemon=True).start()


def connect_wifi_if_needed(ssid, password):
    """Pripoji WiFi z configu. Pouziva rovaku (sifrovanie-tolerantnu) logiku ako setup."""
    if not ssid:
        return
    try:
        import subprocess
        from system_service import SystemService
        iface = SystemService._wifi_iface()
        if SystemService._wifi_active_ssid(iface) == ssid:
            log(f"\u2705 WiFi {ssid} uz je pripojene \u2014 preskakujem"); return
        log(f"\U0001F4E1 Pripajam WiFi: {ssid}")
        res = SystemService.connect_wifi(ssid, password)
        if str(res.get('status', '')).lower() == 'success':
            log(f"\u2705 WiFi {ssid} pripojene ({res.get('message', '')})")
            # === PERSISTENCIA: WiFi sa musi sama pripojit aj po restarte ===
            try:
                # Profil sa vola "elvo-<ssid>", nie <ssid>. Autoconnect treba
                # nastavit na skutocnom aktivnom profile, inak sa WiFi po
                # restarte sama nepripoji.
                _prof = ssid
                try:
                    _prof = subprocess.check_output(
                        ['nmcli', '-g', 'GENERAL.CONNECTION', 'device', 'show', iface],
                        text=True, timeout=8).strip() or ssid
                except Exception:
                    _prof = ssid
                subprocess.run(['nmcli', 'connection', 'modify', 'id', _prof, 'connection.autoconnect', 'yes'],
                               timeout=10, capture_output=True)
                subprocess.run(['nmcli', 'connection', 'modify', 'id', _prof, 'connection.autoconnect-priority', '10'],
                               timeout=10, capture_output=True)
            except Exception:
                pass
        else:
            log(f"\u26A0\uFE0F WiFi {ssid} sa nepripojilo (pokracujem bez WiFi): {res.get('message', '')}")
    except Exception as e:
        log(f"\u26A0\uFE0F WiFi pripojenie zlyhalo (pokracujem bez WiFi): {e}")


def _iface_ipv4(iface):
    """IPv4 adresa konkretneho rozhrania ('' ak ziadna)."""
    try:
        import subprocess
        r = subprocess.run(['ip', '-4', '-o', 'addr', 'show', 'dev', iface],
                           capture_output=True, text=True, timeout=4)
        for tok in (r.stdout or '').split():
            if tok.count('.') == 3 and '/' in tok:
                return tok.split('/')[0]
    except Exception:
        pass
    return ''


def _ping(ip, iface=None, timeout=2):
    try:
        import subprocess
        cmd = ['ping', '-c', '1', '-W', str(timeout)]
        if iface:
            cmd += ['-I', iface]
        cmd.append(str(ip))
        return subprocess.run(cmd, capture_output=True, timeout=timeout + 3).returncode == 0
    except Exception:
        return False


def _iface_ipv4_all(iface):
    """Vsetky IPv4 adresy rozhrania (eth0 moze mat DHCP adresu AJ adresu siete SmartLoggera)."""
    try:
        import subprocess
        r = subprocess.run(['ip', '-4', '-o', 'addr', 'show', 'dev', str(iface)],
                           capture_output=True, text=True, timeout=4)
        out = []
        for tok in (r.stdout or '').split():
            if tok.count('.') == 3 and '/' in tok:
                a = tok.split('/')[0]
                if a and not a.startswith('169.254.') and a not in out:
                    out.append(a)
        return out
    except Exception:
        return []


def _cm5_net_hint(ip=None):
    """Presna diagnostika: IP na rozhraniach + ci SmartLogger odpoveda na ping."""
    parts = []
    for ifc in ('eth0', 'wlan0'):
        addrs = _iface_ipv4_all(ifc)
        if addrs:
            parts.append(f'{ifc}=' + ' + '.join(addrs))
    txt = (' CM5: ' + ', '.join(parts) + '.') if parts else ''
    if ip:
        txt += (f' Ping {ip}: eth0=' + ('OK' if _ping(ip, 'eth0') else 'nie') +
                ', wlan0=' + ('OK' if _ping(ip, 'wlan0') else 'nie') + '.')
        txt += ' Skontroluj Modbus TCP v SmartLogeri (port 502) a ci je kabel v LAN porte.'
        txt += ' CM5 si adresu v sieti SmartLoggera (napr. 192.168.8.20) doplna sam na eth0 - ak tam nie je, kabel nie je pripojeny priamo do LAN portu SmartLoggera.'
    return txt


def _ensure_smartlogger_route(ip):
    """CM5 musi mat adresu v sieti SmartLoggera + host route cez spravne rozhranie.
    Skusi najprv eth0 (priamy kabel), potom wlan0 (SmartLogger na WiFi sieti).
    Vracia True ak sa nieco zmenilo (oplati sa skusit pripojenie znova)."""
    try:
        import subprocess
        parts = str(ip).split('.')
        if len(parts) != 4:
            return False
        net = '.'.join(parts[:3])
        changed = False

        if _ping(ip):
            return False  # uz je dostupny, netreba nic menit

        # 1) eth0 - kabel do LAN portu SmartLoggera
        e0 = _iface_ipv4('eth0')
        if not e0.startswith(net + '.'):
            subprocess.run(['ip', 'link', 'set', 'eth0', 'up'], capture_output=True, timeout=4)
            r = subprocess.run(['ip', 'addr', 'add', net + '.20/24', 'dev', 'eth0'],
                               capture_output=True, text=True, timeout=4)
            if r.returncode == 0:
                changed = True
                log(f"[NETWORK] eth0 dostal adresu {net}.20/24 (siet SmartLoggera {ip})")
        r2 = subprocess.run(['ip', 'route', 'replace', str(ip) + '/32', 'dev', 'eth0'],
                            capture_output=True, text=True, timeout=4)
        if r2.returncode == 0:
            changed = True
            log(f"[NETWORK] host route {ip} dev eth0")
        if _ping(ip):
            return True

        # 2) wlan0 - SmartLogger moze byt na WiFi/LAN sieti routera
        subprocess.run(['ip', 'route', 'replace', str(ip) + '/32', 'dev', 'wlan0'],
                       capture_output=True, timeout=4)
        if _ping(ip):
            log(f"[NETWORK] {ip} dostupny cez wlan0 (nie cez eth0)")
            return True

        # ani jedno rozhranie -> zrus host route, aby platil default
        subprocess.run(['ip', 'route', 'del', str(ip) + '/32'], capture_output=True, timeout=4)
        log(f"[NETWORK] {ip} neodpoveda ani cez eth0, ani cez wlan0")
        return changed
    except Exception as e:
        log(f"[NETWORK] Nepodarilo sa doplnit siet pre {ip}: {e}")
        return False


def _set_power_test_hold(seconds=180):
    """Po skuske drz zapisanu hodnotu. Meraci cyklus inak hned zapise svoj vykon
    (napr. 100 %) a test ukaze inu hodnotu, ako pouzivatel zadal."""
    try:
        conn = get_db_connection()
        cur = conn.cursor()
        cur.execute(
            "INSERT OR REPLACE INTO system_settings (key, value) VALUES ('power_test_hold_until', ?)",
            (str(time.time() + float(seconds)),)
        )
        conn.commit()
        conn.close()
        return True
    except Exception as e:
        log(f"[TEST] drzanie hodnoty sa nezapisalo: {e}")
        return False


def execute_test_power(ip, port, unit_id, pct):
    """
    Testovací zápis výkonu priamo na SmartLogger (Modbus TCP) z CM5.
    Register 40428 (dokumentácia) -> adresuje sa PRIAMO 40428, gain 10, signed 16-bit.
    Vracia dict s výsledkom (ok, readback, chybová správa).
    """
    try:
        # LED: modra prechadzajuca = komunikacia so SmartLoggerom / striedacom
        try:
            from led_service import LedService
            LedService().set_state("bus")
        except Exception:
            pass
        from pymodbus.client import ModbusTcpClient
        client = ModbusTcpClient(host=ip, port=int(port or 502), timeout=3)
        if not client.connect():
            # Siet SmartLoggera nemusi byt na eth0 (napr. po zmene IP v setupe) - dopln adresu + route a skus znova
            client.close()
            if _ensure_smartlogger_route(ip):
                time.sleep(0.5)
            client = ModbusTcpClient(host=ip, port=int(port or 502), timeout=3)
            if not client.connect():
                return {'ok': False, 'error': f'Nepodarilo sa pripojiť k {ip}:{port}.' + _cm5_net_hint(ip)}
        try:
            # Presne podla overeneho PC skriptu: FC16 write_registers na adrese 40428 (BEZ offsetu)
            # Priklad z PC co fungoval: write_registers(address=40428, values=[490], device_id=0) pre 49%
            reg_addr = 40428
            raw = int(round(float(pct) * 10)) & 0xFFFF  # gain 10, signed (490 pre 49%, 780 pre 78%)
            unit = int(unit_id or 0)
            # Kompatibilita pymodbus: nova verzia = device_id, starsia = slave (pripadne unit)
            def _call(fn, **kw):
                for param in ('device_id', 'slave', 'unit'):
                    try:
                        return fn(**{param: unit})
                    except TypeError:
                        continue
                return fn()  # posledna moznost - bez parametra
            # FC16 (multi-register) - presne co SmartLogger prijima (FC06 odmietal exception_code=4)
            # Precitaj POVODNU hodnotu pred zapisom (UI ju zobrazi - co vratit spat po teste)
            original = None
            try:
                r0 = _call(lambda **kw: client.read_holding_registers(address=reg_addr, count=1, **kw))
                if not r0.isError():
                    v0 = r0.registers[0]
                    if v0 > 32767: v0 -= 65536
                    original = round(v0 / 10.0, 1)
            except Exception:
                pass
            w = _call(lambda **kw: client.write_registers(address=reg_addr, values=[raw], **kw))
            if w.isError():
                # Fallback: skus FC06 (single) - niektore firmware to chapu
                w2 = _call(lambda **kw: client.write_register(address=reg_addr, value=raw, **kw))
                if w2.isError():
                    return {'ok': False, 'error': f'SmartLogger odmietol zápis (FC16: {w} / FC06: {w2})'}
            # Drz zapisanu hodnotu, kym test neskonci (inak ju meraci cyklus prepise)
            _set_power_test_hold()
            time.sleep(0.5)
            r = _call(lambda **kw: client.read_holding_registers(address=reg_addr, count=1, **kw))
            if r.isError():
                return {'ok': True, 'original_pct': original, 'readback_pct': None, 'note': 'Zápis prešiel, spätné čítanie zlyhalo'}
            v = r.registers[0]
            if v > 32767: v -= 65536
            return {'ok': True, 'original_pct': original, 'readback_pct': round(v / 10.0, 1)}
        finally:
            client.close()
    except Exception as e:
        return {'ok': False, 'error': str(e)[:200]}


def handle_box_command(obj, ser):
    """
    Spracuje príkaz z PC cez USB kábel (JSON s kľúčom 'cmd').
    Podporované: test_power. Odpovedá JSON-om späť do kábla.
    Vracia True ak bol príkaz rozpoznaný a spracovaný.
    """
    cmd = str(obj.get('cmd', '')).strip().lower()
    if not cmd:
        return False

    if cmd == 'get_info':
        # Setup si vyzdvihne serial + konfiguraciu CM5 (pre web skusku 2 po odpojeni kabla)
        try:
            conn = get_db_connection()
            cur = conn.cursor()
            cur.execute("SELECT serial_number, smartlogger_ip, smartlogger_port, modbus_slave_id FROM devices LIMIT 1")
            row = cur.fetchone(); conn.close()
            info = {
                'cmd': 'info',
                'serial': str(row[0]) if row else '',
                'ip': str(row[1]) if row else '',
                'port': int(row[2]) if row else 502,
                'unit_id': int(row[3]) if row else 0,
            }
        except Exception:
            info = {'cmd': 'info', 'serial': '', 'ip': '', 'port': 502, 'unit_id': 0}
        try:
            import json as _json
            ser.write((_json.dumps(info) + '\n').encode('utf-8'))
        except Exception as e:
            log(f"⚠️ Nemožno poslať info: {e}")
        return True

    if cmd == 'setup_complete':
        # AZ TERAZ je setup dokonceny - az teraz sa box sprava ako nastaveny.
        try:
            conn = get_db_connection()
            cur = conn.cursor()
            cur.execute("DELETE FROM system_settings WHERE key = 'is_claimed'")
            cur.execute("INSERT INTO system_settings (key, value) VALUES ('is_claimed', '1')")
            conn.commit()
            conn.close()
            log("SETUP DOKONCENY - is_claimed=1")
            _ok_done = True
        except Exception as _e_done:
            log(f"setup_complete zlyhal: {_e_done}")
            _ok_done = False
        try:
            import json as _json
            ser.write((_json.dumps({'cmd': 'setup_complete_ack', 'ok': _ok_done}) + chr(10)).encode('utf-8'))
            ser.flush()
        except Exception:
            pass
        return True
    if cmd == 'test_power':
        ip = str(obj.get('ip') or '')
        port = int(obj.get('port') or 502)
        unit = int(obj.get('unit_id') or 0)
        pct = float(obj.get('pct') or 0)
        if not (-100 <= pct <= 100):
            resp = {'cmd': 'test_power_result', 'ok': False, 'error': 'Hodnota mimo rozsahu −100 až 100 %'}
        elif not ip:
            resp = {'cmd': 'test_power_result', 'ok': False, 'error': 'Chýba IP adresa SmartLoggera'}
        else:
            log(f"🧪 TEST POWER cez kábel: {pct}% -> {ip}:{port} (unit {unit})")
            # OKAMZITA ODPOVED: PC nemusi cakat naslepo, kym Modbus zapis dobehne
            try:
                import json as _json
                ser.write((_json.dumps({'cmd': 'test_power_ack', 'ok': True, 'message': 'CM5 prijal prikaz - zapisujem'}) + chr(10)).encode('utf-8'))
                ser.flush()
            except Exception:
                pass
            res = execute_test_power(ip, port, unit, pct)
            log(f"🧪 TEST POWER výsledok: {res}")
            resp = {'cmd': 'test_power_result'}
            resp.update(res)
        try:
            import json as _json
            ser.write((_json.dumps(resp) + '\n').encode('utf-8'))
        except Exception as e:
            log(f"⚠️ Nemožno poslať test odpoveď: {e}")
        return True

    if cmd == 'wifi_test':
        # Setup overuje Wi-Fi hned po zadaní údajov - box sa pokúsi pripojiť a povie výsledok.
        ssid = str(obj.get('ssid') or '').strip()
        password = str(obj.get('password') or '')
        resp = {'cmd': 'wifi_test_result'}
        if not ssid:
            resp.update({'ok': False, 'error': 'Chýba názov Wi-Fi (SSID).'})
        else:
            log(f"📶 WiFi test cez kábel: {ssid}")
            # OKAMZITA ODPOVED: pripajanie k WiFi trva aj 40 s - PC nesmie cakat bez odozvy
            try:
                import json as _json
                ser.write((_json.dumps({'cmd': 'wifi_test_ack', 'ok': True, 'message': 'CM5 prijal WiFi udaje - pripajam'}) + chr(10)).encode('utf-8'))
                ser.flush()
            except Exception:
                pass
            try:
                from system_service import SystemService

                def _prog(text):
                    # priebeh pripajania posielame do setupu (PC tak vidi, co sa deje)
                    try:
                        import json as _pj
                        ser.write((_pj.dumps({'cmd': 'wifi_test_progress', 'message': str(text)}) + chr(10)).encode('utf-8'))
                        ser.flush()
                    except Exception:
                        pass

                res = SystemService.connect_wifi(ssid, password, progress=_prog)
                ok = str(res.get('status', '')).lower() == 'success'
                active = ''
                ip = ''
                try:
                    import subprocess
                    chk = subprocess.run(['nmcli', '-t', '-f', 'ACTIVE,SSID', 'dev', 'wifi'],
                                         timeout=10, capture_output=True, text=True)
                    for line in (chk.stdout or '').splitlines():
                        low = line.lower()
                        if low.startswith('yes:') or low.startswith('ano:'):
                            active = line.split(':', 1)[1].strip() if ':' in line else ''
                            break
                except Exception:
                    pass
                if active == ssid:
                    ok = True
                try:
                    import subprocess
                    ipr = subprocess.run(['nmcli', '-t', '-f', 'IP4.ADDRESS', 'dev', 'show', 'wlan0'],
                                         timeout=8, capture_output=True, text=True)
                    lines = [l for l in (ipr.stdout or '').strip().splitlines() if l.strip()]
                    if lines:
                        ip = lines[0].split(':', 1)[-1].split('/')[0].strip()
                except Exception:
                    pass
                if ok:
                    msg = 'Pripojené k Wi-Fi ' + (active or ssid) + ((' · IP ' + ip) if ip else '')
                else:
                    msg = str(res.get('message') or 'Pripojenie k Wi-Fi zlyhalo.')
                resp.update({'ok': bool(ok), 'ssid': ssid, 'active_ssid': active, 'ip': ip,
                             'key_mgmt': res.get('key_mgmt', ''), 'message': msg,
                             'detail': res.get('detail', '')})
                log(f"📶 WiFi test výsledok: {'OK' if ok else 'CHYBA'} - {msg}")
            except Exception as e:
                resp.update({'ok': False, 'error': str(e)[:180]})
        try:
            import json as _json
            ser.write((_json.dumps(resp) + '\n').encode('utf-8'))
        except Exception as e:
            log(f"⚠️ Nemožno poslať wifi test odpoveď: {e}")
        return True

    return False


def extract_json_from_buffer(buf):
    """
    Najde prvy validny JSON objekt v bufferi.
    Vrati (json_dict, zvysok_buffera) alebo (None, buf).
    """
    start = buf.find(JSON_START)
    if start == -1:
        return None, b''

    depth = 0
    in_str = False
    esc = False
    for i in range(start, len(buf)):
        ch = buf[i:i+1]
        if in_str:
            if esc:
                esc = False
            elif ch == b'\\':
                esc = True
            elif ch == b'"':
                in_str = False
            continue
        if ch == b'"':
            in_str = True
        elif ch == b'{':
            depth += 1
        elif ch == b'}':
            depth -= 1
            if depth == 0:
                raw = buf[start:i+1]
                try:
                    obj = json.loads(raw.decode('utf-8', errors='replace'))
                    if isinstance(obj, dict) and len(raw) >= MIN_JSON_LEN:
                        return obj, buf[i+1:]
                except Exception:
                    pass
                # Zly JSON - posun sa za zaciatok a skus dalsi
                return None, buf[start+1:]
    return None, buf[start:]


def serial_reader_loop():
    """Hlavná slučka - číta z USB konzoly: JSON config aj príkazy (test_power atď.).
    Beží VŽDY - aj keď je zariadenie už nastavené (re-setup + príkazy kedykoľvek)."""
    log("Slučka spustená - čakám na config/príkazy cez USB kábel...")

    while True:
        port = find_console_port()
        if not port:
            time.sleep(10)
            continue

        ser = None
        try:
            ser = serial.Serial(port=port, baudrate=115200, timeout=1.0)
            log(f"Čítam z portu {port} (115200 8N1)...")

            buf = b''
            last_data = time.time()

            while True:
                try:
                    chunk = ser.read(256)
                except Exception:
                    break

                if chunk:
                    buf += chunk
                    last_data = time.time()
                    # Spracuj buffer ak sú v ňom kompletné JSON objekty
                    while True:
                        obj, buf = extract_json_from_buffer(buf)
                        if obj is None:
                            break
                        # === PRÍKAZY (test_power a pod.) - spracuj a odpovedz ===
                        if 'cmd' in obj:
                            handle_box_command(obj, ser)
                            continue
                        # Je to config? (má brand_id alebo device_name alebo comm_mode)
                        if any(k in obj for k in ('brand_id', 'device_name', 'comm_mode', 'model_id')):
                            log("📥 Prijatý JSON config z USB!")
                            log("📋 Obsah JSON:")
                            for _k, _v in obj.items():
                                _show = _v
                                if _k in ('password', 'cloud_password', 'admin_password') and _v:
                                    _show = '***'
                                log(f"   • {_k} = {_show}")
                            if apply_config(obj):
                                connect_wifi_if_needed(obj.get('ssid'), obj.get('password'))
                                # CM5 sa SÁM zaregistruje do cloudu (keď dostane internet)
                                register_to_cloud(obj)
                                # Confirm späť do PC
                                try:
                                    ser.write(b'{"status":"config_applied"}\n')
                                except Exception:
                                    pass
                        else:
                            log("📥 JSON bez config kľúčov - ignorujem")
                else:
                    # Žiadne dáta - čistí starý buffer
                    if time.time() - last_data > 5 and buf:
                        buf = b''
                    time.sleep(0.2)

        except Exception as e:
            import traceback
            log(f"Port {port} chyba: {e}")
            log(f"   traceback: {traceback.format_exc().strip().splitlines()[-2:]}" if traceback.format_exc().strip() else "   (bez detailov)")
            time.sleep(5)
        finally:
            if ser:
                try:
                    ser.close()
                except Exception:
                    pass

        time.sleep(3)


def _wlan0_has_ip():
    """True ak wlan0 ma IPv4 adresu (aj bez default route)."""
    import subprocess
    try:
        r = subprocess.run(['ip', '-4', 'addr', 'show', 'dev', 'wlan0'], capture_output=True, text=True, timeout=5)
        return 'inet ' in (r.stdout or '')
    except Exception:
        return False


def _wlan0_gateway():
    """Vrati gateway wlan0 ak je znama (z route alebo dhcp lease)."""
    import subprocess, re
    try:
        r = subprocess.run(['ip', 'route', 'show', 'dev', 'wlan0'], capture_output=True, text=True, timeout=5)
        for l in (r.stdout or '').splitlines():
            m = re.search(r'default via (\S+)', l)
            if m:
                return m.group(1)
            m = re.search(r'via (\S+)', l)
            if m and 'default' in l:
                return m.group(1)
    except Exception:
        pass
    # fallback: skus dhcpcd lease
    try:
        with open('/var/lib/dhcpcd5/dhcpcd-wlan0.lease', 'r') as f:
            txt = f.read()
        m = re.search(r'router=([^\s]+)', txt)
        if m:
            return m.group(1).split(',')[0]
    except Exception:
        pass
    return None


def heal_default_route():
    """Sieťová samooprava: ak default route ide cez eth0 (LAN ku SmartLoggerovi, ktorý
    nemá internet), presmeruj internet cez WiFi. SmartLogger host route na eth0 ostáva.
    Rieši 'Cloud nedostupny (connect timeout)' pri pripojenom LAN kábli + WiFi.
    Beží ako root (systemd User=root), takže ip route príkazy fungujú bez sudo."""
    import subprocess
    try:
        r = subprocess.run(['ip', 'route', 'show', 'default'], capture_output=True, text=True, timeout=5)
        routes = [l for l in (r.stdout or '').strip().splitlines() if l.strip()]
        eth_default = None
        wifi_default = None
        for l in routes:
            if ' dev eth0 ' in (' ' + l + ' ') or l.strip().endswith('dev eth0'):
                eth_default = l
            elif 'wlan0' in l:
                wifi_default = l

        wlan_ip = _wlan0_has_ip()

        # 1) Konflikt: eth0 default + (wifi default alebo wlan0 IP). Zmaž eth0 default.
        if eth_default and (wifi_default or wlan_ip):
            subprocess.run(['ip', 'route', 'del', 'default', 'dev', 'eth0'], capture_output=True, timeout=5)
            log("[NET-HEAL] Default route cez eth0 zruseny (internet ide cez WiFi; SmartLogger host route ostáva)")
            # refresh
            r = subprocess.run(['ip', 'route', 'show', 'default'], capture_output=True, text=True, timeout=5)
            routes = [l for l in (r.stdout or '').strip().splitlines() if l.strip()]
            wifi_default = any('wlan0' in l for l in routes)

        # 2) Ak po zruseni (alebo uz predtym) nie je ziadny default cez wlan0, ale wlan0 ma IP,
        #    dopln default route cez wlan0 gateway.
        if wlan_ip and not any('wlan0' in l for l in routes):
            gw = _wlan0_gateway()
            if gw:
                subprocess.run(['ip', 'route', 'replace', 'default', 'via', gw, 'dev', 'wlan0'], capture_output=True, timeout=5)
                log(f"[NET-HEAL] Doplnena default route cez wlan0 gateway {gw}")

        # 3) Trvala ochrana: zapis do dhcpcd.conf, aby eth0 nedostaval default route (best-effort).
        try:
            cfg_path = '/etc/dhcpcd.conf'
            with open(cfg_path, 'r') as f:
                txt = f.read()
            marker = '# elvo-no-gateway-eth0'
            if marker not in txt:
                # pridaj blok pre eth0 bez gateway
                block = '\n' + marker + '\ninterface eth0\nno gateway\n'
                with open(cfg_path, 'a') as f:
                    f.write(block)
                # restart dhcpcd (best-effort, neblokuj)
                subprocess.Popen(['systemctl', 'restart', 'dhcpcd'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
                log("[NET-HEAL] Trvala ochrana: eth0 no gateway zapisana do dhcpcd.conf")
        except Exception:
            pass

        # 4) Perzistentna host route na SmartLogger cez eth0 (aby stale fungovalo ovladanie)
        # (uz spravene inde, tu len nic)
    except Exception as _e:
        try:
            log(f"[NET-HEAL] Preskočené: {_e}")
        except Exception:
            pass


def ensure_cloud_registration():
    """Pri každom štarte: ak zariadenie má serial ale nie je v cloude, zaregistruje ho.
    Rieši prípad keď setup prešiel ale registrácia stihla vzdal skôr než nabehla WiFi."""
    def _bg():
        time.sleep(15)  # daj cas appke nabehnut
        heal_default_route()  # sieťová samooprava pred prvým pokusom
        try:
            conn = get_db_connection()
            cur = conn.cursor()
            cur.execute("SELECT serial_number, name FROM devices LIMIT 1")
            row = cur.fetchone()
            try:
                row_owner = cur.execute("SELECT value FROM system_settings WHERE key = 'cloud_username'").fetchone()
            except Exception:
                row_owner = None
            conn.close()
            if not row or not row[0] or not (str(row[0]).startswith('CM5-') or str(row[0]).startswith('SN-CM5')):
                return  # nenastavené - nič
            _serial = str(row[0])
            _name = str(row[1] or 'Moje zariadenie')
            _owner = str(row_owner[0]) if (row_owner and row_owner[0]) else ''
        except Exception:
            return

        # Skús registráciu (retry nekonečne kým nie je online)
        attempt = 0
        import requests as _rq
        CLOUD = os.environ.get("CLOUD_SERVER_URL", "https://app.elvosolar.sk")
        while True:
            attempt += 1
            if attempt % 3 == 1:  # každé 3 minúty: skontroluj default route konflikt
                heal_default_route()
            try:
                r = _rq.post(f"{CLOUD}/api/user/claim-device",
                    json={'serial': _serial, 'name': _name, 'brand_id': 'huawei',
                          'category_id': 'smartlogger', 'model_id': 'sl3000', 'slave_id': 1, 'has_battery': True,
                          'owner_email': _owner},
                    headers=_cloud_headers(), timeout=8)
                if r.status_code == 200:
                    # Over aj TELo - {"status":"error"} s HTTP 200 nie je uspech
                    try:
                        _body = r.json()
                    except Exception:
                        _body = {}
                    if str(_body.get('status', 'success')).lower() == 'error':
                        log(f"⚠️ Štartová registrácia odmietnutá: {_body.get('message', '?')} (pokus {attempt})")
                        time.sleep(60)
                        continue
                    log(f"✅ Štartová registrácia do cloudu OK ({_serial})")
                    return
                log(f"⚠️ Štartová registrácia: HTTP {r.status_code} (pokus {attempt})")
            except Exception:
                if attempt % 10 == 1:
                    log(f"⏳ Štartová registrácia: čakám na internet (pokus {attempt})...")
            time.sleep(60)

    threading.Thread(target=_bg, daemon=True).start()


def start_serial_config_service():
    """Spusti serial config service ako background thread."""
    t = threading.Thread(target=serial_reader_loop, daemon=True)
    t.start()
    log("✅ Serial Config Service spusteny (background)")
    ensure_cloud_registration()
    return t


if __name__ == '__main__':
    print("=" * 50)
    print("  ELVOCONTROLL CM5 - SERIAL CONFIG SERVICE")
    print("  Caka na JSON config z USB kabla...")
    print("=" * 50)
    serial_reader_loop()
