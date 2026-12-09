# Hardware/system_service.py

import subprocess
import socket
import time
import os
import re
import shutil
from Config import COMMON_APNS

class SystemService:
    @staticmethod
    def get_mac_suffix() -> str:
        try:
            for interface in ['wlan0', 'eth0']:
                path = f"/sys/class/net/{interface}/address"
                if os.path.exists(path):
                    with open(path, 'r') as f:
                        mac = f.read().strip().replace(':', '')
                        if mac: return mac[-6:].upper()
            
            if os.path.exists("/sys/class/net/"):
                for interface in sorted(os.listdir("/sys/class/net/")):
                    if interface.startswith(('veth', 'docker', 'br-', 'lo')):
                        continue
                    path = f"/sys/class/net/{interface}/address"
                    if os.path.exists(path):
                        with open(path, 'r') as f:
                            mac = f.read().strip().replace(':', '')
                            if mac and len(mac) >= 6: return mac[-6:].upper()
        except Exception:
            pass
        return "UNKNOWN"

    @staticmethod
    def test_internet_connection() -> bool:
        # Skutocny test internetu: TCP 443 + DNS + TLS. Iba TCP na 8.8.8.8:53
        # casto zlyha (blokovany DNS/ICMP v sieti), hoci internet funguje — z toho
        # bol falosny net_error a oranzove blikanie.
        import ssl
        for host, port in (("1.1.1.1", 443), ("8.8.8.8", 443), ("8.8.8.8", 53)):
            try:
                with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
                    s.settimeout(2.5)
                    s.connect((host, port))
                    return True
            except Exception:
                continue
        for name in ("www.google.com", "cloudflare.com"):
            try:
                socket.getaddrinfo(name, 443)
                ctx = ssl.create_default_context()
                with socket.create_connection((name, 443), timeout=4) as sock:
                    with ctx.wrap_socket(sock, server_hostname=name):
                        return True
            except Exception:
                continue
        return False

    @staticmethod
    def scan_wifi_networks():
        if not shutil.which("nmcli"):
            return [{"ssid": "nmcli nedostupný", "signal": 100, "secure": True}]
        
        try:
            subprocess.run(["nmcli", "device", "wifi", "rescan"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=4)
        except Exception:
            pass
        
        try:
            output = subprocess.check_output(
                ["nmcli", "-f", "SSID,SIGNAL,SECURITY", "device", "wifi", "list"],
                universal_newlines=True, timeout=5
            )
            networks = []
            seen_ssids = set()
            lines = output.strip().split('\n')
            
            if len(lines) > 1:
                for line in lines[1:]:
                    parts = re.split(r'\s{2,}', line.strip())
                    if len(parts) >= 2 and parts[0] and parts[0] != '--':
                        ssid = parts[0]
                        try: signal = int(parts[1])
                        except ValueError: signal = 50
                        secure = "WPA" in parts[2] if len(parts) > 2 else True
                        
                        if ssid not in seen_ssids:
                            seen_ssids.add(ssid)
                            networks.append({"ssid": ssid, "signal": signal, "secure": secure})
            return sorted(networks, key=lambda x: x['signal'], reverse=True)
        except Exception:
            return [{"ssid": "Chyba skenovania", "signal": 0, "secure": True}]

    # ---------- WiFi: pripojenie pre ROZNE sifrovanie (WPA/WPA2, WPA3/SAE, WEP, otvorena) ----------
    @staticmethod
    def _wifi_iface() -> str:
        """Prve WiFi rozhranie (zvycajne wlan0)."""
        try:
            out = subprocess.check_output(["nmcli", "-t", "-f", "DEVICE,TYPE", "device", "status"],
                                           text=True, timeout=6)
            for line in out.splitlines():
                if line.rstrip().endswith(":wifi"):
                    return line.split(":", 1)[0]
        except Exception:
            pass
        return "wlan0"

    @staticmethod
    def _wifi_list(iface: str):
        """[(ssid, security)] z nmcli (SSID moze obsahovat ':' — nmcli ho escapuje ako '\\:')."""
        try:
            out = subprocess.check_output(
                ["nmcli", "-t", "-f", "SSID,SECURITY", "device", "wifi", "list", "ifname", iface],
                text=True, timeout=10)
        except Exception:
            return []
        rows = []
        for line in out.splitlines():
            if ":" not in line:
                continue
            name, sec = line.rsplit(":", 1)
            rows.append((name.replace("\\:", ":"), (sec or "").strip()))
        return rows

    @staticmethod
    def _wifi_security(ssid: str, iface: str) -> str:
        """SECURITY danej SSID (napr. 'WPA2 WPA3', 'WPA2 802.1X', '' alebo '--' = otvorena)."""
        try:
            subprocess.run(["nmcli", "device", "wifi", "rescan", "ifname", iface],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=5)
        except Exception:
            pass
        for _ in range(2):
            for name, sec in SystemService._wifi_list(iface):
                if name == ssid:
                    return "" if sec == "--" else sec
            time.sleep(2)
        return ""

    @staticmethod
    def _wifi_visible(ssid: str, iface: str) -> bool:
        rows = SystemService._wifi_list(iface)
        if not rows:
            return True  # nevieme → netvrdime ze je skryta
        return any(name == ssid for name, _ in rows)

    @staticmethod
    def _wifi_active_ssid(iface: str) -> str:
        try:
            out = subprocess.check_output(
                ["nmcli", "-t", "-f", "ACTIVE,SSID", "device", "wifi", "list", "ifname", iface],
                text=True, timeout=10)
            for line in out.splitlines():
                if line.startswith(("yes:", "ano:")):
                    return line.split(":", 1)[1].replace("\\:", ":")
        except Exception:
            pass
        return ""

    @staticmethod
    def wifi_link_ok() -> bool:
        """WiFi je realne pripojena: ma nazov siete, IP adresu a DNS funguje.

        Sluzi na to, aby sa 'cloud/smartlogger neodpoveda' nemylil s vypadkom
        internetu. Pri dobrom WiFi signali tak LED nesvieti oranzovo a CM5
        sa zbytocne nerestartuje.
        """
        try:
            iface = SystemService._wifi_iface()
            if not SystemService._wifi_active_ssid(iface):
                return False
            if not SystemService._wifi_wait_ip(iface, seconds=2):
                return False
            for name in ("github.com", "www.google.com"):
                try:
                    socket.getaddrinfo(name, 443)
                    return True
                except Exception:
                    continue
        except Exception:
            pass
        return False

    @staticmethod
    def _wifi_wait_ip(iface: str, seconds: int = 15) -> str:
        for _ in range(seconds):
            try:
                out = subprocess.check_output(
                    ["nmcli", "-t", "-f", "IP4.ADDRESS", "device", "show", iface],
                    text=True, timeout=6)
                for line in out.splitlines():
                    if not line.strip():
                        continue
                    ip = line.split(":", 1)[-1].split("/")[0].strip()
                    if ip and not ip.startswith("169.254.") and ip != "--":
                        return ip
            except Exception:
                pass
            time.sleep(1)
        return ""

    @staticmethod
    def _wifi_delete_ssid_profiles(ssid: str) -> None:
        """Zmaze vsetky ulozene NM profily pre dane SSID.

        Stary profil (napr. z 'nmcli device wifi connect') s nespravnym
        zabezpecenim brani pripojeniu k WPA3/WPA2 sieti — NM ho pouzije
        namiesto noveho a spojenie zlyha.
        """
        try:
            out = subprocess.check_output(
                ["nmcli", "-t", "-f", "NAME,TYPE", "connection", "show"],
                text=True, timeout=10)
        except Exception:
            return
        for line in out.splitlines():
            if not line.endswith(":802-11-wireless"):
                continue
            name = line.rsplit(":", 1)[0].replace("\\:", ":")
            if name.startswith("Hotspot"):
                continue
            try:
                cur = subprocess.check_output(
                    ["nmcli", "-g", "802-11-wireless.ssid", "connection", "show", "id", name],
                    text=True, timeout=6).strip()
            except Exception:
                continue
            if cur.replace("\\:", ":") == ssid:
                subprocess.run(["nmcli", "connection", "delete", "id", name],
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10)

    @staticmethod
    def _stop_own_ap() -> bool:
        """Vypne vlastny setup AP (ElvoControll-Setup), ak prave bezi.

        Kym je karta v AP rezime, okolie nenaskenuje — cielova siet sa potom
        'nenajde' ('The Wi-Fi network could not be found', 'key-mgmt property
        is missing'), hoci telefon hotspot vysiela.
        """
        stopped = False
        try:
            out = subprocess.check_output(
                ["nmcli", "-t", "-f", "NAME,TYPE", "connection", "show", "--active"],
                text=True, timeout=8)
        except Exception:
            return False
        for line in out.splitlines():
            if not line.rstrip().endswith(":802-11-wireless"):
                continue
            name = line.rsplit(":", 1)[0].replace("\\:", ":")
            if name.startswith("Hotspot") or name.lower().startswith("elvocontroll"):
                subprocess.run(["nmcli", "connection", "down", "id", name],
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=25)
                stopped = True
        if stopped:
            time.sleep(2)  # karta potrebuje chvilu, kym prepne z AP do klienta
        return stopped

    @staticmethod
    def connect_wifi(ssid: str, password: str, progress=None) -> dict:
        """Pripoji WiFi nezavisle od sifrovania.

        'nmcli device wifi connect SSID password PASS' zlyhava na WPA3-only (SAE),
        WEP a skrytych sietach — preto sa profil vytvori podla SECURITY zo skenu
        a skusi sa aj zalozny variant.
        """
        ssid = (ssid or "").strip()
        password = password or ""
        if not ssid:
            return {"status": "error", "message": "Chyba nazov Wi-Fi (SSID)."}
        if not shutil.which("nmcli"):
            return {"status": "error", "message": "nmcli nie je v systeme dostupny."}

        iface = SystemService._wifi_iface()
        # V AP rezime karta okolie nenaskenuje - setup AP preto pred skenovanim
        # vypneme a po neuspesnom pripojeni ho znovu zapneme.
        ap_was_on = SystemService._stop_own_ap()
        try:
            subprocess.run(["nmcli", "radio", "wifi", "on"],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=8)
        except Exception:
            pass
        sec = SystemService._wifi_security(ssid, iface)
        low = sec.lower()

        if "802.1x" in low:
            return {"status": "error",
                    "message": "Siet '" + ssid + "' pouziva WPA2/WPA3-Enterprise (802.1X) — treba meno aj heslo z IT. "
                               "Pouzi WPA2/WPA3-Personal siet alebo kabel."}
        if not password and ("wpa" in low or "wep" in low):
            return {"status": "error", "message": "Siet '" + ssid + "' je zabezpecena (" + sec + ") — zadaj heslo."}

        # WPA2-Personal aj WPA3-Personal: poradie podla SECURITY zo skenu.
        # WPA3-only = SAE, WPA2 = PSK, WPA2+WPA3 (transition) = skusia sa obe.
        if "wep" in low:
            plan = ["wep"]
        elif not sec:
            # skryta/neznama siet: s heslom je takmer isto WPA2/WPA3, bez hesla otvorena
            plan = ["wpa-psk", "sae"] if password else ["open"]
        else:
            # WPA2-Personal (PSK) je prve - na tejto sieti sa box pripaja.
            # WPA3 (SAE) ostava ako druhy pokus pre WPA3-only siete.
            plan = ["wpa-psk", "sae"]
        profile = "elvo-" + re.sub(r"[^A-Za-z0-9_.-]+", "_", ssid)[:40]
        hidden = not SystemService._wifi_visible(ssid, iface)
        # Stare profily pre tuto SSID (ine zabezpecenie) musia prec, inak NM
        # pouzije ich a novy (SAE/PMF) profil sa nikdy neaktivuje.
        SystemService._wifi_delete_ssid_profiles(ssid)
        attempts = []

        def _note(text):
            """Priebeh pripajania (setup ho zobrazi pocas cakania)."""
            if not progress:
                return
            try:
                progress(text)
            except Exception:
                pass

        labels = {"wpa-psk": "WPA2-Personal (PSK)", "sae": "WPA3-Personal (SAE)",
                  "open": "otvorena siet", "wep": "WEP"}

        # POZOR: NetworkManager ma pmf 0=default, 1=disable, 2=optional, 3=required.
        # Stary kod posielal 'pmf 1' (vypnute PMF) a 'pmf 2' (optional). Niektore
        # verzie NM to pri 'connection add' odmietnu chybou
        # "802-11-wireless-security.pmf: ..." a WPA3 profil sa nikdy nevytvori.
        # Preto sa pmf do 'add' nedava; SAE si PMF zapne sam (standard ho pyta).
        def _build_add(km, is_hidden):
            cmd = ["nmcli", "connection", "add", "type", "wifi", "ifname", iface,
                   "con-name", profile, "ssid", ssid,
                   "connection.autoconnect", "yes",
                   "connection.autoconnect-priority", "10",
                   "ipv4.method", "auto", "ipv6.method", "auto"]
            if is_hidden:
                cmd += ["802-11-wireless.hidden", "yes"]
            if km == "wpa-psk":
                cmd += ["wifi-sec.key-mgmt", "wpa-psk", "wifi-sec.psk", password]
            elif km == "sae":
                cmd += ["wifi-sec.key-mgmt", "sae", "wifi-sec.psk", password]
            elif km == "wep":
                cmd += ["wifi-sec.key-mgmt", "none", "wifi-sec.wep-key0", password,
                        "wifi-sec.wep-key-type", "1"]
            return cmd

        def _attempt(km, is_hidden):
            """Vrati (True, IP) alebo (False, kratka chyba)."""
            try:
                subprocess.run(["nmcli", "connection", "delete", profile],
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10)
                r = subprocess.run(_build_add(km, is_hidden), stdout=subprocess.PIPE,
                                   stderr=subprocess.PIPE, text=True, timeout=20)
                if r.returncode != 0:
                    return False, "profil sa nevytvoril: " + (r.stderr or "").strip()[:80]
                if km == "sae":
                    # najlepsie usilie: PMF optional; ked to NM nepozna, ignoruj
                    subprocess.run(["nmcli", "connection", "modify", profile,
                                    "wifi-sec.pmf", "2"],
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10)
                up = subprocess.run(["nmcli", "connection", "up", profile],
                                    stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=30)
                # Uspech = sme REALNE na tejto SSID. 'connection up' casto vrati
                # chybu len kvoli DHCP, hoci asociacia (WPA3 SAE) presla.
                active = SystemService._wifi_active_ssid(iface)
                if active == ssid or up.returncode == 0:
                    ip = SystemService._wifi_wait_ip(iface)
                    if active == ssid or ip:
                        return True, ip
                return False, (up.stderr or "").strip()[:80] or "pripojenie zlyhalo"
            except Exception as e:
                return False, str(e)[:80]

        for km in plan:
            _note("Skusam " + labels.get(km, km) + "…")
            ok_try, info = _attempt(km, hidden)
            if ok_try:
                return {"status": "success",
                        "message": "Pripojenie k Wi-Fi '" + ssid + "' uspesne" + ((" · IP " + info) if info else ""),
                        "ssid": ssid, "ip": info, "key_mgmt": km}
            attempts.append(labels.get(km, km) + ": " + info)
            # "network could not be found" = siet je skryta alebo mimo dosahu.
            if "not found" in info.lower() or "could not be found" in info.lower():
                _note("Skusam " + labels.get(km, km) + " ako skrytu siet…")
                ok_try, info = _attempt(km, True)
                if ok_try:
                    return {"status": "success",
                            "message": "Pripojenie k Wi-Fi '" + ssid + "' uspesne" + ((" · IP " + info) if info else ""),
                            "ssid": ssid, "ip": info, "key_mgmt": km, "hidden": True}
                attempts.append(labels.get(km, km) + " (skryta): " + info)

        # zalozny klasicky pokus (starsie NetworkManager verzie)
        try:
            subprocess.run(["nmcli", "device", "wifi", "rescan", "ifname", iface],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=6)
            cmd = ["nmcli", "device", "wifi", "connect", ssid, "ifname", iface]
            if password:
                cmd += ["password", password]
            res = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=30)
            if res.returncode == 0:
                ip = SystemService._wifi_wait_ip(iface)
                return {"status": "success",
                        "message": "Pripojenie k Wi-Fi '" + ssid + "' uspesne" + ((" · IP " + ip) if ip else ""),
                        "ssid": ssid, "ip": ip}
            attempts.append("nmcli connect: " + (res.stderr or "").strip()[:80])
        except Exception as e:
            attempts.append("nmcli connect: " + str(e)[:80])

        if ap_was_on:
            # AP vratime, nech sa box da najst aj bez kabla (Wi-Fi stale nie je).
            try:
                SystemService.start_ap_mode()
            except Exception:
                pass

        # Diagnostika: co karta realne vidi. Bez toho sa neda zistit, ci je
        # problem v hesle, v pasme (2,4/5 GHz) alebo v ovladaci.
        diag = []
        try:
            diag.append(subprocess.check_output(["nmcli", "--version"], text=True, timeout=6).strip())
        except Exception:
            pass
        try:
            wv = subprocess.check_output(["wpa_supplicant", "-v"], stderr=subprocess.STDOUT,
                                         text=True, timeout=6)
            diag.append((wv.splitlines() or [""])[0].strip())
        except Exception:
            pass
        try:
            rows = SystemService._wifi_list(iface)
            diag.append("karta " + iface + " vidi " + str(len(rows)) + " sieti")
            if rows:
                diag.append("napr. " + ", ".join(n for n, _ in rows[:3]))
        except Exception:
            pass

        hint = ""
        if sec == "":
            hint = " CM5 tuto siet nevidi - skontroluj, ci je hotspot zapnuty a v pasme 2,4 GHz."

        # Kratka citatelna hlaska + detail pre setup (ten ho ukaze malym pismom).
        return {"status": "error",
                "message": "Pripojenie k '" + ssid + "' zlyhalo (" + (sec or "nezname sifrovanie") + "). "
                           "CM5 skusil " + " aj ".join(labels.get(k, k) for k in plan) + "." + hint,
                "detail": " | ".join(attempts[-3:]) + " || " + " | ".join(diag)}

    @staticmethod
    def ensure_wifi_connected(progress=None) -> dict:
        """Ak WiFi vypadne, skusi znovu pripojit ulozeny profil.

        Vola sa kazdu minutu z cloud_sync_loop. Nic nerobi, ked je wlan0
        pripojene (aj na hotspot) alebo ked nie je ulozeny ziaden profil.
        """
        if not shutil.which("nmcli"):
            return {"status": "unavailable"}
        iface = SystemService._wifi_iface()
        active = SystemService._wifi_active_ssid(iface)
        if active:
            return {"status": "connected", "ssid": active}
        names = []
        try:
            out = subprocess.check_output(
                ["nmcli", "-t", "-f", "NAME,TYPE,AUTOCONNECT", "connection", "show"],
                text=True, timeout=10)
            for line in out.splitlines():
                if not line.endswith(":802-11-wireless:yes"):
                    continue
                name = line.rsplit(":", 2)[0].replace("\\:", ":")
                if name.startswith("Hotspot") or not name:
                    continue
                names.append(name)
        except Exception:
            names = []
        if not names:
            return {"status": "no_profile"}
        # Najprv profily vytvorene setupom (elvo-*), potom ostatne
        names.sort(key=lambda n: (not n.startswith("elvo-"), n))
        errs = []
        for name in names[:3]:
            try:
                subprocess.run(["nmcli", "device", "wifi", "rescan", "ifname", iface],
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=6)
            except Exception:
                pass
            try:
                r = subprocess.run(["nmcli", "connection", "up", "id", name],
                                   stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=35)
            except Exception as e:
                errs.append(name + ": " + str(e)[:60])
                continue
            if r.returncode == 0 or SystemService._wifi_active_ssid(iface):
                ip = SystemService._wifi_wait_ip(iface, 10)
                return {"status": "connected",
                        "ssid": SystemService._wifi_active_ssid(iface),
                        "ip": ip, "profile": name}
            errs.append(name + ": " + (r.stderr or "").strip()[:60])
        try:
            subprocess.run(["nmcli", "device", "connect", iface],
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=35)
        except Exception:
            pass
        if SystemService._wifi_active_ssid(iface):
            return {"status": "connected", "ssid": SystemService._wifi_active_ssid(iface),
                    "ip": SystemService._wifi_wait_ip(iface, 10)}
        return {"status": "error", "message": " | ".join(errs[-3:])}

    @staticmethod
    def start_ap_mode(ssid: str = "ElvoControll-Setup", password: str = "elvo1234") -> dict:
        """Vytvori WiFi hotspot pre pocatecne nastavenie zariadenia."""
        if not shutil.which("nmcli"):
            return {"status": "error", "message": "nmcli nie je dostupny."}
        try:
            # Vytvor AP hotspot
            res = subprocess.run([
                "nmcli", "device", "wifi", "hotspot", 
                "ifname", "wlan0", 
                "ssid", ssid, 
                "password", password
            ], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=15)
            
            if res.returncode == 0:
                return {
                    "status": "success", 
                    "message": f"AP hotspot vytvoreny: {ssid}",
                    "ssid": ssid,
                    "password": password,
                    "ip": "192.168.4.1"
                }
            return {"status": "error", "message": f"AP vytvorenie zlyhalo: {res.stderr}"}
        except Exception as e:
            return {"status": "error", "message": str(e)}

    @staticmethod
    def stop_ap_mode() -> dict:
        """Zastavi AP hotspot."""
        if not shutil.which("nmcli"):
            return {"status": "error", "message": "nmcli nie je dostupny."}
        try:
            subprocess.run(["nmcli", "connection", "delete", "Hotspot"], 
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10)
            return {"status": "success", "message": "AP hotspot zastaveny"}
        except Exception as e:
            return {"status": "error", "message": str(e)}

    @staticmethod
    def check_wifi_configured() -> bool:
        """Skontroluje ci je WiFi nakonfigurovane."""
        if not shutil.which("nmcli"):
            return False
        try:
            res = subprocess.run([
                "nmcli", "-t", "-f", "NAME,TYPE", "connection", "show"
            ], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=5)
            # Ak je aspon jedno WiFi pripojenie okrem Hotspotu
            for line in res.stdout.strip().split('\n'):
                if '802-11-wireless' in line and 'Hotspot' not in line:
                    return True
            return False
        except:
            return False

    @staticmethod
    def configure_cellular(apn: str) -> dict:
        if not shutil.which("nmcli"):
            return {"status": "error", "message": "nmcli nedostupný."}
        try:
            subprocess.run(["nmcli", "connection", "modify", "GSM_Modem", "gsm.apn", apn], capture_output=True, timeout=6)
            res = subprocess.run(["nmcli", "connection", "up", "GSM_Modem"], capture_output=True, text=True, timeout=12)
            if res.returncode == 0:
                return {"status": "success", "message": f"Pripojené k APN: {apn}."}
            return {"status": "error", "message": res.stderr.strip()}
        except Exception as e:
            return {"status": "error", "message": str(e)}

    @staticmethod
    def auto_fallback_cellular() -> dict:
        for apn in COMMON_APNS:
            SystemService.configure_cellular(apn)
            time.sleep(5)
            if SystemService.test_internet_connection():
                return {"status": "success", "apn": apn}
        return {"status": "error", "message": "Záložné LTE pripojenie zlyhalo."}

    @staticmethod
    def setup_mdns(serial_number: str) -> dict:
        try:
            clean_sn = re.sub(r'[^a-zA-Z0-9-]', '', serial_number).lower()
            subprocess.run(["sudo", "hostnamectl", "set-hostname", clean_sn], capture_output=True, timeout=5)
            return {"status": "success", "hostname": f"{clean_sn}.local"}
        except Exception as e:
            return {"status": "error", "message": str(e)}