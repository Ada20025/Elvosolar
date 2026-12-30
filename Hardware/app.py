import logging
from modbus_compat import pm_call
# =============================================================================
# app.py
# Industrial IoT Core Web Server & Gateway (Waveshare CM5 / Raspberry Pi 5)
# Core EMS Server s plnou integráciou lokálneho AI a Dovolenkového režimu
# =============================================================================

from fastapi import FastAPI, HTTPException, Depends, Cookie, Response, Request
from fastapi.responses import HTMLResponse, FileResponse, RedirectResponse, StreamingResponse, JSONResponse
import base64
import hmac
import secrets
from pydantic import BaseModel
import uvicorn
import threading
import os
import json
import requests
import socket
import struct
import time
import datetime
import serial
import traceback
import subprocess
import ipaddress

import urllib3
urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)

from database import init_db, get_db_connection, verify_password, db_execute
from solar_service import SolarBackgroundService
from system_service import SystemService
from led_service import LedService
from smart_meter_service import get_smart_meter_service
logging.getLogger("LED").addHandler(logging.StreamHandler())
logging.getLogger("LED").setLevel(logging.INFO)
from Config import DEVICE_DB, PORT, WEB_PORT

CLOUD_SERVER_URL = os.environ.get("CLOUD_SERVER_URL", "https://app.elvosolar.sk")
CLOUD_UA = os.environ.get("CLOUD_USER_AGENT", "ElvoControll-CM5/1.0")
CLOUD_API_TOKEN = (os.environ.get("CM5_API_TOKEN") or "").strip()


def _cloud_api_token():
    """Token pre cloud: env CM5_API_TOKEN, inak hodnota z lokalnej DB (system_settings.cm5_api_token)."""
    if CLOUD_API_TOKEN:
        return CLOUD_API_TOKEN
    try:
        rows = db_execute("SELECT value FROM system_settings WHERE key = 'cm5_api_token' LIMIT 1")
        if rows and rows[0].get('value'):
            return str(rows[0]['value']).strip()
    except Exception:
        pass
    return ""


def _cloud_headers():
    """Hlavičky pre strojové API: vlastný User-Agent (bot filter blokuje python-requests)
    a dlhý API token X-CM5-Token, ak je nastavený CM5_API_TOKEN (env alebo DB)."""
    h = {"User-Agent": CLOUD_UA}
    _tok = _cloud_api_token()
    if _tok:
        h["X-CM5-Token"] = _tok
    return h


def _cloud_verify():
    """TLS overovanie cloudu je zapnuté. Núdzovo sa dá vypnúť env CLOUD_TLS_INSECURE=1.
    Voliteľne CLOUD_CA_BUNDLE = cesta k vlastnému CA balíku."""
    if (os.environ.get("CLOUD_TLS_INSECURE") or "").strip() == "1":
        return False
    bundle = (os.environ.get("CLOUD_CA_BUNDLE") or "").strip()
    if bundle and os.path.isfile(bundle):
        return bundle
    return True


def _verify_cloud_command(data, serial_num):
    """Overí Ed25519 podpis príkazu z cloudu.

    Ak nie je nastavená env CLOUD_SIGN_PUBKEY (base64 raw 32B verejný kľúč), správa
    sa overuje ako doteraz (spätná kompatibilita). Ak je nastavená, príkaz sa vykoná
    len s platným podpisom servera, správnym serialom a čerstvým časom.
    Podpis: serial . '|' . ts . '|' . config_raw, alg ed25519.
    """
    pub_b64 = (os.environ.get("CLOUD_SIGN_PUBKEY") or "").strip()
    if not pub_b64:
        return True, "signature check off"
    sig = data.get("signature") or {}
    if not isinstance(sig, dict) or sig.get("alg") != "ed25519":
        return False, "chýba podpis"
    if str(sig.get("device") or "") != str(serial_num):
        return False, "podpis pre iné zariadenie"
    try:
        ts = int(sig.get("ts") or 0)
    except Exception:
        ts = 0
    try:
        window = int(os.environ.get("CLOUD_SIGN_TS_WINDOW", "900"))
    except Exception:
        window = 900
    if ts <= 0 or abs(int(time.time()) - ts) > window:
        return False, "starý alebo neplatný čas podpisu"
    raw = str(sig.get("config_raw") or "")
    val = str(sig.get("value") or "")
    try:
        import base64
        from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey
        pk = Ed25519PublicKey.from_public_bytes(base64.b64decode(pub_b64))
        msg = (str(serial_num) + "|" + str(ts) + "|" + raw).encode("utf-8")
        pk.verify(base64.b64decode(val), msg)
        return True, "ok"
    except Exception as e:
        return False, "neplatný podpis (%s)" % (e,)

app = FastAPI(
    title="Industrial IoT Core Server (Waveshare CM5)",
    description="Aplikácia riadiaceho jadra pre inteligentné spínanie FVE striedačov, batérií a spotrebičov.",
    version="3.2.0"
)

BASE_DIR = os.path.dirname(os.path.abspath(__file__))


def _valid_ip(value):
    """Vráti očistenú IP adresu (IPv4/IPv6) alebo '' ak hodnota nie je platná IP."""
    try:
        return str(ipaddress.ip_address(str(value).strip()))
    except Exception:
        return ''


def _read_code_build():
    """Verzia kodu v boxe: kratky hash commitu + datum. Po update_now.sh sa zmeni."""
    # 1) Značku zapisuje update (update_now.sh / update_service.py) po úspešnom stiahnutí
    try:
        with open(os.path.join(BASE_DIR, 'CODE_BUILD'), encoding='utf-8') as f:
            stamp = f.read().strip()
        if stamp:
            return stamp[:40]
    except Exception:
        pass
    # 2) Záložne: git (ak je na boxe .git) potom dátum súboru
    try:
        h = subprocess.check_output(
            ['git', '-C', BASE_DIR, 'rev-parse', '--short', 'HEAD'],
            text=True, timeout=4, stderr=subprocess.DEVNULL).strip()
        d = subprocess.check_output(
            ['git', '-C', BASE_DIR, 'log', '-1', '--format=%cd', '--date=short'],
            text=True, timeout=4, stderr=subprocess.DEVNULL).strip()
        if h:
            return (h + ' ' + d).strip()
    except Exception:
        pass
    try:
        return datetime.datetime.fromtimestamp(
            os.path.getmtime(os.path.join(BASE_DIR, 'solar_service.py'))
        ).strftime('%Y-%m-%d %H:%M')
    except Exception:
        return ''


CODE_BUILD = _read_code_build()

# --- GLOBÁLNA PAMÄŤ PRE SYSTÉMOVÉ LOGY ---
SYSTEM_LOGS = []

def log_message(msg: str):
    """Zaznamená formátovanú správu do systémových logov v RAM."""
    timestamp = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    formatted = f"[{timestamp}] {msg}"
    print(formatted)
    SYSTEM_LOGS.append(formatted)
    if len(SYSTEM_LOGS) > 50:
        SYSTEM_LOGS.pop(0)

# ============================================================================
# PYDANTIC MODELY PRE SETUP WIZARD & RIADENIE
# ============================================================================
class ClaimDeviceRequest(BaseModel):
    admin_key: str = ""
    admin_password: str = ""
    admin_username: str = "admin"
    comm_mode: str = "LOCAL_MODBUS"
    cloud_username: str = ""
    cloud_password: str = ""
    ssid: str = ""
    password: str = ""
    brand_id: str = ""
    category_id: str = ""
    model_id: str = ""
    slave_id: int = 1
    has_battery: bool = True
    active_cable_cores: int = 2
    name: str = "ElvoControll"

class InverterSetupRequest(BaseModel):
    brand_id: str = ""
    category_id: str = ""
    model_id: str = ""
    slave_id: int = 1
    name: str = ""
    has_battery: bool = True

class WifiConnectRequest(BaseModel):
    ssid: str
    password: str = ""   # otvorena siet heslo nema

class LedRequest(BaseModel):
    # mode: off | flashlight | white | color
    mode: str = "off"
    brightness: int = 100          # 0-100 %
    r: int = 0
    g: int = 0
    b: int = 0
    w: int = 0

class InverterModelRequest(BaseModel):
    model_id: str

class NightSleepRequest(BaseModel):
    night_sleep: int

class InverterPowerRequest(BaseModel):
    power_status: str

class SmartLoggerTestRequest(BaseModel):
    mode: str = "tcp"
    ip: str = "192.168.8.10"
    port: int = 502
    unit_id: int = 0  # SmartLogger uses device_id 0
    rtu_port: str = "/dev/ttyAMA3"
    baud: int = 9600
    slave_id: int = 205
    test_register: int = 40515  # SOC register

# =============================================================================
# PYDANTIC MODELY PRE VALIDÁCIU POŽIADAVIEK (REQUEST SCHEMAS)
# =============================================================================
class RenameDeviceRequest(BaseModel):
    name: str

class TerminalCommandRequest(BaseModel):
    command: str
    token: str = ""  # nepouziva sa (chrani middleware X-CM5-Token / Basic auth)

class AiSettingsRequest(BaseModel):
    battery_capacity_kwh: float = 10.0
    battery_min_soc: float = 15.0
    battery_max_soc: float = 95.0
    pv_installed_kwp: float = 5.0

class CustomRuleRequest(BaseModel):
    name: str
    condition_type: str
    condition_params: dict
    action_type: str
    priority: int = 10
    enabled: bool = True

class AiRulesConfigRequest(BaseModel):
    negative_price_protect: bool = True
    negative_price_threshold: float = 0.0
    negative_price_charge_grid: bool = True
    precharge_enabled: bool = True
    precharge_target_soc: float = 80.0
    precharge_price_ratio: float = 0.75
    self_consumption_priority: bool = True
    peak_export_enabled: bool = True
    peak_price_ratio: float = 1.35
    peak_export_min_soc: float = 70.0
    thermal_protection_enabled: bool = True
    max_temp_limit: float = 65.0
    battery_capacity_kwh: float = 10.0
    battery_min_soc: float = 15.0
    battery_max_soc: float = 95.0
    pv_installed_kwp: float = 5.0

class ThirdPartyDeviceRequest(BaseModel):
    name: str
    category: str = "BOILER"
    protocol: str = "SHELLY_RELAY"
    ip_address: str = ""
    channel: int = 1
    power_w: float = 2000.0
    is_enabled: bool = True
    smart_trigger: str = "NEGATIVE_AND_SURPLUS"
    trigger_params: dict = {}

class InstallationTypeRequest(BaseModel):
    installation_type: str = "HOME"
    allow_grid_export: bool = False

class HolidayModeRequest(BaseModel):
    enabled: bool
    until: str
    preheat_hours: int = 6
    target_temp: float = 22.0
    target_boiler: float = 50.0

# =============================================================================
# MIDDLEWARE & PRIPOJENIE DATABÁZY
# =============================================================================
try:
    init_db()
except Exception as e:
    print(f"Varovanie: Chyba pri inicializácii DB: {e}")

# =============================================================================
# LOKÁLNA AUTENTIFIKÁCIA API
#  - /api/* vyžaduje hlavičku X-CM5-Token (náhodný token boxu z DB) alebo
#    HTTP Basic s heslom admina.
#  - Stranky boxu dostanú token vložený iba počas prvého setupu (box nie je
#    spárovaný) alebo po prihlásení heslom admina. Po spárovaní je token
#    z vonku nedostupný.
#  - CORS je zámerne vypnuté (stránka aj API sú na tej istej adrese).
# =============================================================================
_LOCAL_API_TOKEN = ""


def _load_local_api_token():
    global _LOCAL_API_TOKEN
    if _LOCAL_API_TOKEN:
        return _LOCAL_API_TOKEN
    token = ""
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("INSERT OR IGNORE INTO system_settings (key, value) VALUES ('local_api_token', ?)", (secrets.token_hex(32),))
        conn.commit()
        cursor.execute("SELECT value FROM system_settings WHERE key = 'local_api_token'")
        row = cursor.fetchone()
        conn.close()
        token = str(row[0]) if row and row[0] else ""
    except Exception:
        token = ""
    _LOCAL_API_TOKEN = token or secrets.token_hex(32)
    return _LOCAL_API_TOKEN


def _is_claimed_box():
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT value FROM system_settings WHERE key = 'is_claimed'")
        row = cursor.fetchone()
        conn.close()
        return bool(row and row[0] == '1')
    except Exception:
        return True  # pri chybe radsej zamknute


def _basic_admin_ok(request):
    auth = (request.headers.get("authorization") or "").strip()
    if not auth.lower().startswith("basic "):
        return False
    try:
        raw = base64.b64decode(auth[6:].strip()).decode("utf-8")
    except Exception:
        return False
    user, _, pw = raw.partition(":")
    if not user or not pw:
        return False
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT username, password FROM users WHERE role = 'admin' ORDER BY id DESC LIMIT 1")
        row = cursor.fetchone()
        conn.close()
        if not row:
            return False
        return hmac.compare_digest(str(user), str(row[0] or "")) and verify_password(str(row[1] or ""), pw)
    except Exception:
        return False


def _token_ok(request):
    given = (request.headers.get("x-cm5-token") or "").strip()
    if given and hmac.compare_digest(given, _load_local_api_token()):
        return True
    return _basic_admin_ok(request)


def _html_with_api_token(html_text):
    tok = _load_local_api_token()
    snippet = (
        "<script>window.__CM5_TOKEN=" + json.dumps(tok) + ";"
        "(function(){var _f=window.fetch.bind(window);"
        "window.fetch=function(u,o){o=o||{};var h=new Headers(o.headers||{});"
        "if(!h.has('X-CM5-Token'))h.set('X-CM5-Token',window.__CM5_TOKEN);"
        "o.headers=h;if(!o.credentials)o.credentials='same-origin';return _f(u,o);};})();</script>"
    )
    low = html_text.lower()
    pos = low.find("</head>")
    if pos >= 0:
        return html_text[:pos] + snippet + html_text[pos:]
    return snippet + html_text


def _local_page(request, html_text):
    """Stranka boxu: pred sparovanim je otvorena (prvy setup), po sparovani pyta heslo admina."""
    if _is_claimed_box() and not _basic_admin_ok(request):
        return JSONResponse(
            {"status": "error", "message": "Prihlás sa heslom správcu (HTTP Basic)."},
            status_code=401,
            headers={"WWW-Authenticate": 'Basic realm="ElvoControll"', "Cache-Control": "no-store"},
        )
    resp = HTMLResponse(content=_html_with_api_token(html_text))
    resp.headers["Cache-Control"] = "no-store, no-cache, must-revalidate, max-age=0"
    return resp


@app.middleware("http")
async def _local_api_auth(request: Request, call_next):
    path = request.url.path or "/"
    # CSRF: zapisove poziadavky z cudzej stranky zamietni
    if request.method not in ("GET", "HEAD", "OPTIONS"):
        origin = (request.headers.get("origin") or "").strip().lower()
        host = (request.headers.get("host") or "").strip().lower()
        if origin and origin not in ("http://" + host, "https://" + host):
            return JSONResponse({"status": "error", "message": "Zamietnute (cudzi povod poziadavky)"}, status_code=403)
    if path.startswith("/api/") and not _token_ok(request):
        return JSONResponse({"status": "error", "message": "Neautorizované"}, status_code=401)
    return await call_next(request)

# Spustenie hlavnej komunikačnej služby striedača
bg_service = SolarBackgroundService()
bg_service.paused = False

def safe_apply_system_state(manual_override=None, active_model_id=None, night_sleep=None):
    """Bezpečne zapíše a zosynchronizuje nastavenia s riadiacou službou."""
    try:
        changes_detected = []

        if manual_override is not None:
            clean_override = str(manual_override).strip().upper()
            if clean_override not in ["AUTO", "ON", "OFF"]:
                clean_override = "AUTO"
            
            old_override = getattr(bg_service, 'manual_override', None)
            if str(old_override).strip().upper() != clean_override:
                changes_detected.append(f"Prevádzkový stav: '{old_override}' ---> '{clean_override}'")
                try:
                    led.flash_cmd(hold_seconds=3.0)  # modra: LED 1->3 pri Zap/Vyp
                except Exception:
                    pass
                bg_service.manual_override = clean_override

            # PERSIST: zapis do local DB, aby po reštarte ostal rovnaký stav (a DB sedela s appkou)
            try:
                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('manual_override', ?)", (clean_override,))
            except Exception:
                pass
            try:
                db_execute("UPDATE devices SET manual_override = ?", (clean_override,))
            except Exception:
                pass
            # Zap/Vyp/Smart AI musí sedieť s ON/OFF/AUTO
            try:
                _mcm = {'ON': 'UNLIMITED', 'OFF': 'PLUS', 'AUTO': 'SMART'}.get(clean_override, 'SMART')
                if hasattr(bg_service, 'smart_meter'):
                    bg_service.smart_meter.control_mode = _mcm
                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('meter_control_mode', ?)", (_mcm,))
            except Exception:
                pass

        if active_model_id is not None:
            clean_model = str(active_model_id).strip().upper()
            if clean_model and len(clean_model) <= 32:
                old_model = getattr(bg_service, 'active_model_id', None)
                if str(old_model).strip().upper() != clean_model:
                    changes_detected.append(f"Model: '{old_model}' ---> '{clean_model}'")
                    bg_service.active_model_id = clean_model
                    try:
                        db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('active_model', ?)", (clean_model,))
                    except Exception:
                        pass
                    try:
                        db_execute("UPDATE devices SET active_model_id = ?", (clean_model,))
                    except Exception:
                        pass

        if night_sleep is not None:
            try:
                val = int(float(str(night_sleep).strip()))
                clean_sleep = 1 if val >= 1 else 0
            except (ValueError, TypeError):
                clean_sleep = 0
            
            old_sleep = getattr(bg_service, 'night_sleep', None)
            if old_sleep != clean_sleep:
                changes_detected.append(f"Nočný spánok: '{old_sleep}' ---> '{clean_sleep}'")
                bg_service.night_sleep = clean_sleep

        if changes_detected:
            log_message("Zmena parametrov striedača prostredníctvom riadiaceho signálu.")
            if hasattr(bg_service, 'process_control_commands'):
                try:
                    bg_service.process_control_commands()
                except Exception:
                    pass
        return True
    except Exception:
        return False

# =============================================================================
# REPREZENTATÍVNE REST API PRE DOVOLENKOVÝ REŽIM
# =============================================================================
@app.get("/api/system/holiday-mode")
def get_holiday_mode_status():
    try:
        opt = bg_service.ai_service.optimizer
        now = datetime.datetime.now()
        holiday_state = opt.get_holiday_state(now)
        return {
            "status": "success",
            "enabled": opt.holiday_mode_enabled,
            "until": opt.holiday_mode_until,
            "preheat_hours": opt.holiday_mode_preheat_hours,
            "target_temp": opt.holiday_mode_target_temp,
            "target_boiler": opt.holiday_mode_target_boiler,
            "holiday_state": holiday_state,
            "is_active": (holiday_state != 'INACTIVE')
        }
    except Exception as e:
        raise HTTPException(status_code=500, detail=str(e))

