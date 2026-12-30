# Hardware/led_service.py
# =============================================================================
#  SK6812 RGBW — 3 stavové LED (Waveshare CM5 / Raspberry Pi 5)
# =============================================================================
#  Zapojenie:
#    - z 60-LED pásku SK6812 RGBW sú použité len 3 LED (3 ks vystrihnuté/za sebou)
#    - DIN prvej LED = GPIO 27 (pin 13 na 40-pinovom konektore)
#    - 5 V z vlastného zdroja, GND pásku a GND CM5 spoločná
#  Protokol: 800 kHz, 4 bajty na LED v poradí G, R, B, W (SK6812 RGBW)
#
#  Ako sa to riadi na Pi 5 / CM5:
#    Pi 5 nemá starú PWM/DMA cestu (rpi_ws281x ani pigpio tam nefungujú).
#    Používame kernel PIO overlay, ktorý vie hocijaký GPIO vrátane 27:
#
#        /boot/firmware/config.txt:
#        dtoverlay=ws2812-pio,gpio=27,num_leds=3,rgbw
#
#    Po reštarte vznikne /dev/leds0 a zapisujú sa doň surové bajty (4 na LED).
#    Časovanie rieši RP1 PIO, nie Python — žiadne blikanie ani záseky.
#
#  Voliteľné premenné prostredia:
#    SK6812_PIN=27            dátový GPIO
#    SK6812_LEDS=3            počet LED (3)
#    SK6812_DEVICE=/dev/leds0 zariadenie kernel drivera
#    SK6812_BRIGHTNESS=100    predvolený jas v %
#    SK6812_ALLOW_BITBANG=0   1 = povolí záložný bit-bang GPIO (len núdzovo)
#    SK6812_ORDER=rgbw        poradie bajtov pre surové drivery (rgbw = overlay, grbw = pásek)
# =============================================================================

import math
import os
import time
import threading
import logging

logger = logging.getLogger("LED")

# ─── KONFIGURÁCIA ────────────────────────────────────────────────────────────
DATA_PIN = int(os.environ.get("SK6812_PIN", "27"))
NUM_LEDS = int(os.environ.get("SK6812_LEDS", "3"))
LED_DEVICE = os.environ.get("SK6812_DEVICE", "/dev/leds0")
DEFAULT_BRIGHTNESS = int(os.environ.get("SK6812_BRIGHTNESS", "100"))
ALLOW_BITBANG = os.environ.get("SK6812_ALLOW_BITBANG", "0") == "1"
# Poradie bajtov, aké čaká hardvér za surovými drivermi (kernel overlay / SPI / bit-bang).
# Interný frame je vždy G,R,B,W (SK6812 GRBW pásek), overlay ws2812-pio,rgbw chce R,G,B,W.
HW_ORDER = os.environ.get("SK6812_ORDER", "rgbw").strip().lower()
RENDER_FPS = 30

OVERLAY_HINT = f"dtoverlay=ws2812-pio,gpio={DATA_PIN},num_leds={NUM_LEDS},rgbw"

# (r, g, b, w) 0-255
BLACK = (0, 0, 0, 0)
BLUE = (0, 0, 255, 0)
DEEP_BLUE = (0, 0, 170, 0)
CYAN = (0, 255, 255, 0)
AZURE = (0, 130, 255, 0)
PURPLE = (150, 0, 255, 0)
GREEN = (0, 255, 0, 0)
AMBER = (255, 140, 0, 0)
MAGENTA = (255, 0, 120, 0)
RED = (255, 0, 0, 0)
RED_ORANGE = (255, 40, 0, 0)
WHITE = (0, 0, 0, 255)

# Informačné stavy — dajú sa vypnúť v nastaveniach (LED potom nebliká pri každej komunikácii)
INFO_STATES = ("bus", "app")

# ─── DIAGNOSTIKA ─────────────────────────────────────────────────────────────
# Priečinok s dôkazmi, prečo LED svieti tak, ako svieti (aby sa chyba dala rozlíšiť).
DIAG_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), "diagnostics")
DIAG_README = """ElvoControll — diagnostika LED a cien
====================================

README.txt          tento súbor
led.log             história stavov LED: čas, stav, dôvod (posledné zmeny)
led_last.json       aktuálny stav LED + dôvod (pre appku aj rýchlu kontrolu)
okte_prices.json    posledné ceny OKTE, ktoré box stiahol (dnes + zajtra)

Farby a význam:
  ZELENÁ ticho svieti           = všetko OK (SmartLogger odpovedá, cloud beží)
  JANTÁROVÁ 4× blik             = chyba WiFi / internetu (net_error)
  ČERVENÁ 3× blik               = chyba komunikácie so SmartLoggerom (bus_error)
  ČERVENÁ ticho svieti           = porucha striedača (inverter_fault)
  JANTÁROVÁ ticho svieti         = varovanie: vysoká teplota / nízke SOC
  MODRÁ 2× blik                  = bez dát / prvé spustenie
  RUŽOVÁ 2× blik                = prebieha test 2 / overenie konfigurácie (test)

Rýchla kontrola:
  curl -s localhost/api/led/status
  cat ~/Hardware/diagnostics/led_last.json
  tail -n 20 ~/Hardware/diagnostics/led.log
"""


