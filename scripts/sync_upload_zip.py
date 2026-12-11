"""Porovna (a volitelne doplni) obsah App_upload_nahrat.zip s aktualnymi subormi v Software/App."""
import os
import sys
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ZIP = os.path.join(ROOT, "Software", "App_upload_nahrat.zip")
APP = os.path.join(ROOT, "Software", "App")
APPLY = "--apply" in sys.argv

changed, missing, same = [], [], 0
with zipfile.ZipFile(ZIP, "r") as z:
    names = z.namelist()
    for name in names:
        if name.endswith("/"):
            continue
        rel = name.replace("\\", "/")
        src = os.path.join(APP, rel)
        if not os.path.isfile(src):
            missing.append(name)
            continue
        with open(src, "rb") as f:
            cur = f.read()
        with z.open(name) as f:
            old = f.read()
        if cur != old:
            changed.append((name, len(old), len(cur)))

print("ZIP:", ZIP)
print("Suborov v ZIP:", len(names))
print("Rovnakych:", same)
print("Zmenenych:", len(changed))
for n, a, b in changed:
    print("  ZMENA:", n, a, "->", b)
print("Chyba v App (subor v zipe chyba):", len(missing))
for n in missing[:20]:
    print("  CHYBA:", n)

if APPLY and changed:
    tmp = ZIP + ".new"
    with zipfile.ZipFile(ZIP, "r") as zin, zipfile.ZipFile(tmp, "w", zipfile.ZIP_DEFLATED) as zout:
        upd = {n for n, _, _ in changed}
        for item in zin.infolist():
            data = zin.read(item.filename)
            if item.filename in upd and not item.filename.endswith("/"):
                src = os.path.join(APP, item.filename.replace("\\", "/"))
                with open(src, "rb") as f:
                    data = f.read()
            zout.writestr(item, data)
    os.replace(tmp, ZIP)
    print("ZIP aktualizovany.")