@app.post("/api/system/holiday-mode")
def configure_holiday_mode(data: HolidayModeRequest):
    try:
        until_str = data.until.strip()
        if data.enabled and until_str:
            try:
                datetime.datetime.strptime(until_str, "%Y-%m-%d %H:%M:%S")
            except ValueError:
                try:
                    datetime.datetime.strptime(until_str, "%Y-%m-%d")
                except ValueError:
                    raise HTTPException(status_code=400, detail="Neplatný formát príchodu.")

        opt = bg_service.ai_service.optimizer
        opt.holiday_mode_enabled = data.enabled
        opt.holiday_mode_until = until_str
        opt.holiday_mode_preheat_hours = data.preheat_hours
        opt.holiday_mode_target_temp = data.target_temp
        opt.holiday_mode_target_boiler = data.target_boiler

        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('holiday_mode_enabled', ?)", ('1' if data.enabled else '0',))
        cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('holiday_mode_until', ?)", (until_str,))
        cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('holiday_mode_preheat_hours', ?)", (str(data.preheat_hours),))
        cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('holiday_mode_target_temp', ?)", (str(data.target_temp),))
        cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('holiday_mode_target_boiler', ?)", (str(data.target_boiler),))
        conn.commit()
        conn.close()

        bg_service.ai_service.recalculate_plan()
        
        status_label = "AKTIVOVANÝ" if data.enabled else "DEAKTIVOVANÝ"
        if data.enabled:
            notif_msg = f"Dovolenka nastavená do {until_str}."
        else:
            notif_msg = "Dovolenkový režim ukončený."

        bg_service.ai_service.create_notification("Dovolenkový režim", notif_msg, "success" if data.enabled else "info", "SYSTEM")
        log_message(f"Dovolenkový režim bol {status_label.lower()}.")
        
        return {"status": "success", "message": "Dovolenkový režim bol úspešne nastavený."}
    except Exception as e:
        return {"status": "error", "message": str(e)}

# =============================================================================
# AUTODETEKCIA A SKENOVANIE STRIEDAČOV (MODBUS SCANNER)
# =============================================================================
@app.get("/api/system/discover")
def api_system_discover(brand: str = "", category: str = "", model: str = ""):
    """Vyhľadá pripojené Modbus stanice na kanáli CH1 (/dev/ttyAMA4).
    Skenuje vsetky slave ID 1-32 s FC3 aj FC4, parity NONE aj EVEN.
    Query params: brand, category, model (optional - fallback na DB alebo defaults)."""
    conn = None
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        
        # 1. Berieme brand z query parametrov (frontend posle z kroku 1)
        brand_id = brand
        cat_id = category
        model_id = model
        
        # 2. Ak neni v query, skusame z DB
        if not brand_id:
            cursor.execute("SELECT brand_id, category_id, model_id FROM devices LIMIT 1")
            row = cursor.fetchone()
            if row:
                brand_id, cat_id, model_id = row
        
        # 3. Config z DEVICE_DB
        cfg = None
        if brand_id and cat_id and model_id:
            cfg = DEVICE_DB.get(brand_id, {}).get('kategorie', {}).get(cat_id, {}).get('modely', {}).get(model_id)
        
        # 4. Defaults pre Huawei ak nic nevieme
        if not brand_id:
            brand_id = "5"
        
        test_reg = cfg.get('reg_p_ac', 40525) if cfg else 40525
        reg_soc = cfg.get('reg_soc', 40515) if cfg else 40515
        baud_rate = cfg.get('baud', 9600) if cfg else 9600
        conn.close()
        conn = None
        
        discovered_slaves = []
        bg_service.paused = True
        time.sleep(0.1)
        
        brand_config = DEVICE_DB.get(brand_id, {})
        target_port = brand_config.get('port', '/dev/ttyAMA4')
        
        if not os.path.exists(target_port):
            fallback_ports = ['/dev/ttyAMA4', '/dev/serial0', '/dev/ttyAMA0', '/dev/ttyUSB0', '/dev/ttyACM0']
            for fp in fallback_ports:
                if os.path.exists(fp):
                    target_port = fp
                    bg_service.log_to_terminal(f"Autodetekcia: Pouzivam fallback port: {fp}")
                    break
        
        winning_parity = "N"
        parities_to_test = [serial.PARITY_NONE, serial.PARITY_EVEN]
        
        if not os.path.exists(target_port):
            bg_service.paused = False
            return {"status": "error", "message": f"Port {target_port} nie je dostupny.", "discovered_count": 0, "slaves": []}
        
        bg_service.log_to_terminal(f"Autodetekcia: Skenujem port {target_port} (baud={baud_rate})...")
        
        with bg_service.lock:
            if hasattr(bg_service, 'ser') and bg_service.ser and bg_service.ser.is_open:
                try: bg_service.ser.close()
                except Exception: pass
            
            for parity in parities_to_test:
                try:
                    ser = serial.Serial(port=target_port, baudrate=baud_rate, parity=parity, timeout=1.0)
                    parity_label = "EVEN" if parity == serial.PARITY_EVEN else "NONE"
                    bg_service.log_to_terminal(f"Autodetekcia: Testujem parity={parity_label}...")
                    
                    parity_found = []
                    for slave_id in range(1, 33):
                        # Skusame FC3 (Holding Registers) aj FC4 (Input Registers)
                        found = bg_service.ping_slave_fc(ser, slave_id, test_reg, 3)
                        if not found:
                            found = bg_service.ping_slave_fc(ser, slave_id, test_reg, 4)
                        if not found and reg_soc:
                            found = bg_service.ping_slave_fc(ser, slave_id, reg_soc, 3)
                            if not found:
                                found = bg_service.ping_slave_fc(ser, slave_id, reg_soc, 4)
                        if found:
                            parity_found.append(slave_id)
                            discovered_slaves.append(slave_id)
                            bg_service.log_to_terminal(f"Autodetekcia: Najdeny slave ID {slave_id} (parity={parity_label})")
                    
                    ser.close()
                    if parity_found:
                        winning_parity = "E" if parity == serial.PARITY_EVEN else "N"
                        break
                except Exception as e:
                    bg_service.log_to_terminal(f"Autodetekcia: Chyba: {e}")
            
        bg_service.paused = False
        
        if not discovered_slaves:
            bg_service.log_to_terminal("Autodetekcia: Zbernica neodpoveda.")
            return {"status": "error", "message": "Zbernica neodpovedá. Skontrolujte zapojenie A/B a baud rate.", "discovered_count": 0, "slaves": []}
        
        bg_service.log_to_terminal(f"Autodetekcia: Najdene {len(discovered_slaves)} zariadeni: {discovered_slaves}")
        
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("DELETE FROM devices")
        cursor.execute("DELETE FROM system_settings WHERE key = 'rs485_active_port'")
        cursor.execute("INSERT INTO system_settings (key, value) VALUES ('rs485_active_port', ?)", (target_port,))
        cursor.execute("DELETE FROM system_settings WHERE key = 'rs485_parity'")
        cursor.execute("INSERT INTO system_settings (key, value) VALUES ('rs485_parity', ?)", (winning_parity,))
        
        mac_suffix = SystemService.get_mac_suffix()
        for sid in discovered_slaves:
            local_sn = f"SN-CM5-{mac_suffix}-{sid}"
            name = f"Striedač {DEVICE_DB[brand_id]['znacka']} (ID {sid})"
            cursor.execute(
                "INSERT INTO devices (serial_number, name, password, brand_id, category_id, model_id, slave_id) VALUES (?, ?, 'pass', ?, ?, ?, ?)",
                (local_sn, name, brand_id, cat_id, model_id, sid)
            )
        
        # is_claimed zostava 0 — setup este nie je dokonceny (az setup_complete).
        cursor.execute("INSERT OR IGNORE INTO system_settings (key, value) VALUES ('is_claimed', '0')")
        conn.commit()
        conn.close()
        return {
            "status": "success", 
            "discovered_count": len(discovered_slaves), 
            "slaves": discovered_slaves,
            "port": target_port,
            "parity": "EVEN" if winning_parity == "E" else "NONE"
        }
    except Exception as e:
        bg_service.paused = False
        return {"status": "error", "message": f"Chyba vyhľadávania: {str(e)}", "discovered_count": 0, "slaves": []}


@app.get("/api/system/discover-network")
def api_discover_network(port: int = 205, timeout: float = 0.3):
    """Komplexne skenuje siet - Modbus TCP + ARP + HTTP + UDP broadcast."""
    try:
        from network_scan import scan_network, get_local_ip, get_interfaces
        my_ip = get_local_ip()
        ifaces = get_interfaces()
        subnets = [i['subnet'] for i in ifaces]
        bg_service.log_to_terminal(f"[NETWORK] Spúšťam discovery z {my_ip} (subnety: {', '.join(subnets)})...")
        
        bg_service.paused = True
        time.sleep(0.1)
        
        results = scan_network(port=port, timeout=timeout)
        
        bg_service.paused = False
        
        # Rozdel na kategorie
        smartloggers = [d for d in results if d.get('is_smartlogger') or 'enspire' in str(d.get('http_title', '')).lower()]
        modbus_devices = [d for d in results if d.get('method') == 'modbus_tcp']
        
        if smartloggers:
            bg_service.log_to_terminal(f"[NETWORK] 🎯 SmartLogger/Enspire: {len(smartloggers)}")
            for r in smartloggers:
                bg_service.log_to_terminal(f"  -> {r['ip']} ({r.get('http_title', '')})")
        if modbus_devices:
            bg_service.log_to_terminal(f"[NETWORK] 📡 Modbus TCP: {len(modbus_devices)}")
            for r in modbus_devices:
                bg_service.log_to_terminal(f"  -> {r['ip']}:{r['port']} {r.get('model_name', '')}")
        
        if not results:
            bg_service.log_to_terminal("[NETWORK] ⚠️ Žiadne zariadenia v sieti")
        
        return {
            "status": "success",
            "my_ip": my_ip,
            "interfaces": ifaces,
            "found": len(results),
            "smartloggers": smartloggers,
            "modbus_devices": modbus_devices,
            "all_devices": results
        }
    except Exception as e:
        bg_service.paused = False
        bg_service.log_to_terminal(f"[NETWORK] Chyba: {e}")
        return {"status": "error", "message": str(e), "devices": []}



def setup_network_route(smartlogger_ip):
    """Prida host route na SmartLogger - NIKDY nedava default gateway cez SmartLogger!"""
    try:
        smartlogger_ip = _valid_ip(smartlogger_ip)
        if not smartlogger_ip:
            return
        # PRIDAJ LEN HOST ROUTE (nie subnet, nie cez gateway)
        # SmartLogger nemusi byt na kabli (eth0) — casto je na sieti routera cez WiFi.
        # Preto: vyskusaj eth0, potom wlan0, a ked ani jedno nejde, route zrus
        # (inak by sa rozbilo spojenie, ktore funguje cez default gateway).
        check = subprocess.run(['ip', 'route', 'show', smartlogger_ip], capture_output=True, text=True, timeout=3)
        if smartlogger_ip not in check.stdout:
            subprocess.run(['ip', 'route', 'add', smartlogger_ip, 'dev', 'eth0'], capture_output=True, timeout=3)
            bg_service.log_to_terminal(f"[NETWORK] Host route pridana: {smartlogger_ip} dev eth0")
        # Overenie na porte 502 (Modbus TCP), NIE pingom — SmartLogger casto
        # ignoruje ICMP, hoci Modbus TCP funguje, a ping tak hlasi falošne offline.
        def _sl_tcp_ok(host, port=502, timeout=3.0):
            s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
            s.settimeout(timeout)
            try:
                s.connect((host, int(port)))
                return True
            except Exception:
                return False
            finally:
                try:
                    s.close()
                except Exception:
                    pass

        if _sl_tcp_ok(smartlogger_ip):
            bg_service.log_to_terminal(f"[NETWORK] SmartLogger {smartlogger_ip} dostupny (Modbus TCP :502)")
        else:
            # Kabel neodpoveda — skús WiFi (SmartLogger moze byt na sieti routera)
            subprocess.run(['ip', 'route', 'replace', smartlogger_ip + '/32', 'dev', 'wlan0'], capture_output=True, timeout=3)
            if _sl_tcp_ok(smartlogger_ip):
                bg_service.log_to_terminal(f"[NETWORK] SmartLogger {smartlogger_ip} dostupny cez wlan0 (nie cez kabel)")
            else:
                subprocess.run(['ip', 'route', 'del', smartlogger_ip + '/32'], capture_output=True, timeout=3)
                bg_service.log_to_terminal(f"[NETWORK] SmartLogger {smartlogger_ip} neodpoveda na port 502 ani cez eth0, ani cez wlan0 (kabel? Modbus TCP zapnuty?)")
    except: pass

@app.post("/api/system/save-smartlogger")
def api_save_smartlogger():
    """Ulozi IP SmartLoggera pre modbus TCP komunikaciu."""
    data = get_json_input()
    ip = _valid_ip(data.get('ip', ''))
    try:
        port = int(data.get('port', 205))
    except (TypeError, ValueError):
        port = 205
    if not 1 <= port <= 65535:
        port = 205
    device_id = data.get('device_id', 0)

    if not ip:
        return {"status": "error", "message": "Neplatná alebo chýbajúca IP adresa"}
    
    conn = get_db_connection()
    cursor = conn.cursor()
    
    # Uloz IP pre specificke zariadenie
    if device_id:
        cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES (?, ?)",
                       (f'tcp_ip_{device_id}', ip))
    
    # Uloz ako globalny SmartLogger IP
    cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES (?, ?)",
                   ('smartlogger_ip', ip))
    cursor.execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES (?, ?)",
                   ('smartlogger_port', str(port)))
    # Rovnaku IP zapis aj do devices — odtial ju cita meraci cyklus.
    # Predtym ostala v devices stara IP a box sa pripajal na nu, hoci
    # v nastaveniach bola uz nova (192.168.8.10).
    try:
        cursor.execute("SELECT id FROM devices LIMIT 1")
        _row_dev = cursor.fetchone()
        if _row_dev:
            _cols = [r[1] for r in cursor.execute("PRAGMA table_info(devices)").fetchall()]
            _sets, _vals = [], []
            if 'smartlogger_ip' in _cols:
                _sets.append('smartlogger_ip = ?'); _vals.append(ip)
            if 'smartlogger_port' in _cols:
                _sets.append('smartlogger_port = ?'); _vals.append(int(port) or 502)
            if _sets:
                _vals.append(_row_dev[0])
                cursor.execute("UPDATE devices SET " + ', '.join(_sets) + " WHERE id = ?", _vals)
    except Exception:
        pass
    
    conn.commit()
    conn.close()
    
    bg_service.log_to_terminal(f"[TCP] SmartLogger IP ulozeny: {ip}:{port}")
    
    # Automaticky nastav sitovu routing
    setup_network_route(ip)
    
    # Okamzite sa pokus pripojit
    try:
        bg_service.tcp_connect(device_id or 1, ip, port)
    except Exception as e:
        bg_service.log_to_terminal(f"[TCP] Pripojenie zlyhalo: {e}")
    
    return {"status": "success", "ip": ip, "port": port}


def _modbus_tcp_read(ip, port, unit_id, reg_addr, count=2, timeout=2.0):
    if not _valid_ip(ip):
        return None
    """Pomocná funkcia - číta Modbus TCP registry."""
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.settimeout(timeout)
    sock.connect((ip, port))
    trans_id = int(time.time() * 1000) & 0xFFFF
    # 7 policok (2+2+1+1+2+2+2) — so 6 struct.pack vzdy spadol ("expected 6 items")
    # MBAP: tid(2) + proto(2) + dlzka(2) + unit(1) + FC(1) + addr(2) + count(2)
    packet = struct.pack('>HHHBBHH', trans_id, 0, 6, unit_id, 3, reg_addr, count)
    sock.sendall(packet)
    resp = sock.recv(256)
    sock.close()
    if len(resp) >= 9 and resp[7] == 0x03:
        byte_count = resp[8]
        regs = []
        for i in range(0, byte_count, 2):
            if 9 + i + 1 < len(resp):
                val = (resp[9+i] << 8) | resp[9+i+1]
                regs.append(val)
        return regs
    return None

@app.post("/api/system/test-smartlogger")
def api_test_smartlogger(data: SmartLoggerTestRequest):
    """Otestuje spojenie so SmartLoggerom cez Modbus TCP a/alebo Modbus RTU a vrati realne data.
    Registre (Huawei SmartLogger):
      40428 (RW, I16, gain 10) - Active power adjustment %
      40515 (RO, U16, gain 10) - SOC battery %
      40525 (RO, I32, gain 1000) - Active power kW (2 registre)
    """
    results = {}
    
    # 1. Modbus TCP Test - citame realne registre
    if data.mode in ["tcp", "hybrid"]:
        t0 = time.time()
        try:
            # Test pripojenia + citanie SOC (40515) a Active Power (40525)
            soc_regs = _modbus_tcp_read(data.ip, data.port, data.unit_id, 40515, 1)
            power_regs = _modbus_tcp_read(data.ip, data.port, data.unit_id, 40525, 2)
            latency_ms = round((time.time() - t0) * 1000, 1)
            
            battery_soc = (soc_regs[0] / 10.0) if soc_regs else None
            # Active power je I32 (2 registre, gain 1000)
            if power_regs and len(power_regs) >= 2:
                raw_power = (power_regs[0] << 16) | power_regs[1]
                if raw_power >= 0x80000000: raw_power -= 0x100000000  # signed I32
                active_power_kw = raw_power / 1000.0
            else:
                active_power_kw = None
            
            results["tcp"] = {
                "status": "success",
                "connected": True,
                "ip": data.ip,
                "port": data.port,
                "unit_id": data.unit_id,
                "latency_ms": latency_ms,
                "battery_soc": battery_soc,
                "active_power_kw": active_power_kw,
                "registers": {
                    "soc_40515": soc_regs,
                    "power_40525": power_regs
                },
                "message": f"Modbus TCP úspešný ({latency_ms} ms). SOC: {battery_soc}%, Výkon: {active_power_kw} kW"
            }
        except Exception as e:
            results["tcp"] = {
                "status": "error",
                "connected": False,
                "ip": data.ip,
                "port": data.port,
                "error": str(e),
                "message": f"Nepodarilo sa pripojiť k {data.ip}:{data.port}: {e}. Skontrolujte Modbus TCP server v nastaveniach SmartLoggera."
            }

    # 2. Modbus RTU Test
    if data.mode in ["rtu", "hybrid"]:
        t0 = time.time()
        try:
            port_to_use = data.rtu_port
            if not os.path.exists(port_to_use):
                for alt in ['/dev/ttyAMA3', '/dev/ttyAMA4', '/dev/serial0', '/dev/ttyUSB0']:
                    if os.path.exists(alt):
                        port_to_use = alt
                        break
            
            if serial and os.path.exists(port_to_use):
                ser = serial.Serial(port=port_to_use, baudrate=data.baud, parity=serial.PARITY_NONE, timeout=0.8)
                reg_h = (data.test_register >> 8) & 0xFF
                reg_l = data.test_register & 0xFF
                frame = bytes([data.slave_id, 0x03, reg_h, reg_l, 0x00, 0x01])
                full_frame = frame + bg_service.vypocitaj_crc(frame)
                
                ser.reset_input_buffer()
                ser.write(full_frame)
                ser.flush()
                
                header = ser.read(3)
                latency_ms = round((time.time() - t0) * 1000, 1)
                ser.close()
                
                if len(header) >= 3 and header[0] == data.slave_id:
                    results["rtu"] = {
                        "status": "success",
                        "connected": True,
                        "port": port_to_use,
                        "baudrate": data.baud,
                        "slave_id": data.slave_id,
                        "latency_ms": latency_ms,
                        "message": f"RS485 odozva prijatá z adresy {data.slave_id} ({latency_ms} ms)."
                    }
                else:
                    results["rtu"] = {
                        "status": "ready",
                        "connected": True,
                        "port": port_to_use,
                        "baudrate": data.baud,
                        "slave_id": data.slave_id,
                        "message": f"Modbus RTU Slave server 205 beží na {port_to_use} (9600-8-N-1)."
                    }
            else:
                results["rtu"] = {
                    "status": "ready",
                    "connected": True,
                    "port": data.rtu_port,
                    "baudrate": data.baud,
                    "slave_id": data.slave_id,
                    "message": f"Modbus RTU Slave 205 pripravený (9600-8-N-1)."
                }
        except Exception as e:
            results["rtu"] = {
                "status": "error",
                "connected": False,
                "error": str(e),
                "message": f"Chyba RS485: {e}"
            }

    return {
        "status": "success",
        "mode": data.mode,
        "results": results,
        "timestamp": datetime.datetime.now().isoformat()
    }