def _diag_path(name):
    try:
        os.makedirs(DIAG_DIR, exist_ok=True)
        return os.path.join(DIAG_DIR, name)
    except Exception:
        return None


def ensure_diagnostics():
    """Priečinok diagnostics musí existovať vždy — aj pred prvým OKTE sťahovaním."""
    try:
        readme = _diag_path("README.txt")
        if readme and not os.path.exists(readme):
            with open(readme, "w", encoding="utf-8") as f:
                f.write(DIAG_README)
        okte = _diag_path("okte_prices.json")
        if okte and not os.path.exists(okte):
            with open(okte, "w", encoding="utf-8") as f:
                f.write('{"prices": [], "avg": 0, "min": 0, "max": 0}')
    except Exception:
        pass


ensure_diagnostics()   # priečinok + README + okte_prices.json existujú od štartu


def _diag_log_led(code, note=""):
    """Zapíše každú zmenu LED (čas, stav, dôvod) — z toho je vidieť, čo zlyhalo."""
    try:
        readme = _diag_path("README.txt")
        if readme and not os.path.exists(readme):
            with open(readme, "w", encoding="utf-8") as f:
                f.write(DIAG_README)
        path = _diag_path("led.log")
        if not path:
            return
        try:
            if os.path.getsize(path) > 300000:
                os.replace(path, path + ".1")
        except Exception:
            pass
        spec = STATE_TABLE.get(code, STATE_TABLE.get("off", {}))
        meaning = spec.get("meaning", "")
        with open(path, "a", encoding="utf-8") as f:
            f.write("%s\t%s\t%s\t%s\n" % (time.strftime("%Y-%m-%d %H:%M:%S"), code, note, meaning))
        last = _diag_path("led_last.json")
        if last:
            import json as _json
            with open(last, "w", encoding="utf-8") as f:
                _json.dump({"at": time.strftime("%Y-%m-%d %H:%M:%S"), "state": code,
                            "label": spec.get("label", ""), "note": note,
                            "meaning": meaning}, f, ensure_ascii=False)
    except Exception:
        pass

