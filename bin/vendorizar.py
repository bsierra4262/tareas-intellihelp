#!/usr/bin/env python3
"""Baja los terceros del Plan 3 desde el registro de npm, verifica el integrity sha512 que publica
el registro y copia sólo lo necesario a app/web/assets/vendor/. Se corre una vez a mano (necesita
internet) y el resultado se commitea: el repo no usa npm ni CDN en tiempo de ejecución.

Uso: python bin/vendorizar.py
"""
import base64
import hashlib
import io
import json
import re
import shutil
import sys
import tarfile
import urllib.parse
import urllib.request
from pathlib import Path

RAIZ = Path(__file__).resolve().parent.parent
ASSETS = RAIZ / "app" / "web" / "assets"
VENDOR = ASSETS / "vendor"
REGISTRO = "https://registry.npmjs.org"

# Íconos de lucide que usa la interfaz (se unen en assets/img/iconos.svg como <symbol id="i-<nombre>">).
ICONOS = [
    "plus", "x", "check", "search", "bell", "menu", "settings", "user", "users", "log-out", "chevron-down",
    "chevron-up", "chevron-left", "chevron-right", "arrow-left", "arrow-right", "arrow-up", "arrow-down",
    "ellipsis", "ellipsis-vertical", "pencil", "trash-2", "copy", "archive", "archive-restore", "star",
    "tag", "calendar", "clock", "paperclip", "message-square", "list-checks", "square-check-big", "square",
    "align-left", "eye", "eye-off", "link", "external-link", "image", "download", "upload", "filter", "layout-grid",
    "layout-dashboard", "kanban", "folder", "house", "info", "triangle-alert", "circle-alert", "lock", "lock-open",
    "share-2", "move", "mail", "zap", "play", "pause", "timer", "thumbs-up", "bookmark", "grip-vertical",
    "moon", "sun", "globe", "rotate-ccw", "refresh-cw", "save", "send", "inbox", "flag", "hash", "type", "palette",
    "shield", "key", "chart-column", "sliders-horizontal", "panel-left", "panel-left-close", "panel-left-open",
]

PAQUETES = [
    # (paquete, versión, [(archivo dentro del tarball, destino relativo a vendor/<paq>-<ver>/)], licencias)
    ("sortablejs", "1.15.6", [("package/modular/sortable.esm.js", "sortable.esm.js")], ["package/LICENSE"]),
    ("marked", "15.0.7", [("package/lib/marked.esm.js", "marked.esm.js")], ["package/LICENSE.md"]),
    ("dompurify", "3.2.4", [("package/dist/purify.es.mjs", "purify.es.js")], ["package/LICENSE"]),
    ("chart.js", "4.4.8", [("package/dist/chart.umd.js", "chart.umd.js")], ["package/LICENSE.md"]),
    ("@fontsource-variable/saira", "5.1.0",
     [(f"package/files/saira-{r}-wght-normal.woff2", f"files/saira-{r}-wght-normal.woff2") for r in ("latin", "latin-ext")],
     ["package/LICENSE"]),
    ("@fontsource-variable/source-sans-3", "5.1.0",
     [(f"package/files/source-sans-3-{r}-wght-{e}.woff2", f"files/source-sans-3-{r}-wght-{e}.woff2")
      for r in ("latin", "latin-ext") for e in ("normal", "italic")],
     ["package/LICENSE"]),
]


def pedir(url):
    req = urllib.request.Request(url, headers={"User-Agent": "vendorizar/1.0"})
    with urllib.request.urlopen(req, timeout=120) as r:
        return r.read()