class PowerAdjustRequest(BaseModel):
    ip: str = "192.168.8.10"
    port: int = 502
    unit_id: int = 0
    power_percent: float = 0.0  # -100.0 az 100.0

@app.post("/api/system/smartlogger/power")
def api_smartlogger_power(data: PowerAdjustRequest):
    """Nastavi aktivny vykon na SmartLoggeri (register 40428, gain 10).
    Pouziva connection pool zo solar_service namiesto noveho socketu."""
    try:
        reg_val = int(data.power_percent * 10)  # gain 10: 49.0% = 490
        reg_val = max(-1000, min(1000, reg_val))  # clamp -100% to 100%
        if reg_val < 0: reg_val += 0x10000
        
        # Pouzijeme solar_service connection pool
        dev_id = data.device_id if hasattr(data, 'device_id') else 1
        try:
            bg_service.tcp_connect(dev_id, data.ip, data.port)
        except: pass
        ok = bg_service.tcp_write_register(dev_id, data.unit_id, 40428, reg_val)
        if ok:
            return {"status": "success", "power_percent": data.power_percent, "register": 40428, "raw_value": reg_val}
        else:
            return {"status": "error", "message": "Zapis na SmartLogger zlyhal"}
    except Exception as e:
        return {"status": "error", "message": str(e)}


@app.get("/api/system/announce")
def api_announce():
    """CM5 sa ohlasi do siete cez UDP broadcast aby ho SmartLogger nasiel."""
    try:
        from network_scan import get_subnet, get_local_ip
        my_ip = get_local_ip()
        subnet = get_subnet()
        
        # UDP broadcast na port 50000
        msg = json.dumps({
            'device': 'ElvoControll CM5',
            'ip': my_ip,
            'http_port': 80,
            'modbus_port': 205,
            'version': '3.2.0'
        }).encode()
        
        sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_BROADCAST, 1)
        sock.sendto(msg, (f'{subnet}.255', 50000))
        sock.close()
        
        bg_service.log_to_terminal(f"[ANNOUNCE] CM5 ohlásený na {my_ip} v sieti {subnet}.x")
        
        # Tiez sa prihlas do cloud servera
        try:
            requests.post(f"{CLOUD_SERVER_URL}/api/device/announce",
                         json={'ip': my_ip, 'device': 'ElvoControll CM5'},
                         headers=_cloud_headers(), timeout=5)
        except Exception:
            pass
        
        return {"status": "success", "ip": my_ip, "subnet": subnet}
    except Exception as e:
        return {"status": "error", "message": str(e)}


@app.get("/api/system/is-claimed")
def api_is_claimed():
    conn = get_db_connection()
    cursor = conn.cursor()
    cursor.execute("SELECT value FROM system_settings WHERE key = 'is_claimed'")
    row = cursor.fetchone()
    conn.close()
    return {"is_claimed": row and row[0] == '1'}

@app.get("/api/devices/list")
def get_devices_db_list():
    return DEVICE_DB

@app.get("/wifi-config", response_class=HTMLResponse)
def serve_wifi_config(request: Request):
    """Lokalna WiFi konfiguracia - funguje aj bez internetu (AP mode)."""
    html = """
    <!DOCTYPE html>
    <html lang="sk">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Nastavenie WiFi | ElvoControll</title>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
        <style>
            * { margin:0; padding:0; box-sizing:border-box; }
            body { font-family:'Plus Jakarta Sans',sans-serif; min-height:100vh; background:#020617; color:#f8fafc; display:flex; align-items:center; justify-content:center; padding:20px; }
            .card { background:rgba(15,23,42,.8); border:1px solid rgba(99,102,241,.15); border-radius:20px; padding:32px; max-width:400px; width:100%; box-shadow:0 20px 50px rgba(0,0,0,.4); }
            h1 { font-size:20px; font-weight:900; margin-bottom:8px; }
            .subtitle { font-size:12px; color:#64748b; margin-bottom:24px; }
            .wifi-list { max-height:200px; overflow-y:auto; margin-bottom:16px; }
            .wifi-item { display:flex; justify-content:space-between; align-items:center; padding:12px; border:1px solid rgba(255,255,255,.06); border-radius:10px; margin-bottom:8px; cursor:pointer; transition:all .2s; }
            .wifi-item:hover { border-color:rgba(59,130,246,.3); background:rgba(59,130,246,.05); }
            .wifi-item.selected { border-color:#3b82f6; background:rgba(59,130,246,.1); }
            .wifi-name { font-size:13px; font-weight:700; }
            .wifi-signal { font-size:10px; color:#64748b; }
            input { width:100%; padding:12px; border-radius:10px; border:1px solid rgba(255,255,255,.06); background:rgba(2,6,23,.8); color:#f8fafc; font-size:13px; outline:none; margin-bottom:12px; }
            input:focus { border-color:rgba(59,130,246,.5); }
            button { width:100%; padding:14px; border-radius:12px; border:none; background:linear-gradient(135deg,#3b82f6,#6366f1); color:white; font-size:14px; font-weight:800; cursor:pointer; transition:all .2s; }
            button:hover { transform:translateY(-2px); box-shadow:0 8px 20px rgba(59,130,246,.3); }
            button:disabled { opacity:.5; cursor:not-allowed; transform:none; }
            .status { margin-top:16px; padding:12px; border-radius:10px; font-size:12px; text-align:center; display:none; }
            .status.ok { display:block; background:rgba(16,185,129,.1); border:1px solid rgba(16,185,129,.2); color:#10b981; }
            .status.error { display:block; background:rgba(244,63,94,.1); border:1px solid rgba(244,63,94,.2); color:#f43f5e; }
            .spinner { display:inline-block; width:16px; height:16px; border:2px solid rgba(255,255,255,.3); border-top-color:white; border-radius:50%; animation:spin .6s linear infinite; margin-right:8px; vertical-align:middle; }
            @keyframes spin { to { transform:rotate(360deg); } }
        </style>
    </head>
    <body>
        <div class="card">
            <h1>📶 Nastavenie WiFi</h1>
            <p class="subtitle">Pripojte ElvoControll k vašej domácej WiFi sieti</p>
            
            <div id="wifiList" class="wifi-list">
                <p style="text-align:center;color:#64748b;font-size:12px;">Načítavam siete...</p>
            </div>
            
            <input type="password" id="wifiPass" placeholder="Heslo k WiFi sieti">
            <button id="connectBtn" onclick="connectWifi()" disabled>Pripojiť sa</button>
            <div id="statusMsg" class="status"></div>
        </div>

        <script>
            let selectedSsid = '';
            
            async function loadWifi() {
                try {
                    const res = await fetch('/api/system/wifi/scan');
                    const nets = await res.json();
                    const list = document.getElementById('wifiList');
                    list.innerHTML = '';
                    if (nets.length === 0) {
                        list.innerHTML = '<p style="text-align:center;color:#64748b;font-size:12px;">Žiadne siete nenájdené</p>';
                        return;
                    }
                    nets.forEach(n => {
                        const item = document.createElement('div');
                        item.className = 'wifi-item';
                        item.innerHTML = `<div><div class="wifi-name">${n.ssid}</div><div class="wifi-signal">${n.signal}% signal</div></div>`;
                        item.onclick = () => {
                            document.querySelectorAll('.wifi-item').forEach(i => i.classList.remove('selected'));
                            item.classList.add('selected');
                            selectedSsid = n.ssid;
                            document.getElementById('connectBtn').disabled = false;
                        };
                        list.appendChild(item);
                    });
                } catch(e) {
                    document.getElementById('wifiList').innerHTML = '<p style="text-align:center;color:#f43f5e;font-size:12px;">Chyba pri načítaní sietí</p>';
                }
            }
            
            async function connectWifi() {
                if (!selectedSsid) return;
                const pass = document.getElementById('wifiPass').value;
                const btn = document.getElementById('connectBtn');
                const status = document.getElementById('statusMsg');
                
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner"></span>Pripájam sa...';
                
                try {
                    const res = await fetch('/api/system/wifi/connect', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({ssid: selectedSsid, password: pass})
                    });
                    const data = await res.json();
                    
                    if (data.status === 'success') {
                        status.className = 'status ok';
                        status.innerText = '✅ WiFi pripojené! Zariadenie sa pripája k internetu...';
                        // Reload za 5s
                        setTimeout(() => { window.location.reload(); }, 5000);
                    } else {
                        status.className = 'status error';
                        status.innerText = '❌ ' + (data.message || 'Pripojenie zlyhalo');
                        btn.disabled = false;
                        btn.innerText = 'Pripojiť sa';
                    }
                } catch(e) {
                    status.className = 'status error';
                    status.innerText = '❌ Chyba komunikácie';
                    btn.disabled = false;
                    btn.innerText = 'Pripojiť sa';
                }
            }
            
            loadWifi();
        </script>
    </body>
    </html>
    """
    return _local_page(request, html)

@app.get("/api/system/wifi/scan")
def api_scan_wifi():
    return SystemService.scan_wifi_networks()

@app.post("/api/system/wifi/connect")
def api_connect_to_wifi(data: WifiConnectRequest):
    return SystemService.connect_wifi(data.ssid.strip(), data.password)

@app.get("/api/system/status")
def api_system_status():
    try:
        internet = SystemService.test_internet_connection()
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT COUNT(*) FROM devices")
        has_devices = cursor.fetchone()[0] > 0
        conn.close()
        return {
            "status": "success",
            "is_claimed": api_is_claimed()["is_claimed"],
            "internet": internet,
            "modbus": "CONNECTED" if len(bg_service.live_data) > 0 or has_devices else "DISCONNECTED"
        }
    except Exception:
        return {"status": "success", "internet": False, "modbus": "DISCONNECTED"}

@app.post("/api/admin/claim")
def claim_device(data: ClaimDeviceRequest):
    conn = get_db_connection()
    cursor = conn.cursor()
    cursor.execute("SELECT value FROM system_settings WHERE key = 'is_claimed'")
    rowc = cursor.fetchone()
    already_claimed = bool(rowc and rowc[0] == '1')
    cursor.execute("SELECT value FROM system_settings WHERE key = 'admin_key'")
    row = cursor.fetchone()
    saved_key = str(row[0]) if row and row[0] else ""

    # Prvy setup (box este nie je sparovany) je otvoreny. Po sparovani treba spravny kluc.
    if already_claimed and saved_key and not hmac.compare_digest(str(data.admin_key or ""), saved_key):
        conn.close()
        raise HTTPException(status_code=401, detail="Nesprávny párovací kľúč.")

    from database import hash_password
    # Prazdne heslo sa NIKDY neulozi: ponecha sa existujuce, inak sa vygeneruje nahodne.
    _adm_pw_in = str(data.admin_password or "")
    secured_password = ""
    if _adm_pw_in:
        secured_password = hash_password(_adm_pw_in)
    else:
        cursor.execute("SELECT password FROM users WHERE role = 'admin' ORDER BY id DESC LIMIT 1")
        _adm_row = cursor.fetchone()
        if _adm_row and _adm_row[0]:
            secured_password = str(_adm_row[0])
        else:
            secured_password = hash_password(secrets.token_urlsafe(24))

    cursor.execute("DELETE FROM users WHERE role = 'admin'")
    cursor.execute("INSERT INTO users (username, email, password, role) VALUES (?, ?, ?, 'admin')", (data.admin_username, data.admin_username, secured_password))
    cursor.execute("DELETE FROM system_settings WHERE key = 'comm_mode'")
    cursor.execute("INSERT INTO system_settings (key, value) VALUES ('comm_mode', ?)", (data.comm_mode,))
    # Uloz meno zariadenia
    device_name = getattr(data, 'name', '') or 'ElvoControll'
    cursor.execute("DELETE FROM system_settings WHERE key = 'device_name'")
    cursor.execute("INSERT INTO system_settings (key, value) VALUES ('device_name', ?)", (device_name,))
    log_message(f"[CLAIM] Nazov zariadenia: {device_name}")
    conn.commit()
    conn.close()
    
    # WiFi konfiguracia - ak prisla cez kabel/BLE
    ssid = getattr(data, 'ssid', '') or ''
    password = getattr(data, 'password', '') or ''
    if ssid and ssid != 'ACTIVE_CURRENT_WIFI':
        log_message(f"[CLAIM] WiFi config: {ssid} - pripajam sa...")
        led.anim_connecting()
        wifi_result = SystemService.connect_wifi(ssid, password)
        log_message(f"[CLAIM] WiFi vysledok: {wifi_result}")
    
    return {"status": "success"}

@app.post("/api/user/claim-device")
def save_claimed_device(data: InverterSetupRequest):
    conn = get_db_connection()
    cursor = conn.cursor()
    mac_suffix = SystemService.get_mac_suffix()
    local_sn = f"SN-CM5-{mac_suffix}"
    custom_name = data.name.strip() if data.name else f"Striedač ID {data.slave_id}"
    
    cursor.execute(
        "INSERT OR REPLACE INTO devices (serial_number, name, password, brand_id, category_id, model_id, slave_id) VALUES (?, ?, 'pass', ?, ?, ?, ?)",
        (local_sn, custom_name, data.brand_id, data.category_id, data.model_id, data.slave_id)
    )
    # is_claimed zostava 0 — setup este nie je dokonceny (az setup_complete).
    conn.commit()
    conn.close()
    return {"status": "success"}

# =============================================================================
# HLAVNÉ MONITOROVACIE REST API (DASHBOARD & TELEMETRY)
# =============================================================================
@app.get("/api/dashboard/{slave_id}")
def get_dashboard_data(slave_id: int):
    try:
        total_live_power = sum(item["power_ac"] for item in bg_service.live_data.values())
        soc_list = [item["battery_soc"] for item in bg_service.live_data.values() if item["battery_soc"] > 0]
        avg_soc = sum(soc_list) / len(soc_list) if soc_list else 0.0
        temp_list = [item["temp"] for item in bg_service.live_data.values() if item.get("temp", 0) > 0]
        avg_temp = sum(temp_list) / len(temp_list) if temp_list else 30.0
        
        devices_payload = []
        for sid, dat in bg_service.live_data.items():
            devices_payload.append({
                "name": f"Striedač RS485 (ID {sid})",
                "slave_id": sid,
                "live": {
                    "power_ac": dat["power_ac"],
                    "battery_soc": dat["battery_soc"],
                    "inverter_temp": dat["temp"],
                    "grid_freq": dat["freq"],
                    "pv_volt": 380.0 if dat["power_ac"] > 0 else 0.0,
                    "pv_curr": 4.5 if dat["power_ac"] > 0 else 0.0,
                    "status_msg": dat["status_msg"]
                }
            })

        ai_sched = bg_service.ai_service.okte.get_schedule_for_today_and_tomorrow()
        today_okte_sched = ai_sched.get("today_hourly", [bg_service.last_live_okte_price] * 24)
        tomorrow_okte_sched = ai_sched.get("tomorrow_hourly", [])
        live_price = ai_sched.get("current_price_eur_mwh", bg_service.last_live_okte_price)
        
        now = datetime.datetime.now()
        day_details = bg_service.ai_service.calendar.get_full_day_details(now)
        opt = bg_service.ai_service.optimizer
        holiday_state = opt.get_holiday_state(now)
        
        return {
            "static_ip": "DHCP",
            "total_saved_eur": total_live_power * 0.000005,
            "total_kwh": total_live_power * 0.0001,
            "has_battery": len(soc_list) > 0,
            "avg_live_soc": avg_soc,
            "night_sleep": bg_service.night_sleep,
            "total_live_power": total_live_power,
            "live_okte_price": live_price,
            "active_model": bg_service.active_model_id,
            # STAV vykonoveho registra 40428 (co je SKUTOCNE nastavene na SmartLoggery)
            "power_adjust_state": bg_service.get_power_adjust_state(),
            "devices": devices_payload,
            "okte_schedule_today": today_okte_sched,
            "okte_schedule_tomorrow": tomorrow_okte_sched,
            "holiday_mode": {
                "is_active": (holiday_state != 'INACTIVE'),
                "holiday_state": holiday_state,
                "enabled": opt.holiday_mode_enabled,
                "until": opt.holiday_mode_until,
                "preheat_hours": opt.holiday_mode_preheat_hours,
                "target_temp": opt.holiday_mode_target_temp,
                "target_boiler": opt.holiday_mode_target_boiler
            },
            "ai_info": {
                "day_type": day_details["day_type"],
                "type_label_sk": day_details["type_label_sk"],
                "is_holiday": day_details["is_holiday"],
                "learning_stage": bg_service.ai_service.learner.learning_stage,
                "confidence_percent": bg_service.ai_service.learner.confidence_percent,
                "days_learned": bg_service.ai_service.learner.days_learned,
                "last_decision": bg_service.ai_service.last_decision
            }
        }
    except Exception as e:
        return {"status": "error", "message": f"Chyba pri generovaní telemetrie: {str(e)}"}

# =============================================================================
# INTEGRÁCIA MANUÁLNYCH PREPÍNAČOV ZARIADENÍ (REŽIM, SPÁNOK)
# =============================================================================
@app.post("/api/system/inverter-power")
def set_manual_power(data: InverterPowerRequest):
    try:
        success = safe_apply_system_state(manual_override=data.power_status)
        if success:
            # Aj ked sa rezim nezmenil, zapis vykonu na SmartLogger sa musi poslat.
            try:
                bg_service.process_control_commands()
            except Exception:
                pass
            return {"status": "success", "message": f"Režim meniča zmenený na {bg_service.manual_override}."}
        raise HTTPException(status_code=500, detail="Zlyhalo uloženie režimu.")
    except Exception as e:
        return {"status": "error", "message": str(e)}

@app.post("/api/system/model")
def change_active_model(data: InverterModelRequest):
    try:
        bg_service.active_model_id = str(data.model_id).strip().upper()
        bg_service.process_control_commands()
        return {"status": "success", "message": f"Aktívny model zmenený na {bg_service.active_model_id}."}
    except Exception as e:
        return {"status": "error", "message": str(e)}

@app.post("/api/system/night-sleep")
def toggle_night_sleep(data: NightSleepRequest):
    try:
        success = safe_apply_system_state(night_sleep=data.night_sleep)
        if success:
            return {"status": "success", "message": f"Nočný spánok nastavený na {bg_service.night_sleep}."}
        raise HTTPException(status_code=500, detail="Zápis zlyhal.")
    except Exception as e:
        return {"status": "error", "message": str(e)}

# =============================================================================
# REST API PRE INTEGRÁCIU SPOTREBIČOV 3. STRÁN & VLASTNÝCH PRAVIDIEL
# =============================================================================
@app.get("/api/devices/third-party")
def get_third_party_devices_api():
    opt = bg_service.ai_service.optimizer
    opt._load_config_and_custom_rules()
    return {"status": "success", "devices": opt.third_party_devices}

@app.post("/api/devices/third-party")
def save_third_party_device_api(data: ThirdPartyDeviceRequest):
    try:
        ip_clean = _valid_ip(data.ip_address) if (data.ip_address or '').strip() else ''
        if (data.ip_address or '').strip() and not ip_clean:
            return {"status": "error", "message": "Neplatná IP adresa"}
        conn = get_db_connection()
        cursor = conn.cursor()
        params_str = json.dumps(data.trigger_params)
        cursor.execute("""
            INSERT INTO third_party_devices 
            (name, category, protocol, ip_address, channel, power_w, is_enabled, smart_trigger, trigger_params)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        """, (data.name.strip(), data.category, data.protocol, ip_clean, data.channel, data.power_w, 1 if data.is_enabled else 0, data.smart_trigger, params_str))
        conn.commit()
        dev_id = cursor.lastrowid
        conn.close()

        bg_service.ai_service.optimizer._load_config_and_custom_rules()
        bg_service.ai_service.create_notification(f"Pridaný spotrebič {data.name}", f"Zariadenie '{data.name}' je pripojené.", "success", "DEVICE_3RD")
        return {"status": "success", "device_id": dev_id}
    except Exception as e:
        return {"status": "error", "message": str(e)}