# =============================================================================
#  SLOVNÍK SVETLA — každý stav má farbu, vzor a význam
# =============================================================================
#  effect: solid | breathe | blink | chase | off
#  blink:  (počet bliknutí, svieti s, pauza s, medzera medzi bliknutiami s)
STATE_TABLE = {
    "off": dict(
        color=BLACK, effect="off", label="Vypnuté",
        meaning="Pásek nesvieti.",
    ),
    "boot": dict(
        color=BLUE, effect="solid", label="Štart",
        meaning="Modrá stále svieti rovnakým jasom = systém sa spúšťa (boot).",
    ),
    "no_data": dict(
        color=BLUE, effect="blink", blink=(2, 0.6, 0.4, 0.6),
        label="Bez dát",
        meaning="Celý rad bliká modro (2×) = prvé spustenie / v databáze ešte nie sú žiadne dáta.",
    ),
    "setup": dict(
        color=CYAN, effect="blink", blink=(2, 0.25, 0.25, 1.2),
        label="Setup",
        meaning="Azúrová 2× blik = zariadenie čaká na nastavenie (setup režim).",
    ),
    "ap_mode": dict(
        color=CYAN, effect="blink", blink=(1, 0.1, 0.1, 0.25),
        label="WiFi AP",
        meaning="Azúrová rýchlo bliká = WiFi hotspot pre nastavenie je aktívny.",
    ),
    "connecting": dict(
        color=GREEN, effect="solid", label="Pripájanie",
        meaning="Zelená ticho svieti = systém sa pripája (žiadne modré preblikávanie).",
    ),
    "cloud": dict(
        color=AZURE, effect="solid", label="Cloud",
        meaning="Modrozelená stále svieti rovnakým jasom = komunikácia s cloudom.",
    ),
    "scanning": dict(
        color=PURPLE, effect="chase", label="Hľadanie",
        meaning="Fialová behá po 3 LED = hľadajú sa zariadenia na zbernici.",
    ),
    "bus": dict(
        color=BLUE, effect="chase", label="Zbernica",
        meaning="Modrá prechádza po LED = komunikácia so SmartLoggerom / striedačom (Modbus).",
    ),
    "cmd_send": dict(
        color=BLUE, effect="wipe", finish=BLUE, label="Zap/Vyp",
        meaning="Modrá postupne rozsvecuje LED 1 až 3 = odosielanie príkazu Zap/Vyp.",
    ),
    "app": dict(
        color=GREEN, effect="solid", label="App / DB",
        meaning="Zelená ticho svieti = komunikácia s aplikáciou alebo databázou.",
    ),
    "ok": dict(
        color=GREEN, effect="solid", label="OK",
        meaning="Zelená ticho svieti = všetko v poriadku, komunikácia beží.",
    ),
    "test": dict(
        color=MAGENTA, effect="blink", blink=(2, 0.25, 0.25, 0.8),
        label="Test / overenie",
        meaning="Ružová 2× blik = zariadenie práve vykonáva skúšku 2 (cez web) alebo overenie konfigurácie.",
    ),
    "warn": dict(
        color=AMBER, effect="solid", label="Varovanie",
        meaning="Jantárová stále svieti = varovanie: vysoká teplota alebo nízke SOC.",
    ),
    "bus_error": dict(
        color=RED, effect="blink", blink=(3, 0.2, 0.2, 1.4),
        label="Chyba komunikácie",
        meaning="Červená 3× blik = SmartLogger/striedač neodpovedá (Modbus TCP/RS485).",
    ),
    "cmd_error": dict(
        color=RED_ORANGE, effect="blink", blink=(5, 0.1, 0.1, 1.6),
        label="Príkaz zlyhal",
        meaning="Červeno-oranžová 5× rýchlo = striedač príkaz nevykonal (test/overenie zlyhalo).",
    ),
    "inverter_fault": dict(
        color=RED, effect="solid", label="Porucha striedača",
        meaning="Červená stále svieti = striedač hlási poruchu (fault).",
    ),
    "net_error": dict(
        color=AMBER, effect="blink", blink=(4, 0.2, 0.2, 1.2),
        label="Chyba WiFi/internetu",
        meaning="Jantárová (oranžová) 4× blik = výpadok WiFi / internetu. Červená 3× blik = chyba komunikácie so SmartLoggerom.",
    ),
    "update_check": dict(
        color=GREEN, effect="blink", blink=(1, 0.4, 0.4, 2.0),
        label="Update: kontrola",
        meaning="Zelená 1× blik = kontroluje sa nová verzia.",
    ),
    "update_download": dict(
        color=GREEN, effect="blink", blink=(2, 0.25, 0.25, 1.2),
        label="Update: sťahovanie",
        meaning="Zelená 2× blik = sťahuje sa nová verzia.",
    ),
    "update_install": dict(
        color=GREEN, effect="blink", blink=(3, 0.15, 0.15, 1.0),
        label="Update: inštalácia",
        meaning="Zelená 3× blik = zapisujú sa nové súbory.",
    ),
    "update_restart": dict(
        color=GREEN, effect="solid", label="Update: reštart",
        meaning="Zelená stále svieti = reštart aplikácie po update.",
    ),
    "flashlight": dict(
        color=WHITE, effect="solid", label="Baterka",
        meaning="Čistá biela = manuálne svetlo z appky (baterka).",
    ),
    "manual": dict(
        color=WHITE, effect="solid", label="Manuálna farba",
        meaning="Manuálna farba nastavená z appky.",
    ),
}

# Staré názvy animácií -> nové stavy (spätná kompatibilita)
_LEGACY_ANIM = {
    "anim_boot": "boot",
    "anim_connecting": "connecting",
    "anim_fault": "bus_error",
    "anim_ok": "ok",
    "anim_white": "flashlight",
    "anim_scanning": "scanning",
    "anim_cloud_connecting": "cloud",
    "anim_wifi_ap": "ap_mode",
    "anim_startup": "boot",
}


def _clamp8(value):
    try:
        value = int(value)
    except (TypeError, ValueError):
        return 0
    return 0 if value < 0 else (255 if value > 255 else value)


def _raw_frame(frame):
    """G,R,B,W (interné poradie) -> bajty v poradí, aké čaká hardvér."""
    if HW_ORDER.startswith("grb"):
        return bytes(frame)
    out = bytearray(len(frame))
    for i in range(0, len(frame) - 3, 4):
        out[i] = frame[i + 1]      # R
        out[i + 1] = frame[i]      # G
        out[i + 2] = frame[i + 2]  # B
        out[i + 3] = frame[i + 3]  # W
    return bytes(out)


