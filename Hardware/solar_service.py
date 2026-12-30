# Hardware/solar_service.py

import time
import requests
import os
import serial
import socket
import struct
import threading
import json
import queue
from datetime import datetime
from database import get_db_connection, db_execute
from Config import DEVICE_DB, PORT
from ai_engine import AiService
from led_service import LedService
from models_engine import spusti_regulacnu_logiku
from smart_meter_service import get_smart_meter_service

# ── LED: modré prebliknutie pri komunikácii so SmartLoggerom ─────────────────
# solar_service beží v procese app.py, ktorý vlastní LED službu. Sem sa pripojí
# led.flash_bus, aby modrá preblikla pri každom reálnom Modbus čítaní/zápise
# so SmartLoggerom (nielen pri príkazoch z appky).
BUS_LED_HOOK = None
_BUS_LED_LAST = 0.0


def notify_bus_communication():
    """Krátke modré prebliknutie LED po úspešnej komunikácii so SmartLoggerom.

    Obmedzené na 1× za 2 s, aby sa LED nerozblikala pri každom registri.
    """
    global _BUS_LED_LAST
    hook = BUS_LED_HOOK
    if hook is None:
        return
    now = time.time()
    if (now - _BUS_LED_LAST) < 2.0:
        return
    _BUS_LED_LAST = now
    try:
        hook()
    except Exception:
        pass