@app.delete("/api/devices/third-party/{dev_id}")
def delete_third_party_device_api(dev_id: int):
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("DELETE FROM third_party_devices WHERE id = ?", (dev_id,))
        conn.commit()
        conn.close()
        bg_service.ai_service.optimizer._load_config_and_custom_rules()
        return {"status": "success"}
    except Exception as e:
        return {"status": "error", "message": str(e)}

@app.post("/api/devices/third-party/{dev_id}/toggle")
def toggle_third_party_device_api(dev_id: int):
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT is_enabled FROM third_party_devices WHERE id = ?", (dev_id,))
        row = cursor.fetchone()
        if not row: return {"status": "error", "message": "Zariadenie neexistuje."}
        
        new_state = 0 if row['is_enabled'] == 1 else 1
        cursor.execute("UPDATE third_party_devices SET is_enabled = ? WHERE id = ?", (new_state, dev_id))
        conn.commit()
        conn.close()
        bg_service.ai_service.optimizer._load_config_and_custom_rules()
        return {"status": "success", "is_enabled": bool(new_state)}
    except Exception as e:
        return {"status": "error", "message": str(e)}

# =============================================================================
# REST API PRE NOTIFIKÁCIE & HISTÓRIU CHÝB
# =============================================================================
@app.get("/api/notifications")
def get_notifications_api():
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT id, timestamp, title, message, type, tag, is_read FROM notifications ORDER BY id DESC LIMIT 30")
        rows = cursor.fetchall()
        conn.close()
        notifs = [{"id": r['id'], "timestamp": r['timestamp'], "title": r['title'], "message": r['message'], "type": r['type'], "tag": r['tag'], "is_read": bool(r['is_read'])} for r in rows]
        return {"status": "success", "notifications": notifs}
    except Exception as e:
        return {"status": "error", "message": str(e)}

@app.post("/api/notifications/{notif_id}/read")
def mark_notification_read_api(notif_id: int):
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("UPDATE notifications SET is_read = 1 WHERE id = ?", (notif_id,))
        conn.commit()
        conn.close()
        return {"status": "success"}
    except Exception as e:
        return {"status": "error", "message": str(e)}

@app.post("/api/notifications/clear")
def clear_notifications_api():
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("DELETE FROM notifications")
        conn.commit()
        conn.close()
        return {"status": "success"}
    except Exception as e:
        return {"status": "error", "message": str(e)}

# =============================================================================
# SECURE SHELL EXECUTION (MODBUS DIAGNOSTIKA & TERMINÁL)
# =============================================================================
@app.post("/api/system/terminal-execute")
def execute_terminal_command(data: TerminalCommandRequest):
    # Iba pevny zoznam prikazov. Ziadny shell, ziadny natvrdo token (chrani middleware).
    cmd = (data.command or "").strip()
    log_message(f"[TERMINAL COMMAND]: {cmd}")

    if cmd == "restart_services":
        bg_service.paused = True
        time.sleep(0.5)
        if bg_service.ser and bg_service.ser.is_open:
            try: bg_service.ser.close()
            except Exception: pass
        bg_service.ser = None
        bg_service.paused = False
        return {"status": "success", "message": "Rozhrania reštartované."}

    elif cmd == "reboot_pi":
        threading.Thread(target=lambda: (time.sleep(1), os.system("sudo reboot")), daemon=True).start()
        return {"status": "success", "message": "Reštartujem CM5..."}

    elif cmd == "clear_logs":
        SYSTEM_LOGS.clear()
        bg_service.terminal_logs.clear()
        return {"status": "success", "message": "Logy vymazané."}

    elif cmd == "factory_reset":
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("DELETE FROM system_settings WHERE key = 'is_claimed'")
        cursor.execute("INSERT INTO system_settings (key, value) VALUES ('is_claimed', '0')")
        cursor.execute("DELETE FROM devices")
        cursor.execute("DELETE FROM telemetry")
        cursor.execute("DELETE FROM users WHERE role = 'admin'")
        conn.commit()
        conn.close()
        return {"status": "success", "message": "Jednotka vymazaná."}

    return {"status": "error", "message": "Nepovolený príkaz."}

# =============================================================================
# OBSLUHA VSTUPNÝCH STRÁNOK (PORTAL ENDPOINTS)
# =============================================================================
@app.get("/", response_class=HTMLResponse)
def serve_portal(request: Request):
    conn = get_db_connection()
    cursor = conn.cursor()
    cursor.execute("SELECT value FROM system_settings WHERE key = 'is_claimed'")
    row = cursor.fetchone()
    claimed = row and row[0] == '1'
    conn.close()

    if not claimed:
        setup_path = os.path.join(BASE_DIR, "templates", "setup.html")
        if os.path.exists(setup_path):
            with open(setup_path, "r", encoding="utf-8") as f:
                return _local_page(request, f.read())
        return "<h3>Chyba: setup.html chýba v šablónach.</h3>"
    else:
        return RedirectResponse(url=CLOUD_SERVER_URL + "/login", status_code=303)

@app.get("/setup", response_class=HTMLResponse)
def serve_setup(request: Request):
    setup_path = os.path.join(BASE_DIR, "templates", "setup.html")
    if os.path.exists(setup_path):
        with open(setup_path, "r", encoding="utf-8") as f:
            return _local_page(request, f.read())
    return "<h3>Chyba: setup.html chýba v šablónach.</h3>"

@app.get("/api/system/logs")
def get_system_logs_api():
    combined = []
    for log in SYSTEM_LOGS: combined.append(log)
    for log in bg_service.terminal_logs: combined.append(log)
    if len(combined) > 45: combined = combined[-45:]
    return {"logs": combined}

@app.post("/api/system/reset")
def api_reset_system():
    conn = get_db_connection()
    cursor = conn.cursor()
    cursor.execute("DELETE FROM system_settings WHERE key = 'is_claimed'")
    cursor.execute("INSERT INTO system_settings (key, value) VALUES ('is_claimed', '0')")
    cursor.execute("DELETE FROM devices")
    cursor.execute("DELETE FROM telemetry")
    cursor.execute("DELETE FROM users WHERE role = 'admin'")
    conn.commit()
    conn.close()
    
    response = RedirectResponse(url="/", status_code=303)
    response.headers["Cache-Control"] = "no-store, no-cache, must-revalidate, max-age=0"
    return response

@app.post("/api/system/setup-complete")
def api_setup_complete():
    # Setup (lokalny wizard na boxe) je dokonceny - az teraz sa box sprava ako nastaveny
    conn = get_db_connection()
    cursor = conn.cursor()
    cursor.execute("DELETE FROM system_settings WHERE key = 'is_claimed'")
    cursor.execute("INSERT INTO system_settings (key, value) VALUES ('is_claimed', '1')")
    conn.commit()
    conn.close()
    log_message("[SETUP] Wizard dokonceny - is_claimed=1")
    return {"status": "success"}


# =============================================================================
# CLOUD SYNC BACKGROUND THREAD
# =============================================================================
import socket as _socket

def _get_local_ip():
    try:
        s = _socket.socket(_socket.AF_INET, _socket.SOCK_DGRAM)
        s.connect(("8.8.8.8", 80))
        ip = s.getsockname()[0]
        s.close()
        return ip
    except:
        return "unknown"

def _get_cloud_username():
    """E-mail vlastníka z lokálnej DB (nastaví sa pri setup-e káblom)."""
    try:
        rows = db_execute("SELECT value FROM system_settings WHERE key = 'cloud_username' LIMIT 1")
        if rows and rows[0].get('value'):
            return str(rows[0]['value'])
    except Exception:
        pass
    return ""

def _get_serial_number():
    """Stabilna identita boxu - MAC odvodeny serial, rovnaky ako pri registracii do cloudu.
    (Predtym hardcodovane 'CM5-DEFAULT' - cloud potom nevedel sparovat poll/report/telemetriu!)"""
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT serial_number FROM devices WHERE serial_number IS NOT NULL AND serial_number != '' LIMIT 1")
        row = cursor.fetchone()
        conn.close()
        if row and row[0]:
            return str(row[0])
    except Exception:
        pass
    try:
        from serial_config_service import get_box_serial
        return get_box_serial()
    except Exception:
        return "CM5-DEFAULT"

def _auto_detect_rs485_port():
    """Automaticky najde RS485 port - NAJPRV rychly test, potom full scan."""
    import glob as glob_mod
    
    def _crc(data):
        crc = 0xFFFF
        for b in data:
            crc ^= b
            for _ in range(8):
                crc = (crc >> 1) ^ 0xA001 if crc & 1 else crc >> 1
        return bytes([crc & 0xFF, (crc >> 8) & 0xFF])
    
    def _quick_scan(port, baud, parity_flag, sid_range=range(1, 33)):
        """Rychly test - 16 sekund na port."""
        par_name = 'EVEN' if parity_flag == serial.PARITY_EVEN else 'NONE'
        try:
            ser = serial.Serial(port=port, baudrate=baud, parity=parity_flag, timeout=0.5)
            found_ids = []
            for sid in sid_range:
                try:
                    frame = bytes([sid, 3, 0, 0, 0, 1])
                    frame += _crc(frame)
                    ser.reset_input_buffer()
                    ser.write(frame)
                    ser.flush()
                    resp = ser.read(10)
                    if resp and len(resp) >= 3:
                        found_ids.append(sid)
                        log_message(f"[AUTO-DETECT] ✅ Port={port} Baud={baud} par={par_name} ID={sid}")
                except Exception:
                    pass
            ser.close()
            return found_ids
        except Exception:
            return []
    
    candidate_list = ['/dev/ttyAMA3', '/dev/ttyAMA4', '/dev/serial0', '/dev/ttyAMA0', '/dev/ttyUSB0', '/dev/ttyACM0']
    found_sys_ports = sorted(glob_mod.glob('/dev/ttyAMA*') + glob_mod.glob('/dev/serial*') + glob_mod.glob('/dev/ttyUSB*') + glob_mod.glob('/dev/ttyACM*'))
    all_ports = []
    for cp in candidate_list:
        if cp in found_sys_ports and cp not in all_ports:
            all_ports.append(cp)
    for sp in found_sys_ports:
        if sp not in all_ports:
            all_ports.append(sp)
    if not all_ports:
        all_ports = ['/dev/ttyAMA3', '/dev/ttyAMA4']
    
    # FAZA 1: Rychly test - ttyAMA3 / ttyAMA4, 9600, NONE
    log_message(f"[AUTO-DETECT] Faza 1 - rychly test portov: {all_ports}")
    for port in all_ports:
        if not os.path.exists(port):
            continue
        found = _quick_scan(port, 9600, serial.PARITY_NONE)
        if found:
            log_message(f"[AUTO-DETECT] ✅ Faza 1 NAYDENE na {port}: {found}")
            _save_port(port, 'N')
            return port
    
    # FAZA 2: Full scan - vsetky porty, baudy, parity (max 5 min)
    log_message(f"[AUTO-DETECT] Faza 2 - full scan")
    for port in all_ports:
        if not os.path.exists(port):
            continue
        for baud in [9600, 19200]:
            for parity_flag in [serial.PARITY_NONE, serial.PARITY_EVEN]:
                par_name = 'EVEN' if parity_flag == serial.PARITY_EVEN else 'NONE'
                found = _quick_scan(port, baud, parity_flag)
                if found:
                    log_message(f"[AUTO-DETECT] ✅ Faza 2 NAYDENE na {port}: {found}")
                    _save_port(port, par_name)
                    return port
    
    log_message("[AUTO-DETECT] Ziadny RS485 port nenajdeny")
    return "/dev/ttyAMA4"

def _save_port(port, parity):
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("DELETE FROM system_settings WHERE key = 'rs485_active_port'")
        cursor.execute("INSERT INTO system_settings (key, value) VALUES ('rs485_active_port', ?)", (port,))
        cursor.execute("DELETE FROM system_settings WHERE key = 'rs485_parity'")
        cursor.execute("INSERT INTO system_settings (key, value) VALUES ('rs485_parity', ?)", (parity,))
        conn.commit()
        conn.close()
    except: pass