def _scale(color, factor):
    factor = 0.0 if factor < 0 else factor
    return (_clamp8(color[0] * factor), _clamp8(color[1] * factor),
            _clamp8(color[2] * factor), _clamp8(color[3] * factor))


# =============================================================================
#  DRIVERY
# =============================================================================
class _KernelPioDriver:
    """Kernel ws2812-pio overlay -> /dev/leds0 (Pi 5 / CM5, ľubovoľný GPIO)."""

    name = "kernel-ws2812-pio"

    def __init__(self):
        self._path = LED_DEVICE
        self._fd = None
        if not os.path.exists(self._path):
            raise RuntimeError(f"{self._path} neexistuje (overlay nie je zapnutý)")
        self._open()

    def _open(self):
        if self._fd is not None:
            try:
                os.close(self._fd)
            except OSError:
                pass
        self._fd = os.open(self._path, os.O_WRONLY)

    def write(self, frame):
        frame = _raw_frame(frame)
        try:
            os.write(self._fd, frame)
        except OSError:
            # Kernel driver po chybe zavrie buffer — skúsime znovu otvoriť raz
            self._open()
            os.write(self._fd, frame)

    def close(self):
        if self._fd is not None:
            try:
                os.close(self._fd)
            except OSError:
                pass
            self._fd = None


class _Ws281xDriver:
    """rpi_ws281x — funguje len na PWM kanáloch (GPIO 18 / 12 / 21 / 10)."""

    name = "rpi_ws281x"

    def __init__(self):
        if DATA_PIN not in (10, 12, 18, 21):
            raise RuntimeError(f"GPIO {DATA_PIN} nie je PWM kanál pre rpi_ws281x")
        from rpi_ws281x import PixelStrip, Color, SK6812_STRIP_RGBW  # noqa: F401
        self._Color = Color
        self._strip = PixelStrip(
            NUM_LEDS, DATA_PIN, freq_hz=800000, dma=10, invert=False,
            brightness=255, channel=0, strip_type=SK6812_STRIP_RGBW,
        )
        self._strip.begin()

    def write(self, frame):
        # frame je G,R,B,W na LED
        for i in range(NUM_LEDS):
            g, r, b, w = frame[i * 4:i * 4 + 4]
            self._strip.setPixelColor(i, self._Color(r, g, b, w))
        self._strip.show()

    def close(self):
        try:
            self.write(bytes(4 * NUM_LEDS))
        except Exception:
            pass


class _SpiDriver:
    """SPI (MOSI = GPIO 10) — záložná cesta, ak LED visia na pine 10."""

    name = "spidev"

    def __init__(self):
        if DATA_PIN != 10:
            raise RuntimeError("SPI driver vyžaduje dátový pin GPIO 10 (MOSI)")
        import spidev
        self._spi = spidev.SpiDev()
        self._spi.open(0, 0)
        self._spi.max_speed_hz = 2400000
        self._spi.mode = 0

    @staticmethod
    def _encode(frame):
        # 3 bity na jeden dátový bit pri 2.4 MHz = 800 kHz
        table = {0: (0b100, 3), 1: (0b110, 3)}
        out = bytearray()
        acc = 0
        bits = 0
        for byte in frame:
            for shift in range(7, -1, -1):
                val, n = table[(byte >> shift) & 1]
                acc = (acc << n) | val
                bits += n
                while bits >= 8:
                    bits -= 8
                    out.append((acc >> bits) & 0xFF)
        if bits:
            out.append((acc << (8 - bits)) & 0xFF)
        out.extend(b"\x00" * 40)  # reset pulse
        return bytes(out)

    def write(self, frame):
        self._spi.writebytes2(self._encode(_raw_frame(frame)))

    def close(self):
        try:
            self._spi.close()
        except Exception:
            pass


