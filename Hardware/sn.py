#!/usr/bin/env python3
"""
ElvoControll — zistenie SN (ESN) SmartLogera cez Modbus TCP.

Použitie na CM5:
    ~/Hardware/venv/bin/python3 ~/Hardware/sn.py
    ~/Hardware/venv/bin/python3 ~/Hardware/sn.py --ip 192.168.0.10
    ~/Hardware/venv/bin/python3 ~/Hardware/sn.py --ip 192.168.0.10 --save

Skúša registre 40713 (primárny) a 30000 (staršie firmvéry), 10 registrov
ASCII = sériové číslo SmartLogera (ESN). Nič nezapisuje, iba číta;
s --save uloží nájdenú IP a SN do lokálnej DB, aby ich použil celý systém.
"""
import argparse
import os
import socket
import sqlite3
import struct
import sys

BASE = os.path.dirname(os.path.abspath(__file__))
DB = os.path.join(BASE, 'database.db')

SN_REGISTERS = (40713, 30000)
MODEL_REGISTER = 30070


def db_rows(sql, args=()):
    try:
        conn = sqlite3.connect(DB, timeout=5)
        rows = conn.execute(sql, args).fetchall()
        conn.close()
        return rows
    except Exception:
        return []


def db_first(sql, args=()):
    rows = db_rows(sql, args)
    return rows[0][0] if rows else None


def db_exec(sql, args=()):
    try:
        conn = sqlite3.connect(DB, timeout=5)
        conn.execute(sql, args)
        conn.commit()
        conn.close()
        return True
    except Exception as e:
        msg = str(e)
        print(f"  ! DB zápis zlyhal: {msg}")
        if 'readonly' in msg.lower() or 'read-only' in msg.lower():
            print("    DB je len na čítanie (vlastní ju root zo služby). Oprav práva:")
            print("    sudo chown pi:pi ~/Hardware/database.db ~/Hardware/database.db-wal ~/Hardware/database.db-shm 2>/dev/null")
            print("    alebo spusti celý príkaz cez sudo.")
        elif 'no such column' in msg.lower():
            print("    chýba stĺpec — najprv sa musí povoliť zápis do DB (práva vyššie).")
        return False


def read_registers(ip, port, unit, address, count=10, timeout=3.0):
    """Čistý Modbus TCP (FC 3), bez závislosti na pymodbus."""
    sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    sock.settimeout(timeout)
    try:
        sock.connect((ip, int(port)))
        tid = int.from_bytes(os.urandom(2), 'big')
        # MBAP (7 B: tid, protocol, length, unit) + PDU (5 B: FC 3, addr, count)
        packet = struct.pack('>HHHBBHH', tid, 0, 6, unit, 3, address, count)
        sock.sendall(packet)
        resp = sock.recv(512)
        if len(resp) < 9:
            return None
        if resp[7] & 0x80:
            return None  # exception response (zlé unit ID / register)
        if resp[7] != 0x03:
            return None
        byte_count = resp[8]
        regs = []
        for i in range(0, byte_count, 2):
            if 9 + i + 1 < len(resp):
                regs.append((resp[9 + i] << 8) | resp[9 + i + 1])
        return regs or None
    except Exception:
        return None
    finally:
        try:
            sock.close()
        except Exception:
            pass


def regs_to_text(regs):
    chars = []
    for r in regs:
        chars.append((r >> 8) & 0xFF)
        chars.append(r & 0xFF)
    return ''.join(chr(c) for c in chars if 32 <= c < 127).strip()