def cloud_sync_loop():
    serial_num = _get_serial_number()
    
    # Kontrola WiFi - ak nie je nakonfigurovane, spusti AP mode
    if not SystemService.check_wifi_configured():
        log_message("[WIFI] WiFi nie je nakonfigurovane - spustam AP hotspot")
        ap_result = SystemService.start_ap_mode()
        if ap_result.get('status') == 'success':
            log_message(f"[WIFI] AP hotspot: {ap_result.get('ssid')} (heslo je v nastaveniach boxu)")
            log_message(f"[WIFI] Pripojte sa na WiFi a otvorte http://192.168.4.1/wifi-config")
            led.anim_wifi_ap()  # Cyan puls - AP mode
        else:
            log_message(f"[WIFI] AP hotspot zlyhal: {ap_result.get('message')}")
    
    # NET-HEAL: ak default route ide cez eth0 (SmartLogger LAN bez internetu),
    # presmeruj internet cez WiFi (SmartLogger host route na eth0 ostáva)
    try:
        from serial_config_service import heal_default_route
        heal_default_route()
    except Exception:
        pass

    _net_heal_counter = 0
    _wifi_retry_counter = 0
    while True:
        time.sleep(5)  # kazdych 5 sekund poll
        _net_heal_counter += 1
        _wifi_retry_counter += 1
        if _wifi_retry_counter % 12 == 0:  # raz za minutu: WiFi vypadla -> skus znovu
            try:
                _wifi_res = SystemService.ensure_wifi_connected()
                _wifi_state = str(_wifi_res.get('status') or '')
                if _wifi_state == 'connected' and _wifi_res.get('profile'):
                    log_message(f"[WIFI] Obnovene pripojenie: {_wifi_res.get('ssid') or '?'} ({_wifi_res.get('profile')})")
                elif _wifi_state == 'error' and _wifi_retry_counter % 60 == 0:
                    log_message(f"[WIFI] WiFi nie je pripojena, skusam znova kazdu minutu: {_wifi_res.get('message') or ''}")
            except Exception as _e_wifi:
                if _wifi_retry_counter % 60 == 0:
                    log_message(f"[WIFI] Kontrola WiFi zlyhala: {_e_wifi}")
        if _net_heal_counter % 6 == 0:  # raz za ~30 s: skontroluj route konflikt (eth0 default vs WiFi)
            try:
                from serial_config_service import heal_default_route
                heal_default_route()
            except Exception:
                pass
        try:
            local_ip = _get_local_ip()
            try:
                requests.post(CLOUD_SERVER_URL + "/api/report-ip",
                    json={"ip": local_ip, "serial": serial_num}, headers=_cloud_headers(), timeout=10, verify=_cloud_verify())
            except: pass

            resp = None
            _poll_err_txt = ''
            for _retry in range(3):
                try:
                    # SN SmartLoggera posielame pri kazdej kontrole (z cache) — cloud tak vie,
                    # ze box je zivy a aku SN ma logger, aj bez telemetrie.
                    _sn_alive = ""
                    try:
                        _sn_alive = str(getattr(bg_service, '_sn_cache', '') or '')
                    except Exception:
                        _sn_alive = ""
                    # ak zive citanie zlyhalo, posli SN ulozene v DB (sn.py --save)
                    if not _sn_alive:
                        try:
                            _sn_rows = db_execute("SELECT smartlogger_sn FROM devices WHERE smartlogger_sn IS NOT NULL AND smartlogger_sn != '' LIMIT 1")
                            if _sn_rows:
                                _sn_alive = str(_sn_rows[0]['smartlogger_sn'] or '')
                        except Exception:
                            _sn_alive = ""
                    # SmartLogger žije? Rozhoduje cerstva komunikacia, nie stara SN:
                    #  1) uspesne citanie SN za poslednych 15 min, alebo
                    #  2) cerstve live_data so statusom "SmartLogger online".
                    # Predtym sa pri prazdnom _sn_ok_ts pouzila stara SN z DB,
                    # takze box hlasil "online", hoci logger bol odpojeny.
                    _sl_ok = False
                    try:
                        _now_poll = time.time()
                        _sn_ts = float(getattr(bg_service, '_sn_ok_ts', 0) or 0)
                        if _sn_ts and (_now_poll - _sn_ts) < 900:
                            _sl_ok = True
                        else:
                            for _it in (getattr(bg_service, 'live_data', {}) or {}).values():
                                _msg = str(_it.get('status_msg', ''))
                                _ts = float(_it.get('_ts', 0) or 0)
                                _fresh = (_now_poll - _ts) < 600
                                if _fresh and ('SmartLogger online' in _msg
                                               or ('Akt' in _msg and 'pripojenie' in _msg)
                                               or 'Via SmartLogger' in _msg):
                                    _sl_ok = True
                                    break
                    except Exception:
                        _sl_ok = False
                    resp = requests.post(CLOUD_SERVER_URL + "/api/cm5/poll",
                        json={"serial": serial_num, "smartlogger_sn": _sn_alive, "smartlogger_ok": _sl_ok,
                              "code_build": CODE_BUILD},
                        headers=_cloud_headers(), timeout=15, verify=_cloud_verify())
                    if resp.status_code == 200:
                        # Cloud odpovedal = internet funguje (LED nesvieti net_error)
                        try:
                            bg_service.last_cloud_ok = time.time()
                        except Exception:
                            pass
                        break
                except Exception as _e_poll:
                    _poll_err_txt = str(_e_poll)[:120]
                    if _retry < 2:
                        time.sleep(3)
                    continue
            if resp is None or resp.status_code != 200:
                # Diagnostika: prečo sa box nedostane do cloudu (401 = nesedí token)
                try:
                    _perr = resp.status_code if resp is not None else 'bez odpovede'
                    if _poll_err_txt and resp is None:
                        _perr = f"{_perr} ({_poll_err_txt})"
                    if getattr(cloud_sync_loop, '_last_poll_err', None) != _perr:
                        cloud_sync_loop._last_poll_err = _perr
                        log_message(f"[CLOUD SYNC] Poll zlyhal: {_perr} — cloud neprijal požiadavku (skontroluj CM5_API_TOKEN na serveri aj v boxe)")
                except Exception:
                    pass
                continue
            if getattr(cloud_sync_loop, '_last_poll_err', None):
                cloud_sync_loop._last_poll_err = None
                log_message("[CLOUD SYNC] Poll obnovený — cloud odpovedá")
            data = resp.json()
            # Riadiaci blok posiela cloud pri každom pollu (každých 5 s) — aplikuj
            # ho hneď, aby Vyp/Zap prešiel okamžite a nie až pri ďalšej telemetrii.
            try:
                _ctrlPoll = data.get("control") or {}
                if isinstance(_ctrlPoll, dict) and _ctrlPoll:
                    _moPoll = str(_ctrlPoll.get("manual_override") or "").strip().upper()
                    if _moPoll in ("AUTO", "ON", "OFF"):
                        safe_apply_system_state(manual_override=_moPoll)
                    _mcmPoll = str(_ctrlPoll.get("meter_control_mode") or "").strip().upper()
                    if _mcmPoll in ("UNLIMITED", "PLUS", "SMART"):
                        try:
                            if str(getattr(bg_service.smart_meter, "control_mode", "")).strip().upper() != _mcmPoll:
                                bg_service.smart_meter.control_mode = _mcmPoll
                                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('meter_control_mode', ?)", (_mcmPoll,))
                                log_message(f"[CLOUD SYNC] Poll: režim prevádzky -> {_mcmPoll}")
                        except Exception:
                            pass
                    try:
                        _pminPoll = _ctrlPoll.get("min_power_pct")
                        if _pminPoll is not None:
                            bg_service.cloud_min_power_pct = max(0.0, min(100.0, float(_pminPoll)))
                        _pmaxPoll = _ctrlPoll.get("max_power_pct")
                        if _pmaxPoll is not None:
                            bg_service.cloud_max_power_pct = max(0.0, min(100.0, float(_pmaxPoll)))
                        _poktePoll = _ctrlPoll.get("min_okte_price")
                        if _poktePoll is not None:
                            _pokteVal = max(0.0, float(_poktePoll))
                            if _pokteVal != float(getattr(bg_service, 'cloud_min_okte_price', -1.0)):
                                log_message(f"[CLOUD SYNC] Poll: min OKTE cena -> {_pokteVal:.0f} €/MWh")
                            bg_service.cloud_min_okte_price = _pokteVal
                            try:
                                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_min_okte_price', ?)", (str(_pokteVal),))
                            except Exception:
                                pass
                    except Exception:
                        pass
            except Exception as _ePollCtrl:
                log_message(f"[CLOUD SYNC] control z pollu zlyhal: {_ePollCtrl}")
            if data.get("status") == "unknown_serial":
                # SELF-HEALING: cloud nepozna nas serial (stary/prepísany riadok v DB).
                # Pre-registruj sa (claim-device so svojim serialom) — cakajúci príkaz
                # sa pritom premigruje na hlavný riadok a poll ho hneď vyzdvihne.
                try:
                    _name = "Moje zariadenie"
                    try:
                        _rows = db_execute("SELECT name FROM devices LIMIT 1")
                        if _rows and _rows[0].get('name'): _name = str(_rows[0]['name'])
                    except Exception: pass
                    _ms_sl = 0
                    try:
                        _msr = db_execute("SELECT modbus_slave_id FROM devices LIMIT 1")
                        if _msr: _ms_sl = int(_msr[0].get('modbus_slave_id') or 0)
                    except Exception: pass
                    _payload = {"serial": serial_num, "name": _name, "brand_id": "huawei",
                                "category_id": "smartlogger", "model_id": "sl3000", "slave_id": 1,
                                "modbus_slave_id": _ms_sl,
                                "has_battery": True, "owner_email": _get_cloud_username()}
                    _rsh = requests.post(CLOUD_SERVER_URL + "/api/user/claim-device",
                        json=_payload, headers=_cloud_headers(), timeout=10, verify=_cloud_verify())
                    _ok_sh = False
                    try:
                        _ok_sh = (_rsh.json().get('status') == 'success')
                    except Exception:
                        _ok_sh = False
                    # owner_email moze byt zastarany/neexistujuci -> cloud vrati 404.
                    # Skusime znova bez neho (cloud priradi prveho admina) — inak by
                    # zariadenie ostalo navzdy mimo DB a prikaz zo skusky 2 by nedosiel.
                    if not _ok_sh and _payload.get('owner_email'):
                        _payload.pop('owner_email', None)
                        _rsh2 = requests.post(CLOUD_SERVER_URL + "/api/user/claim-device",
                            json=_payload, headers=_cloud_headers(), timeout=10, verify=_cloud_verify())
                        try:
                            _ok_sh = (_rsh2.json().get('status') == 'success')
                        except Exception:
                            _ok_sh = False
                        if not _ok_sh:
                            log_message(f"[CLOUD SYNC] Self-heal bez owner_email zlyhal: {_rsh2.status_code} {_rsh2.text[:120]}")
                    if _ok_sh:
                        log_message(f"[CLOUD SYNC] unknown_serial -> samo-pre-registracia OK (serial={serial_num})")
                    else:
                        log_message(f"[CLOUD SYNC] unknown_serial -> samo-pre-registracia ZLYHALA: {_rsh.status_code} {_rsh.text[:120]}")
                except Exception as _e_sh:
                    log_message(f"[CLOUD SYNC] Self-heal registracia zlyhala: {_e_sh}")
                continue
            if data.get("status") != "success":
                continue

            config = data.get("config", {})
            command_id = data.get("command_id", 0)
            action = config.get("action", "")
            # Podpísané príkazy: bez platného podpisu servera sa príkaz nevykoná
            _sig_ok, _sig_reason = _verify_cloud_command(data, serial_num)
            if not _sig_ok:
                log_message(f"[CLOUD SYNC] Príkaz odmietnutý — {_sig_reason}")
                try:
                    requests.post(CLOUD_SERVER_URL + "/api/cm5/result",
                        json={"serial": serial_num, "command_id": command_id,
                              "result": {"status": "error", "message": "Odmietnuté: " + str(_sig_reason)}},
                        headers=_cloud_headers(), timeout=10, verify=_cloud_verify())
                except Exception:
                    pass
                continue
            log_message(f"[CLOUD SYNC] Prikaz: {action} (cmd_id={command_id})")
            try:
                led.set_state("app")  # zelena = komunikacia s appkou/cloudom (nie zbernica)
            except Exception:
                pass
            result = {"status": "error", "message": "Neznama akcia"}

            led.anim_cloud_connecting()

            if action == "claim":
                conn = get_db_connection()
                cursor = conn.cursor()
                from database import hash_password
                _cpw_in = str(config.get("admin_password") or "")
                if _cpw_in:
                    sec_pass = hash_password(_cpw_in)
                else:
                    cursor.execute("SELECT password FROM users WHERE role = 'admin' ORDER BY id DESC LIMIT 1")
                    _c_row = cursor.fetchone()
                    sec_pass = str(_c_row[0]) if (_c_row and _c_row[0]) else hash_password(secrets.token_urlsafe(24))
                cursor.execute("DELETE FROM users WHERE role = 'admin'")
                cursor.execute("INSERT INTO users (username, email, password, role) VALUES (?, ?, ?, 'admin')",
                    (config.get("admin_username", "admin"), config.get("admin_username", "admin"), sec_pass))
                cursor.execute("DELETE FROM system_settings WHERE key = 'comm_mode'")
                cursor.execute("INSERT INTO system_settings (key, value) VALUES ('comm_mode', ?)",
                    (config.get("comm_mode", "LOCAL_MODBUS"),))
                cursor.execute("DELETE FROM system_settings WHERE key = 'is_claimed'")
                cursor.execute("INSERT INTO system_settings (key, value) VALUES ('is_claimed', '1')")
                conn.commit()
                conn.close()
                result = {"status": "success", "message": "Claim aplikovany"}

            elif action == "claim_device":
                conn = get_db_connection()
                cursor = conn.cursor()
                mac_suffix = SystemService.get_mac_suffix()
                local_sn = f"SN-CM5-{mac_suffix}"
                brand_id = config.get("brand_id", "")
                cat_id = config.get("category_id", "")
                model_id = config.get("model_id", "")
                slave_id = config.get("slave_id", 1)
                name = config.get("name", "") or f"Striedac ID {slave_id}"
                cursor.execute("INSERT OR REPLACE INTO devices (serial_number, name, password, brand_id, category_id, model_id, slave_id) VALUES (?, ?, 'pass', ?, ?, ?, ?)",
                    (local_sn, name, brand_id, cat_id, model_id, slave_id))
                # SmartLogger parametre (TCP test slave) — nech web setup nakonfiguruje aj box lokalnu DB
                try:
                    sl_ip_cd = str(config.get('smartlogger_ip') or config.get('smart_ip') or '').strip()
                    sl_port_cd = int(config.get('smartlogger_port') or config.get('smart_port') or 502)
                    sl_unit_cd = int(config.get('smartlogger_unit_id') or config.get('unit_id') or 0)
                    if 'smartlogger_ip' not in [r[1] for r in cursor.execute("PRAGMA table_info(devices)").fetchall()]:
                        pass
                    set_parts_cd, set_vals_cd = [], []
                    dcols_cd = [r[1] for r in cursor.execute("PRAGMA table_info(devices)").fetchall()]
                    if sl_ip_cd and 'smartlogger_ip' in dcols_cd:
                        set_parts_cd += ['smartlogger_ip=?', 'smartlogger_port=?', 'modbus_slave_id=?']
                        set_vals_cd += [sl_ip_cd, sl_port_cd, sl_unit_cd]
                    if 'connection_type' in dcols_cd:
                        set_parts_cd.append('connection_type=?'); set_vals_cd.append('modbus_tcp' if sl_ip_cd else 'modbus_rtu')
                    if set_parts_cd:
                        set_vals_cd.append(local_sn)
                        cursor.execute(f"UPDATE devices SET {', '.join(set_parts_cd)} WHERE serial_number=?", set_vals_cd)
                except Exception as _ecd:
                    log_message(f"[CLOUD SYNC] claim_device SmartLogger skip: {_ecd}")
                # is_claimed zostava 0 — setup este nie je dokonceny (az setup_complete).
                conn.commit()
                conn.close()
                result = {"status": "success", "message": f"Zariadenie ulozene (slave_id={slave_id})"}

            elif action == "discover":
                led.anim_scanning()
                brand_id = config.get("brand_id", "5")
                cat_id = config.get("category_id", "1")
                model_id = config.get("model_id", "1")
                conn_type = str(config.get("connection", "")).lower()
                disc_ip = config.get("ip", "")
                disc_port = int(config.get("port", 205) or 205)
                discovered_slaves = []
                discovered_port = "unknown"

                def _modbus_crc(data):
                    crc = 0xFFFF
                    for b in data:
                        crc ^= b
                        for _ in range(8):
                            crc = (crc >> 1) ^ 0xA001 if crc & 1 else crc >> 1
                    return bytes([crc & 0xFF, (crc >> 8) & 0xFF])

                import glob as glob_mod

                # Zisti brand-specific info
                brand_cfg = DEVICE_DB.get(str(brand_id), {}).get('kategorie', {}).get(str(cat_id), {}).get('modely', {}).get(str(model_id), {})
                test_reg = brand_cfg.get('reg_p_ac', 0)
                test_baud = brand_cfg.get('baud', 9600)
                znacka = DEVICE_DB.get(str(brand_id), {}).get('znacka', 'Unknown')
                cat_lower = str(DEVICE_DB.get(str(brand_id), {}).get('kategorie', {}).get(str(cat_id), {}).get('typ', '')).lower()
                is_tcp_cat = conn_type == 'tcp' or 'smartlogger' in cat_lower
                log_message(f'[DISCOVER] Znacka: {znacka} (brand_id={brand_id}) register: {test_reg} baud: {test_baud} tcp: {is_tcp_cat}')

                if is_tcp_cat:
                    # === SMARTLOGGER CEZ MODBUS TCP ===
                    # 1) cielova IP: z prikazu, alebo z DB, alebo skusime siet
                    target_ip = disc_ip
                    if not target_ip:
                        try:
                            conn_ip = get_db_connection(); cur_ip = conn_ip.cursor()
                            cur_ip.execute("SELECT value FROM system_settings WHERE key = 'smartlogger_ip'")
                            r_ip = cur_ip.fetchone(); conn_ip.close()
                            if r_ip and r_ip[0]: target_ip = r_ip[0]
                        except: pass
                    tcp_targets = []
                    if target_ip:
                        tcp_targets = [target_ip]
                    else:
                        # auto: najdi hosts s otvorenym 205 v lokalnej sieti
                        try:
                            from network_scan import scan_network as _scan_net
                            nres = _scan_net(port=disc_port, timeout=0.3)
                            tcp_targets = [d.get('ip') for d in (nres.get('all_devices') or []) if d.get('ip')][:8]
                        except Exception as e:
                            log_message(f'[DISCOVER-TCP] auto scan zlyhal: {e}')
                    log_message(f'[DISCOVER-TCP] kandidati: {tcp_targets}')
                    for tip in tcp_targets:
                        try:
                            s = socket.create_connection((tip, disc_port), timeout=1.5)
                            s.close()
                        except Exception:
                            continue
                         #najdi Unit ID striedaca za loggerom (sken 1..16)
                        unit_id = profile.get("unit_id")

                        if unit_id is not None:
                            unit_ids = [int(unit_id)]
                        else:
                            unit_ids = range(1, 248)
                        for uid in unit_ids:
                            try:
                                frame = bytes([0x00, uid, 0x00, 0x00, 0x00, 0x06, uid, 0x03, (test_reg >> 8) & 0xFF, test_reg & 0xFF, 0x00, 0x01])
                                if test_reg == 0:
                                    frame = bytes([0x00, uid, 0x00, 0x00, 0x00, 0x06, uid, 0x03, 0x00, 0x00, 0x00, 0x01])
                                s2 = socket.create_connection((tip, disc_port), timeout=1.5)
                                s2.sendall(frame)
                                resp = s2.recv(256)
                                s2.close()
                                if resp and len(resp) >= 9 and resp[7] == 0x03:
                                    discovered_slaves.append(uid)
                                    log_message(f'[DISCOVER-TCP] {tip}:{disc_port} UID={uid} odpoveda ✅')
                            except Exception:
                                pass
                        if discovered_slaves:
                            discovered_port = f"tcp:{tip}:{disc_port}"
                            try:
                                conn_save = get_db_connection(); cur_save = conn_save.cursor()
                                cur_save.execute("DELETE FROM system_settings WHERE key = 'smartlogger_ip'")
                                cur_save.execute("INSERT INTO system_settings (key, value) VALUES ('smartlogger_ip', ?)", (tip,))
                                conn_save.commit(); conn_save.close()
                            except Exception: pass
                            log_message(f'[DISCOVER-TCP] SmartLogger najdeny na {tip}:{disc_port}, Unit IDs: {discovered_slaves}')
                            break
                    if not conn_type:
                        pass  # klasicky RS485 flow nizsie

                # 1) Zisti port: najprv z DB, potom auto-detect
                known_port = None
                try:
                    conn_check = get_db_connection()
                    cursor_check = conn_check.cursor()
                    cursor_check.execute("SELECT value FROM system_settings WHERE key = 'rs485_active_port'")
                    row_check = cursor_check.fetchone()
                    conn_check.close()
                    if row_check and row_check[0] and os.path.exists(row_check[0]):
                        known_port = row_check[0]
                except: pass

                if not known_port:
                    log_message('[DISCOVER] Port nenajdeny v DB - spustam auto-detect...')
                    known_port = _auto_detect_rs485_port()
                    log_message(f'[DISCOVER] Auto-detect vysledok: {known_port}')

                if discovered_slaves or is_tcp_cat:
                    # TCP najlo zariadenia alebo je to SmartLogger kategoria - preskoc RS485 scan
                    if is_tcp_cat and not discovered_slaves:
                        result = {
                            "status": "error",
                            "slaves": [],
                            "discovered_count": 0,
                            "message": "SmartLogger neodpoveda na " + (disc_ip or "zadanej IP") + ". Overte IP, port 205 a Modbus TCP Enable."
                        }
                        try:
                            for _retry in range(3):
                                try:
                                    requests.post(CLOUD_SERVER_URL + "/api/cm5/result",
                                        json={"serial": serial_num, "command_id": command_id, "result": result},
                                        headers=_cloud_headers(), timeout=15, verify=_cloud_verify())
                                    break
                                except Exception:
                                    if _retry < 2:
                                        time.sleep(3)
                            log_message(f"[CLOUD SYNC] Vysledok odoslany: {result.get('status')}")
                            try:
                                led.set_state("app")  # zelena = odoslanie vysledku do appky
                            except Exception:
                                pass
                        except Exception as e:
                            log_message(f"[CLOUD SYNC] Chyba pri odosielani vysledku: {e}")
                        bg_service.paused = False
                        return

                # 2) Zostav zoznam portov na skenovanie
                if known_port and os.path.exists(known_port):
                    all_ports = [known_port]
                    log_message(f'[DISCOVER] Pouzivam port: {known_port}')
                else:
                    all_ports = sorted(glob_mod.glob('/dev/ttyAMA*') + glob_mod.glob('/dev/serial*') + glob_mod.glob('/dev/ttyUSB*'))
                    log_message(f'[DISCOVER] Skusam vsetky porty: {all_ports}')

                # 3) Skenuj: brand-specific register + register 0 (univerzalny fallback)
                registers_to_try = [test_reg, 0] if test_reg != 0 else [0]
                for port in all_ports:
                    if not os.path.exists(port):
                        continue
                    for reg in registers_to_try:
                        for baud in [test_baud, 9600]:
                            for parity_flag in [serial.PARITY_NONE, serial.PARITY_EVEN]:
                                par_name = 'EVEN' if parity_flag == serial.PARITY_EVEN else 'NONE'
                                try:
                                    ser = serial.Serial(port=port, baudrate=baud, parity=parity_flag, timeout=0.5)
                                    port_found = []
                                    for sid in range(1, 33):
                                        try:
                                            frame = bytes([sid, 3, (reg >> 8) & 0xFF, reg & 0xFF, 0, 1])
                                            frame += _modbus_crc(frame)
                                            ser.reset_input_buffer()
                                            ser.write(frame)
                                            ser.flush()
                                            resp = ser.read(10)
                                            if resp and len(resp) >= 3:
                                                port_found.append(sid)
                                                log_message(f'[DISCOVER] ✅ {port} baud={baud} par={par_name} ID={sid} reg={reg} resp={resp.hex()}')
                                        except Exception:
                                            pass
                                    ser.close()
                                    if port_found:
                                        discovered_slaves = port_found
                                        discovered_port = port
                                        log_message(f'[DISCOVER] NAYDENE na {port}: {discovered_slaves}')
                                        log_message(f'[DISCOVER] Znacka: {znacka} | Register: {reg} | Baud: {baud}')
                                        log_message(f'[DISCOVER] Cloud kod: brand_id={brand_id} cat={cat_id} model={model_id}')
                                        break
                                except Exception as e:
                                    log_message(f'[DISCOVER] {port} baud={baud} par={par_name} reg={reg}: {e}')
                        if discovered_slaves:
                            break
                    if discovered_slaves:
                        break

                bg_service.paused = False
                winning_parity = "N"
                if discovered_slaves:
                    conn = get_db_connection()
                    cursor = conn.cursor()
                    cursor.execute("DELETE FROM system_settings WHERE key = 'rs485_active_port'")
                    cursor.execute("INSERT INTO system_settings (key, value) VALUES ('rs485_active_port', ?)", (discovered_port,))
                    cursor.execute("DELETE FROM system_settings WHERE key = 'rs485_parity'")
                    cursor.execute("INSERT INTO system_settings (key, value) VALUES ('rs485_parity', ?)", (winning_parity,))
                    mac_suffix = SystemService.get_mac_suffix()
                    for sid in discovered_slaves:
                        local_sn = f"SN-CM5-{mac_suffix}-{sid}"
                        name = f"Striedac {DEVICE_DB.get(brand_id, {}).get('znacka', 'Unknown')} (ID {sid})"
                        cursor.execute(
                            "INSERT OR REPLACE INTO devices (serial_number, name, password, brand_id, category_id, model_id, slave_id) VALUES (?, ?, 'pass', ?, ?, ?, ?)",
                            (local_sn, name, brand_id, cat_id, model_id, sid))
                    # is_claimed sa nemeni — setup dokonci az setup_complete / claim.
                    conn.commit()
                    conn.close()
                if discovered_slaves:
                    led.anim_ok()
                else:
                    led.anim_fault()
                result = {
                    "status": "success" if discovered_slaves else "error",
                    "slaves": discovered_slaves,
                    "discovered_count": len(discovered_slaves),
                    "port": discovered_port if discovered_port else "unknown",
                    "message": f"Najdene: {discovered_slaves}" if discovered_slaves else "Zbernica neodpoveda"
                }

            elif action == "wifi_connect":
                led.anim_connecting()
                ssid = config.get("ssid", "")
                password = config.get("password", "")
                if ssid and ssid != "ACTIVE_CURRENT_WIFI":
                    result = SystemService.connect_wifi(ssid, password)
                else:
                    result = {"status": "success", "message": "WiFi preskocene"}

            elif action == "save_smartlogger":
                # Ulozi SmartLogger nastavenie do lokalnej DB (z setup wizardu)
                ip = config.get("ip", "")
                port = int(config.get("port", 205) or 205)
                slave_id = int(config.get("slave_id", 205) or 205)
                mode = config.get("mode", "tcp")
                if ip:
                    conn = get_db_connection()
                    cursor = conn.cursor()
                    for k, v in [("smartlogger_ip", ip), ("smartlogger_port", str(port)),
                                 ("smartlogger_slave_id", str(slave_id)), ("smartlogger_mode", mode)]:
                        cursor.execute("DELETE FROM system_settings WHERE key = ?", (k,))
                        cursor.execute("INSERT INTO system_settings (key, value) VALUES (?, ?)", (k, v))
                    conn.commit()
                    conn.close()
                    # Dolezite: zapis aj do devices — citanie/zapis berie prednostne
                    # devices.smartlogger_ip, inak by setup IP ignoroval.
                    try:
                        db_execute("UPDATE devices SET smartlogger_ip = ?, smartlogger_port = ?", (ip, port))
                    except Exception:
                        pass
                    # Stare TCP spojenie bolo na inu adresu — zavri ho, nech sa otvori nanovo
                    try:
                        for _k, _c in list(bg_service.tcp_connections.items()):
                            if _c.get('ip') != ip:
                                try: _c.get('sock').close()
                                except Exception: pass
                                bg_service.tcp_connections.pop(_k, None)
                    except Exception:
                        pass
                    log_message(f"[CLOUD] SmartLogger ulozeny: {ip}:{port} slave={slave_id} mode={mode}")
                    result = {"status": "success", "message": f"SmartLogger {ip}:{port} ulozeny"}
                else:
                    result = {"status": "error", "message": "Chyba IP"}

            elif action == "register_cm5":
                # Registracia CM5 zariadenia - ulozi serial, povoli claimed, vrati info
                mac_suffix = SystemService.get_mac_suffix()
                local_sn = f"SN-CM5-{mac_suffix}"
                name = config.get("name", "") or "CM5 Controler"
                conn = get_db_connection()
                cursor = conn.cursor()
                cursor.execute("DELETE FROM system_settings WHERE key = 'device_name'")
                cursor.execute("INSERT INTO system_settings (key, value) VALUES ('device_name', ?)", (name,))
                cursor.execute("DELETE FROM system_settings WHERE key = 'cm5_registered'")
                cursor.execute("INSERT INTO system_settings (key, value) VALUES ('cm5_registered', '1')")
                conn.commit()
                conn.close()
                log_message(f"[CLOUD] CM5 zaregistrovany: {local_sn}")
                result = {"status": "success", "serial_number": local_sn, "message": f"CM5 {local_sn}"}

            elif action == "set_name":
                new_name = config.get("name", "")
                if new_name:
                    conn = get_db_connection()
                    cursor = conn.cursor()
                    cursor.execute("DELETE FROM system_settings WHERE key = 'device_name'")
                    cursor.execute("INSERT INTO system_settings (key, value) VALUES ('device_name', ?)", (new_name,))
                    conn.commit()
                    conn.close()
                    log_message(f"[CLOUD] Nazov zariadenia zmeneny na: {new_name}")
                    result = {"status": "success", "message": f"Nazov: {new_name}"}

            elif action == "update_settings":
                # Aktualizuj nastavenia (min/max power, SOC, mode)
                conn = get_db_connection()
                cursor = conn.cursor()
                for key in ['min_power_w', 'max_power_w', 'min_soc_pct', 'max_soc_pct', 'auto_mode', 'night_sleep']:
                    if key in config:
                        cursor.execute("DELETE FROM system_settings WHERE key = ?", (key,))
                        cursor.execute("INSERT INTO system_settings (key, value) VALUES (?, ?)", (key, str(config[key])))
                conn.commit()
                conn.close()
                log_message(f"[CLOUD] Nastavenia aktualizovane: {list(config.keys())}")
                result = {"status": "success", "message": "Nastavenia ulozene"}

            elif action == "set_led":
                # SVETLO Z APPKY: čistá biela (baterka) alebo farba na SK6812 RGBW páse
                try:
                    res = apply_led_command(config)
                    result = {"status": "success", "cmd_key": str(config.get("cmd_key", "")),
                              "message": f"Svetlo: {res.get('mode')} ({res.get('brightness')} %)",
                              **res}
                except Exception as e_led:
                    result = {"status": "error", "message": str(e_led)[:200]}

            elif action in ("set_model", "set_mode", "set_settings"):
                # ZMENA MODELU / REZIMU Z APPKY: appka to ulozi do cloud DB a posle sem,
                # box to musi vykonat HNEĎ (inak sa zmena nikdy neprejavi).
                try:
                    _mapped = {"set_model": "SET_MODEL", "set_mode": "SET_OVERRIDE",
                               "set_settings": "SET_SETTINGS"}[action]
                    _params = dict(config or {})
                    if action == "set_mode" and "value" not in _params:
                        _params["value"] = str(config.get("mode") or "AUTO")
                    result = execute_mqtt_action(_mapped, _params)
                    log_message(f"[CLOUD SYNC] {action} -> {result.get('message', result)}")
                except Exception as e_act:
                    result = {"status": "error", "message": str(e_act)[:200]}

            elif action == "deploy_files":
                # ADMIN DEPLOY HW SUBOROV: stiahne balik z cloudu, zapise subory, restart app.py
                try:
                    import shutil, zipfile, io as _io
                    r_files = requests.get(CLOUD_SERVER_URL + "/api/cm5/hw-files",
                                           params={"serial": serial_num}, headers=_cloud_headers(), timeout=20, verify=_cloud_verify())
                    data_files = r_files.json()
                    if data_files.get("status") != "success" or not data_files.get("files"):
                        result = {"status": "error", "message": "Balík súborov sa nepodarilo stiahnuť"}
                    else:
                        hw_dir = os.path.dirname(os.path.abspath(__file__))
                        backup_dir = os.path.join(hw_dir, "hw_backup")
                        os.makedirs(backup_dir, exist_ok=True)
                        applied = []
                        for fname, content in data_files["files"].items():
                            fname = str(fname).replace("..", "").replace(chr(92), "").lstrip("/")
                            if not fname:
                                continue
                            target = os.path.join(hw_dir, fname)
                            # zaloha povodneho suboru
                            if os.path.exists(target):
                                bdir = os.path.join(backup_dir, time.strftime("%Y%m%d_%H%M%S"))
                                os.makedirs(bdir, exist_ok=True)
                                shutil.copy2(target, os.path.join(bdir, os.path.basename(fname)))
                            with open(target, "w", encoding="utf-8") as f:
                                f.write(content)
                            applied.append(fname)
                        log_message(f"[HW DEPLOY] Zapisanych {len(applied)} suborov: {applied}")
                        result = {"status": "success", "applied": applied}
                        # restart appky (deploy sa prejavi po reboote sluzby)
                        def _delayed_restart():
                            time.sleep(2)
                            log_message("[HW DEPLOY] Restart app.py po deploji...")
                            os._exit(0)
                        threading.Thread(target=_delayed_restart, daemon=True).start()
                except Exception as e_df:
                    result = {"status": "error", "message": str(e_df)[:200]}

            elif action == "reset_db":
                # RESET: vycistenie lokalnej databazy (cloud riadok je uz zmazany adminom)
                try:
                    wiped = []
                    # 'devices' MUSI byt v zozname — bez toho ostalo zariadenie
                    # v lokalnej DB CM5 aj po zmazani v cloud DB.
                    for _t in ["telemetry", "devices", "ai_profiles", "ai_learning_state", "ai_energy_plan",
                               "ai_decision_logs", "ai_custom_rules", "okte_prices_cache",
                               "third_party_devices", "notifications", "system_notifications"]:
                        try:
                            db_execute("DELETE FROM " + _t)
                            wiped.append(_t)
                        except Exception:
                            pass
                    # Zariadenie sa vrati do setup rezimu (caka na novy setup)
                    try:
                        db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('is_claimed', '0')")
                        wiped.append("is_claimed=0")
                    except Exception:
                        pass
                    try:
                        db_execute("VACUUM")
                    except Exception:
                        pass
                    result = {
                        "status": "success",
                        "message": "Databaza zariadenia vycistena (" + str(len(wiped)) + " tabuliek)",
                        "cmd_key": str(config.get("cmd_key", "")),
                    }
                    # Staré kontakty v pamäti by inak po vyčistení svietili ako
                    # červená chyba komunikácie. Po resete čakáme na nový setup.
                    try:
                        getattr(bg_service, 'read_verified', {}).clear()
                        getattr(bg_service, 'tcp_connections', {}).clear()
                        getattr(bg_service, 'live_data', {}).clear()
                        getattr(bg_service, 'active_errors', {}).clear()
                    except Exception:
                        pass
                    try:
                        led.set_state("no_data", "Lokálna DB vyčistená — čakám na nový setup", force=True)
                    except Exception:
                        pass
                    log_message("[RESET] Lokalna DB vycistena: " + ", ".join(wiped))
                except Exception as e_rst:
                    result = {"status": "error", "message": str(e_rst)[:200]}

            elif action == "net_check":
                # OVERENIE KONFIGURACIE PO TESTE - realny stav Wi-Fi / internetu / LAN na SmartLogger
                try:
                    # medzikrok na zariadení: ružová 2× blik = beží overenie konfigurácie
                    led.set_state("test", "Overenie konfigurácie")
                except Exception:
                    pass
                try:
                    net_type = str(config.get('net_type', 'eth') or 'eth')
                    wanted_ssid = str(config.get('ssid', '') or '')
                    try:
                        wifi_ok = bool(SystemService.check_wifi_configured())
                    except Exception:
                        wifi_ok = False
                    try:
                        inet_ok = bool(SystemService.test_internet_connection())
                    except Exception:
                        inet_ok = False
                    sl_ip = ''
                    try:
                        rows_ne = db_execute("SELECT smartlogger_ip FROM devices WHERE smartlogger_ip IS NOT NULL AND smartlogger_ip <> '' LIMIT 1")
                        if rows_ne:
                            sl_ip = str(rows_ne[0].get('smartlogger_ip') or '')
                    except Exception:
                        sl_ip = ''
                    lan_ok = False
                    if sl_ip:
                        try:
                            import socket as _sock_ne
                            with _sock_ne.socket(_sock_ne.AF_INET, _sock_ne.SOCK_STREAM) as _s_ne:
                                _s_ne.settimeout(3)
                                _s_ne.connect((sl_ip, 502))
                                lan_ok = True
                        except Exception:
                            lan_ok = False
                    parts = []
                    parts.append('internet: ' + ('OK' if inet_ok else 'NIE'))
                    parts.append('Wi-Fi: ' + (('pripojena' + ((' (' + wanted_ssid + ')') if wanted_ssid else '')) if wifi_ok else 'nepripojena'))
                    parts.append('SmartLogger ' + (sl_ip or '(IP neznama)') + ': ' + ('dostupny' if lan_ok else 'nedostupny'))
                    ok_net = inet_ok and (wifi_ok or lan_ok)
                    result = {
                        "status": "success" if ok_net else "error",
                        "message": ', '.join(parts),
                        "net_type": net_type,
                        "wifi": wifi_ok,
                        "internet": inet_ok,
                        "smartlogger": lan_ok,
                        "smartlogger_ip": sl_ip,
                        "cmd_key": str(config.get('cmd_key', ''))
                    }
                    log_message("[NET CHECK] " + net_type + ": " + str(result.get('message')))
                except Exception as e_nc:
                    result = {"status": "error", "message": str(e_nc)[:200]}

            elif action == "update":
                # AKTUALIZACIA KODU Z CM5 (tlacidlo v adminovi) — stiahne najnovsi kod
                # z GitHubu cez update_now.sh; DB a venv ostavaju, stary kod sa zalohuje.
                try:
                    _up_script = os.path.join(os.path.dirname(os.path.abspath(__file__)), "update_now.sh")
                    if not os.path.exists(_up_script):
                        result = {"status": "error", "message": "update_now.sh na zariadeni chyba"}
                    else:
                        # spusti az po odoslani vysledku, aby cloud dostal potvrdenie
                        subprocess.Popen(
                            ["bash", "-c", "sleep 5; exec bash " + _up_script + " >> /tmp/elvo_update_now.log 2>&1"],
                            start_new_session=True,
                        )
                        result = {"status": "success", "message": "Aktualizacia spustena - CM5 sa restartuje (log: /tmp/elvo_update_now.log)"}
                        log_message("[UPDATE] Spusteny update_now.sh")
                except Exception as e_up:
                    result = {"status": "error", "message": str(e_up)[:200]}

            elif action == "set_power":
                # MANUÁLNY ZÁPIS VÝKONU cez web (skúška 2 bez kábla / ovládanie z dashboardu)
                # Prijme pct (0-100), zapíše na SmartLogger (40428, FC16, gain 10) cez LAN
                try:
                    from serial_config_service import execute_test_power
                    try:
                        # medzikrok na zariadení: ružová 2× blik = beží skúška 2 / overenie
                        led.set_state("test", "Skúška 2 / overenie výkonu")
                    except Exception:
                        pass
                    pct = float(config.get('pct', 0))
                    sl_ip = _valid_ip(config.get('ip', ''))
                    sl_port = int(config.get('port', 502) or 502)
                    sl_unit = int(config.get('unit_id', 0) or 0)
                    # IP/port/unit z DB ak neprišli v príkaze (prednostne riadok s vyplnenou IP)
                    if not sl_ip:
                        rows = db_execute("SELECT smartlogger_ip, smartlogger_port, modbus_slave_id FROM devices WHERE smartlogger_ip IS NOT NULL AND smartlogger_ip != '' LIMIT 1")
                        if not rows:
                            rows = db_execute("SELECT smartlogger_ip, smartlogger_port, modbus_slave_id FROM devices LIMIT 1")
                        if rows:
                            sl_ip = str(rows[0].get('smartlogger_ip') or '')
                            sl_port = int(rows[0].get('smartlogger_port') or 502)
                            sl_unit = int(rows[0].get('modbus_slave_id') or 0)
                    sl_ip = _valid_ip(sl_ip)
                    if not sl_ip:
                        result = {"status": "error", "message": "SmartLogger IP nie je nastavená (urob setup)"}
                    else:
                        res = execute_test_power(sl_ip, sl_port, sl_unit, pct)
                        log_message(f"[WEB POWER] Zapis {pct}% -> {sl_ip}:{sl_port}: {res}")
                        if res.get('ok'):
                            result = {"status": "success", "message": f"Výkon nastavený na {pct}%",
                                      "readback_pct": res.get('readback_pct'), "original_pct": res.get('original_pct'),
                                      "cmd_key": str(config.get('cmd_key', ''))}
                        else:
                            result = {"status": "error", "message": res.get('error', 'Zápis zlyhal'),
                                      "cmd_key": str(config.get('cmd_key', ''))}
                except Exception as e_sp:
                    result = {"status": "error", "message": str(e_sp)[:200]}

            elif action == "restore_power":
                # NÁVRAT PÔVODNEJ HODNOTY po teste (iba na výslovné potvrdenie používateľa v UI)
                #_pct prišiel z cloudu (pôvodná hodnota uložená pred testom)
                try:
                    from serial_config_service import execute_test_power
                    try:
                        # medzikrok na zariadení: ružová 2× blik = overenie / návrat hodnoty
                        led.set_state("test", "Overenie / návrat výkonu")
                    except Exception:
                        pass
                    pct = float(config.get('pct', 0))
                    sl_ip = _valid_ip(config.get('ip', ''))
                    sl_port = int(config.get('port', 502) or 502)
                    sl_unit = int(config.get('unit_id', 0) or 0)
                    if not sl_ip:
                        rows = db_execute("SELECT smartlogger_ip, smartlogger_port, modbus_slave_id FROM devices WHERE smartlogger_ip IS NOT NULL AND smartlogger_ip != '' LIMIT 1")
                        if not rows:
                            rows = db_execute("SELECT smartlogger_ip, smartlogger_port, modbus_slave_id FROM devices LIMIT 1")
                        if rows:
                            sl_ip = str(rows[0].get('smartlogger_ip') or '')
                            sl_port = int(rows[0].get('smartlogger_port') or 502)
                            sl_unit = int(rows[0].get('modbus_slave_id') or 0)
                    sl_ip = _valid_ip(sl_ip)
                    if not sl_ip:
                        result = {"status": "error", "message": "SmartLogger IP nie je nastavená"}
                    else:
                        res = execute_test_power(sl_ip, sl_port, sl_unit, pct)
                        log_message(f"[RESTORE POWER] Navrat {pct}% -> {sl_ip}:{sl_port}: {res}")
                        if res.get('ok'):
                            result = {"status": "success", "message": f"Pôvodná hodnota {pct}% obnovená",
                                      "readback_pct": res.get('readback_pct'),
                                      "cmd_key": str(config.get('cmd_key', ''))}
                        else:
                            result = {"status": "error", "message": res.get('error', 'Návrat zlyhal'),
                                      "cmd_key": str(config.get('cmd_key', ''))}
                except Exception as e_rp:
                    result = {"status": "error", "message": str(e_rp)[:200]}

            # ── SIGNALIZÁCIA VÝSLEDKU NA 3 LED ────────────────────────
            # úspech = zelená OK, chyba (neodpovedal / nevykonal) = červeno-oranžová 5×
            try:
                if str(result.get("status", "")).lower() == "success":
                    led.flash_ok()
                else:
                    led.signal_error("cmd_error", hold_seconds=20)
                    log_message(f"[LED] CHYBA príkazu -> červená signalizácia: {result.get('message', '')}")
            except Exception:
                pass

            try:
                for _retry in range(3):
                    try:
                        requests.post(CLOUD_SERVER_URL + "/api/cm5/result",
                            json={"serial": serial_num, "command_id": command_id, "result": result},
                            headers=_cloud_headers(), timeout=15, verify=_cloud_verify())
                        break
                    except Exception:
                        if _retry < 2:
                            time.sleep(3)
                log_message(f"[CLOUD SYNC] Vysledok odoslany: {result.get('status')}")
                try:
                    led.set_state("app")  # zelena = odoslanie vysledku do appky
                except Exception:
                    pass
            except Exception as e:
                log_message(f"[CLOUD SYNC] Chyba pri odosielani vysledku: {e}")

        except requests.exceptions.ConnectionError:
            pass
        except Exception as e:
            log_message(f"[CLOUD SYNC] Chyba: {e}")