class _BlinkaNeopixelDriver:
    """Adafruit Blinka + neopixel (board.D<pin>) — rovnaký backend ako ručný
    /home/pi/led.py. Funguje AJ BEZ kernel overlayu /dev/leds0 (CM5, Pi 5).
    Vyžaduje: pip install adafruit-blinka adafruit-circuitpython-neopixel"""

    name = "adafruit-neopixel"

    def __init__(self):
        import board
        import neopixel

        pin_name = "D%d" % DATA_PIN
        pin = getattr(board, pin_name, None)
        if pin is None:
            raise RuntimeError(f"board.{pin_name} nie je dostupný (Blinka nepozná GPIO {DATA_PIN})")
        # Jas sa aplikuje už pri skladaní frame (brightness=1.0 = bez ďalšieho stmievania).
        # pixel_order=GRBW = hardvérové poradie SK6812 RGBW; hodnoty sa zadávajú R,G,B,W.
        self._np = neopixel.NeoPixel(
            pin, NUM_LEDS, brightness=1.0, auto_write=False, bpp=4, pixel_order=neopixel.GRBW
        )

    def write(self, frame):
        # frame = G,R,B,W na každú LED -> neopixel očakáva R,G,B,W
        count = min(NUM_LEDS, len(frame) // 4)
        for i in range(count):
            b = i * 4
            self._np[i] = (frame[b + 1], frame[b], frame[b + 2], frame[b + 3])
        self._np.show()

    def close(self):
        try:
            self._np.fill((0, 0, 0, 0))
            self._np.show()
        except Exception:
            pass


class _GpiodBitbangDriver:
    """Núdzový bit-bang z userspace. Časovanie nie je garantované."""

    name = "gpiod-bitbang"

    def __init__(self):
        import gpiod
        chip = None
        for path in ("/dev/gpiochip4", "/dev/gpiochip0", "gpiochip4", "gpiochip0"):
            try:
                chip = gpiod.Chip(path)
                break
            except Exception:
                continue
        if chip is None:
            raise RuntimeError("gpiod chip nenájdený")
        self._chip = chip
        settings = gpiod.LineSettings(direction=gpiod.line.Direction.OUTPUT,
                                      output_value=gpiod.line.Value.INACTIVE)
        self._request = chip.request_lines(consumer="sk6812", config={DATA_PIN: settings})
        self._gpiod = gpiod

    def _bit(self, one):
        high_ns = 600 if one else 300
        low_ns = 900
        r = self._request
        gpiod = self._gpiod
        r.set_value(DATA_PIN, gpiod.line.Value.ACTIVE)
        t0 = time.perf_counter_ns()
        while time.perf_counter_ns() - t0 < high_ns:
            pass
        r.set_value(DATA_PIN, gpiod.line.Value.INACTIVE)
        t0 = time.perf_counter_ns()
        while time.perf_counter_ns() - t0 < low_ns:
            pass

    def write(self, frame):
        for byte in _raw_frame(frame):
            for shift in range(7, -1, -1):
                self._bit((byte >> shift) & 1)
        time.sleep(0.0003)

    def close(self):
        try:
            self._request.release()
            self._chip.close()
        except Exception:
            pass


# =============================================================================
#  SLUŽBA
# =============================================================================
class LedService:
    _instance = None
    _instance_lock = threading.Lock()

    def __new__(cls):
        with cls._instance_lock:
            if cls._instance is None:
                cls._instance = super().__new__(cls)
                cls._instance._initialized = False
            return cls._instance

    def __init__(self):
        if getattr(self, "_initialized", False):
            return
        self._initialized = True
        self._lock = threading.RLock()
        self._stop_event = threading.Event()
        self._num_leds = NUM_LEDS
        self._brightness = max(0, min(100, DEFAULT_BRIGHTNESS))
        self._state = "off"
        self._state_since = time.monotonic()
        self._state_note = ""
        self._manual_until = 0.0        # 0 = manuál nikdy nevyprší (baterka)
        self._manual_state = None
        self._error_until = 0.0         # dočasná chybová signalizácia
        self._error_state = None
        self._last_auto_state = "boot"
        self._manual_color = WHITE
        # Informačné stavy (bus/app) sú defaultne vypnuté — LED ticho svieti zelenou,
        # nebliká pri každej komunikácii. Zapnúť sa dajú v appke.
        self._info_enabled = False
        self._flash_until = 0.0
        self._flash_state = "bus"
        self._driver = None
        self._driver_error = ""
        self._render_thread = None
        self._init_driver()
        self.set_state("boot")
        self._start_renderer()

    # ── inicializácia ────────────────────────────────────────────────────────
    def _init_driver(self):
        candidates = [_KernelPioDriver, _BlinkaNeopixelDriver, _Ws281xDriver, _SpiDriver]
        if ALLOW_BITBANG:
            candidates.append(_GpiodBitbangDriver)

        errors = []
        for cls in candidates:
            try:
                self._driver = cls()
                logger.info("[LED] Driver: %s | %d LED | GPIO %d",
                            cls.name, self._num_leds, DATA_PIN)
                return
            except ImportError as e:
                errors.append(f"{cls.name}: chýba knižnica ({e})")
            except Exception as e:
                errors.append(f"{cls.name}: {e}")

        self._driver = None
        self._driver_error = " | ".join(errors)
        logger.warning("[LED] Žiadny driver nedostupný — LED sa neovládajú. %s",
                       self._driver_error)
        if not os.path.exists(LED_DEVICE):
            logger.warning("[LED] Zapni kernel overlay v /boot/firmware/config.txt:")
            logger.warning("[LED]     %s", OVERLAY_HINT)
            logger.warning("[LED] potom reštart CM5 (5 V + spoločná GND).")

    def _start_renderer(self):
        self._render_thread = threading.Thread(target=self._render_loop, daemon=True)
        self._render_thread.start()

    # ── render slučka ────────────────────────────────────────────────────────
    def _render_loop(self):
        period = 1.0 / RENDER_FPS
        while not self._stop_event.is_set():
            try:
                self._push(self._frame_for(self._state, self._elapsed()))
            except Exception:
                pass
            time.sleep(period)

    def _elapsed(self):
        return time.monotonic() - self._state_since

    def _frame_for(self, state, elapsed):
        spec = STATE_TABLE.get(state, STATE_TABLE["off"])
        color = spec.get("color", BLACK)
        effect = spec.get("effect", "off")
        n = self._num_leds

        if state == "manual":
            # manuálna farba z appky (nie z tabuľky stavov)
            color = getattr(self, "_manual_color", WHITE)
            effect = "solid"

        if effect == "off":
            pixels = [BLACK] * n
        elif effect == "solid":
            pixels = [color] * n
        elif effect == "breathe":
            # Jas sa NEMENÍ — farba svieti stále rovnako (žiadané: LED neblikajú jasom).
            pixels = [color] * n
        elif effect == "pulse":
            # Jas sa NEMENÍ — farba svieti stále rovnako.
            pixels = [color] * n
        elif effect == "blink":
            count, on_s, off_s, pause_s = spec.get("blink", (2, 0.2, 0.2, 1.0))
            unit = on_s + off_s
            cycle = count * unit + pause_s
            t = elapsed % cycle
            lit = False
            if t < count * unit:
                idx = int(t / unit)
                lit = (t - idx * unit) < on_s
            pixels = [color if lit else BLACK] * n
        elif effect == "wipe":
            # Postupné rozsvecovanie LED po jednej, potom zelené prebliknutie a pauza.
            step = 0.45          # sekundy na jednu LED
            hold = 0.55          # ako dlho svieti celý rad pred prebliknutím
            flash = 0.35         # dĺžka zeleného prebliknutia
            pause = 0.35         # pauza po prebliknutí
            finish = spec.get("finish", GREEN)
            cycle = n * step + hold + flash + pause
            t = elapsed % cycle
            if t < n * step:
                lit = int(t / step) + 1
                pixels = [color if i < lit else BLACK for i in range(n)]
            elif t < n * step + hold:
                pixels = [color] * n
            elif t < n * step + hold + flash:
                pixels = [finish] * n
            else:
                pixels = [BLACK] * n
        elif effect == "chase":
            idx = int(elapsed / 0.25) % n
            pixels = [BLACK] * n
            pixels[idx] = color
        else:
            pixels = [BLACK] * n

        br = self._brightness / 100.0
        return [_scale(px, br) for px in pixels]

    def _push(self, pixels):
        if self._driver is None:
            return False
        frame = bytearray()
        for r, g, b, w in pixels:
            frame += bytes((_clamp8(g), _clamp8(r), _clamp8(b), _clamp8(w)))
        try:
            self._driver.write(bytes(frame))
            return True
        except Exception as e:
            logger.warning("[LED] Zápis do LED zlyhal: %s", e)
            return False

    # ── stavy ────────────────────────────────────────────────────────────────
    def is_manual(self):
        """True ak svieti manuálne svetlo z appky (baterka / farba)."""
        return self._manual_state is not None

    def set_state(self, code, note="", force=False):
        """Nastaví stav svietenia podľa slovníka. Manuálne svetlo má prednosť."""
        if code not in STATE_TABLE:
            code = "ok"
        with self._lock:
            # Vypnutá LED informácia: bus/app sa vôbec nezobrazuje (ostane posledný stav).
            if code in INFO_STATES and not self._info_enabled and not force:
                return self._state
            if self._manual_state is not None and not force:
                return self._state
            if time.time() < self._error_until and not force:
                return self._state
            # Pocas modreho prebliknutia (Zap/Vyp) nechaj flashed stav drzat
            if time.time() < getattr(self, "_flash_until", 0.0) and not force and code != getattr(self, "_flash_state", "bus"):
                return self._state
            if code == self._state and not note:
                return self._state
            self._state = code
            self._state_note = note
            self._state_since = time.monotonic()
            if code not in ("manual", "flashlight", "off"):
                self._last_auto_state = code
            logger.info("[LED] Stav: %s (%s)%s", code,
                        STATE_TABLE[code]["label"], f" — {note}" if note else "")
            _diag_log_led(code, note)
        return self._state

    def set_info_enabled(self, enabled):
        """Zapne/vypne informačné blikanie (bus/app). Vypnuté = LED neruší."""
        with self._lock:
            self._info_enabled = bool(enabled)
            if not self._info_enabled and self._state in INFO_STATES:
                fallback = self._last_auto_state
                if fallback in INFO_STATES or fallback in ("manual", "flashlight", "off"):
                    fallback = "ok"
                self._state = fallback
                self._state_since = time.monotonic()
            logger.info("[LED] Informačné blikanie: %s", "zapnuté" if self._info_enabled else "vypnuté")
        return self._info_enabled

    def info_enabled(self):
        return self._info_enabled

    def signal_error(self, code="cmd_error", hold_seconds=20):
        """Dočasná chyba (napr. príkaz nevykonaný) — bliká a potom sa vráti stav."""
        if code not in STATE_TABLE:
            code = "cmd_error"
        with self._lock:
            self._error_state = code
            self._error_until = time.time() + max(1, int(hold_seconds))
            self._manual_state = None
            self._manual_until = 0.0
            self._state = code
            self._state_since = time.monotonic()
            logger.info("[LED] Chyba: %s (%s)", code, STATE_TABLE[code]["meaning"])
        threading.Timer(max(1, int(hold_seconds)), self._clear_error).start()
        return self._state

    def _clear_error(self):
        with self._lock:
            if self._error_state and time.time() >= self._error_until:
                self._error_state = None
                fallback = self._last_auto_state
                if fallback in ("manual", "flashlight", "off"):
                    fallback = "ok"
                self._state = fallback
                self._state_since = time.monotonic()

    def flash_bus(self, hold_seconds=2.0):
        """Krátke modré prebliknutie pri komunikácii so SmartLoggerom.

        Nezávisí od prepínača „LED informácia" — komunikácia so SmartLoggerom
        má byť vidieť aj pri vypnutom informačnom blikaní. Po chvíli sa LED vráti
        do automatického stavu (zelená OK), takže nič nebliká donekonečna.
        """
        try:
            hold = max(0.5, float(hold_seconds))
        except (TypeError, ValueError):
            hold = 2.0
        with self._lock:
            # Manuálne svetlo z appky má prednosť
            if self._manual_state is not None:
                return self._state
            # Prebiehajúcu chybovú signalizáciu neprerušuj
            if self._error_state and time.time() < self._error_until:
                return self._state
            self._flash_until = time.time() + hold
            self._state = "bus"
            self._state_note = "Komunikácia so SmartLoggerom"
            self._state_since = time.monotonic()
        threading.Timer(hold, self._clear_bus_flash).start()
        return self._state

    def flash_bus_sequence(self, holds=(1.0, 2.0, 3.0)):
        """Modré prebliknutie v postupnosti: najprv 1 s, potom 2 s, potom 3 s."""
        try:
            hs = [max(0.5, float(h)) for h in holds]
        except (TypeError, ValueError):
            hs = [1.0, 2.0, 3.0]

        def _run():
            for h in hs:
                try:
                    self.flash_bus(hold_seconds=h)
                except Exception:
                    pass
                time.sleep(h + 0.35)

        threading.Thread(target=_run, daemon=True).start()
        return self._state

    def flash_cmd(self, hold_seconds=3.0):
        """Modré postupné rozsvecovanie LED 1->3 pri odosielaní Zap/Vyp."""
        try:
            hold = max(1.0, float(hold_seconds))
        except (TypeError, ValueError):
            hold = 3.0
        with self._lock:
            if self._manual_state is not None:
                return self._state
            if self._error_state and time.time() < self._error_until:
                return self._state
            self._flash_until = time.time() + hold
            self._flash_state = "cmd_send"
            self._state = "cmd_send"
            self._state_note = "Odosielanie Zap/Vyp"
            self._state_since = time.monotonic()
        threading.Timer(hold, self._clear_bus_flash).start()
        return self._state

    def _clear_bus_flash(self):
        """Po prebliknutí sa vráti automatický stav (typicky zelená OK)."""
        with self._lock:
            if time.time() < self._flash_until:
                return
            self._flash_state = "bus"
            if self._manual_state is not None:
                return
            if self._error_state and time.time() < self._error_until:
                return
            fallback = self._last_auto_state
            if fallback in INFO_STATES or fallback in ("manual", "flashlight", "off"):
                fallback = "ok"
            self._state = fallback
            self._state_note = ""
            self._state_since = time.monotonic()

    def flash_ok(self):
        """Krátke zelené potvrdenie (3× rýchlo) a návrat k stavu OK."""
        with self._lock:
            if self._manual_state is not None:
                return
            self._error_state = None
            self._state = "ok"
            self._state_since = time.monotonic()
            self._last_auto_state = "ok"

    # ── manuálne svetlo z appky ─────────────────────────────────────────────
    def flashlight(self, on=True, brightness=None, hold_seconds=0):
        """Čistá biela ako baterka na telefóne — svieti iba biela LED (W)."""
        if not on:
            self.off()
            return self.status()
        self.stop_animation()
        with self._lock:
            if brightness is not None:
                self._brightness = max(0, min(100, int(brightness)))
            self._manual_state = "flashlight"
            self._manual_until = 0.0 if not hold_seconds else time.time() + int(hold_seconds)
            self._state = "flashlight"
            self._state_since = time.monotonic()
        logger.info("[LED] Baterka: čistá biela, jas %d%%", self._brightness)
        return self.status()

    def set_manual(self, mode="color", brightness=None, r=0, g=0, b=0, w=0,
                   hold_seconds=0):
        self.stop_animation()
        with self._lock:
            if brightness is not None:
                self._brightness = max(0, min(100, int(brightness)))
            self._manual_state = "white" if mode == "white" else "color"
            self._manual_until = 0.0 if not hold_seconds else time.time() + int(hold_seconds)
            self._state = "manual"
            self._state_since = time.monotonic()
            self._manual_color = ((0, 0, 0, 255) if self._manual_state == "white"
                                  else (_clamp8(r), _clamp8(g), _clamp8(b), _clamp8(w)))
        return self.status()

    def set_color(self, r=0, g=0, b=0, w=0):
        """Manuálna farba (r, g, b, w), drží kým sa nezavolá off()."""
        return self.set_manual("color", r=r, g=g, b=b, w=w)

    def set_brightness(self, percent):
        self._brightness = max(0, min(100, int(percent)))
        return self._brightness

    def off(self):
        """Vypne LED a vráti ovládanie stavovému režimu."""
        with self._lock:
            self._manual_state = None
            self._manual_until = 0.0
            self._error_state = None
            self._error_until = 0.0
            self._state = "off"
            self._state_since = time.monotonic()
            self._last_auto_state = "off"
        self._push([BLACK] * self._num_leds)
        logger.info("[LED] Vypnuté")
        return self.status()

    def status(self):
        spec = STATE_TABLE.get(self._state, STATE_TABLE["off"])
        return {
            "state": self._state,
            "label": spec["label"],
            "meaning": spec["meaning"],
            "note": self._state_note,
            "info_enabled": self._info_enabled,
            "brightness": self._brightness,
            "num_leds": self._num_leds,
            "pin": DATA_PIN,
            "driver": self._driver.name if self._driver else None,
            "driver_error": self._driver_error or "",
            "device": LED_DEVICE,
            "device_exists": os.path.exists(LED_DEVICE),
            "manual": self._manual_state is not None,
            "manual_color": list(getattr(self, "_manual_color", (0, 0, 0, 0))),
            "overlay_hint": OVERLAY_HINT,
        }

    @staticmethod
    def legend():
        """Slovník svietenia pre appku / diagnostiku."""
        return [
            {"state": code, "label": spec["label"], "color": list(spec["color"]),
             "effect": spec["effect"], "meaning": spec["meaning"]}
            for code, spec in STATE_TABLE.items() if code != "off"
        ]

    # ── spätná kompatibilita so starými anim_* volaniami ────────────────────
    def stop_animation(self):
        return None

    def anim_boot(self):
        return self.set_state("boot")

    def anim_connecting(self):
        return self.set_state("connecting")

    def anim_fault(self):
        return self.set_state("bus_error")

    def anim_ok(self):
        return self.set_state("ok")

    def anim_white(self):
        return self.set_state("flashlight")

    def anim_scanning(self):
        return self.set_state("scanning")

    def anim_cloud_connecting(self):
        return self.set_state("cloud")

    def anim_wifi_ap(self):
        return self.set_state("ap_mode")

    def anim_startup(self):
        return self.set_state("boot")

    def anim_no_data(self):
        return self.set_state("no_data")

    # ── upratovanie ─────────────────────────────────────────────────────────
    def cleanup(self):
        self._stop_event.set()
        if self._render_thread and self._render_thread.is_alive():
            self._render_thread.join(timeout=2)
        try:
            self._push([BLACK] * self._num_leds)
        except Exception:
            pass
        if self._driver is not None:
            try:
                self._driver.close()
            except Exception:
                pass
            self._driver = None
        logger.info("[LED] Cleanup")

    def __del__(self):
        try:
            self.cleanup()
        except Exception:
            pass