def main():
    ap = argparse.ArgumentParser(description='Zisti SN (ESN) SmartLogera cez Modbus TCP')
    ap.add_argument('--ip', default='', help='IP SmartLogera (inak sa vezme z DB)')
    ap.add_argument('--port', type=int, default=0, help='TCP port (default 502)')
    ap.add_argument('--unit', type=int, default=-1, help='Modbus unit/slave ID (inak z DB)')
    ap.add_argument('--reg', type=int, default=0, help='Precítat jeden register (diagnostika), napr. 40515')
    ap.add_argument('--count', type=int, default=1, help='Pocet registrov pri --reg')
    ap.add_argument('--save', action='store_true', help='Uložiť nájdenú IP a SN do DB')
    args = ap.parse_args()

    ip = args.ip.strip() or (db_first("SELECT smartlogger_ip FROM devices WHERE smartlogger_ip IS NOT NULL AND smartlogger_ip != '' LIMIT 1") or '')
    if not ip:
        ip = db_first("SELECT value FROM system_settings WHERE key = 'smartlogger_ip'") or ''
    port = args.port or int(db_first("SELECT smartlogger_port FROM devices WHERE smartlogger_port IS NOT NULL LIMIT 1") or 502)
    db_unit = db_first("SELECT modbus_slave_id FROM devices WHERE modbus_slave_id IS NOT NULL LIMIT 1")

    if not ip:
        print('CHYBA: IP SmartLogera nie je v DB. Skús: sn.py --ip 192.168.0.10')
        return 2

    units = []
    if args.unit >= 0:
        units.append(args.unit)
    for u in (db_unit, 205, 0, 1):
        try:
            u = int(u)
        except Exception:
            continue
        if u not in units:
            units.append(u)

    print(f"SmartLogger: {ip}:{port}")
    print(f"Unit ID kandidáti: {units}")

    # Diagnostika jedného registra: sn.py --reg 40515 --count 1
    if args.reg:
        for unit in units:
            regs = read_registers(ip, port, unit, args.reg, args.count)
            print(f"  unit {unit} reg {args.reg} x{args.count} = {regs if regs is not None else 'žiadna odpoveď'}")
        return 0

    sn = ''
    used_unit = None
    for unit in units:
        print(f"  skúšam unit {unit} ... ", end='', flush=True)
        model = read_registers(ip, port, unit, MODEL_REGISTER, 2)
        found = ''
        for reg in SN_REGISTERS:
            regs = read_registers(ip, port, unit, reg, 10)
            if regs:
                text = regs_to_text(regs)
                if text:
                    print(f"register {reg} = '{text}'")
                    found = text
                    break
        if found:
            sn = found
            used_unit = unit
            if model and len(model) >= 2:
                mid = (model[0] << 16) | model[1]
                print(f"  model ID: {mid}")
            else:
                print("  model ID: –")
            break
        print("žiadna odpoveď")

    if not sn:
        print("\nCHYBA: SN sa nepodarilo prečítať.")
        print("   Skontroluj: SmartLogger odpovedá na port 502 (nc -z -w2 IP 502),")
        print("   Modbus TCP je v SmartLoggeri zapnutý a unit ID sedí.")
        return 1

    print(f"\nOK: SN SmartLogera (ESN): {sn}   [unit {used_unit}]")

    if args.save:
        # stlpec smartlogger_sn nemusi v lokalnej DB existovat (starsie instalacie)
        # — pridame ho len ked chyba, inak SQLite vrati "duplicate column name"
        cols = [str(r[1]) for r in db_rows("PRAGMA table_info(devices)")]
        if cols and 'smartlogger_sn' not in cols:
            db_exec("ALTER TABLE devices ADD COLUMN smartlogger_sn VARCHAR(64) DEFAULT ''")
        ok1 = db_exec("UPDATE devices SET smartlogger_sn = ?, smartlogger_ip = ?, smartlogger_port = ?", (sn[:64], ip, port))
        ok2 = db_exec("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('smartlogger_ip', ?)", (ip,))
        ok3 = db_exec("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('smartlogger_port', ?)", (str(port),))
        print("   uložené do DB: " + ("áno" if (ok1 and ok2 and ok3) else "čiastočne"))
        print("   reštart služby:  sudo systemctl restart elvosolar")
    else:
        print("   (nič neuložené — spusti s --save, aby si to uložil do DB)")
    return 0


if __name__ == '__main__':
    sys.exit(main())