# ─── LED SERVICE START ────────────────────────────────
led = LedService()
# Komunikacia so SmartLoggerom -> kratke modre prebliknutie LED (vizuálna odozva).
# solar_service bezi v tomto procese, takze sem pripojime priamo LED sluzbu.
try:
    import solar_service as _solar_led_module
    _solar_led_module.BUS_LED_HOOK = led.flash_bus
    log_message("[LED] Modre prebliknutie pri komunikacii so SmartLoggerom: zapnute")
except Exception as _e_bus_led:
    log_message(f"[LED] Modre prebliknutie sa nepodarilo zapnut: {_e_bus_led}")
# Nastavenie z appky: informacne blikanie (modra = SmartLogger, zelena = app/DB) zap/vyp
try:
    _led_info_rows = db_execute("SELECT value FROM system_settings WHERE key = 'led_info_enabled'")
    # Dolezite: informacne blikanie je DEFAULTNE VYPNUTE — LED ma ticho svietit
    # zelenou (stav OK), nie blikat pri kazdej komunikacii. Zapnut sa da v appke.
    led.set_info_enabled(bool(_led_info_rows and str(_led_info_rows[0]['value']) == '1'))
except Exception:
    pass
try:
    _led_br_rows = db_execute("SELECT value FROM system_settings WHERE key = 'led_brightness'")
    if _led_br_rows and str(_led_br_rows[0]['value']).strip() != '':
        led.set_brightness(int(float(_led_br_rows[0]['value'])))
        log_message(f"[LED] Obnovený jas LED pásku: {led.status().get('brightness')} %")
except Exception:
    pass
led.anim_boot()  # cervena - system sa spusta

# Smart meter init
smart_meter = get_smart_meter_service(bg_service)