def bajar_tarball(paquete, version):
    """Devuelve (TarFile, versión usada, integrity). Si la versión no existe, la última del mismo menor."""
    meta = json.loads(pedir(f"{REGISTRO}/{urllib.parse.quote(paquete, safe='@')}"))
    usada = version
    if version not in meta["versions"]:
        mayor_menor = ".".join(version.split(".")[:2])
        candidatas = sorted((v for v in meta["versions"] if v.startswith(mayor_menor + ".") and re.fullmatch(r"\d+\.\d+\.\d+", v)),
                            key=lambda v: tuple(map(int, v.split("."))))
        if not candidatas:
            sys.exit(f"{paquete}@{version}: no existe y no hay otra del mismo menor")
        usada = candidatas[-1]
        print(f"  AVISO: {paquete}@{version} no existe; se usa {usada}")
    dist = meta["versions"][usada]["dist"]
    datos = pedir(dist["tarball"])
    integ = dist.get("integrity", "")
    if not integ.startswith("sha512-"):
        sys.exit(f"{paquete}@{usada}: el registro no publica integrity sha512")
    calculado = base64.b64encode(hashlib.sha512(datos).digest()).decode()
    if calculado != integ[len("sha512-"):]:
        sys.exit(f"{paquete}@{usada}: INTEGRITY NO COINCIDE")
    return tarfile.open(fileobj=io.BytesIO(datos), mode="r:gz"), usada, integ


def leer(tar, nombre):
    miembro = tar.extractfile(nombre)
    if miembro is None:
        sys.exit(f"falta {nombre} en el tarball")
    return miembro.read()


def main():
    if VENDOR.exists():
        shutil.rmtree(VENDOR)
    VENDOR.mkdir(parents=True)
    lineas = ["# Terceros vendorizados por bin/vendorizar.py (integrity sha512 verificado contra registry.npmjs.org)"]
    for paquete, version, archivos, licencias in PAQUETES:
        print(f"{paquete}@{version}")
        tar, usada, integ = bajar_tarball(paquete, version)
        destino = VENDOR / f"{paquete.split('/')[-1]}-{usada}"
        for origen, rel in archivos:
            salida = destino / rel
            salida.parent.mkdir(parents=True, exist_ok=True)
            salida.write_bytes(leer(tar, origen))
        for lic in licencias:
            try:
                (destino / Path(lic).name).write_bytes(leer(tar, lic))
            except (KeyError, SystemExit):
                sys.exit(f"{paquete}: falta la licencia {lic}")
        nota = "" if usada == version else f"  (pedida {version}, no existe)"
        lineas.append(f"{paquete} {usada} {integ}{nota}")

    print("lucide-static@0.473.0")
    tar, usada, integ = bajar_tarball("lucide-static", "0.473.0")
    simbolos, faltan = [], []
    for nombre in ICONOS:
        try:
            svg = leer(tar, f"package/icons/{nombre}.svg").decode()
        except KeyError:
            faltan.append(nombre)
            continue
        interior = re.search(r"<svg[^>]*>(.*)</svg>", svg, re.S).group(1).strip()
        simbolos.append(f'  <symbol id="i-{nombre}" viewBox="0 0 24 24">{interior}</symbol>')
    if faltan:
        print("  AVISO: íconos que no existen en esta versión (se omiten):", ", ".join(faltan))
    img = ASSETS / "img"
    img.mkdir(parents=True, exist_ok=True)
    (img / "iconos.svg").write_text(
        '<svg xmlns="http://www.w3.org/2000/svg" fill="none" stroke="currentColor" stroke-width="2" '
        'stroke-linecap="round" stroke-linejoin="round">\n' + "\n".join(simbolos) + "\n</svg>\n", encoding="utf-8")
    lic_dir = VENDOR / f"lucide-static-{usada}"
    lic_dir.mkdir()
    (lic_dir / "LICENSE").write_bytes(leer(tar, "package/LICENSE"))
    lineas.append(f"lucide-static {usada} {integ}  (sólo los SVG de ICONOS, unidos en assets/img/iconos.svg)")
    (VENDOR / "VERSIONES.txt").write_text("\n".join(lineas) + "\n", encoding="utf-8")
    print("listo")


if __name__ == "__main__":
    main()