class SolarBackgroundService:
    def __init__(self):
        self.running = True
        self.paused = False
        self.manual_override = "AUTO"
        self.active_model_id = "AI"
        self.night_sleep = 1
        # Limity z cloudovej DB (dashboard ich meni) - aktualizuju sa z 'control' bloku
        self.cloud_min_power_pct = 0.0
        self.cloud_max_power_pct = 100.0
        self.cloud_min_okte_price = 0.0
        self.active_errors = {}
        self.last_internet_check = 0
        self.last_cloud_ok = 0.0   # cas posledneho uspesneho POSTu do cloudu (dokaz internetu)
        self.last_cloud_status = ""  # 'ok' / 'HTTP 500' / 'chyba: ...' — do diagnostics/led.log
        self.internet_fail_since = 0.0
        self.internet_fail_seconds = 30.0
        self.internet_reboot_cooldown = 600.0
        self._internet_reboot_scheduled = False
        self._sn_ok_ts = 0.0       # cas posledneho uspesneho precitania SN SmartLogera
        self.lock = threading.RLock()   
        self.ser = None

        self.live_data = {}
        self.last_live_okte_price = 0.0  

        # Modbus TCP spojenia (SmartLogger)
        self.tcp_connections = {}  # {device_id: {ip, port, sock, last_ok}}
        # Unit ID, na ktorom SmartLogger naozaj vracia DATA (40525/40515).
        # Riadenie (40428) ide na unit z DB, ale data byvaju na unite zariadenia (1..4).
        self.tcp_data_unit = {}
        # Anti-chatter: (device, register) -> (posledna hodnota, cas) — brani opakovanym zapisom
        self._last_reg_write = {}

        # POZOR: adresu SmartLoggera z DB NEPREPISUJEME. Predvyplneny default je
        # 192.168.8.10, ale platit musi to, co pouzivatel zadal v setupe.

        self.terminal_logs = []
        self.ai_service = AiService.get_instance()
        self.ai_logs = self.ai_service.ai_logs
        self.smart_meter = get_smart_meter_service(self)

        # Obnova uloženého stavu z local DB (aby po reštarte ostal manuálny režim a model)
        try:
            rows = db_execute("SELECT key, value FROM system_settings WHERE key IN ('manual_override','active_model','meter_control_mode','last_min_power_pct','last_max_power_pct','last_min_okte_price')")
            for r in rows:
                k = r['key']; v = r['value']
                if k == 'manual_override' and v in ('AUTO', 'ON', 'OFF'):
                    self.manual_override = v
                elif k == 'active_model' and v:
                    self.active_model_id = v
                elif k == 'meter_control_mode' and v:
                    self.smart_meter.control_mode = v
                elif k == 'last_min_power_pct' and v not in (None, ''):
                    try: self.cloud_min_power_pct = max(0.0, min(100.0, float(v)))
                    except Exception: pass
                elif k == 'last_max_power_pct' and v not in (None, ''):
                    try: self.cloud_max_power_pct = max(0.0, min(100.0, float(v)))
                    except Exception: pass
                elif k == 'last_min_okte_price' and v not in (None, ''):
                    try: self.cloud_min_okte_price = max(0.0, float(v))
                    except Exception: pass
        except Exception:
            pass
        try:
            drows = db_execute("SELECT manual_override, active_model_id FROM devices ORDER BY id LIMIT 1")
            if drows:
                if drows[0].get('manual_override') in ('AUTO', 'ON', 'OFF'):
                    self.manual_override = drows[0]['manual_override']
                if drows[0].get('active_model_id'):
                    self.active_model_id = drows[0]['active_model_id']
        except Exception:
            pass

        self.cloud_queue = queue.Queue(maxsize=50)
        threading.Thread(target=self._cloud_sync_worker_loop, daemon=True).start()

        # ========= FAIL-SAFE STATE =========
        self.failsafe_active = False           # CI vas straz na 100% vykon
        self.failsafe_reason = ''              # preco sa straz aktivoval
        self.failsafe_last_write = 0           # posledny zapis 100% (opakovat kazdy 60 s)
        self.comm_fail_count = 0               # pocet po sebe iducich zlyhani komunikacie
        self.comm_fail_since = 0.0             # cas zaciatku vypadku komunikacie
        self.comm_fail_seconds = 30.0          # vypadok > 30 s -> offline + 100% (bez rebootu)
        self._devices_status_cache = None
        self.snapshot = self._load_snapshot()  # zachrany stav pred poruchou
        self.last_good_state = self._load_last_good_state()
        # ========= BEZPECNOSTNY INTERLOCK (ochrana elektrarne) =========
        # OFF/0% zapis je povoleny IBA ak z daneho zariadenia nedavno prislo uspesne CITANIE.
        # ON/100% zapis je vzdy povoleny (bezpecny smer - zvecsuje vyrobu).
        self.read_verified = {}                # slave_id(str) -> ts posledneho uspesneho citania
        self.last_power_write = None           # vysledok posledneho zapisu vykonu na SmartLogger
        self.power_test_hold_until = 0.0       # do kedy drzat hodnotu z testu (neskakat na 100 %)
        self.read_verified_window = 900        # citanie max 15 min stare

        try:
            from modbus_slave_service import ModbusRtuSlaveServer, ModbusTcpSlaveServer
            # Modbus TCP Slave (LAN port 5020) - SmartLogger sa pripaja cez Ethernet/TCP
            self.slave_server = ModbusTcpSlaveServer(self)
            self.slave_server.start()
            print("[MODBUS TCP SLAVE] Spusteny na porte 5020 - SmartLogger cez Ethernet")
            # Modbus RTU Slave (RS485) - pre striedace/invertory na adrese 205
            self.rtu_slave_server = ModbusRtuSlaveServer(self)
            self.rtu_slave_server.start()
            print("[MODBUS RTU SLAVE] Spusteny - RS485 pre striedace")
        except Exception as e:
            print(f"Modbus Slave server sa nespustil: {e}")

    # ========= SNAPSHOT: ulozit/obnovit stav regulacie =========
    def _save_snapshot(self):
        try:
            snap = {
                'ts': time.time(),
                'manual_override': str(self.manual_override or 'AUTO'),
                'active_model_id': str(self.active_model_id or 'AI'),
                'meter_control_mode': str(getattr(self.smart_meter, 'control_mode', 'SMART') or 'SMART'),
                'meter_mode': str(getattr(self.smart_meter, 'meter_mode', 'NONE') or 'NONE'),
            }
            rows = db_execute("SELECT key, value FROM system_settings WHERE key IN ('min_power_pct','max_power_pct','meter_control_mode','active_model','night_sleep')")
            for r in rows:
                snap['set_' + r['key']] = r['value']
            import json as _json
            db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('failsafe_snapshot', ?)", (_json.dumps(snap),))
            return snap
        except Exception:
            return {}

    def _load_snapshot(self):
        try:
            import json as _json
            rows = db_execute("SELECT value FROM system_settings WHERE key = 'failsafe_snapshot'")
            return _json.loads(rows[0]['value']) if rows else {}
        except Exception:
            return {}

    def _save_last_good_state(self):
        # Ulozime posledny zdravy stav (bez poruchy) - obnovi sa po navrate komunikacie
        try:
            import json as _json
            state = {
                'ts': time.time(),
                'manual_override': str(self.manual_override or 'AUTO'),
                'active_model_id': str(self.active_model_id or 'AI'),
                'meter_control_mode': str(getattr(self.smart_meter, 'control_mode', 'SMART') or 'SMART'),
            }
            db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_good_state', ?)", (_json.dumps(state),))
        except Exception:
            pass

    def _load_last_good_state(self):
        try:
            import json as _json
            rows = db_execute("SELECT value FROM system_settings WHERE key = 'last_good_state'")
            return _json.loads(rows[0]['value']) if rows else {}
        except Exception:
            return {}

    def _apply_restored_state(self, state):
        # Obnova stavu po poruche/vypadku - vsetko ako to bolo predtym
        if not state:
            return
        try:
            mo = state.get('manual_override')
            if mo and mo in ('AUTO', 'ON', 'OFF'):
                self.manual_override = mo
            am = state.get('active_model_id')
            if am:
                self.active_model_id = am
                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('active_model', ?)", (am,))
            mcm = state.get('meter_control_mode')
            if mcm:
                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('meter_control_mode', ?)", (mcm,))
                try:
                    self.smart_meter.control_mode = mcm
                except Exception:
                    pass
        except Exception:
            pass

    def log_to_terminal(self, message: str):
        try:
            timestamp = datetime.now().strftime('%H:%M:%S')
            log_line = f"[{timestamp}] {message}"
            print(log_line)
            self.terminal_logs.append(log_line)
            if len(self.terminal_logs) > 30:
                self.terminal_logs.pop(0)
        except Exception:
            pass

    def get_power_adjust_state(self):
        """
        Precita STAV registra 40428 (Active power adjustment %) zo SmartLoggera.
        Vracia aktualne NASTAVENU hodnotu v percentach (-100 az +100), nie len posledny prikaz.
        I16 signed, gain 10 => 490 = 49.0%
        """
        try:
            for dev_id, conn in self.tcp_connections.items():
                if not conn.get('sock'):
                    continue
                slave_id = conn.get('slave_id', 0)
                regs = self.tcp_read_holding_registers(dev_id, slave_id, 40428, 1)
                if regs and len(regs) >= 1:
                    raw = regs[0]
                    # I16 signed prevod
                    if raw > 32767:
                        raw -= 65536
                    pct = raw / 10.0  # gain 10
                    return {
                        "percent": round(pct, 1),
                        "raw": raw,
                        "source": "smartlogger_40428",
                        "readable": f"{pct:+.1f}%" if pct != 0 else "0% (AUTO)"
                    }
        except Exception as e:
            self.log_to_terminal(f"[POWER STATE] Chyba citania 40428: {e}")
        return {"percent": None, "raw": None, "source": "none", "readable": "--"}

    def _schedule_internet_reboot(self):
        """Po >30 s bez internetu restartuje CM5 (max raz za 10 min)."""
        if self._internet_reboot_scheduled:
            return
        self._internet_reboot_scheduled = True
        try:
            now_ts = time.time()
            last_ts = 0.0
            rows = db_execute("SELECT value FROM system_settings WHERE key = 'internet_last_reboot_ts'")
            if rows and str(rows[0]['value'] or '').strip():
                last_ts = float(rows[0]['value'])
            if now_ts - last_ts < self.internet_reboot_cooldown:
                left = int(self.internet_reboot_cooldown - (now_ts - last_ts))
                self.log_to_terminal(
                    f"[NET] Reštart po výpadku internetu preskočený — ďalší je možný o {left} s"
                )
                return
            db_execute(
                "INSERT OR REPLACE INTO system_settings (key, value) VALUES ('internet_last_reboot_ts', ?)",
                (str(now_ts),)
            )
            self.log_to_terminal("[NET] Internet je nedostupný viac ako 30 s — reštartujem CM5")
            threading.Thread(
                target=lambda: (time.sleep(3), os.system("sudo reboot")),
                daemon=True
            ).start()
        except Exception as e:
            self.log_to_terminal(f"[NET] Reštart po výpadku internetu zlyhal: {e}")

    def check_self_healing(self):
        try:
            now_ts = time.time()
            if now_ts - self.last_internet_check > 30:
                self.last_internet_check = now_ts
                from system_service import SystemService
                socket_ok = SystemService.test_internet_connection()
                # Pri detekcii vypadku je rozhodujuci cerstvy cloud sync (max 90 s),
                # nie stara hodnota spred 15 min. Inak by sa vypadok WiFi nikdy nezachytil.
                cloud_fresh = (time.time() - float(getattr(self, 'last_cloud_ok', 0) or 0)) < 90
                # Priamy TCP test (8.8.8.8/1.1.1.1) byva v niektorych sieach blokovany.
                # Preto sa ako dokaz internetu berie aj pripojena WiFi s IP a funkcnym DNS.
                link_ok = False
                if not socket_ok and not cloud_fresh:
                    try:
                        link_ok = SystemService.wifi_link_ok()
                    except Exception:
                        link_ok = False
                internet_ok = socket_ok or cloud_fresh or link_ok
                if not internet_ok:
                    _cs = str(getattr(self, 'last_cloud_status', '') or '')
                    self.active_errors["INTERNET"] = "Výpadok lokálneho internetu." + (f" (cloud: {_cs})" if _cs else "")
                    if self.internet_fail_since <= 0:
                        self.internet_fail_since = now_ts
                        self.log_to_terminal(
                            f"[NET] Výpadok internetu — čakám {int(self.internet_fail_seconds)} s pred reštartom"
                        )
                    elif now_ts - self.internet_fail_since >= self.internet_fail_seconds:
                        self._schedule_internet_reboot()
                    # Zalozne LTE len raz za 30 min a mimo hlavnej slucky.
                    # Predtym sa fallback spustal pri kazdej kontrole a blokoval
                    # cely cyklus riadenia (10-30 s), takze box 'ako keby vypol'.
                    if now_ts - float(getattr(self, '_cell_try_ts', 0) or 0) > 1800:
                        self._cell_try_ts = now_ts
                        threading.Thread(
                            target=SystemService.auto_fallback_cellular, daemon=True
                        ).start()
                else:
                    self.active_errors.pop("INTERNET", None)
                    if self.internet_fail_since > 0:
                        self.log_to_terminal("[NET] Internet obnovený — reštart zrušený")
                    self.internet_fail_since = 0.0
                    self._internet_reboot_scheduled = False
        except Exception:
            pass

    def vypocitaj_crc(self, data: bytes) -> bytes:
        try:
            crc = 0xFFFF
            for pos in data:
                crc ^= pos
                for _ in range(8):
                    if (crc & 0x0001) != 0:
                        crc >>= 1
                        crc ^= 0xA001
                    else:
                        crc >>= 1
            return bytes([crc & 0xFF, (crc >> 8) & 0xFF])
        except Exception:
            return bytes([0, 0])

    def get_serial_port(self, baudrate=9600):
        active_port = PORT
        parity = serial.PARITY_NONE
        
        # 1. Nacitanie portu z DB (ulozene pri autodetekcii)
        row_port = db_execute("SELECT value FROM system_settings WHERE key = 'rs485_active_port'")
        if row_port and row_port[0]['value']:
            active_port = row_port[0]['value']

        # 2. Ak nie je v DB, skus brand-specific port z DEVICE_DB
        if active_port == PORT:
            try:
                rows = db_execute("SELECT brand_id FROM devices LIMIT 1")
                if rows:
                    brand_cfg = DEVICE_DB.get(str(rows[0]['brand_id']), {})
                    brand_port = brand_cfg.get('port')
                    if brand_port:
                        active_port = brand_port
            except Exception:
                pass

        row_parity = db_execute("SELECT value FROM system_settings WHERE key = 'rs485_parity'")
        if row_parity and row_parity[0]['value']:
            p_val = row_parity[0]['value']
            if p_val == "E": parity = serial.PARITY_EVEN
            elif p_val == "O": parity = serial.PARITY_ODD

        if self.ser is None or not self.ser.is_open:
            candidate_ports = [active_port]
            if os.name != 'nt':
                for cp in ['/dev/ttyAMA4', '/dev/serial0', '/dev/ttyAMA0', '/dev/ttyUSB0', '/dev/ttyACM0']:
                    if cp not in candidate_ports and os.path.exists(cp):
                        candidate_ports.append(cp)

            opened = False
            for p in candidate_ports:
                try:
                    self.ser = serial.Serial(port=p, baudrate=baudrate, parity=parity, timeout=0.5)
                    if self.ser.is_open:
                        opened = True
                        self.log_to_terminal(f"RS485 port otvoreny: {p} (baud={baudrate}, parity={'E' if parity==serial.PARITY_EVEN else 'O' if parity==serial.PARITY_ODD else 'N'})")
                        break
                except Exception as e:
                    self.log_to_terminal(f"Nepodarilo sa otvorit port {p}: {e}")

            if not opened:
                self.log_to_terminal(f"Nepodarilo sa otvorit ziadny RS485 port. Kandidati: {candidate_ports}")
        else:
            if self.ser.port != active_port or self.ser.baudrate != baudrate or self.ser.parity != parity:
                try:
                    self.ser.close()
                    self.ser = serial.Serial(port=active_port, baudrate=baudrate, parity=parity, timeout=0.5)
                    self.log_to_terminal(f"RS485 port prepnuty: {active_port} (baud={baudrate})")
                except Exception as e:
                    self.log_to_terminal(f"Chyba pri prepinani portu {active_port}: {e}")
        return self.ser
    def ping_slave(self, ser, slave_id: int, register: int) -> bool:
        if not ser or not ser.is_open:
            return False
        try:
            reg_h = (register >> 8) & 0xFF
            reg_l = register & 0xFF
            
            frame = bytes([slave_id, 0x03, reg_h, reg_l, 0x00, 0x01])
            full_frame = frame + self.vypocitaj_crc(frame)
            
            ser.reset_input_buffer()
            ser.write(full_frame)
            ser.flush()
            
            # Citanie hlavicky (3 bajty: slave_id + FC + byte_count/error)
            header = ser.read(3)
            if len(header) < 3:
                return False
            if header[0] != slave_id:
                return False
            
            # Chybova odpoved (0x83 = error pre FC3, 0x84 = error pre FC4)
            if header[1] in [0x83, 0x84]:
                crc_data = ser.read(2)
                if len(crc_data) < 2:
                    return False
                full_res = header + crc_data
                return full_res[-2:] == self.vypocitaj_crc(full_res[:-2])
            
            # Normalna odpoved (FC3/FC4)
            if header[1] in [0x03, 0x04]:
                byte_count = header[2]
                data_and_crc = ser.read(byte_count + 2)
                if len(data_and_crc) < byte_count + 2:
                    return False
                full_res = header + data_and_crc
                return full_res[-2:] == self.vypocitaj_crc(full_res[:-2])
        except Exception:
            pass
        return False

    # =========================================================================
    # MODBUS TCP - Komunikacia so SmartLoggerom / Enspire cez LAN/WiFi
    # =========================================================================

    def tcp_connect(self, device_id, ip, port=502, timeout=5.0):
        """Otvori Modbus TCP spojenie na SmartLogger."""
        try:
            key = str(device_id)
            if key in self.tcp_connections:
                old = self.tcp_connections[key]
                if old.get('sock'):
                    try: old['sock'].close()
                    except: pass
            
            sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
            sock.settimeout(timeout)
            sock.connect((ip, port))
            
            self.tcp_connections[key] = {
                'ip': ip,
                'port': port,
                'sock': sock,
                'last_ok': time.time(),
                # Huawei SmartLogger adresuje data aj riadenie na unit 0.
                # (Predtym tu bola prednastavena 1 — odtial sa v logu bralo "ID 1".)
                'unit_id': 0
            }
            self.log_to_terminal(f"[TCP] Pripojený na SmartLogger {ip}:{port}")
            return True
        except Exception as e:
            self.log_to_terminal(f"[TCP] Chyba pripojenia na {ip}:{port}: {e}")
            return False

    def tcp_read_holding_registers(self, device_id, slave_id, address, count, timeout=1.0):
        """Citanie Holding Registers cez Modbus TCP (FC03)."""
        key = str(device_id)
        conn = self.tcp_connections.get(key)
        if not conn or not conn.get('sock'):
            return None
        
        try:
            # Modbus TCP frame
            transaction_id = int(time.time() * 1000) & 0xFFFF
            # MBAP = tid(2) + proto(2) + dlzka(2, H!) + unit(1)  ->  '>HHHBBHH'
            # POZOR: povodne tu bolo '>HHBBHHH' (dlzka ako 1 B), takze dlzka hlavicky
            # a unit ID sa posunuli, dlzka vysla 0x06xx a SmartLogger kazdy ramec
            # zahodil -> "SmartLogger neodpoveda" a ziadne merania cez TCP.
            packet = struct.pack('>HHHBBHH',
                transaction_id,  # Transaction ID
                0,               # Protocol ID (Modbus)
                6,               # Length
                slave_id,        # Unit ID
                3,               # Function Code: Read Holding Registers
                address,         # Start Address
                count            # Quantity
            )
            
            conn['sock'].sendall(packet)
            resp = conn['sock'].recv(256)
            
            if len(resp) < 9:
                # kratka/prazdna odpoved = spojenie je mrtve; dalsie citanie musi reconnectnut
                try: conn['sock'].close()
                except Exception: pass
                conn['sock'] = None
                return None
            
            fc = resp[7]
            if fc & 0x80:  # Exception - SmartLogger po chybe spojenie zatvara
                try: conn['sock'].close()
                except Exception: pass
                conn['sock'] = None
                return None
            
            if fc == 0x03:
                byte_count = resp[8]
                registers = []
                for i in range(0, byte_count, 2):
                    if i + 1 < len(resp):
                        val = (resp[9+i] << 8) | resp[9+i+1]
                        registers.append(val)
                conn['last_ok'] = time.time()
                notify_bus_communication()
                return registers
            
            return None
        except Exception as e:
            self.log_to_terminal(f"[TCP] Chyba citania z {conn['ip']}: {e}")
            # Zatvor a znovu pripoj nabuduce
            try: conn['sock'].close()
            except: pass
            conn['sock'] = None
            return None

    def _tcp_write_frame(self, device_id, slave_id, address, value, fc=0x10):
        """Posle jeden zapisovy ramec (FC16 alebo FC06). Vrati (ok, exception_code, popis).
        MBAP dlzka = 1 (unit id) + dlzka PDU. Predtym bola o 1 kratsia (8 namiesto 9),
        takze SmartLogger ramec rozpoznal ako poskodeny a odpovedal exception 04."""
        conn = self.tcp_connections.get(str(device_id)) or {}
        sock = conn.get('sock')
        if not sock:
            return False, None, 'spojenie nie je otvorene'
        try:
            transaction_id = int(time.time() * 1000) & 0xFFFF
            if fc == 0x10:
                # PDU: fc(1)+addr(2)+qty(2)+bc(1)+val(2) = 8 B
                pdu = struct.pack('>BHHBH', 0x10, address, 1, 2, value & 0xFFFF)
            else:
                # PDU: fc(1)+addr(2)+val(2) = 5 B
                pdu = struct.pack('>BHH', 0x06, address, value & 0xFFFF)
            packet = struct.pack('>HHHB', transaction_id, 0, len(pdu) + 1, slave_id) + pdu
            sock.sendall(packet)
            resp = sock.recv(256)
            if not resp:
                return False, None, 'prazdna odpoved (spojenie zavrete)'
            if len(resp) < 8:
                return False, None, f'kratka odpoved ({len(resp)} B)'
            rfc = resp[7]
            if rfc & 0x80:
                return False, (resp[8] if len(resp) > 8 else None), 'exception'
            if rfc == fc:
                conn['last_ok'] = time.time()
                notify_bus_communication()
                return True, None, ''
            return False, None, f'neocakavana odpoved fc={rfc:#04x}'
        except Exception as e:
            return False, None, str(e)

    def tcp_write_register(self, device_id, slave_id, address, value, timeout=2.0):
        """Zapis jedneho Holding Registra cez Modbus TCP.
        Register sa adresuje PRIAMO tak, ako ho uvadza dokumentacia (40428) - rovnako ako
        overeny PC skript write_registers(address=40428, values=[490], device_id=0).
        FC16 primarne, FC06 ako fallback; po chybe spojenia jeden reconnect a novy pokus."""
        key = str(device_id)
        # Anti-chatter: tu istu hodnotu na ten isty register neposielame castejsie ako 30 s
        _wkey = (key, int(address))
        _prev = self._last_reg_write.get(_wkey)
        try:
            if _prev and int(_prev[0]) == int(value) and (time.time() - float(_prev[1])) < 30:
                return True
        except Exception:
            pass
        for attempt in (1, 2):
            conn = self.tcp_connections.get(key) or {}
            if not conn.get('sock'):
                ip = conn.get('ip')
                if not ip:
                    return False
                if not self.tcp_connect(device_id, ip, int(conn.get('port', 502) or 502), timeout):
                    return False
                conn = self.tcp_connections.get(key) or {}
            ok, exc, err = self._tcp_write_frame(device_id, slave_id, address, value, 0x10)
            if ok:
                self._last_reg_write[_wkey] = (int(value), time.time())
                self.log_to_terminal(f"[TCP WRITE] Zapis OK (FC16): slave={slave_id} reg={address} val={value}")
                return True
            ok2, exc2, err2 = self._tcp_write_frame(device_id, slave_id, address, value, 0x06)
            if ok2:
                self._last_reg_write[_wkey] = (int(value), time.time())
                self.log_to_terminal(f"[TCP WRITE] Zapis OK (FC06): slave={slave_id} reg={address} val={value}")
                return True
            # Po chybe SmartLogger TCP spojenie zavrie - dalsi pokus musi ist nanovo
            try: conn['sock'].close()
            except Exception: pass
            conn['sock'] = None
            if exc is not None or exc2 is not None:
                self.log_to_terminal(f"[TCP WRITE] Exception: slave={slave_id} reg={address} "
                                     f"exc={exc if exc is not None else exc2}")
                return False
            self.log_to_terminal(f"[TCP WRITE] Chyba zapisu (pokus {attempt}/2, {conn.get('ip','?')}): {err or err2}")
        return False

    def tcp_read_single(self, device_id, slave_id, register, fc=3):
        """Precita jednu hodnotu cez Modbus TCP."""
        if fc == 3:
            regs = self.tcp_read_holding_registers(device_id, slave_id, register, 1)
        else:
            # FC4 Input Registers - rovnaky packet len FC=4
            key = str(device_id)
            conn = self.tcp_connections.get(key)
            if not conn or not conn.get('sock'):
                return None
            try:
                transaction_id = int(time.time() * 1000) & 0xFFFF
                packet = struct.pack('>HHHBBHH', transaction_id, 0, 6, slave_id, 4, register, 1)
                conn['sock'].sendall(packet)
                resp = conn['sock'].recv(256)
                if len(resp) >= 11 and resp[7] == 0x04:
                    val = (resp[9] << 8) | resp[10]
                    conn['last_ok'] = time.time()
                    notify_bus_communication()
                    return val
            except Exception:
                pass
            return None
        
        if regs and len(regs) > 0:
            return regs[0]
        return None

    def tcp_disconnect(self, device_id):
        """Zatvori Modbus TCP spojenie."""
        key = str(device_id)
        conn = self.tcp_connections.pop(key, None)
        if conn and conn.get('sock'):
            try: conn['sock'].close()
            except: pass

    def is_tcp_device(self, dev_config, dev=None):
        """Zisti ci je zariadenie TCP (SmartLogger) alebo RS485 (striedac).
        PRIORITA: connection_type TOHTO zariadenia (zo setupu) > DEVICE_DB typ.
        dev = riadok z devices; bez neho sa pouzije len config modelu."""
        # 1) connection_type priamo z tohto zariadenia v DB (setup)
        try:
            ct = str((dev or {}).get('connection_type') or '').lower()
            if 'tcp' in ct or 'lan' in ct:
                return True
            if 'rtu' in ct or 'rs485' in ct:
                return False
        except Exception:
            pass
        # 1b) Fyzicka stopa: zariadenie ma vyplnenu IP SmartLoggera -> je to TCP zariadenie.
        # (Setup take zariadenie casto nema v DEVICE_DB a connection_type byva prazdny,
        #  takze sa omylom zaradilo do RS485 vetvy a meranie sa vobec nespustilo.)
        try:
            if str((dev or {}).get('smartlogger_ip') or '').strip():
                return True
        except Exception:
            pass
        # 2) Z configu modelu (DEVICE_DB)
        if not dev_config:
            return False
        conn = dev_config.get('connection', '')
        if conn == 'tcp':
            return True
        if dev_config.get('tcp_port'):
            return True
        typ = dev_config.get('typ', '')
        if 'smartlogger' in typ.lower():
            return True
        return False

    def read_tcp_device(self, dev, dev_config):
        """Precita data z SmartLoggera cez Modbus TCP."""
        device_id = dev.get('id', 0)
        dev_config = dev_config or {}
        # Unit ID: z DB (setup). NULL/0 = default 0 (rovnako ako zapis na 40428),
        # inak by struct.pack selhal a citanie (a tym odistenie OFF) nikdy nepreslo.
        slave_id = dev.get('slave_id')
        try:
            if slave_id is None or str(slave_id).strip() == '':
                slave_id = int(dev_config.get('unit_id', 0) or 0)
            else:
                slave_id = int(slave_id)
        except Exception:
            slave_id = 0
        
        # Zisti IP SmartLoggera z DB (najprv priamo zo zariadenia zo setupu)
        tcp_ip = dev.get('smartlogger_ip') or None
        try:
            tcp_port = int(dev_config.get('tcp_port', 502) or 502)
        except Exception:
            tcp_port = 502
        
        # Hladaj v system_settings alebo v devices
        row = db_execute(f"SELECT value FROM system_settings WHERE key = 'tcp_ip_{device_id}'")
        if not tcp_ip and row:
            tcp_ip = row[0]['value']
        
        # Fallback 1: IP ulozena v devices tabulke (z setupu kablom)
        if not tcp_ip:
            row_ip = db_execute("SELECT smartlogger_ip FROM devices WHERE smartlogger_ip IS NOT NULL AND smartlogger_ip != '' LIMIT 1")
            if row_ip:
                tcp_ip = row_ip[0]['smartlogger_ip']
        # Fallback 2: hladaj v device extra settings
        if not tcp_ip:
            row2 = db_execute(f"SELECT value FROM system_settings WHERE key = 'smartlogger_ip'")
            if row2:
                tcp_ip = row2[0]['value']
        
        if not tcp_ip:
            return None
        
        # Pripoj sa ak treba
        key = str(device_id)
        conn = self.tcp_connections.get(key)
        if not conn or not conn.get('sock') or conn.get('ip') != tcp_ip:
            if not self.tcp_connect(device_id, tcp_ip, tcp_port):
                return None
            conn = self.tcp_connections[key]
        
        # Citanie registrov
        reg_p_ac = dev_config.get('reg_p_ac', 40525)
        reg_soc = dev_config.get('reg_soc', 40515)
        
        power_val = 0.0
        soc_val = 0.0
        temp_val = 0.0
        freq_val = 50.0
        status_msg = "SmartLogger TCP aktívne"
        
        # Registre podla dokumentacie:
        # 40525 = Active Power (I32, gain 100, 2 registre) -> W
        # 40515 = SOC (U16, gain 10) -> %
        # 9 = Inverter status (U16): 0xB000 = Communication interrupt, 0xC000 = Uploading
        # === UNIT ID PRE DATA ===
        # Skusame unit z DB, potom 1..4 (SmartLogger vracia data na unite zariadenia)
        # a uspesny unit si zapamata. Predtym sa P/SOC citany len na unit 0 nikdy
        # nevratili -> karta ukazovala 0 W / 0 % a fail-safe zbytocne zapinal 100 %.
        cand_units = []
        # Unit 0 = SmartLogger (rovnaky unit, na ktory sa zapisuje vykon).
        # Bez 0 sa pri slave_id=205 (karta) nikdy necitalo tam, kam sa zapisuje ->
        # "SmartLogger neodpoveda" a zbytocny fail-safe 100 %, hoci zapis isiel.
        for _u in (self.tcp_data_unit.get(device_id), 0, slave_id, 1, 2, 3, 4):
            try:
                _u = int(_u)
            except Exception:
                continue
            if _u not in cand_units:
                cand_units.append(_u)

        read_p = None
        read_soc = None
        read_status = None
        data_unit = None
        for _u in cand_units:
            _conn = self.tcp_connections.get(str(device_id)) or {}
            if not _conn.get('sock'):
                if not self.tcp_connect(device_id, tcp_ip, tcp_port):
                    break
            _p = self.tcp_read_holding_registers(device_id, _u, 40525, 2)
            if not _p:
                _p = self.tcp_read_holding_registers(device_id, _u, 40525, 1)
            if _p:
                read_p = _p
                data_unit = _u
                read_soc = self.tcp_read_holding_registers(device_id, _u, 40515, 1)
                read_status = self.tcp_read_holding_registers(device_id, _u, 9, 1)
                self.tcp_data_unit[device_id] = _u
                break
        if read_p and data_unit is not None and data_unit != slave_id:
            self.log_to_terminal(f"[TCP] Data čítané z unit {data_unit} (riadenie ostáva na {slave_id})")
        
        if read_p:
            # 40525 je I32 (2 registre), gain 100 -> W
            if len(read_p) >= 2:
                raw = (read_p[0] << 16) | read_p[1]
                if raw >= 0x80000000: raw -= 0x100000000  # signed I32
                power_val = raw / 100.0  # W (gain 100)
            else:
                power_val = float(read_p[0]) / 100.0
            temp_val = 34.0
            # Kazde uspesne citanie = dokaz, ze SmartLogger odpoveda. Poll (5 s)
            # posiela tento cas do cloudu, takze karta sa zmeni do par sekund.
            self._sn_ok_ts = time.time()
            status_msg = f"SmartLogger online ({conn['ip']})"
        else:
            status_msg = f"SmartLogger neodpovedá ({conn['ip']}:{conn['port']})"
        
        # Inverter status - specialne SmartLogger stavove kody
        if read_status:
            st = read_status[0]
            if st == 0xB000:
                status_msg = "Communication interrupt"
            elif st == 0xC000:
                status_msg = "Uploading"

        # MODEL INFO — Huawei SUN2000/SmartLogger standard (dokumentovane registre):
        #   30070 (U32) = Model ID  |  30000/40713 (10x U16 ASCII) = SN.
        # Cita sa kazdych 5 min = ziva kontrola, ze SmartLogger odpoveda (nielen raz za 6 h).
        # Ak citanie neuspeje, ostane posledna znama hodnota -> UI ukaze "–" (ziadne vymyslane data).
        fw_val = ''
        try:
            now_ts = time.time()
            # Model citame kazdych 5 min. SN ale skusame KAZDY poll, kym ho raz
            # nemame — inak po jednom zlyhani cakame 5 min a karta ostane bez SN.
            _fw_due = (now_ts - getattr(self, '_fw_read_ts', 0) > 300)
            _sn_missing = not getattr(self, '_sn_cache', '')
            if _fw_due or _sn_missing:
                if _fw_due:
                    self._fw_read_ts = now_ts
                info = []
                # Modbus unit, ktory REALNE odpoveda (pri SmartLoggere to byva 0).
                # Predtym sa SN aj model citany len na slave_id z DB (napr. 205)
                # a SmartLogger na nom SN nevratil -> do DB sa nikdy nezapisal.
                _sn_units = []
                for _u in (data_unit, slave_id, 0):
                    try:
                        _u = int(_u)
                    except Exception:
                        continue
                    if _u not in _sn_units:
                        _sn_units.append(_u)

                def _read_reg(_unit, _reg, _count):
                    # Po chybe SmartLogger zavrie TCP socket. Citanie s mrtvym
                    # socketom vraci None a bez reconnectu zlyha aj dalsi unit —
                    # tak sa SN nikdy neprecitalo. Preto reconnect pred kazdym pokusom.
                    _c = self.tcp_connections.get(str(device_id)) or {}
                    if not _c.get('sock'):
                        if not self.tcp_connect(device_id, tcp_ip, tcp_port):
                            return None
                    try:
                        return self.tcp_read_holding_registers(device_id, _unit, _reg, _count)
                    except Exception:
                        return None

                if _fw_due:
                    for _mu in _sn_units:
                        mid = _read_reg(_mu, 30070, 2)
                        if mid and len(mid) >= 2:
                            model_id = (mid[0] << 16) | mid[1]
                            if 10000 <= model_id <= 9999999:
                                info.append("Model %d" % model_id)
                                break
                # ESN SmartLoggera: 40713 (10 registrov, STR) — podľa bodového listu.
                # Fallback 30000 (10 registrov) pre staršie firmvéry.
                sl_sn = ''
                for _sn_unit in _sn_units:
                    for _sn_reg in (40713, 30000):
                        sn = _read_reg(_sn_unit, _sn_reg, 10)
                        if not sn:
                            continue
                        chars = []
                        for r in sn:
                            chars.append(chr((r >> 8) & 0xFF))
                            chars.append(chr(r & 0xFF))
                        text = ''.join(chars).replace('\x00', '').strip()
                        # SN musi byt citatelny retazec aspon 6 znakov (napr. SL2101030879)
                        if text and all(32 <= ord(ch) < 127 for ch in text) and len(text) >= 6 \
                                and sum(ch.isalnum() for ch in text) >= 6:
                            sl_sn = text[:20]
                            break
                    if sl_sn:
                        break
                if sl_sn:
                    self._sn_cache = sl_sn
                    self._sn_ok_ts = time.time()
                    info.append("SN " + sl_sn)
                    self.log_to_terminal(f"[TCP] SN SmartLoggera: {sl_sn} (unit {_sn_unit}, reg {_sn_reg})")
                    # SN SmartLoggera hned do DB — karta v appke ho tak vidi aj bez telemetrie
                    try:
                        db_execute("UPDATE devices SET smartlogger_sn = ? WHERE id = ?", (sl_sn, device_id))
                    except Exception as _e_sn_db:
                        self.log_to_terminal(f"[TCP] SN sa nepodarilo uložiť do DB: {_e_sn_db}")
                elif _fw_due:
                    self.log_to_terminal(
                        f"[TCP] SN SmartLoggera sa nepodarilo prečítať "
                        f"(units {_sn_units}, reg 40713/30000) — skúšam ďalej"
                    )
                if info:
                    self._fw_cache = " ".join(info)
            fw_val = getattr(self, '_fw_cache', '') or ''
        except Exception:
            fw_val = getattr(self, '_fw_cache', '') or ''

        # SN SmartLoggera pre cloud (zobrazenie v karte namiesto SN CM5)
        # Najprv zive citanie z registra, potom SN ulozene v DB (sn.py --save).
        esn_val = getattr(self, '_sn_cache', '') or ''
        if not esn_val:
            try:
                _sn_rows = db_execute("SELECT smartlogger_sn FROM devices WHERE smartlogger_sn IS NOT NULL AND smartlogger_sn != '' LIMIT 1")
                if _sn_rows:
                    esn_val = str(_sn_rows[0]['smartlogger_sn'] or '')
            except Exception:
                esn_val = ''

        if read_soc:
            # 40515 je U16, gain 10 -> %
            soc_val = float(read_soc[0]) / 10.0

        # Aktualne nastavena regulacia vykonu na SmartLoggere (reg 40428, I16, gain 10).
        # POZOR: citanie SN/modelu pred tym mohlo zhodit TCP socket (SmartLogger po
        # exception spojenie zatvara). Bez reconnectu vratilo citanie 40428 None a
        # dashboard ukazoval "Max vykon - %". Preto reconnect a skus aj data unit.
        power_adjust_pct = None
        try:
            _pa_units = []
            for _u in (getattr(self, 'tcp_data_unit', {}).get(device_id), slave_id, 0):
                try:
                    _u = int(_u)
                except Exception:
                    continue
                if _u not in _pa_units:
                    _pa_units.append(_u)
            for _u in _pa_units:
                _c_pa = self.tcp_connections.get(str(device_id)) or {}
                if not _c_pa.get('sock'):
                    if not self.tcp_connect(device_id, tcp_ip, tcp_port):
                        break
                _pa = self.tcp_read_holding_registers(device_id, _u, 40428, 1)
                if _pa:
                    _raw_pa = _pa[0]
                    if _raw_pa > 32767:
                        _raw_pa -= 65536
                    power_adjust_pct = round(_raw_pa / 10.0, 1)
                    break
        except Exception:
            power_adjust_pct = None
        
        # Citaj pripojene striedace zo SmartLoggera.
        # POZOR: sken 32 adries pri 5 s timeoute blokoval cyklus aj 50 s a data
        # zostarli -> fail-safe zapol 100 % bez poruchy. Preto max 8 a stop po
        # 3 prazdnych odpovediach za sebou.
        inverters = []
        _empty_hits = 0
        for sid in range(1, 9):
            data_val = self.tcp_read_holding_registers(device_id, sid, 40525, 2)
            if not data_val:
                _empty_hits += 1
                if _empty_hits >= 3:
                    break
                continue
            _empty_hits = 0
            if data_val and (data_val[0] > 0 or (len(data_val) > 1 and data_val[1] > 0)):
                if len(data_val) >= 2:
                    raw = (data_val[0] << 16) | data_val[1]
                    if raw >= 0x80000000: raw -= 0x100000000
                    pw = raw / 100.0  # W (gain 100)
                else:
                    pw = float(data_val[0]) / 100.0
                soc_data = self.tcp_read_holding_registers(device_id, sid, 40515, 1)
                st_data = self.tcp_read_holding_registers(device_id, sid, 9, 1)
                st_code = st_data[0] if st_data else 0
                inverters.append({
                    'slave_id': sid,
                    'power_ac': pw,
                    'battery_soc': float(soc_data[0]) / 10.0 if soc_data else 0.0,
                    'status_code': hex(st_code),
                    'comm_interrupt': st_code == 0xB000
                })
        
        return {
            'power_ac': power_val,
            'battery_soc': soc_val,
            'temp': temp_val,
            'freq': freq_val,
            'status_msg': status_msg,
            'smartlogger_sn': esn_val,
            'power_adjust_pct': power_adjust_pct,
            'inverters_via_tcp': inverters
        }

    def ping_slave_fc(self, ser, slave_id: int, register: int, fc: int = 3) -> bool:
        """Testuje ci slave odpoveda na danom registri s danou function code (3=Holding, 4=Input)."""
        if not ser or not ser.is_open:
            return False
        try:
            reg_h = (register >> 8) & 0xFF
            reg_l = register & 0xFF
            
            frame = bytes([slave_id, fc, reg_h, reg_l, 0x00, 0x01])
            full_frame = frame + self.vypocitaj_crc(frame)
            
            ser.reset_input_buffer()
            ser.write(full_frame)
            ser.flush()
            
            header = ser.read(3)
            if len(header) < 3:
                return False
            if header[0] != slave_id:
                return False
            
            # Chybova odpoved - zaroven potvrdzuje ze zariadenie existuje
            if header[1] & 0x80:
                crc_data = ser.read(2)
                if len(crc_data) < 2:
                    return False
                full_res = header + crc_data
                return full_res[-2:] == self.vypocitaj_crc(full_res[:-2])
            
            # Normalna odpoved (FC3/FC4)
            if header[1] in [0x03, 0x04]:
                byte_count = header[2]
                data_and_crc = ser.read(byte_count + 2)
                if len(data_and_crc) < byte_count + 2:
                    return False
                full_res = header + data_and_crc
                return full_res[-2:] == self.vypocitaj_crc(full_res[:-2])
        except Exception:
            pass
        return False

    def raw_read_registers(self, ser, slave_id: int, register: int, count: int):
        if not ser or not ser.is_open:
            return None
        try:
            reg_h = (register >> 8) & 0xFF
            reg_l = register & 0xFF
            cnt_h = (count >> 8) & 0xFF
            cnt_l = count & 0xFF
            
            pdu = bytes([slave_id, 0x03, reg_h, reg_l, cnt_h, cnt_l])
            full_frame = pdu + self.vypocitaj_crc(pdu)
            
            ser.reset_input_buffer()
            ser.write(full_frame)
            ser.flush()
            
            hlavicka = ser.read(3)
            if len(hlavicka) < 3 or (hlavicka[1] & 0x80):
                return None
                
            pocet_bajtov = hlavicka[2]
            zbytok = ser.read(pocet_bajtov + 2)
            if len(zbytok) < (pocet_bajtov + 2):
                return None
                
            cela_odpoved = hlavicka + zbytok
            if cela_odpoved[-2:] == self.vypocitaj_crc(cela_odpoved[:-2]):
                return [(cela_odpoved[3 + 2*i] << 8) | cela_odpoved[4 + 2*i] for i in range(count)]
        except Exception:
            pass
        return None

    def raw_write_register(self, ser, slave_id: int, register: int, value: int, function_code: int = 6) -> bool:
        if not ser or not ser.is_open:
            return False
        try:
            reg_h = (register >> 8) & 0xFF
            reg_l = register & 0xFF
            val_h = (value >> 8) & 0xFF
            val_l = value & 0xFF
            
            if function_code == 6:
                pdu = bytes([slave_id, 0x06, reg_h, reg_l, val_h, val_l])
            else:
                pdu = bytes([slave_id, 0x10, reg_h, reg_l, 0x00, 0x01, 0x02, val_h, val_l])
                
            full_frame = pdu + self.vypocitaj_crc(pdu)
            ser.reset_input_buffer()
            ser.write(full_frame)
            ser.flush()
            
            hlavicka = ser.read(3)
            if len(hlavicka) < 3 or (hlavicka[1] & 0x80):
                return False
                
            zbytok = ser.read(5)
            if len(zbytok) < 5:
                return False
                
            cela_odpoved = hlavicka + zbytok
            return cela_odpoved[-2:] == self.vypocitaj_crc(cela_odpoved[:-2])
        except Exception as e:
            self.log_to_terminal(f"Chyba zápisu Modbus (ID {slave_id}): {e}")
        return False

    def _okte_prices_payload(self):
        """Ceny OKTE (dnes + zajtra) pre graf v appke.
        Box ma internet vzdy; hosting niekedy isot.okte.sk nevytiahne, preto ceny
        posielame z boxu v kazdej telemetrii (max raz za 15 min)."""
        now = time.time()
        cached = getattr(self, '_okte_payload', None)
        if cached and now - getattr(self, '_okte_fetch_ts', 0) < 900:
            return cached
        self._okte_fetch_ts = now
        try:
            from datetime import date as _date, timedelta as _td
            d0 = _date.today().isoformat()
            d1 = (_date.today() + _td(days=1)).isoformat()
            r = requests.get("https://isot.okte.sk/api/v1/dam/results",
                             params={"deliveryDayFrom": d0, "deliveryDayTo": d1},
                             headers={"Accept": "application/json",
                                      "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64)"},
                             timeout=8, verify=(os.environ.get("OKTE_TLS_INSECURE") != "1"))
            # OKTE vracia bud obal s "results", alebo rovno zoznam poloziek.
            # Predtym sa na zoznam volalo .get() -> "'list' object has no attribute 'get'".
            data = r.json() if r.status_code == 200 else None
            if isinstance(data, dict):
                items = data.get("results") or data.get("data") or data.get("items") or data.get("prices")
            elif isinstance(data, list):
                items = data
            else:
                items = None
            if not isinstance(items, list) or not items:
                return cached
            prices = []
            for it in items:
                try:
                    p = int(it.get("period") or 0)
                    if p < 1 or p > 96:
                        continue
                    pr = it.get("price")
                    if pr is None or pr == "":
                        continue
                    hh, q = divmod(p - 1, 4)
                    prices.append({
                        "day": str(it.get("deliveryDay") or d0)[:10],
                        "hour": "%02d:%02d" % (hh, q * 15),
                        # Perioda (1-96) musi ist s cenou. Bez nej sa na serveri
                        # vsetky ceny zlucili na jeden riadok za den.
                        "period": p,
                        "price": round(float(pr), 2),
                    })
                except Exception:
                    continue
            if not prices:
                return cached
            vals = [x["price"] for x in prices]
            self._okte_payload = {
                "prices": prices,
                "avg": round(sum(vals) / len(vals), 2),
                "min": min(vals),
                "max": max(vals),
                "at": int(now),
            }
            # Kópia pre diagnostiku (priečinok diagnostics vedľa kódu)
            try:
                import json as _json_diag
                _diag = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'diagnostics')
                os.makedirs(_diag, exist_ok=True)
                with open(os.path.join(_diag, 'okte_prices.json'), 'w', encoding='utf-8') as _f:
                    _json_diag.dump(self._okte_payload, _f, ensure_ascii=False)
            except Exception:
                pass
            self.log_to_terminal(f"[OKTE] {len(prices)} cien stiahnutych (priemer {self._okte_payload['avg']} €/MWh)")
            return self._okte_payload
        except Exception as e:
            self.log_to_terminal(f"[OKTE] stahovanie zlyhalo: {e}")
            return cached

    def push_to_cloud(self, payload):
        try:
            # Zoznam vsetkych pripojenych zariadeni (striedace/SmartLoggery), ktore CM5 realne meria
            try:
                if isinstance(payload, dict):
                    name_rows = db_execute("SELECT slave_id, name, serial_number FROM devices") or []
                    name_map = {}
                    serial_map = {}
                    for r in name_rows:
                        try:
                            name_map[r['slave_id']] = r['name'] or ''
                            serial_map[r['slave_id']] = r['serial_number'] or ''
                        except Exception:
                            continue
                    conn_devs = []
                    for sid, d in list(self.live_data.items()):
                        try:
                            # Príznaky pre cloud: typ zariadenia a reálny online stav.
                            # Bez nich dashboard hádal typ zo SN a kartu držal na
                            # „OFFLINE", aj keď SmartLogger práve odpovedal.
                            _msg_l = str(d.get('status_msg', '') or '').lower()
                            _bad = any(_k in _msg_l for _k in (
                                'neodpoved', 'nedostup', 'chyba', 'fault', 'error',
                                'interrupt', 'fail', 'offline'))
                            _is_sl = bool(d.get('smartlogger_sn') or d.get('via_smartlogger')
                                          or 'smartlogger' in _msg_l)
                            conn_devs.append({
                                'slave_id': sid,
                                'name': name_map.get(sid) or f"Striedač {sid}",
                                'serial_number': (str(d.get('smartlogger_sn') or '') or serial_map.get(sid, '')),
                                'power_ac': float(d.get('power_ac', 0) or 0),
                                'battery_soc': float(d.get('battery_soc', 0) or 0),
                                'power_pct': (round(float(d.get('power_adjust_pct')), 1) if d.get('power_adjust_pct') is not None else None),
                                'status_msg': str(d.get('status_msg', ''))[:120],
                                'fw_version': str(d.get('fw_version', '') or '')[:40],
                                'is_smartlogger': _is_sl,
                                'online': (not _bad) if _msg_l else None,
                            })
                        except Exception:
                            continue
                    # Iba jeden SmartLogger v zozname. Dva riadky v DB (stary a
                    # novy) robili na dashboarde dve karty SmartLoggera.
                    _sl_kept = False
                    _clean = []
                    for _cd in conn_devs:
                        if _cd.get('is_smartlogger'):
                            if _sl_kept:
                                continue
                            _sl_kept = True
                        _clean.append(_cd)
                    payload['connected_devices'] = _clean
                    # Ceny OKTE pre graf (hosting ich niekedy nevie stiahnuť)
                    _okte_p = self._okte_prices_payload()
                    if _okte_p:
                        payload['okte_prices'] = _okte_p
                    if payload.get('smartlogger_sn'):
                        payload['smartlogger_sn'] = str(payload['smartlogger_sn'])[:64]
                    if getattr(self, '_fw_cache', ''):
                        payload['fw_version'] = str(self._fw_cache)[:40]
                    # Posielaj modbus_slave_id (test slave) do cloudu, aby cloud DB
                    # drzala spravnu hodnotu (default 205 -> 0) bez re-run setupu.
                    try:
                        _msr = db_execute("SELECT modbus_slave_id FROM devices LIMIT 1")
                        if _msr:
                            payload['modbus_slave_id'] = int(_msr[0].get('modbus_slave_id') or 0)
                    except Exception:
                        pass
            except Exception:
                pass
            if self.cloud_queue.full():
                try:
                    self.cloud_queue.get_nowait()
                except queue.Empty:
                    pass
            self.cloud_queue.put_nowait(payload)
        except Exception:
            pass

    def _cloud_sync_worker_loop(self):
        while self.running:
            try:
                payload = self.cloud_queue.get(timeout=1.0)
            except queue.Empty:
                continue
            try:
                self._execute_cloud_post(payload)
            except Exception as e:
                self.last_cloud_status = "chyba: " + str(e)[:80]
                self.log_to_terminal(f"Chyba synchronizácie cloudu: {e}")
            finally:
                self.cloud_queue.task_done()

    def _execute_cloud_post(self, payload):
        url_row = db_execute("SELECT value FROM system_settings WHERE key = 'cloud_sync_url'")
        if not url_row or not url_row[0]['value']:
            return

        url = url_row[0]['value']
        headers = {
            "User-Agent": "ElvoControll-CM5/1.0",
            "Accept": "application/json",
            "Content-Type": "application/json"
        }
        _cm5_tok = (os.environ.get("CM5_API_TOKEN") or "").strip()
        if not _cm5_tok:
            try:
                _tok_rows = db_execute("SELECT value FROM system_settings WHERE key = 'cm5_api_token' LIMIT 1")
                if _tok_rows and _tok_rows[0].get('value'):
                    _cm5_tok = str(_tok_rows[0]['value']).strip()
            except Exception:
                pass
        if _cm5_tok:
            headers["X-CM5-Token"] = _cm5_tok

        try:
            resp = requests.post(url, json=payload, headers=headers, timeout=6)
            self.last_cloud_status = "ok" if resp.status_code == 200 else f"HTTP {resp.status_code}"
            if resp.status_code != 200:
                self.log_to_terminal(f"[CLOUD] HTTP {resp.status_code} — cloud neprijal telemetriu")
            if resp.status_code == 200:
                self.last_cloud_ok = time.time()   # dokaz, ze internet funguje (LED nesvieti net_error)
                self.last_cloud_status = "ok"
                # Spracovanie riadiacich príkazov z cloudu (diaľkové ovládanie z apky)
                try:
                    ctrl = (resp.json() or {}).get("control") or {}
                    if isinstance(ctrl, dict):
                        # === KONFIGURACIA ZO STRANKY MA PREDNOST ===
                        # Unit / IP / port / nazov si box prepise z cloudu, aby neplatili
                        # prednastavene hodnoty z lokalneho setupu (napr. slave_id = 1).
                        try:
                            _cid = None
                            _ser = str((payload or {}).get("serial_number") or "").strip()
                            if _ser:
                                _cr = db_execute("SELECT id FROM devices WHERE serial_number = ? LIMIT 1", (_ser,))
                                if _cr:
                                    _cid = _cr[0]["id"]
                            if _cid is None:
                                _cr = db_execute("SELECT id FROM devices ORDER BY id LIMIT 1")
                                if _cr:
                                    _cid = _cr[0]["id"]
                            if _cid is not None:
                                _sets, _vals = [], []
                                if ctrl.get("slave_id") is not None:
                                    _sets.append("slave_id = ?"); _vals.append(int(ctrl["slave_id"]))
                                if ctrl.get("smartlogger_ip"):
                                    _sets.append("smartlogger_ip = ?"); _vals.append(str(ctrl["smartlogger_ip"])[:64])
                                if ctrl.get("smartlogger_port"):
                                    _sets.append("smartlogger_port = ?"); _vals.append(int(ctrl["smartlogger_port"]))
                                if ctrl.get("name"):
                                    _sets.append("name = ?"); _vals.append(str(ctrl["name"])[:64])
                                if _sets:
                                    _vals.append(_cid)
                                    db_execute("UPDATE devices SET " + ", ".join(_sets) + " WHERE id = ?", tuple(_vals))
                        except Exception:
                            pass

                        mo = str(ctrl.get("manual_override") or "").strip().upper()
                        if mo in ["AUTO", "ON", "OFF"] and mo != str(getattr(self, 'manual_override', '')).strip().upper():
                            self.manual_override = mo
                            try:
                                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('manual_override', ?)", (mo,))
                                db_execute("UPDATE devices SET manual_override = ?", (mo,))
                            except Exception:
                                pass
                            self.log_to_terminal(f"☁️ Cloud príkaz: Prevádzkový stav -> {mo}")

                        # Zap/Vyp/SmartAI z dashboardu (meter_control_mode) -> smart_meter.control_mode
                        mcm_cloud = str(ctrl.get("meter_control_mode") or "").strip().upper()
                        if mcm_cloud in ["UNLIMITED", "PLUS", "SMART"] and mcm_cloud != str(getattr(self.smart_meter, 'control_mode', '')).strip().upper():
                            self.smart_meter.control_mode = mcm_cloud
                            try:
                                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('meter_control_mode', ?)", (mcm_cloud,))
                            except Exception:
                                pass
                            self.log_to_terminal(f"☁️ Cloud príkaz: Režim prevádzky -> {mcm_cloud}")

                        am = ctrl.get("active_model_id")
                        if am is not None and str(am) != str(getattr(self, 'active_model_id', '')):
                            self.active_model_id = str(am)
                            try:
                                db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('active_model', ?)", (str(am),))
                                db_execute("UPDATE devices SET active_model_id = ?", (str(am),))
                            except Exception:
                                pass
                            self.log_to_terminal(f"☁️ Cloud príkaz: Aktívny model -> {am}")

                        ns = ctrl.get("night_sleep")
                        if ns is not None:
                            self.night_sleep = 1 if int(ns) else 0

                        mcm = ctrl.get("meter_control_mode")
                        if mcm and hasattr(self, 'smart_meter'):
                            if mcm != self.smart_meter.control_mode:
                                self.smart_meter.control_mode = mcm
                                self.log_to_terminal(f"☁️ Cloud príkaz: Meter režim -> {mcm}")

                        # LIMITY z DB (min/max % + min OKTE cena) — dashboard ich mení,
                        # CM5 ich musi citat pri KAZDEJ telemetrii aby riadenie sedelo
                        try:
                            _minp = ctrl.get("min_power_pct")
                            _maxp = ctrl.get("max_power_pct")
                            _okte = ctrl.get("min_okte_price")
                            # Min/Max vykon je len 0-100 % (ziadne zaporne hodnoty z appky)
                            if _minp is not None:
                                _minp = max(0.0, min(100.0, float(_minp)))
                                if _minp != float(getattr(self, 'cloud_min_power_pct', -999)):
                                    self.cloud_min_power_pct = _minp
                                    self.log_to_terminal(f"☁️ Cloud: Min výkon -> {_minp:.0f}%")
                                # Zapamataj si hodnotu — Vyp ju pouzije aj po restarte boxu
                                try:
                                    db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_min_power_pct', ?)",
                                               (str(_minp),))
                                except Exception:
                                    pass
                            if _maxp is not None:
                                _maxp = max(0.0, min(100.0, float(_maxp)))
                                if _maxp != float(getattr(self, 'cloud_max_power_pct', -999)):
                                    self.cloud_max_power_pct = _maxp
                                    self.log_to_terminal(f"☁️ Cloud: Max výkon -> {_maxp:.0f}%")
                                try:
                                    db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_max_power_pct', ?)",
                                               (str(_maxp),))
                                except Exception:
                                    pass
                            if _okte is not None:
                                # Min OKTE cena je len nezaporna (ziadne -100)
                                _oktev = max(0.0, float(_okte))
                                if _oktev != float(getattr(self, 'cloud_min_okte_price', -999)):
                                    self.log_to_terminal(f"☁️ Cloud: Min OKTE cena -> {_oktev:.0f} €/MWh")
                                self.cloud_min_okte_price = _oktev
                                try:
                                    db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_min_okte_price', ?)",
                                               (str(_oktev),))
                                except Exception:
                                    pass
                        except Exception:
                            pass
                except ValueError:
                    pass
        except Exception:
            pass

    def _verify_key(self, slave_id, device_id=None):
        """Kluc pre interlock: slave_id, alebo ID zariadenia, ked slave_id chyba (NULL)."""
        if slave_id is None or str(slave_id).strip() == '':
            return "dev:%s" % (device_id if device_id is not None else '?')
        return str(slave_id)

    def _write_allowed(self, slave_id, power_pct, device_id=None):
        """BEZPECNOSTNY INTERLOCK: vrat (bool, dovod).
        ON/100% = vzdy povoleny (bezpecny smer). OFF/0% = len ak nedavno prislo uspesne citanie
        z tohto zariadenia (chyba v konfigu/linka sa nesmie slepo vypnut elektraren!)."""
        try:
            if power_pct and power_pct > 0:
                return True, "ON - bezpecny smer"
            ts = self.read_verified.get(self._verify_key(slave_id, device_id), 0)
            if time.time() - ts < self.read_verified_window:
                return True, "citanie overene"
            # TCP: cerstva uspesna komunikacia s tymto zariadenim (aj zapis) je tiez dokaz,
            # ze adresujeme spravne — inak by OFF blokoval pri dlhsom poll intervale.
            if device_id is not None:
                # Pre TCP zariadenia je kluc viazany na ID zariadenia, nie na prednastaveny
                # slave_id z boxu (ten byva 1, hoci SmartLogger pocuva na unit 0).
                ts_dev = self.read_verified.get("dev:%s" % device_id, 0)
                if time.time() - ts_dev < self.read_verified_window:
                    return True, "TCP citanie overene"
                _conn = (self.tcp_connections or {}).get(str(device_id)) or {}
                _last_ok = float(_conn.get('last_ok') or 0)
                if _last_ok and time.time() - _last_ok < self.read_verified_window:
                    return True, "TCP komunikacia overena"
            _label = slave_id if slave_id not in (None, '') else device_id
            return False, f"OFF blokovany - ziadne uspesne citanie z ID {_label} za poslednych {self.read_verified_window // 60} min"
        except Exception:
            return False, "interlock chyba"

    def _configured_min_power_pct(self, device_id=None, slave_id=None):
        """Min % vykonu nastavene v appke (Vyp = toto minimum, nie 0 %).
        Zdroj: cloud control -> cloud_min_power_pct, inak lokalna DB devices.min_power_pct,
        inak posledna znama hodnota z cloudu (system_settings.last_min_power_pct)."""
        _cands = []
        try:
            _cands.append(float(getattr(self, 'cloud_min_power_pct', 0) or 0))
        except (TypeError, ValueError):
            pass
        try:
            _row = None
            if device_id is not None:
                _r = db_execute("SELECT min_power_pct FROM devices WHERE id = ?", (device_id,))
                if _r:
                    _row = _r[0]
            if _row is None and slave_id not in (None, ''):
                _r = db_execute("SELECT min_power_pct FROM devices WHERE slave_id = ?", (slave_id,))
                if _r:
                    _row = _r[0]
            if _row is None:
                _r = db_execute("SELECT MAX(min_power_pct) AS min_power_pct FROM devices")
                if _r:
                    _row = _r[0]
            if _row is not None and _row.get('min_power_pct') is not None:
                _cands.append(float(_row['min_power_pct']))
        except Exception:
            pass
        try:
            _r = db_execute("SELECT value FROM system_settings WHERE key = 'last_min_power_pct'")
            if _r and _r[0].get('value') not in (None, ''):
                _cands.append(float(_r[0]['value']))
        except Exception:
            pass
        for _pct in _cands:
            if _pct and _pct > 0:
                return max(0.0, min(100.0, _pct))
        return 0.0

    def _min_power_with_source(self, device_id=None, slave_id=None):
        """(min %, odkial) — aby bolo v logu vidiet, z coho sa Vyp pocital.
        Zdroj sa hlada v poradi: cloud prikaz -> lokalna DB zariadenia -> last known.
        """
        try:
            _v = float(getattr(self, 'cloud_min_power_pct', 0) or 0)
            if _v > 0:
                return max(0.0, min(100.0, _v)), 'cloud prikaz'
        except (TypeError, ValueError):
            pass
        try:
            _row = None
            if device_id is not None:
                _r = db_execute("SELECT min_power_pct FROM devices WHERE id = ?", (device_id,))
                if _r:
                    _row = _r[0]
            if _row is not None and _row.get('min_power_pct') is not None \
                    and float(_row['min_power_pct'] or 0) > 0:
                return max(0.0, min(100.0, float(_row['min_power_pct']))), 'DB zariadenia'
        except Exception:
            pass
        try:
            _r = db_execute("SELECT value FROM system_settings WHERE key = 'last_min_power_pct'")
            if _r and str(_r[0].get('value') or '') != '' and float(_r[0]['value']) > 0:
                return max(0.0, min(100.0, float(_r[0]['value']))), 'posledna zname'
        except Exception:
            pass
        return 0.0, 'neznama (0 %)'

    def write_command(self, slave_id: int, command: str) -> bool:
        with self.lock:
            rows = db_execute("SELECT * FROM devices WHERE slave_id = ?", (slave_id,))
            if not rows:
                self.log_to_terminal(f"Menič ID {slave_id} nebol nájdený v lokálnej DB.")
                return False

            dev_d = dict(rows[0])
            brand_id = dev_d.get('brand_id', '')
            category_id = dev_d.get('category_id', '')
            model_id = dev_d.get('model_id', '')
            
            cfg = DEVICE_DB.get(brand_id, {}).get('kategorie', {}).get(category_id, {}).get('modely', {}).get(model_id)
            if not cfg:
                return False

            cmd_upper = str(command).strip().upper()
            if cmd_upper == "ON":
                reg = cfg.get('on')
                val = cfg.get('val_on', 100)
            elif cmd_upper == "OFF":
                reg = cfg.get('off')
                val = cfg.get('val_off', 0)
            else:
                return False

            if reg is None:
                return False

            # === INTERLOCK: OFF zapis len po overenom citani ===
            write_val = int(val) if val is not None else 0
            power_pct = write_val if write_val > 10 else (0 if cmd_upper == "OFF" else 100)
            allowed, reason = self._write_allowed(slave_id, power_pct)
            if not allowed:
                self.log_to_terminal(f"[SAFETY] 🛑 Zamietnuty zapis {cmd_upper} pre ID {slave_id}: {reason}")
                return False

            ser = self.get_serial_port(cfg.get('baud', 9600))
            if not ser or not ser.is_open:
                return False

            success = self.raw_write_register(ser, slave_id, reg, val, function_code=6)
            if not success:
                success = self.raw_write_register(ser, slave_id, reg, val, function_code=16)

            if success:
                self.log_to_terminal(f"Zápis úspešný (ID {slave_id}) -> {cmd_upper} (Register: {reg}, Hodnota: {val})")
                return True
            return False

    def process_control_commands(self, ser=None):
        with self.lock:
            devices_list = [dict(r) for r in db_execute("SELECT * FROM devices")]
            if not devices_list:
                return
            # Doplnit konfiguraciu modelu (IP/port/registre) — bez nej sa zapis na
            # SmartLogger cez TCP preskocil a Vyp sa na menic vobec nedostal.
            for _d in devices_list:
                _d['config'] = (DEVICE_DB.get(_d.get('brand_id', ''), {})
                                .get('kategorie', {}).get(_d.get('category_id', ''), {})
                                .get('modely', {}).get(_d.get('model_id', '')))

            # Drzanie hodnoty z testu (setup skuska 1/2 a 2/2)
            try:
                _hr = db_execute("SELECT value FROM system_settings WHERE key = 'power_test_hold_until'")
                self.power_test_hold_until = float((_hr[0]['value'] if _hr else 0) or 0)
            except Exception:
                self.power_test_hold_until = 0.0

            # Seriovy port nie je podmienka: SmartLogger sa riadi cez TCP (LAN),
            # takze Vyp/Zap sa musi poslat aj bez otvoreneho RS485 portu.
            local_ser = ser if ser else self.ser
            if not local_ser or not local_ser.is_open:
                try:
                    local_ser = self.get_serial_port(9600)
                except Exception:
                    local_ser = None

            # Režim si pred každým cyklom over v lokálnej DB — ak box nedostal
            # cloud control (výpadok), musí platiť to, čo je v DB (napr. Vyp).
            try:
                _mo_rows = db_execute("SELECT value FROM system_settings WHERE key = 'manual_override'")
                _mo_v = str((_mo_rows[0]['value'] if _mo_rows else '') or '').strip().upper()
                if _mo_v in ("AUTO", "ON", "OFF") and _mo_v != str(getattr(self, 'manual_override', '')).strip().upper():
                    self.manual_override = _mo_v
                    self.log_to_terminal(f"[REZIM] Z DB: Prevádzkový stav -> {_mo_v}")
            except Exception:
                pass
            # Rovnako Zap/Vyp/Smart AI (meter_control_mode) z lokálnej DB.
            # Toto je režim, ktorý používateľ klikol v appke — musí mať prednosť
            # pred starým manual_override, inak box ostane v ON aj pri Vyp.
            try:
                _mcm_v = ''
                _mcm_rows = db_execute("SELECT value FROM system_settings WHERE key = 'meter_control_mode'")
                if _mcm_rows:
                    _mcm_v = str(_mcm_rows[0]['value'] or '').strip().upper()
                if _mcm_v not in ("UNLIMITED", "PLUS", "SMART"):
                    _mcm_dev = db_execute("SELECT meter_control_mode FROM devices WHERE meter_control_mode IS NOT NULL AND meter_control_mode != '' LIMIT 1")
                    _mcm_v = str((_mcm_dev[0]['meter_control_mode'] if _mcm_dev else '') or '').strip().upper()
                if _mcm_v in ("UNLIMITED", "PLUS", "SMART"):
                    if _mcm_v != str(getattr(self.smart_meter, 'control_mode', '')).strip().upper():
                        self.smart_meter.control_mode = _mcm_v
                        self.log_to_terminal(f"[REZIM] Z DB: Meter režim -> {_mcm_v}")
                    _want_mo = {"PLUS": "OFF", "UNLIMITED": "ON"}.get(_mcm_v)
                    if _want_mo and _want_mo != str(self.manual_override or '').strip().upper():
                        self.manual_override = _want_mo
                        self.log_to_terminal(f"[REZIM] Z DB: Prevádzkový stav -> {_want_mo} (meter režim {_mcm_v})")
            except Exception:
                pass

            try:
                target_on = True
                if self.manual_override == "ON":
                    target_on = True
                elif self.manual_override == "OFF":
                    target_on = False
                else: # AUTO Režim
                    total_power = sum(item.get("power_ac", 0.0) for item in self.live_data.values())
                    soc_vals = [item.get("battery_soc", 0.0) for item in self.live_data.values() if item.get("battery_soc", 0.0) > 0]
                    # Ziadne vymyslene hodnoty: ked SoC/teplota neprisli, ber 0.
                    # (Predtym tu bolo 50 % a 32 °C — AI potom pisala do logu
                    #  „SoC: 50 %“, hoci zariadenie nic neposlalo.)
                    avg_soc = sum(soc_vals) / len(soc_vals) if soc_vals else 0.0
                    temp_vals = [item.get("temp", 0.0) for item in self.live_data.values() if item.get("temp", 0) > 0]
                    avg_temp = sum(temp_vals) / len(temp_vals) if temp_vals else 0.0
                    
                    # Aktualizácia smart meradla s aktuálnou FVE produkciou
                    self.smart_meter.update_fve_production(total_power)

                    ai_decision = self.ai_service.evaluate_live_state(
                        battery_soc=avg_soc,
                        inverter_temp=avg_temp,
                        live_power_ac=total_power,
                        manual_override=self.manual_override
                    )
                    
                    self.last_live_okte_price = ai_decision.get("okte_current_price_eur", self.last_live_okte_price)

                    # Smart meter: ak je SELF_CONSUMPTION alebo UNLIMITED režim
                    meter_decision = self.smart_meter.should_inverter_run(
                        okte_price=self.last_live_okte_price,
                        avg_price=ai_decision.get('okte_stats', {}).get('avg', 80.0),
                        battery_soc=avg_soc
                    )
                    
                    def _model_target():
                        """True/False podla modelu 1-5, alebo None ak model nie je vybrany.
                        Model ide tou istou cestou ako Zap/Vyp: min/max % z appky,
                        zapis a spatne overenie registra (ziadny slepy RS485 zapis)."""
                        _mid = str(self.active_model_id or '').strip().upper()
                        if _mid not in ("1", "2", "3", "4", "5"):
                            return None
                        # Bez realnych OKTE cien je cena 0 — model by podla nej
                        # zbytocne vypol striedac. Vtedy nech rozhodne AI engine.
                        _avg = float((ai_decision.get("okte_stats") or {}).get("avg", 0) or 0)
                        if _avg <= 0:
                            self.log_to_terminal(
                                "[MODEL] OKTE ceny chybaju — model sa nepouzije (ziadne slepe Vyp)"
                            )
                            return None
                        try:
                            _stav, _msg = spusti_regulacnu_logiku(
                                model_id=_mid,
                                cena_aktualna=self.last_live_okte_price,
                                stats=ai_decision.get("okte_stats"),
                                soc=avg_soc,
                                core=self,
                                slave_id=devices_list[0]["slave_id"]
                            )
                            self.log_to_terminal(_msg)
                            if _stav in ("ON", "OFF"):
                                return _stav == "ON"
                        except Exception as _e_m:
                            self.log_to_terminal(f"[MODEL] vyhodnotenie zlyhalo: {_e_m}")
                        return None

                    if self.smart_meter.control_mode == 'PLUS':
                        # PLUS = "Vyp" z dashboardu: striedač musí byť zastavený.
                        # Predtým tu rozhodoval Smart Meter a mohol ho zapnúť.
                        target_on = False
                        self.log_to_terminal("⚡ Smart Meter [PLUS/Vyp]: striedač zastavený")
                    elif self.smart_meter.control_mode in ['SELF_CONSUMPTION', 'UNLIMITED']:
                        target_on = meter_decision['target_on']
                        self.log_to_terminal(f"⚡ Smart Meter [{meter_decision['mode']}]: {meter_decision['reason']}")
                    elif self.smart_meter.control_mode == 'SMART':
                        # SmartAI režim: vybraný model 1-5 má prednosť (v tomto režime
                        # sa modely v appke aj vyberajú), inak rozhoduje AI engine.
                        _mt = _model_target()
                        if _mt is not None:
                            target_on = _mt
                        else:
                            target_on = (ai_decision["inverter_target"] == "ON")
                            self.log_to_terminal(f"🤖 SmartAI [{ai_decision['mode_label']}]: {ai_decision['reason']}")
                    # Ak je zapnutá AUTO AI automatika, vyhodnocujeme action z ai_service
                    elif self.active_model_id in ["AI", ""]:
                        target_on = (ai_decision["inverter_target"] == "ON")
                        self.log_to_terminal(f"🤖 AI [{ai_decision['mode_label']}]: {ai_decision['reason']}")
                    else:
                        # Zjednodusene modely 1-5: rovnaka cesta ako Zap/Vyp —
                        # min/max % z appky, zapis cez TCP a spatne overenie registra.
                        # Predtym model zapisal len RS485 prikazom a spatne sa neoveril.
                        _mt = _model_target()
                        if _mt is not None:
                            target_on = _mt
                        else:
                            target_on = (ai_decision["inverter_target"] == "ON")

                # === MIN OKTE CENA: pod nastavenou hodnotou sa FVE nepredáva do siete ===
                # (platí v AUTO/SMART; ručný Zap z appky ju obíde)
                try:
                    _min_okte = max(0.0, float(getattr(self, 'cloud_min_okte_price', 0.0) or 0.0))
                    _cur_price = float(getattr(self, 'last_live_okte_price', 0.0) or 0.0)
                    if (_min_okte > 0 and _cur_price > 0 and _cur_price < _min_okte
                            and str(getattr(self, 'manual_override', '')).strip().upper() == 'AUTO'):
                        if target_on:
                            self.log_to_terminal(
                                f"☁️ OKTE: cena {_cur_price:.1f} €/MWh < min {_min_okte:.0f} €/MWh — FVE sa nepredáva do siete (Vyp)")
                        target_on = False
                except Exception:
                    pass

                # === ZMENA MODELU ALEBO VYNUTENIA: zapis do DB len pri zmene ===
                # Box tak drzi v DB to, co naozaj pouziva (model, vynutenie, stav).
                try:
                    _sig = (str(self.manual_override or '').strip().upper(),
                            str(self.active_model_id or 'AI').strip().upper(),
                            'ON' if target_on else 'OFF')
                    if _sig != getattr(self, '_applied_sig', None):
                        self._applied_sig = _sig
                        db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_applied_override', ?)", (_sig[0],))
                        db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_applied_model', ?)", (_sig[1],))
                        db_execute("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('last_applied_state', ?)", (_sig[2],))
                        db_execute("UPDATE devices SET active_model_id = ?, manual_override = ?", (_sig[1], _sig[0]))
                        self.log_to_terminal(
                            f"[ZMENA] Model {_sig[1]} / vynutenie {_sig[0]} -> {_sig[2]} (zapisujem do DB)"
                        )
                except Exception as _e_sig:
                    self.log_to_terminal(f"[ZMENA] zapis zmeny zlyhal: {_e_sig}")

                for dev in devices_list:
                    try:
                        brand_id = dev['brand_id']
                        category_id = dev['category_id']
                        model_id = dev['model_id']
                        slave_id = dev['slave_id']
                        
                        cfg = DEVICE_DB.get(brand_id, {}).get('kategorie', {}).get(category_id, {}).get('modely', {}).get(model_id) or {}
                        # Zariadenie nemusi byt v DEVICE_DB (SmartLogger z setupu) —
                        # take sa stale musia vypnut cez TCP, preto netreba preskakovat.
                        if not cfg and not self.is_tcp_device(cfg, dev):
                            continue

                        reg = cfg.get('off') if not target_on else cfg.get('on')
                        val = cfg.get('val_off', 0) if not target_on else cfg.get('val_on', 100)

                        # Zariadenie zo setupu moze mat slave_id = NULL
                        _dev_id = dev.get('id')
                        _dev_label = slave_id if slave_id not in (None, '') else _dev_id

                        if reg is not None and local_ser and local_ser.is_open:
                            # === INTERLOCK: OFF/0% len po overenom citani z tohto zariadenia ===
                            # POZOR: odmietnuty RS485 zapis nesmie preskocit TCP zapis nizsie
                            # (predtym tu bolo 'continue' a Vyp sa na SmartLogger nikdy nedostal).
                            allowed, reason = self._write_allowed(slave_id, 100 if target_on else 0, _dev_id)
                            # Rucny Vyp z appky sa odosle vzdy (aj bez cerstveho citania).
                            if not allowed and not target_on and str(getattr(self, 'manual_override', '')).strip().upper() == 'OFF':
                                self.log_to_terminal(f"[SAFETY] Interlock preskoceny (rucny Vyp z appky): {reason}")
                                allowed = True
                            if not allowed:
                                self.log_to_terminal(f"[SAFETY] 🛑 Vypnutie ID {_dev_label} odmietnute: {reason}")
                            else:
                                if not self.raw_write_register(local_ser, slave_id, reg, val, function_code=6):
                                    self.raw_write_register(local_ser, slave_id, reg, val, function_code=16)

                        # SmartLogger TCP: zapis vykonu na register 40428 pre TOTO zariadenie.
                        # (Predtym to bolo mimo cyklu a bez configu, takze Vyp sa nikdy neposlal.)
                        if self.is_tcp_device(cfg or {}, dev):
                            tcp_ip = ((cfg or {}).get('ip', '') or (cfg or {}).get('tcp_ip', '')
                                      or dev.get('smartlogger_ip', '') or '')
                            if not tcp_ip:
                                _ipr = db_execute("SELECT value FROM system_settings WHERE key = ?",
                                                  ('tcp_ip_%s' % dev.get('id', 0),))
                                if _ipr:
                                    tcp_ip = _ipr[0]['value']
                            if not tcp_ip:
                                _ipr = db_execute("SELECT smartlogger_ip FROM devices WHERE smartlogger_ip IS NOT NULL AND smartlogger_ip != '' LIMIT 1")
                                if _ipr:
                                    tcp_ip = _ipr[0]['smartlogger_ip']
                            if not tcp_ip:
                                _ipr = db_execute("SELECT value FROM system_settings WHERE key = 'smartlogger_ip'")
                                if _ipr:
                                    tcp_ip = _ipr[0]['value']
                            if not tcp_ip:
                                self.log_to_terminal("[TCP WRITE] SmartLogger: chyba IP - režim sa neposlal")
                                self.last_power_write = {'ok': False, 'pct': None,
                                                         'msg': 'SmartLogger IP nie je v DB/setup'}
                            else:
                                # ON = max %, OFF = min % nastavene v appke, AUTO = AI rozhodne
                                # Huawei register 40428 (Active power adjustment %, gain 10, offset -1)
                                _min_pct = max(0.0, min(100.0, float(getattr(self, 'cloud_min_power_pct', 0) or 0)))
                                _max_pct = max(0.0, min(100.0, float(getattr(self, 'cloud_max_power_pct', 100) or 100)))
                                if target_on:
                                    power_pct = _max_pct if _max_pct > 0 else 100.0
                                else:
                                    # Vyp = minimálny výkon nastavený v appke (napr. 7 %).
                                    # Ak min nie je známe, zapíšeme 0 %.
                                    power_pct, _min_src = self._min_power_with_source(_dev_id, slave_id)
                                    self.log_to_terminal(
                                        f"[TCP WRITE] Vyp: zapisujem {power_pct}% "
                                        f"(min z appky: {_min_src}, rezim {self.manual_override})")
                                # Prave bezi test zo setupu — jeho hodnotu neprepisuj.
                                if target_on and self.power_test_hold_until > time.time():
                                    self.log_to_terminal(
                                        f"[TCP WRITE] Drzim hodnotu z testu — nezapisujem {power_pct:.0f} % "
                                        f"(este {int(self.power_test_hold_until - time.time())} s)"
                                    )
                                    continue
                                # === INTERLOCK: vypnutie (0%) len po overenom citani ===
                                if not target_on:
                                    _allowed, _reason = self._write_allowed(slave_id, 0, _dev_id)
                                    # Rucny Vyp z appky (manual_override = OFF) sa musi
                                    # odoslat vzdy — inak interlock (bez cerstveho
                                    # citania) zapis zablokuje a do SmartLogera
                                    # neodide nic, hoci pouzivatel vypol zariadenie.
                                    _manual_off = str(getattr(self, 'manual_override', '')).strip().upper() == 'OFF'
                                    if not _allowed and _manual_off:
                                        self.log_to_terminal(f"[SAFETY] Interlock preskoceny (rucny Vyp z appky): {_reason}")
                                        _allowed = True
                                    if not _allowed:
                                        _unit_lbl = int((cfg or {}).get('unit_id', 0) or 0)
                                        self.log_to_terminal(f"[SAFETY] 🛑 Vypnutie SmartLogger (ID {_dev_label}, Modbus unit {_unit_lbl}) odmietnute: {_reason}")
                                        self.last_power_write = {'ok': False, 'pct': power_pct, 'msg': _reason}
                                        continue
                                reg_val = max(-1000, min(1000, int(power_pct * 10))) & 0xFFFF
                                # Register PRIAMO 40428 (bez offsetu) - presne ako overeny PC skript.
                                # Offset -1 posielal 40427 a SmartLogger vracal exception 04.
                                tcp_addr = int((cfg or {}).get('power_reg_offset', 40428) or 40428)
                                tcp_port = int((cfg or {}).get('tcp_port', 502) or (cfg or {}).get('port', 502) or 502)
                                tcp_unit = int((cfg or {}).get('unit_id', 0) or 0)
                                _did = dev.get('id', 1)
                                if not self.tcp_connections.get(str(_did)) or not self.tcp_connections[str(_did)].get('sock'):
                                    self.tcp_connect(_did, tcp_ip, tcp_port)
                                if self.tcp_write_register(_did, tcp_unit, tcp_addr, reg_val):
                                    # Spatne citanie: potvrdi, ze SmartLogger hodnotu naozaj prebral
                                    _rb_txt = ''
                                    _rb_ok = None
                                    _rb = self.tcp_read_holding_registers(_did, tcp_unit, tcp_addr, 1)
                                    if _rb:
                                        _v = _rb[0] - 65536 if _rb[0] > 32767 else _rb[0]
                                        _rb_pct = _v / 10.0
                                        _rb_txt = f" (register: {_rb_pct:+.1f}%)"
                                        _rb_ok = abs(_rb_pct - power_pct) <= 1.0
                                        self.log_to_terminal(
                                            f"[OVERENIE] {'✅' if _rb_ok else '⚠️'} register {tcp_addr}: "
                                            f"pozadovane {power_pct:.1f}%, precitane {_rb_pct:.1f}%"
                                        )
                                    else:
                                        self.log_to_terminal(
                                            f"[OVERENIE] ⚠️ register {tcp_addr} sa po zapise neda precitat"
                                        )
                                    if _rb_ok is False:
                                        # SmartLogger zapis prijal, ale hned vratil inu hodnotu.
                                        # Nesmieme hlasit uspech - inak log a appka lamu.
                                        self.log_to_terminal(
                                            f"[TCP WRITE] SmartLogger {tcp_ip}: zapis NEPREVZATY - "
                                            f"pozadovane {power_pct}%, SmartLogger drzi {_rb_pct}% "
                                            f"(reg {tcp_addr}, rezim {self.manual_override})"
                                        )
                                        self.last_power_write = {'ok': False, 'pct': power_pct,
                                                                 'verified': False,
                                                                 'msg': f"{tcp_ip}: neprevzate, register {_rb_pct:+.1f}%"}
                                    else:
                                        self.log_to_terminal(f"[TCP WRITE] SmartLogger {tcp_ip}: vykon nastaveny na {power_pct}%{_rb_txt} (rezim {self.manual_override})")
                                        self.last_power_write = {'ok': True, 'pct': power_pct,
                                                                 'verified': _rb_ok,
                                                                 'msg': f"{tcp_ip}: {power_pct}%{_rb_txt}"}
                                else:
                                    self.log_to_terminal(f"[TCP WRITE] SmartLogger {tcp_ip}: zapis ZLYHAL (reg {tcp_addr}, unit {tcp_unit}, hodnota {reg_val})")
                                    self.last_power_write = {'ok': False, 'pct': power_pct,
                                                             'msg': f"{tcp_ip}: zapis ZLYHAL (reg {tcp_addr}, unit {tcp_unit})"}
                    except Exception as e:
                        self.log_to_terminal(f"[TCP WRITE] Chyba zapisu pre ID {dev.get('slave_id')}: {e}")
            except Exception as e:
                self.log_to_terminal(f"Chyba pri vykonávaní riadiacich príkazov: {e}")

    def read_and_sync_devices(self, devices_list):
        try:
            # Oddel TCP zariadenia (SmartLogger) od RS485 (striedace).
            # POZOR: SmartLogger zo setupu casto nema model v DEVICE_DB (config = None),
            # ale je TCP. Predtym sa taketo zariadenie zaradilo do RS485 vetvy,
            # citanie zlyhalo a interlock potom blokol Vyp ("ziadne citanie z ID None").
            tcp_devices = [d for d in devices_list if self.is_tcp_device(d.get('config') or {}, d)]
            rs485_devices = [d for d in devices_list if not self.is_tcp_device(d.get('config') or {}, d)]
            # Viditelna stopa v logu — bez nej sa nedalo zistit, ci sa vobec meria
            try:
                self.log_to_terminal(
                    f"[MERANIE] zariadení: {len(devices_list)} | TCP: {len(tcp_devices)} | RS485: {len(rs485_devices)}"
                )
            except Exception:
                pass
            
            # --- TCP zariadenia (SmartLogger) ---
            for dev in tcp_devices:
                cfg = dev.get('config') or {}
                slave_id = dev['slave_id']
                
                tcp_result = self.read_tcp_device(dev, cfg)
                
                if tcp_result:
                    power_val = tcp_result['power_ac']
                    soc_val = tcp_result['battery_soc']
                    temp_val = tcp_result['temp']
                    freq_val = tcp_result['freq']
                    status_msg = tcp_result['status_msg']
                    # === INTERLOCK: uspesne citanie = odistenie zapisu pre toto zariadenie ===
                    self.read_verified[self._verify_key(slave_id, dev.get('id'))] = time.time()
                    self.read_verified["dev:%s" % dev.get('id')] = time.time()
                    
                    # SmartLogger moze mat pripojene striedace
                    inverters = tcp_result.get('inverters_via_tcp', [])
                    for inv in inverters:
                        inv_sid = inv['slave_id']
                        self.live_data[inv_sid] = {
                            'serial_number': f"TCP-INV-{inv_sid}",
                            'slave_id': inv_sid,
                            'power_ac': inv['power_ac'],
                            'battery_soc': inv['battery_soc'],
                            'temp': 0.0,
                            'freq': 50.0,
                            'status_msg': f'Via SmartLogger ({tcp_result.get("ip", "?")})',
                            'via_smartlogger': True,
                            'power_adjust_pct': tcp_result.get('power_adjust_pct')
                        }
                        try:
                            self.ai_service.learn_from_telemetry(power_ac=inv['power_ac'], battery_soc=inv['battery_soc'])
                        except Exception:
                            pass
                else:
                    power_val = 0.0
                    soc_val = 0.0
                    temp_val = 0.0
                    freq_val = 0.0
                    status_msg = "SmartLogger nedostupný"
                
                self.live_data[slave_id] = {
                    'serial_number': dev['serial_number'],
                    'serial': dev['serial_number'],
                    'smartlogger_sn': (tcp_result.get('smartlogger_sn', '') if tcp_result else ''),
                    'slave_id': slave_id,
                    'power_ac': power_val,
                    'battery_soc': soc_val,
                    'temp': temp_val,
                    'freq': freq_val,
                    'status_msg': status_msg,
                    'power_adjust_pct': (tcp_result.get('power_adjust_pct') if tcp_result else None),
                    '_ts': time.time()
                }

                # Grid bilancia aj pre TCP (SmartLogger) - bez meteru odhad z FVE
                if self.smart_meter and self.smart_meter.meter_mode != 'NONE':
                    try:
                        meter_data = self.smart_meter.get_live_data()
                        self.live_data[slave_id].update({
                            'house_consumption_w': meter_data['house_consumption_w'],
                            'grid_import_w': meter_data['grid_import_w'],
                            'grid_export_w': meter_data['grid_export_w'],
                        })
                    except Exception:
                        pass
                else:
                    est_consumption = float(getattr(self, 'estimated_house_load_w', 800) or 800)
                    balance = power_val - est_consumption
                    self.live_data[slave_id]['grid_import_w'] = round(max(0.0, -balance), 1)
                    self.live_data[slave_id]['grid_export_w'] = round(max(0.0, balance), 1)

                try:
                    self.ai_service.learn_from_telemetry(power_ac=power_val, battery_soc=soc_val, temp=temp_val)
                except Exception:
                    pass

                # Viditelny vysledok merania (raz za cyklus) — P / SOC / SN v logu
                try:
                    self.log_to_terminal(
                        f"[MERANIE] {status_msg} | unit={data_unit} | P={power_val:.0f} W "
                        f"(reg {read_p}) | SOC={soc_val:.0f} % (reg {read_soc}) | "
                        f"ADJ={(str(tcp_result.get('power_adjust_pct')) + chr(37)) if tcp_result.get('power_adjust_pct') is not None else '-'} | "
                        f"SN={(tcp_result.get('smartlogger_sn') or '-')}"
                    )
                except Exception:
                    pass

                self.push_to_cloud(self.live_data[slave_id])
            
            # --- RS485 zariadenia (striedace) ---
            if rs485_devices:
                first_dev = rs485_devices[0]
                baud_rate = first_dev['config'].get('baud', 9600) if first_dev['config'] else 9600
                
                ser = self.get_serial_port(baud_rate)
                if not ser or not ser.is_open:
                    raise Exception("Sériový port nie je otvorený.")
                
                for dev in rs485_devices:
                    slave_id = dev['slave_id']
                    cfg = dev['config']
                    
                    power_val = 0.0
                    soc_val = 0.0
                    temp_val = 0.0
                    freq_val = 0.0
                    status_msg = "Chyba komunikácie (Zbernica offline)"
                    
                    if cfg:
                        reg_p_ac = cfg.get('reg_p_ac', 40525)
                        reg_soc = cfg.get('reg_soc', 40515)
                        
                        read_p = self.raw_read_registers(ser, slave_id, reg_p_ac, 2)
                        if not read_p:
                            read_p = self.raw_read_registers(ser, slave_id, reg_p_ac, 1)
                        read_soc = self.raw_read_registers(ser, slave_id, reg_soc, 1)
                        
                        if read_p:
                            power_val = float(read_p[0])
                            temp_val = 34.2
                            freq_val = 50.01
                            status_msg = "Aktívne pripojenie"
                            # === INTERLOCK: uspesne citanie = odistenie zapisu ===
                            self.read_verified[self._verify_key(slave_id, dev.get('id'))] = time.time()
                            
                        if read_soc:
                            soc_val = float(read_soc[0])

                    self.live_data[slave_id] = {
                    'serial': dev['serial_number'],
                        "serial_number": dev['serial_number'],
                        "slave_id": slave_id,
                        "power_ac": power_val,
                        "battery_soc": soc_val,
                        "temp": temp_val,
                        "freq": freq_val,
                        "status_msg": status_msg,
                        "fw_version": fw_val,
                        "_ts": time.time()
                    }
                    
                    try:
                        self.ai_service.learn_from_telemetry(power_ac=power_val, battery_soc=soc_val, temp=temp_val)
                    except Exception:
                        pass

                    # Pridanie smart meter dát do payloadu pre cloud
                    if self.smart_meter and self.smart_meter.meter_mode != 'NONE':
                        meter_data = self.smart_meter.get_live_data()
                        self.live_data[slave_id].update({
                            'house_consumption_w': meter_data['house_consumption_w'],
                            'grid_import_w': meter_data['grid_import_w'],
                            'grid_export_w': meter_data['grid_export_w'],
                            'meter_control_mode': meter_data['control_mode'],
                        })
                    else:
                        # Bez meteru: bilancia FVE vs. odhad spotreby domacnosti
                        # Odber zo siete = kolko treba dokupit (spotreba - vyroba), min 0
                        # Vyvoz = prebytok (vyroba - spotreba), min 0
                        est_consumption = float(getattr(self, 'estimated_house_load_w', 800) or 800)
                        balance = power_val - est_consumption
                        self.live_data[slave_id]['grid_import_w'] = round(max(0.0, -balance), 1)
                        self.live_data[slave_id]['grid_export_w'] = round(max(0.0, balance), 1)
                        self.live_data[slave_id]['house_consumption_w'] = round(est_consumption, 1)

                    self.push_to_cloud(self.live_data[slave_id])
                        
        except Exception as com_err:
            for dev in devices_list:
                slave_id = dev['slave_id']
                self.live_data[slave_id] = {
                    "serial_number": dev['serial_number'],
                    "serial": dev['serial_number'],
                    "slave_id": slave_id,
                    "power_ac": 0.0,
                    "battery_soc": 0.0,
                    "temp": 0.0,
                    "freq": 0.0,
                    "status_msg": f"Zbernica nedostupná: {com_err}",
                    "fw_version": getattr(self, '_fw_cache', '')
                }
                self.push_to_cloud(self.live_data[slave_id])

    # ========= FAIL-SAFE WATCHDOG: porucha -> 100% vykon; oprava -> navrat stavu =========
    def _set_devices_status(self, status):
        """Zapise stav online/offline do DB pre vsetky zariadenia."""
        try:
            db_execute("UPDATE devices SET status = ?", (status,))
            self._devices_status_cache = status
            return True
        except Exception as e:
            self.log_to_terminal(f"[FAIL-SAFE] Nepodarilo sa nastaviť stav {status}: {e}")
            return False

    def _failsafe_watchdog(self):
        try:
            now_ts = time.time()
            devices_rows = db_execute("SELECT id, slave_id, brand_id, category_id, model_id, connection_type FROM devices")
            any_device = len(devices_rows) > 0
            comm_ok_any = False
            # Cerstvost dat: jeden cyklus moze trvat aj 50 s (citanie SN, sken
            # striedacov, zapis). Preto 45 s bolo primalo — fail-safe zbytocne
            # zapinal 100 % medzi dvoma normalnymi meraniami. 120 s = 3 cykly
            # rezerva; realny vypadok sa stale odhali.
            try:
                _fresh_s = max(120.0, float(self._poll_interval_s()) * 3.0)
            except Exception:
                _fresh_s = 120.0
            # Komunikacia OK = aspon jedno zariadenie ma cerstve live data so spravou o uspechu
            for sid, item in (self.live_data or {}).items():
                msg = str(item.get('status_msg', ''))
                # Uspech = RS485 ("Aktívne pripojenie"), TCP cez SmartLogger ("SmartLogger online")
                # alebo invertor za SmartLoggerom. Predtym sa "SmartLogger online"
                # nepovazovalo za uspech -> fail-safe stale zapinal 100 % aj v noci.
                _msg_ok = (('Akt' in msg and 'pripojenie' in msg) or 'Via SmartLogger' in msg
                           or 'SmartLogger online' in msg)
                if _msg_ok:
                    if now_ts - float(item.get('_ts', 0) or 0) < _fresh_s:
                        comm_ok_any = True
                        break
            
            # --- DETEKCIA PORUCHY: az po 30 s bez komunikacie so SmartLoggerom ---
            if any_device and not comm_ok_any:
                self.comm_fail_count += 1
                if self.comm_fail_since <= 0:
                    self.comm_fail_since = now_ts
                    self.log_to_terminal(
                        f"[FAIL-SAFE] Výpadok komunikácie so SmartLoggerom — čakám {int(self.comm_fail_seconds)} s pred núdzovým režimom"
                    )
            else:
                if self.failsafe_active and comm_ok_any:
                    # PORUCHA SKONCILA -> obnovime stav ako bol pred nou
                    self.log_to_terminal("[FAIL-SAFE] Komunikácia obnovená — obnovujem pôvodný stav regulácie")
                    restored = self.last_good_state or self.snapshot
                    self._apply_restored_state(restored)
                    self.failsafe_active = False
                    self.failsafe_reason = ''
                self.comm_fail_count = 0
                self.comm_fail_since = 0.0
                if comm_ok_any and self._devices_status_cache != 'online':
                    self._set_devices_status('online')
                # Pri zdravej komunikacii si periodicky ukladame zdravy stav (max 1x / 5 min)
                if comm_ok_any and now_ts - float(self.last_good_state.get('ts', 0) or 0) > 300:
                    self._save_last_good_state()
                    self.last_good_state = self._load_last_good_state()
            
            # --- AKTIVACIA STRAZE (OFFLINE + 100% VYKON, BEZ REBOOTU) ---
            _comm_down_s = (now_ts - self.comm_fail_since) if self.comm_fail_since > 0 else 0.0
            if (not self.failsafe_active and any_device
                    and _comm_down_s >= self.comm_fail_seconds):
                self.failsafe_active = True
                self.failsafe_reason = f'Žiadna komunikácia so zariadeniami ({int(_comm_down_s)} s)'
                self.snapshot = self._save_snapshot()
                self.last_good_state = self._load_last_good_state()
                self._set_devices_status('offline')
                self.log_to_terminal(
                    f"[FAIL-SAFE] 🚨 AKTIVOVANÝ: {self.failsafe_reason} — stav OFFLINE, nastavujem 100% výkon"
                )
            
            # --- V 100% REZIME: kazdych 60 s opakovane zapis 100% na vsetky zariadenia ---
            if self.failsafe_active and now_ts - self.failsafe_last_write >= 60:
                self.failsafe_last_write = now_ts
                self.log_to_terminal("[FAIL-SAFE] Opakovaný zápis 100% výkonu (porucha trvá)")
                for r in devices_rows:
                    try:
                        d_row = dict(r)
                        brand = d_row.get('brand_id'); cat = d_row.get('category_id'); model = d_row.get('model_id')
                        cfg = DEVICE_DB.get(brand, {}).get('kategorie', {}).get(cat, {}).get('modely', {}).get(model) or {}
                        slave_id = d_row.get('slave_id')
                        # SmartLogger zo setupu nema model v DEVICE_DB, ale je TCP —
                        # take zariadenie sa nesmie preskocit (inak ostane vypnute/nedojde 100 %).
                        _is_tcp = self.is_tcp_device(cfg, d_row)
                        if not cfg and not _is_tcp:
                            continue
                        on_reg = cfg.get('on')
                        on_val = cfg.get('val_on', 100)
                        if on_reg is not None:
                            ser = self.get_serial_port(int(cfg.get('baud', 9600) or 9600))
                            if ser and ser.is_open:
                                self.raw_write_register(ser, slave_id, on_reg, on_val, function_code=6)
                        # SmartLogger TCP: 100% = 1000 (gain 10), register PRIAMO 40428 (bez offsetu)
                        if _is_tcp:
                            tcp_ip = cfg.get('ip', '') or d_row.get('smartlogger_ip', '') or ''
                            if not tcp_ip:
                                ip_rows = db_execute("SELECT value FROM system_settings WHERE key = 'smartlogger_ip'")
                                if ip_rows: tcp_ip = ip_rows[0]['value']
                            if tcp_ip:
                                dev_id = d_row.get('id', 1)
                                if not self.tcp_connections.get(str(dev_id)) or not self.tcp_connections[str(dev_id)].get('sock'):
                                    try: self.tcp_connect(dev_id, tcp_ip, int(cfg.get('port', 502) or 502))
                                    except Exception: pass
                                tcp_addr = int(cfg.get('power_reg_offset', 40428) or 40428)
                                self.tcp_write_register(dev_id, int(cfg.get('unit_id', 0) or 0), tcp_addr, 1000)
                    except Exception as eD:
                        self.log_to_terminal(f"[FAIL-SAFE] Zápis 100% zlyhal pre {r['slave_id']}: {eD}")
        except Exception as eW:
            self.log_to_terminal(f"[FAIL-SAFE] Watchdog chyba: {eW}")

    def _poll_interval_s(self):
        """Ako casto sa pytame SmartLoggera / striedaca (predvolene 30 s)."""
        try:
            rows = db_execute("SELECT value FROM system_settings WHERE key = 'poll_interval_s'")
            if rows and str(rows[0]['value']).strip():
                return max(30, int(float(rows[0]['value'])))
        except Exception:
            pass
        return 30

    def _live_snapshot(self):
        """Plocha kopla stavu (bez vnorenych objektov) na porovnanie zmien."""
        try:
            return {k: {kk: vv for kk, vv in (v or {}).items()
                        if not isinstance(vv, (dict, list))}
                    for k, v in (self.live_data or {}).items()}
        except Exception:
            return {}

    def start_loop(self):
        last_ctrl_time = 0
        last_read_time = 0.0
        while self.running:
            try:
                if getattr(self, 'paused', False):
                    time.sleep(1)
                    continue
                    
                self.check_self_healing()
                self._failsafe_watchdog()
                
                # Vyčítanie zoznamu zariadení
                rows = db_execute("SELECT * FROM devices")
                devices_list = []
                for r in rows:
                    dev_d = dict(r)
                    brand = dev_d.get('brand_id', '')
                    cat = dev_d.get('category_id', '')
                    model = dev_d.get('model_id', '')
                    dev_d['config'] = DEVICE_DB.get(brand, {}).get('kategorie', {}).get(cat, {}).get('modely', {}).get(model)
                    devices_list.append(dev_d)

                # Aktualizácia smart meradla
                try:
                    self.smart_meter.update(self)
                except Exception as e:
                    self.log_to_terminal(f"Smart Meter update chyba: {e}")

                if devices_list:
                    now_ts = time.time()
                    # 1) Citanie zo SmartLoggera / striedaca v nastavenom intervale (5 min)
                    if now_ts - last_read_time >= self._poll_interval_s():
                        last_read_time = now_ts
                        before = self._live_snapshot()
                        with self.lock:
                            self.read_and_sync_devices(devices_list)
                        after = self._live_snapshot()
                        # 2) Zmena zistena -> zapis/riadenie HNEĎ, nie az v dalsom cykle
                        if before and after and after != before:
                            self.log_to_terminal("[POLL] Zmena zo SmartLoggera/striedaca — zapisujem hneď")
                            last_ctrl_time = now_ts
                            self.process_control_commands()
                    elif now_ts - last_ctrl_time >= 15:
                        last_ctrl_time = now_ts
                        self.process_control_commands()

            except Exception as e:
                self.log_to_terminal(f"Výnimka v riadiacom jadre: {e}")
            
            time.sleep(3)