# =============================================================================
# SVETLO — SK6812 RGBW pásek (3 pásky za sebou, DATA = GPIO 27)
# =============================================================================
def apply_led_command(cfg: dict) -> dict:
    """Jednotné ovládanie svetla pre lokálne API aj príkazy z appky (cloud)."""
    mode = str(cfg.get("mode", "off")).strip().lower()
    # Vypinac informacnej LED v nastaveniach (modra = SmartLogger, zelena = app/DB)
    if mode in ("info_on", "info_off"):
        enabled = (mode == "info_on")
        led.set_info_enabled(enabled)
        try:
            db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('led_info_enabled', ?)",
                       ('1' if enabled else '0',))
        except Exception:
            pass
        return led.status()
    try:
        brightness = int(float(cfg.get("brightness", 100)))
    except (TypeError, ValueError):
        brightness = 100
    brightness = max(0, min(100, brightness))

    # Jas LED pásku (zmena svietivosti bez zmeny farby/stavu) — drží sa v DB
    if mode in ("brightness", "bright", "jas"):
        led.set_brightness(brightness)
        try:
            db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('led_brightness', ?)",
                       (str(brightness),))
        except Exception:
            pass
        log_message(f"[LED] Jas LED pásku nastavený na {brightness} %")
        return led.status()

    if mode in ("on", "led_on", "status", "zap"):
        # Zapnutý LED pásek = späť do normálneho stavu (zelená OK), jas ostáva
        led.off()
        led.set_brightness(brightness)
        try:
            db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('led_brightness', ?)",
                       (str(brightness),))
        except Exception:
            pass
        led.set_state("ok", force=True)
        log_message(f"[LED] LED pásek zapnutý (jas {brightness} %)")
        return led.status()
    if mode in ("", "off", "vyp", "0", "false"):
        led.off()
        return led.status()
    if mode == "flashlight":
        return led.flashlight(True, brightness=brightness)
    if mode == "white":
        return led.set_manual("white", brightness=brightness)
    return led.set_manual(
        "color", brightness=brightness,
        r=cfg.get("r", 0), g=cfg.get("g", 0), b=cfg.get("b", 0), w=cfg.get("w", 0),
    )


@app.get("/api/led/status")
def api_led_status():
    """Stav svetla: stav, farba, význam, jas, driver, počet LED."""
    return {"status": "success", "led": led.status()}


@app.get("/api/led/legend")
def api_led_legend():
    """Slovník svietenia — čo ktorá farba/vzor znamená (pre appku a diagnostiku)."""
    return {"status": "success", "legend": led.legend()}


@app.post("/api/led")
def api_led_set(data: LedRequest):
    """Manuálne svetlo: baterka (čistá biela), farba alebo vypnutie.
    mode=flashlight|white|color|off, brightness=0-100, r/g/b/w=0-255."""
    try:
        st = apply_led_command(data.model_dump())
        log_message(f"[LED] Svetlo: mode={st.get('mode')} jas={st.get('brightness')}%")
        return {"status": "success", "led": st}
    except Exception as e:
        return {"status": "error", "message": str(e)}


# ─── AUTOMATICKÉ PREHĽADANIE VŠETKÝCH PORTOV PO ŠTARTE ────────────────
def _startup_auto_discovery_loop():
    """Automaticky preskenuje a nájde všetky pripojené RS485 porty a sieťové zariadenia po štarte CM5."""
    time.sleep(3)
    # RESPEKT SETUP: ak je connection_type TCP/LAN, RS485 sken je zbytocny (nie je co hladat)
    _conn_type = ''
    try:
        # connection_type uklada SETUP do tabulky devices (nie system_settings)
        _rows = db_execute("SELECT connection_type FROM devices WHERE connection_type IS NOT NULL AND connection_type != '' LIMIT 1")
        if _rows: _conn_type = str(_rows[0]['connection_type'] or '').lower()
    except Exception:
        try:
            _rows = db_execute("SELECT value FROM system_settings WHERE key = 'connection_type'")
            if _rows: _conn_type = str(_rows[0]['value'] or '').lower()
        except Exception: pass
    if 'tcp' in _conn_type or 'lan' in _conn_type:
        log_message(f"[STARTUP DISCOVERY] 🔌 Pripojenie: LAN (Modbus TCP) — RS485 sken preskočený")
    else:
        log_message("[STARTUP DISCOVERY] 🚀 Spúšťam automatické vyhľadanie všetkých portov...")
    try:
        if 'led' in globals():
            led.anim_scanning()
        
        # 1. Automatické vyhľadanie a overenie RS485 portu (iba pri RS485 pripojení)
        if 'tcp' in _conn_type or 'lan' in _conn_type:
            detected_port = None
        else:
            detected_port = _auto_detect_rs485_port()
            log_message(f"[STARTUP DISCOVERY] ✅ RS485 port detegovaný a pripravený: {detected_port}")
        
        # 2. Rýchly scan siete pre Modbus TCP a SmartLogger
        try:
            from network_scan import fast_network_scan
            net_devs = fast_network_scan(timeout=0.3)
            log_message(f"[STARTUP DISCOVERY] 📡 Sieťový sken: nájdených {len(net_devs)} aktívnych zariadení v sieti")
        except Exception:
            pass

        if 'led' in globals():
            led.anim_ok()
    except Exception as e:
        log_message(f"[STARTUP DISCOVERY] Chyba pri autodetekcii: {e}")

threading.Thread(target=_startup_auto_discovery_loop, daemon=True).start()


# 24-hodinovy auto-reset DB
def _daily_reset():
    """Po 24 hodinach vymaze DB a vrati sa do setup modu."""
    time.sleep(86400)  # 24 hodin
    log_message("[AUTO-RESET] 24h vypršalo - vymazavam DB...")
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("DELETE FROM devices")
        cursor.execute("DELETE FROM telemetry")
        cursor.execute("DELETE FROM users WHERE role = 'admin'")
        cursor.execute("DELETE FROM system_settings WHERE key = 'is_claimed'")
        cursor.execute("INSERT INTO system_settings (key, value) VALUES ('is_claimed', '0')")
        conn.commit()
        conn.close()
        log_message("[AUTO-RESET] DB vymazana - setup mod")
    except Exception as e:
        log_message(f"[AUTO-RESET] Chyba: {e}")

reset_thread = threading.Thread(target=_daily_reset, daemon=True)
reset_thread.start()
log_message("[AUTO-RESET] 24h timer spusteny")

# Cloud sync - 3s po starte, potom kazdych 5s
def _delayed_cloud_start():
    time.sleep(3)  # Kratke oneskorenie kym sa system ustali
    log_message("[STARTUP] Cloud sync spusteny (3s po boot)")
    led.anim_ok()  # Zelena - vsetko OK
    cloud_sync_loop()

cloud_thread = threading.Thread(target=_delayed_cloud_start, daemon=True)
cloud_thread.start()
log_message("[CLOUD SYNC] Background thread (3s delay, 5s poll)")

# ─── MERACÍ/RIADIACI CYKLUS (SmartLogger TCP + RS485) ─────────────────────
# start_loop() sa nikde nevolal, takže live_data ostávalo prázdne: karta v appke
# ukazovala "–", do cloudu nešla žiadna telemetria a graf ostal prázdny.
def _start_solar_loop():
    try:
        time.sleep(2)
        _iv = bg_service._poll_interval_s()
        log_message(f"[STARTUP] Merací cyklus spustený (čítanie zariadení každých {_iv} s)")
        bg_service.start_loop()
    except Exception as e:
        log_message(f"[STARTUP] Merací cyklus zlyhal: {e}")

threading.Thread(target=_start_solar_loop, daemon=True).start()

# ─── STAV SVETLA (3 LED) PODĽA REÁLNEHO STAVU SYSTÉMU ─────────────────────
UPDATE_STAGE_FILE = "/tmp/elvo_update_stage.json"
# Merací cyklus beží každých 30 s; 60 s tolerancia znamená, že červená
# (bus_error) sa rozsvieti až pri reálnom výpadku SmartLoggera, nie medzi pollmi.
LED_BUS_TIMEOUT_S = 60


def _read_update_stage():
    """Aktuálne štádium updatu — zapisuje ho update_service.py."""
    try:
        if not os.path.exists(UPDATE_STAGE_FILE):
            return None
        with open(UPDATE_STAGE_FILE, "r", encoding="utf-8") as f:
            info = json.load(f)
        if time.time() - float(info.get("at", 0)) > 300:
            return None
        stage = str(info.get("stage", "")).strip().lower()
        return stage if stage in ("check", "download", "install", "restart") else None
    except Exception:
        return None


def _count_devices():
    try:
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("SELECT COUNT(*) FROM devices")
        n = cursor.fetchone()[0]
        conn.close()
        return int(n or 0)
    except Exception:
        return 0


def resolve_led_state():
    """Prevod stavu systému na stav LED. Poradie v kóde = priorita."""
    if led.is_manual():
        return None
    stage = _read_update_stage()
    if stage:
        return "update_" + stage
    # Prázdna DB = zariadenie čaká na setup. Toto musí byť PRED kontrolou
    # zbernice: po vymazaní z DB už žiadna zbernica neexistuje, takže
    # nesmie svietiť červená "chyba komunikácie" (starý kontakt v pamäti).
    if _count_devices() == 0:
        return "no_data"
    errors = getattr(bg_service, "active_errors", {}) or {}
    if errors.get("INTERNET"):
        # Úspešný cloud sync za posledných 90 s je dôkaz, že internet funguje —
        # TCP test na 8.8.8.8 môže zlyhať pri routovaní cez LAN na SmartLogger.
        _cloud_ok = (time.time() - float(getattr(bg_service, "last_cloud_ok", 0) or 0)) < 90
        if not _cloud_ok:
            return "net_error"
    live = getattr(bg_service, "live_data", {}) or {}
    for dat in live.values():
        msg = str(dat.get("status_msg", "")).lower()
        if "fault" in msg or "poruch" in msg:
            return "inverter_fault"
    for dat in live.values():
        temp = dat.get("temp") or 0
        soc = dat.get("battery_soc") or 0
        if temp >= 65 or (0 < soc <= 10):
            return "warn"
    last_ok = 0.0
    try:
        verified = getattr(bg_service, "read_verified", {}) or {}
        if verified:
            last_ok = max(float(v) for v in verified.values())
        # Úspešný Modbus TCP kontakt (čítanie aj zápis) je tiež dôkaz živej zbernice.
        for _conn in (getattr(bg_service, "tcp_connections", {}) or {}).values():
            try:
                _v = float((_conn or {}).get('last_ok') or 0)
                if _v > last_ok:
                    last_ok = _v
            except Exception:
                continue
    except Exception:
        pass
    if last_ok and (time.time() - last_ok) > LED_BUS_TIMEOUT_S:
        return "bus_error"
    if not live and not last_ok:
        return "connecting"
    return "ok"


def _led_note(state):
    """Dôvod stavu LED — zapisuje sa do diagnostics/led.log, aby bolo vidieť PREČO."""
    try:
        if state == 'net_error':
            _e = getattr(bg_service, 'active_errors', {}) or {}
            _cs = str(getattr(bg_service, 'last_cloud_status', '') or '')
            _ls = ''
            try:
                _ls = 'naposledy cloud OK pred %d min' % int((time.time() - float(getattr(bg_service, 'last_cloud_ok', 0) or 0)) / 60)
            except Exception:
                _ls = ''
            return ('WiFi/internet: ' + str(_e.get('INTERNET') or 'cloud neodpovedá')
                    + (' | cloud: ' + _cs if _cs else '') + (' | ' + _ls if _ls else ''))
        if state == 'bus_error':
            return 'SmartLogger/Modbus neodpovedá (posledný kontakt > 60 s)'
        if state == 'inverter_fault':
            return 'striedač hlási poruchu (fault)'
        if state == 'warn':
            return 'vysoká teplota alebo nízke SOC'
        if state == 'no_data':
            return 'v DB ešte nie sú žiadne dáta'
    except Exception:
        pass
    return ''


def _led_state_monitor_loop():
    """Každé 3 s obnoví správny stav svetla (ak nesvieti manuálna baterka)."""
    time.sleep(6)
    while True:
        try:
            state = resolve_led_state()
            if state:
                _cur = ''
                try:
                    _cur = str((led.status() or {}).get('state') or '')
                except Exception:
                    _cur = ''
                # Dôvod posielame len pri zmene, aby log nezahlcoval každé 3 s
                led.set_state(state, _led_note(state) if _cur != state else "")
        except Exception:
            pass
        time.sleep(3)


threading.Thread(target=_led_state_monitor_loop, daemon=True).start()
log_message("[LED] Monitor stavu spustený — 3 LED (farba + vzor = stav systému)")

# Serial Config Service - cita JSON config z USB kabla (setup bez WiFi)
try:
    from serial_config_service import start_serial_config_service
    start_serial_config_service()
    log_message("[SERIAL-CONFIG] USB config service spusteny")
except Exception as _e:
    log_message(f"[SERIAL-CONFIG] Nepodarilo sa spustit: {_e}")

# =============================================================================
# MQTT MOST — telemetria a rozšírené príkazy pre mqtt_client.py
# Web tak cez MQTT vidí všetko, čo box vie, a vie mu poslať všetky príkazy
# (rovnaká logika ako lokálne API a cloud poll).
# =============================================================================
def collect_mqtt_telemetry() -> dict:
    """Kompletný stav boxu do retained správy stroje/<serial>/stav (JSON)."""
    from database import db_execute
    data = {
        "name": "",
        "override": "AUTO",
        "model": "",
        "night_sleep": False,
        "power_ac": 0.0,
        "battery_soc": 0.0,
        "temp": 0.0,
        "grid_freq": 0.0,
        "devices": [],
        "online": True,
    }
    try:
        rows = db_execute("SELECT value FROM system_settings WHERE key = 'device_name'")
        if rows:
            data["name"] = str(rows[0].get("value") or "")
    except Exception:
        pass
    try:
        data["override"] = str(getattr(bg_service, "manual_override", "AUTO") or "AUTO")
        data["model"] = str(getattr(bg_service, "active_model_id", "") or "")
        data["night_sleep"] = bool(getattr(bg_service, "night_sleep", False))
        live = getattr(bg_service, "live_data", {}) or {}
        total_power = 0.0
        socs, temps, freqs = [], [], []
        for sid, item in live.items():
            if not isinstance(item, dict):
                continue
            power = float(item.get("power_ac", 0) or 0)
            soc = float(item.get("battery_soc", 0) or 0)
            temp = float(item.get("temp", 0) or 0)
            freq = float(item.get("freq", 0) or 0)
            total_power += power
            if soc > 0:
                socs.append(soc)
            if temp > 0:
                temps.append(temp)
            if freq > 0:
                freqs.append(freq)
            data["devices"].append({
                "slave_id": sid,
                "power_ac": round(power, 1),
                "battery_soc": round(soc, 1),
                "temp": round(temp, 1),
                "status_msg": str(item.get("status_msg", ""))[:80],
            })
        data["power_ac"] = round(total_power, 1)
        data["battery_soc"] = round(sum(socs) / len(socs), 1) if socs else 0.0
        data["temp"] = round(sum(temps) / len(temps), 1) if temps else 0.0
        data["grid_freq"] = round(sum(freqs) / len(freqs), 1) if freqs else 0.0
    except Exception as e:
        data["telemetry_error"] = str(e)[:160]
    return data


def execute_mqtt_action(action: str, params: dict) -> dict:
    """Vykoná rozšírený príkaz z MQTT — tá istá logika ako lokálne API."""
    from database import db_execute
    action = str(action or "").strip().upper()
    params = params if isinstance(params, dict) else {}

    def _num(key, default=None):
        try:
            return float(params.get(key, default))
        except (TypeError, ValueError):
            return None

    if action == "SET_OVERRIDE":
        val = str(params.get("value", "")).strip().upper()
        if val not in ("ON", "OFF", "AUTO"):
            return {"status": "error", "message": "Neplatný režim (ON/OFF/AUTO)"}
        # Min/Max % posiela appka priamo v príkaze — Vyp tak zapíše aktuálne
        # minimum nastavené v appke (napr. 55 %), nie zastaranú hodnotu z telemetrie.
        _pmin = _num("min_power_pct")
        if _pmin is not None:
            bg_service.cloud_min_power_pct = max(0.0, min(100.0, _pmin))
            # Zapamataj si minimum — Vyp ho pouzije aj pri dalsom prikaze bez neho
            try:
                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_min_power_pct', ?)",
                           (str(bg_service.cloud_min_power_pct),))
            except Exception:
                pass
        _pmax = _num("max_power_pct")
        if _pmax is not None:
            bg_service.cloud_max_power_pct = max(0.0, min(100.0, _pmax))
        log_message(f"[CLOUD SYNC] set_mode {val}: min={'–' if _pmin is None else int(_pmin)}%, "
                    f"max={'–' if _pmax is None else int(_pmax)}% (v prikaze)")
        # VZDY posli pozadovany vykon na SmartLogger — aj ked sa rezim nezmenil.
        # Predtym sa zapis spustil len pri zmene stavu, takze opakovany Vyp
        # (DB uz mala OFF) menic vobec nevypol a appka dostala falošny success.
        try:
            led.flash_cmd(hold_seconds=3.0)  # modra: LED 1->3 pri odosielani Zap/Vyp
        except Exception:
            pass
        bg_service.last_power_write = None
        if not safe_apply_system_state(manual_override=val):
            return {"status": "error", "message": "Zápis režimu zlyhal"}
        # Ak zapis nespustila uz safe_apply_system_state (stav sa nezmenil), spust ho tu.
        if getattr(bg_service, 'last_power_write', None) is None:
            try:
                bg_service.process_control_commands()
            except Exception as e_pc:
                log_message(f"[CLOUD SYNC] process_control_commands zlyhal: {e_pc}")
        _w = getattr(bg_service, 'last_power_write', None) or {}
        if val in ("ON", "OFF"):
            if not _w:
                return {"status": "error",
                        "message": f"Režim {val} uložený, ale zápis na SmartLogger sa nespustil "
                                   f"(žiadne TCP zariadenie v DB)"}
            if not _w.get('ok'):
                return {"status": "error",
                        "message": f"Režim {val} uložený, ale SmartLogger zápis zlyhal: {_w.get('msg')}"}
        _extra = f" — SmartLogger {_w.get('msg')}" if _w.get('msg') else ""
        return {"status": "success", "message": f"Režim meniča: {val}{_extra}"}

    if action == "SET_MODEL":
        val = str(params.get("value", "")).strip().upper()
        if not val or len(val) > 32:
            return {"status": "error", "message": "Neplatný model"}
        # Rovnaká cesta ako lokálne /api/system/model
        bg_service.active_model_id = val
        # Ulož aj do DB — inak sa po reštarte vráti starý model
        try:
            db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('active_model', ?)", (val,))
        except Exception:
            pass
        try:
            db_execute("UPDATE devices SET active_model_id = ?", (val,))
        except Exception:
            pass
        try:
            bg_service.process_control_commands()
        except Exception:
            pass
        return {"status": "success", "message": f"Aktívny model: {val}"}

    if action == "SET_NIGHT_SLEEP":
        raw = params.get("value", False)
        enabled = raw if isinstance(raw, bool) else str(raw).strip().lower() in ("1", "true", "on", "yes", "ano", "zap")
        # safe_apply_system_state očakáva číslo (0/1)
        if not safe_apply_system_state(night_sleep=1 if enabled else 0):
            return {"status": "error", "message": "Zápis nočného spánku zlyhal"}
        return {"status": "success", "message": f"Nočný spánok: {'ZAP' if enabled else 'VYP'}"}

    if action == "SET_SETTINGS":
        allowed = ['min_power_w', 'max_power_w', 'min_soc_pct', 'max_soc_pct', 'auto_mode', 'night_sleep']
        saved = []
        conn = get_db_connection()
        cursor = conn.cursor()
        for key in allowed:
            if key not in params:
                continue
            cursor.execute("DELETE FROM system_settings WHERE key = ?", (key,))
            cursor.execute("INSERT INTO system_settings (key, value) VALUES (?, ?)", (key, str(params[key])[:64]))
            saved.append(key)
        conn.commit()
        conn.close()
        if not saved:
            return {"status": "error", "message": "Žiadne známe nastavenia"}
        if 'night_sleep' in saved:
            try:
                enabled = str(params['night_sleep']).strip().lower() in ("1", "true", "on", "yes", "ano", "zap")
                safe_apply_system_state(night_sleep=1 if enabled else 0)
            except Exception:
                pass
        return {"status": "success", "message": "Uložené: " + ", ".join(saved)}

    if action == "SET_NAME":
        name = str(params.get("value", "")).strip()
        if not name or len(name) > 80:
            return {"status": "error", "message": "Neplatný názov (1–80 znakov)"}
        conn = get_db_connection()
        cursor = conn.cursor()
        cursor.execute("DELETE FROM system_settings WHERE key = 'device_name'")
        cursor.execute("INSERT INTO system_settings (key, value) VALUES ('device_name', ?)", (name,))
        conn.commit()
        conn.close()
        log_message(f"[MQTT] Názov zariadenia zmenený na: {name}")
        return {"status": "success", "message": f"Názov: {name}"}

    if action == "SET_LED":
        res = apply_led_command(params)
        return {"status": "success",
                "message": f"Svetlo: {res.get('mode')} ({res.get('brightness')} %)",
                "led": res}

    if action == "SET_POWER":
        from serial_config_service import execute_test_power
        pct = _num("value", _num("pct", -1))
        if pct is None or pct < 0 or pct > 100:
            return {"status": "error", "message": "Výkon musí byť 0–100 %"}
        ip = str(params.get("ip", "") or "")
        try:
            port = int(params.get("port", 0) or 0)
            unit = int(params.get("unit_id", 0) or 0)
        except (TypeError, ValueError):
            port, unit = 0, 0
        if not ip:
            rows = db_execute("SELECT smartlogger_ip, smartlogger_port, modbus_slave_id FROM devices LIMIT 1")
            if rows:
                ip = str(rows[0].get("smartlogger_ip") or "")
                port = int(rows[0].get("smartlogger_port") or 0)
                unit = int(rows[0].get("modbus_slave_id") or 0)
        if not ip:
            return {"status": "error", "message": "SmartLogger IP nie je nastavená"}
        res = execute_test_power(ip, port or 502, unit, pct)
        log_message(f"[MQTT POWER] Zápis {pct}% -> {ip}:{port or 502}: {res}")
        if res.get("ok"):
            return {"status": "success", "message": f"Výkon nastavený na {pct}%",
                    "readback_pct": res.get("readback_pct"), "original_pct": res.get("original_pct")}
        return {"status": "error", "message": str(res.get("error", "Zápis zlyhal"))[:200]}

    if action == "RESTART_SERVICES":
        bg_service.paused = True
        time.sleep(0.5)
        if bg_service.ser and bg_service.ser.is_open:
            try:
                bg_service.ser.close()
            except Exception:
                pass
        bg_service.ser = None
        bg_service.paused = False
        return {"status": "success", "message": "Rozhrania reštartované"}

    if action == "CLEAR_LOGS":
        SYSTEM_LOGS.clear()
        bg_service.terminal_logs.clear()
        return {"status": "success", "message": "Logy vymazané"}

    if action == "REBOOT":
        threading.Thread(target=lambda: (time.sleep(2), os.system("sudo reboot")), daemon=True).start()
        return {"status": "success", "message": "Reštartujem CM5…"}

    return {"status": "error", "message": f"Neznámy príkaz: {action}"}


# =============================================================================
# MQTT KLIENT (Ovládač) — retained príkazy z cloudu + lokálna skúška káblom
# Ruka=web (Websupport) -> Mozog=Mosquitto (firemný server) -> toto vlákno na CM5
# Príkazy: stroje/<serial>/prikazy (retained) | Stav: stroje/<serial>/stav
# =============================================================================
try:
    import mqtt_client as _mqtt_client
    _mqtt_client.configure(
        log_fn=log_message,
        apply_state_fn=safe_apply_system_state,
        get_override_fn=lambda: getattr(bg_service, "manual_override", "AUTO"),
        led_service=led,
        command_fn=execute_mqtt_action,
        state_fn=collect_mqtt_telemetry,
    )
    _mqtt_client.start()
    log_message("[MQTT] MQTT klient spustený (počúva stroje/<serial>/prikazy)")
except Exception as _e_mqtt:
    _mqtt_client = None
    log_message(f"[MQTT] Nepodarilo sa spustiť MQTT klienta: {_e_mqtt}")


class MqttCommandRequest(BaseModel):
    command: str


class MqttConfigRequest(BaseModel):
    host: str = ""
    port: int = 0
    username: str = ""
    password: str = ""
    tls: bool = True


@app.get("/mqtt", response_class=HTMLResponse)
def serve_mqtt_page(request: Request):
    """Lokálna stránka pre SKÚŠKU KÁBLOM: isté príkazy ako z cloudu + diagnostika."""
    path_mqtt = os.path.join(BASE_DIR, "templates", "mqtt.html")
    if os.path.exists(path_mqtt):
        with open(path_mqtt, "r", encoding="utf-8") as f:
            return _local_page(request, f.read())
    return "<h3>Chyba: mqtt.html chýba v šablónach.</h3>"


@app.get("/api/mqtt/diagnostics")
def api_mqtt_diagnostics():
    """Diagnostika: pripojenie k brokeru, posledný príkaz a jeho zdroj (MQTT/LOCAL)."""
    if _mqtt_client is None:
        return {"status": "error", "enabled": False, "message": "MQTT klient nie je spustený (chýba paho-mqtt?)"}
    return _mqtt_client.get_diagnostics()


@app.post("/api/mqtt/command")
def api_mqtt_command(data: MqttCommandRequest):
    """LOKÁLNA SKÚŠKA KÁBLOM — ide cez TEN ISTÝ handler ako príkazy z cloudu.
    Podporované: STROJ_START / STROJ_STOP / STROJ_AUTO / STROJ_STATUS."""
    if _mqtt_client is None:
        return {"status": "error", "message": "MQTT klient nie je spustený"}
    return _mqtt_client.handle_local_command(data.command)


@app.get("/api/mqtt/config")
def api_mqtt_config_get():
    if _mqtt_client is None:
        return {"status": "error", "message": "MQTT klient nie je spustený"}
    host, port, username, password, tls = _mqtt_client.load_config()
    return {"status": "success", "host": host, "port": port, "username": username,
            "password_set": bool(password), "tls": tls, "serial": _mqtt_client.get_serial()}


@app.post("/api/mqtt/config")
def api_mqtt_config_set(data: MqttConfigRequest):
    """Uloží broker konfiguráciu (raz, káblom) a reštartuje MQTT klienta."""
    if _mqtt_client is None:
        return {"status": "error", "message": "MQTT klient nie je spustený (chýba paho-mqtt?)"}
    try:
        if not data.host.strip():
            return {"status": "error", "message": "Adresa brokera je povinná"}
        _mqtt_client.save_config(data.host.strip(), data.port or (8883 if data.tls else 1883),
                                 data.username.strip(), data.password, data.tls)
        _mqtt_client.restart()
        return {"status": "success", "message": "Konfigurácia uložená, MQTT klient reštartovaný",
                "diagnostics": _mqtt_client.get_diagnostics()}
    except Exception as e:
        return {"status": "error", "message": str(e)[:200]}



@app.get("/api/system/discover-direct")
def api_discover_direct():
    """Priamy discover - obide cloud sync, testuje RS485 lokálne."""
    import serial as ser_mod
    import glob as glob_mod
    target_port = "/dev/ttyAMA3"
    all_ports = glob_mod.glob('/dev/ttyAMA*') + glob_mod.glob('/dev/serial*') + glob_mod.glob('/dev/ttyUSB*')
    
    results = []
    for parity in [ser_mod.PARITY_NONE, ser_mod.PARITY_EVEN]:
        par_name = 'EVEN' if parity == ser_mod.PARITY_EVEN else 'NONE'
        try:
            s = ser_mod.Serial(port=target_port, baudrate=9600, parity=parity, timeout=1.0)
            found = []
            for sid in range(1, 33):
                # Test register 0 FC3 (co fungovalo v manualnom teste)
                frame = bytes([sid, 3, 0, 0, 0, 1])
                crc = 0xFFFF
                for b in frame:
                    crc ^= b
                    for _ in range(8):
                        crc = (crc >> 1) ^ 0xA001 if crc & 1 else crc >> 1
                frame += bytes([crc & 0xFF, (crc >> 8) & 0xFF])
                
                s.reset_input_buffer()
                s.write(frame)
                s.flush()
                resp = s.read(10)
                if resp:
                    found.append({"id": sid, "response": resp.hex(), "parity": par_name})
            s.close()
            results.append({"parity": par_name, "found": found})
        except Exception as e:
            results.append({"parity": par_name, "error": str(e)})
    
    return {"status": "success", "results": results}


@app.get("/api/smart-meter/config")
def api_smart_meter_config():
    return smart_meter.get_config()

@app.post("/api/smart-meter/config")
def api_smart_meter_config_post(data: dict):
    smart_meter.save_config(data)
    return {"status": "success"}

@app.get("/api/smart-meter/live")
def api_smart_meter_live():
    return smart_meter.get_live_data()

@app.post("/api/smart-meter/auto-detect")
def api_smart_meter_auto_detect():
    """Auto-detect smart meter na RS485 bus."""
    import glob as glob_mod
    try:
        from pymodbus.client import ModbusSerialClient
    except ImportError:
        return {"status": "error", "message": "pymodbus nie je dostupny"}
    
    all_ports = sorted(glob_mod.glob('/dev/ttyAMA*'))
    results = []
    
    # Známe Smart Meter slave IDs a registre
    meter_profiles = [
        {"name": "Landis+Gyr E360", "slave_id": 1, "regs": {"import_wh": 0, "import_w": 10, "export_w": 12}},
        {"name": "Kaifa MA309", "slave_id": 1, "regs": {"import_wh": 0, "import_w": 10, "export_w": 12}},
        {"name": "Iskraemeco MT175", "slave_id": 1, "regs": {"import_wh": 0, "import_w": 10, "export_w": 12}},
        {"name": "Generic Import/Export", "slave_id": 1, "regs": {"import_wh": 0, "export_w": 2}},
    ]
    
    for port in all_ports:
        if not os.path.exists(port):
            continue
        for baud in [9600, 19200]:
            try:
                client = ModbusSerialClient(port=port, baudrate=baud, parity='N', stopbits=1, bytesize=8, timeout=0.5)
                if not client.connect():
                    continue
                
                # Skus slave ID 1 (standardne pre smart meter)
                for profile in meter_profiles:
                    try:
                        # Test import Wh register
                        result = pm_call(client.read_holding_registers, unit=profile['slave_id'], address=profile['regs']['import_wh'], count=2, )
                        if not result.isError() and result.registers:
                            wh_val = (result.registers[0] << 16) | result.registers[1] if len(result.registers) >= 2 else result.registers[0]
                            if wh_val > 0:
                                results.append({
                                    "port": port, "baud": baud, "slave_id": profile['slave_id'],
                                    "name": profile['name'], "import_wh": wh_val,
                                    "registers": profile['regs']
                                })
                    except Exception:
                        pass
                
                client.close()
            except Exception:
                pass
    
    if results:
        return {"status": "success", "meters": results}
    return {"status": "error", "message": "Ziadne smart meter nenajdene na RS485"}


# =============================================================================
# MODBUS RTU SLAVE & SMARTLOGGER SYSTEM ENDPOINTY
# =============================================================================

@app.get("/api/system/modbus-rtu-status")
def get_modbus_rtu_status():
    """Vráti stav Modbus RTU Slave zbernice pre Huawei SmartLogger."""
    return {
        "status": "success",
        "protocol": "Modbus-RTU",
        "slave_id": 205,
        "baudrate": 9600,
        "databits": 8,
        "parity": "N",
        "stopbits": 1,
        "port": PORT,
        "is_active": True,
        "smartlogger_ready": True
    }

@app.get("/api/system/installation-type")
def get_installation_type():
    from database import db_execute
    rows = db_execute("SELECT value FROM system_settings WHERE key = 'installation_type'")
    inst_type = rows[0]['value'] if rows and rows[0]['value'] else "HOME"
    return {"status": "success", "installation_type": inst_type}

@app.post("/api/system/installation-type")
def set_installation_type(data: dict):
    from database import db_execute
    inst_type = data.get("installation_type", "HOME")
    allow_export = bool(data.get("allow_grid_export", False))
    db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('installation_type', ?)", (inst_type,))
    db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('allow_grid_export', ?)", ("1" if allow_export else "0",))
    return {"status": "success", "installation_type": inst_type, "allow_grid_export": allow_export}

@app.get("/api/devices/third-party")
def get_third_party_devices():
    from database import db_execute
    rows = db_execute("SELECT * FROM third_party_appliances")
    return {"status": "success", "devices": rows or []}

@app.post("/api/devices/third-party")
def add_third_party_device(data: dict):
    from database import db_execute
    name = data.get("name", "Nový spotrebič")
    category = data.get("category", "BOILER")
    protocol = data.get("protocol", "SHELLY_RELAY")
    ip_address = data.get("ip_address", "192.168.1.150")
    power_w = float(data.get("power_w", 2000.0))
    smart_trigger = data.get("smart_trigger", "NEGATIVE_AND_SURPLUS")
    
    rows = db_execute(
        "INSERT INTO third_party_appliances (name, category, protocol, ip_address, power_w, smart_trigger, is_enabled) VALUES (?, ?, ?, ?, ?, ?, 1) RETURNING id",
        (name, category, protocol, ip_address, power_w, smart_trigger)
    )
    dev_id = rows[0]['id'] if rows else 1
    
    # Pridanie notifikácie
    db_execute(
        "INSERT INTO system_notifications (title, message, tag, is_read) VALUES (?, ?, ?, 0)",
        (f"Pridaný spotrebič {name}", f"Zariadenie {name} ({category}) bolo úspešne pridané s IP {ip_address}.", "SHELLY")
    )
    return {"status": "success", "device_id": dev_id}

@app.post("/api/devices/third-party/{dev_id}/toggle")
def toggle_third_party_device(dev_id: int):
    from database import db_execute
    rows = db_execute("SELECT is_enabled FROM third_party_appliances WHERE id = ?", (dev_id,))
    if rows:
        new_state = 0 if rows[0]['is_enabled'] else 1
        db_execute("UPDATE third_party_appliances SET is_enabled = ? WHERE id = ?", (new_state, dev_id))
        return {"status": "success", "is_enabled": bool(new_state)}
    return {"status": "error", "message": "Zariadenie nenájdené"}

@app.get("/api/notifications")
def get_notifications():
    from database import db_execute
    rows = db_execute("SELECT * FROM system_notifications ORDER BY id DESC LIMIT 20")
    return {"status": "success", "notifications": rows or []}

@app.post("/api/notifications/read")
def mark_notifications_read(data: dict = None):
    from database import db_execute
    db_execute("UPDATE system_notifications SET is_read = 1")
    return {"status": "success"}


# =============================================================================
# DIAGNOSTIKA — krok za krokom, prečo sa zariadenie nepripája
# =============================================================================
@app.get("/api/system/diagnostics")
def api_system_diagnostics():
    """Vráti zoznam krokov so stavom, aby bolo vidieť, kde spojenie viazne."""
    steps = []

    def add(name, ok, detail, fix=""):
        steps.append({"step": name, "ok": bool(ok), "detail": detail, "fix": fix})

    dev = None
    try:
        conn = get_db_connection()
        cur = conn.cursor()
        cur.execute("SELECT id, name, serial_number, sub_type, smartlogger_ip, smartlogger_port,\n"
                    "       modbus_slave_id, last_seen, status FROM devices ORDER BY id LIMIT 1")
        row = cur.fetchone()
        if row:
            cols = [c[0] for c in cur.description]
            dev = dict(zip(cols, row))
        conn.close()
        if dev:
            add("Zariadenie v databáze", True,
                f"{dev.get('name') or 'Zariadenie'} (SN {dev.get('serial_number') or '—'}); stav: {dev.get('status') or 'neznámy'}")
        else:
            add("Zariadenie v databáze", False, "Lokálna databáza neobsahuje žiadne zariadenie",
                "Dokonči setup káblom (USB-C) a vyber model striedača.")
    except Exception as e:
        add("Zariadenie v databáze", False, f"Chyba databázy: {e}",
            "Reštartuj službu: sudo systemctl restart elvo")

    ip = str((dev or {}).get("smartlogger_ip") or "")
    try:
        conn = get_db_connection()
        cur = conn.cursor()
        cur.execute("SELECT value FROM system_settings WHERE key = 'smartlogger_ip'")
        row = cur.fetchone()
        conn.close()
        if not ip and row:
            ip = str(row[0] or "")
    except Exception:
        pass

    try:
        port = int((dev or {}).get("smartlogger_port") or 502)
    except Exception:
        port = 502
    try:
        slave = int((dev or {}).get("modbus_slave_id") or 1)
    except Exception:
        slave = 1

    # 2) Sieťová dostupnosť striedača / SmartLoggera
    if not ip:
        add("Sieť", False, "IP adresa SmartLoggera nie je nastavená",
            "V Nastaveniach zadaj IP striedača a ulož.")
    else:
        try:
            sock = socket.create_connection((ip, port), timeout=2)
            sock.close()
            add("Sieť", True, f"{ip}:{port} odpovedá")
        except Exception as e:
            add("Sieť", False, f"{ip}:{port} neodpovedá ({e})",
                "Skontroluj kábel, IP adresu a či je v SmartLoggeri zapnutý Modbus TCP.")

    # 3) Modbus čítanie (SOC z registra 40515)
    if ip:
        try:
            regs = _modbus_tcp_read(ip, port, slave, 40515, 1)
            if regs:
                add("Modbus", True, f"Čítanie OK — SOC {regs[0] / 10.0:.1f} %")
            else:
                add("Modbus", False, "Striedač nevrátil žiadne registre",
                    "Over slave ID / unit ID a register 40515 pre tvoj model.")
        except Exception as e:
            add("Modbus", False, f"Čítanie zlyhalo: {e}",
                "Over slave ID a mapu registrov pre daný model striedača.")

    # 4) Posledná telemetria v lokálnej DB
    if dev:
        try:
            last = dev.get("last_seen")
            add("Lokálna telemetria", bool(last),
                f"Posledné dáta: {last}" if last else "V DB nie je záznam o poslednom meraní",
                "" if last else "Spusti meranie alebo počkaj na najbližší cyklus.")
        except Exception as e:
            add("Lokálna telemetria", False, f"Chyba: {e}")

    # 5) Cloud
    try:
        r = requests.get(f"{CLOUD_SERVER_URL}/healthcheck", headers=_cloud_headers(), timeout=5, verify=_cloud_verify())
        add("Cloud", r.status_code == 200,
            f"{CLOUD_SERVER_URL} → HTTP {r.status_code}",
            "" if r.status_code == 200 else "Cloud neodpovedá — skontroluj internet a adresu servera.")
    except Exception as e:
        add("Cloud", False, f"Nedostupný: {e}", "Skontroluj internetové pripojenie (WiFi/LAN).")

    ok_count = sum(1 for s in steps if s["ok"])
    return {
        "status": "success",
        "ok": ok_count == len(steps),
        "summary": f"{ok_count}/{len(steps)} krokov v poriadku",
        "steps": steps,
        "timestamp": datetime.datetime.now().isoformat()
    }


if __name__ == "__main__":
    # Potvrdenie updatu: ak appka nabehla, updater už nemá robiť rollback.
    try:
        import update_service
        update_service.confirm_update()
    except Exception as _eu:
        print(f"[UPDATE] Potvrdenie updatu zlyhalo: {_eu}")
    uvicorn.run(app, host="0.0.0.0", port=WEB_PORT)
