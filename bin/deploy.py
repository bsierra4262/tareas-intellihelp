#!/usr/bin/env python3
"""
Despliegue de tareas-intellihelp a Hostinger por SFTP/SSH.

Todo comando necesita el destino, escrito a proposito: --pruebas (tareas-nuevo) o
--produccion (tareas.intellihelp.tech). Con --produccion el config local es
app/server-config/tareas-produccion.php (ignorado por git) y va a ~/tareas_config/tareas.php.

    python bin/deploy.py app --pruebas        sube app/web/ al webroot (armado aparte, sin lo
                                              que el repo ya no tiene en app/ y assets/, con la
                                              huella de los assets en app/version_assets,
                                              php -l, y recien ahi dos `mv`; las ultimas
                                              5 versiones quedan en ~/tareas_versiones/<destino>)
    python bin/deploy.py app --pruebas --volver
                                              vuelve a la version anterior
    python bin/deploy.py config --pruebas     sube app/server-config/tareas-pruebas.php a
                                              ~/tareas_config/tareas-nuevo.php (600)
    python bin/deploy.py schema --pruebas     importa app/db/schema.sql en una base VACIA
                                              y despues aplica las migraciones
    python bin/deploy.py migrar --pruebas     sube y corre bin/migrar_esquema.php: aplica las
                                              migraciones de app/db/migraciones que falten
    python bin/deploy.py cron --pruebas       sube bin/cron.php a ~/tareas_bin/<destino>/cron.php (el cron del
                                              hosting corre: php ~/tareas_bin/<destino>/cron.php --app <webroot>/app)
    python bin/deploy.py check --pruebas      php -l de todo lo desplegado
    python bin/deploy.py test --pruebas       sube test/ y corre las baterias en el servidor
                                              (contra la base de TESTS, nunca la de pruebas)
    python bin/deploy.py run "<cmd>" --pruebas
                                              ejecuta un comando por SSH
    python bin/deploy.py migrar-planka <planka.sql> <carpeta data> <tablas-y-filas.txt> --pruebas [--forzar]
                                              sube el dump y los adjuntos a ~/tareas_migracion/, corre
                                              bin/migrar_planka.php --verificar y borra el .sql del servidor

Credenciales: variables TAREAS_SSH_HOST/PORT/USER/PASS o bin/deploy.local.json
(ignorado por git: host, port, user, pass, db_tests_user, db_tests_name, db_tests_pass).
La clave de la base de pruebas sale de app/server-config/tareas-pruebas.php.

Clave del servidor: se compara con ~/.ssh/known_hosts o bin/deploy.known_hosts; la
primera vez se acepta a mano con --aceptar-clave-nueva.
"""
# ============================================================
#  Notas (adaptado de crm-intellihelp/bin/deploy.py):
#  · La config vive FUERA de public_html: ~/tareas_config/<carpeta del sitio>.php.
#    app/web/app/db.php (ruta_config) la encuentra sola por la ruta del codigo;
#    los scripts por linea de comandos reciben TAREAS_CONFIG.
#  · Los datos (adjuntos) van en ~/tareas_datos/<destino>, tambien fuera del webroot.
#  · Ningun archivo con pinta de secreto se sube con `app` ni con `test`.
# ============================================================
from __future__ import annotations

import fnmatch
import hashlib
import json
import os
import posixpath
import re
import shlex
import stat
import sys
import time
from pathlib import Path

RAIZ = Path(__file__).resolve().parent.parent

for _flujo in (sys.stdout, sys.stderr):
    try:
        _flujo.reconfigure(encoding="utf-8", errors="replace")
    except AttributeError:  # pragma: no cover
        pass

HOME      = "/home/u566451014"
BASE_HTML = HOME + "/domains/intellihelp.tech/public_html"
CONFDIR   = HOME + "/tareas_config"
MIGRACION = HOME + "/tareas_migracion"
BIN_DIR   = HOME + "/tareas_bin"

# Dos destinos, siempre elegidos a proposito en la linea de comandos.
DESTINOS = {
    "pruebas": {
        "webroot": BASE_HTML + "/tareas-nuevo",
        "datos":   HOME + "/tareas_datos/pruebas",
        "db":      "u566451014_tareas_pr",
        "url":     "https://tareas-nuevo.intellihelp.tech",
        "config":  "tareas-pruebas.php",        # local, en app/server-config/
        "config_remoto": "tareas-nuevo.php",    # en CONFDIR: nombre de la carpeta del sitio
    },
    "produccion": {
        "webroot": BASE_HTML + "/tareas",
        "datos":   HOME + "/tareas_datos/produccion",
        "db":      "u566451014_tareas_pd",
        "url":     "https://tareas.intellihelp.tech",
        "config":  "tareas-produccion.php",     # local, en app/server-config/
        "config_remoto": "tareas.php",          # en CONFDIR: nombre de la carpeta del sitio
    },
}

DESTINO = ""
WEBROOT = ""
DATOS   = ""
URL     = ""

OPCIONES = {
    "app":           {"--volver"},
    "config":        set(),
    "schema":        set(),
    "migrar":        set(),
    "cron":          set(),
    "test":          set(),
    "check":         set(),
    "run":           set(),
    "migrar-planka": {"--forzar"},
}
OPCIONES_GLOBALES = {"--pruebas", "--produccion", "--aceptar-clave-nueva"}

EXCLUIR = (
    ".git", "__pycache__", ".DS_Store", "Thumbs.db",
    "config.php", "config.*.php", "*.local.php", "*.local.*", "*-pruebas.php", "*-produccion.php",
    ".env", ".env.*", "*.pem", "*.key", "id_rsa*", "*.sqlite", "*.sql.gz",
    "deploy.local.json", "deploy.known_hosts",
)

KNOWN_HOSTS_LOCAL = RAIZ / "bin" / "deploy.known_hosts"


class ErrorUso(Exception):
    """Argumentos mal puestos: se informa con la ayuda y codigo 2."""


def excluido(nombre: str) -> bool:
    """True si un archivo o carpeta con ese nombre no se sube nunca."""
    return any(fnmatch.fnmatchcase(nombre, p) for p in EXCLUIR)


def leer_argumentos(argv):
    """Devuelve (accion, destino, sueltos, opciones). Corta con ErrorUso si falta
    la accion o el destino, si hay una opcion desconocida (un typo no puede terminar
    en otro destino) o si se piden dos destinos a la vez."""
    if not argv:
        raise ErrorUso("Falta el comando.")
    accion, resto = argv[0], argv[1:]
    if accion not in OPCIONES:
        raise ErrorUso(f"Comando desconocido: {accion}")
    sueltos = [a for a in resto if not a.startswith("--")]
    opciones = {a for a in resto if a.startswith("--")}
    desconocidas = opciones - OPCIONES_GLOBALES - OPCIONES[accion]
    if desconocidas:
        raise ErrorUso("Opcion desconocida para «" + accion + "»: " + ", ".join(sorted(desconocidas)))
    destinos = opciones & {"--pruebas", "--produccion"}
    if not destinos:
        raise ErrorUso("Falta el destino: agregá --pruebas o --produccion.")
    if len(destinos) > 1:
        raise ErrorUso("Elegí un solo destino.")
    destino = "pruebas" if "--pruebas" in destinos else "produccion"
    if accion == "run" and not sueltos:
        raise ErrorUso('Falta el comando: run "<cmd>"')
    if accion == "migrar-planka" and len(sueltos) != 3:
        raise ErrorUso("migrar-planka <planka.sql> <carpeta data> <tablas-y-filas.txt>")
    return accion, destino, sueltos, opciones


def configurar_destino(destino: str) -> None:
    global DESTINO, WEBROOT, DATOS, URL
    DESTINO = destino
    d = DESTINOS[destino]
    WEBROOT, DATOS, URL = d["webroot"], d["datos"], d["url"]


def config_local() -> Path:
    return RAIZ / "app" / "server-config" / DESTINOS[DESTINO]["config"]


def clave_db_de_config(texto: str):
    """(base, usuario, clave) del bloque 'db' de un config, o None."""
    bloque = re.search(r"'db'\s*=>\s*\[(.*?)\]", texto, re.S)
    if not bloque:
        return None
    campos = {}
    for k in ("name", "user", "pass"):
        m = re.search(r"'" + k + r"'\s*=>\s*'((?:[^'\\]|\\.)*)'", bloque.group(1))
        if not m:
            return None
        campos[k] = re.sub(r"\\(['\\])", r"\1", m.group(1))
    return campos["name"], campos["user"], campos["pass"]


def config_coincide(destino: str, texto: str):
    """None si el config corresponde al destino; si no, el motivo."""
    c = clave_db_de_config(texto)
    if c is None:
        return "no se encontro 'db' => ['name', 'user', 'pass'] en el config"
    if c[0] != DESTINOS[destino]["db"]:
        return f"apunta a la base «{c[0]}» y el destino {destino} usa «{DESTINOS[destino]['db']}»"
    return None


def mysql_defaults(usuario: str, clave: str) -> str:
    """Contenido de un archivo de opciones para --defaults-extra-file.

    Los valores van entre comillas dobles, con la barra invertida y la
    comilla escapadas, que es como el cliente mysql los lee. Asi la
    contrasena nunca aparece en la linea de comandos (que en un hosting
    compartido ven los demas procesos) y ningun caracter rompe el comando.
    """
    def cita(v: str) -> str:
        if "\n" in v or "\r" in v:
            raise ValueError("la contrasena no puede tener saltos de linea")
        return '"' + v.replace("\\", "\\\\").replace('"', '\\"') + '"'
    return f"[client]\nuser={cita(usuario)}\npassword={cita(clave)}\n"


# Datos de conexion SSH. Las variables de entorno mandan sobre el JSON local;
# el puerto por defecto es el SSH de Hostinger (65002). Si falta algo, corta
# con un mensaje y sin conectar.
def credenciales() -> dict:
    local = RAIZ / "bin" / "deploy.local.json"
    datos = json.loads(local.read_text(encoding="utf-8")) if local.is_file() else {}
    cred = {
        "host": os.getenv("TAREAS_SSH_HOST") or datos.get("host", ""),
        "port": int(os.getenv("TAREAS_SSH_PORT") or datos.get("port", 65002)),
        "user": os.getenv("TAREAS_SSH_USER") or datos.get("user", ""),
        "pass": os.getenv("TAREAS_SSH_PASS") or datos.get("pass", ""),
        **{k: datos.get(k, "") for k in ("db_tests_user", "db_tests_name", "db_tests_pass")},
    }
    if not cred["host"] or not cred["user"] or not cred["pass"]:
        sys.exit(
            "Faltan credenciales. Definí TAREAS_SSH_HOST / TAREAS_SSH_USER / TAREAS_SSH_PASS\n"
            "o creá bin/deploy.local.json con {host, port, user, pass}."
        )
    return cred


def preguntar(texto: str) -> str:
    """Lee una respuesta del teclado; sin teclado (en un script) es «no»."""
    if not sys.stdin or not sys.stdin.isatty():
        return ""
    try:
        return input(texto).strip()
    except EOFError:
        return ""


# Abre la sesion SSH verificando la clave del servidor contra las conocidas
# (~/.ssh/known_hosts y bin/deploy.known_hosts). Un servidor desconocido o con
# otra clave se rechaza: es justo lo que haria un impostor. El respaldo para
# la primera vez (o un cambio de clave legitimo, que Hostinger avisa) es
# --aceptar-clave-nueva: muestra la huella SHA-256, pide confirmarla
# escribiendo «si» y la guarda en bin/deploy.known_hosts. La huella se puede
# comparar con la de hPanel (SSH Access) o con `ssh-keyscan -p 65002 <host>`.
def conectar(aceptar_nueva: bool = False):
    try:
        import paramiko
    except ImportError:  # pragma: no cover
        sys.exit("Falta paramiko:  pip install paramiko")
    import base64
    import hashlib

    c = credenciales()
    cli = paramiko.SSHClient()
    try:
        cli.load_system_host_keys()
    except OSError:
        pass
    if KNOWN_HOSTS_LOCAL.is_file():
        cli.load_host_keys(str(KNOWN_HOSTS_LOCAL))

    class Confirmar(paramiko.MissingHostKeyPolicy):
        def missing_host_key(self, client, hostname, key):
            huella = base64.b64encode(hashlib.sha256(key.asbytes()).digest()).decode().rstrip("=")
            print(f"Clave del servidor {hostname}: {key.get_name()} SHA256:{huella}")
            if preguntar("¿Es la huella correcta? Escribí «si» para aceptarla y guardarla: ").lower() != "si":
                raise SystemExit("Clave no aceptada: no se conecto.")
            client.get_host_keys().add(hostname, key.get_name(), key)
            client.save_host_keys(str(KNOWN_HOSTS_LOCAL))
            print(f"Guardada en {KNOWN_HOSTS_LOCAL.relative_to(RAIZ)}.")

    cli.set_missing_host_key_policy(Confirmar() if aceptar_nueva else paramiko.RejectPolicy())
    try:
        cli.connect(c["host"], port=c["port"], username=c["user"], password=c["pass"], timeout=30)
    except paramiko.BadHostKeyException as e:
        sys.exit(f"La clave del servidor NO coincide con la conocida ({e}). No se conecto.\n"
                 "Si Hostinger la cambio de verdad, sacá la linea vieja de bin/deploy.known_hosts\n"
                 "(o de ~/.ssh/known_hosts) y volvé a correr con --aceptar-clave-nueva.")
    except paramiko.SSHException as e:
        if "not found in known_hosts" in str(e):
            sys.exit("Servidor desconocido: su clave no esta en ~/.ssh/known_hosts ni en\n"
                     "bin/deploy.known_hosts. La primera vez, corré con --aceptar-clave-nueva\n"
                     "y compará la huella con la de hPanel antes de aceptarla.")
        raise
    return cli


# Corre un comando en el servidor (con un tope de 600 s) y devuelve
# (codigo de salida, salida + errores). Salvo `silencioso`, imprime lo que
# devolvio. El comando va tal cual al shell remoto: quien lo arma es
# responsable de las comillas (shlex.quote para lo variable).
def ejecutar(cli, cmd: str, silencioso: bool = False) -> tuple[int, str]:
    _, out, err = cli.exec_command(cmd, timeout=600)
    salida = out.read().decode("utf-8", "replace")
    error = err.read().decode("utf-8", "replace")
    rc = out.channel.recv_exit_status()
    if not silencioso:
        if salida.strip():
            print(salida.rstrip())
        if error.strip():
            print("stderr:", error.rstrip())
    return rc, salida + error


def mkdirs(sftp, ruta: str) -> None:
    """mkdir -p sobre SFTP."""
    partes, acumulado = ruta.strip("/").split("/"), ""
    for p in partes:
        acumulado += "/" + p
        try:
            sftp.stat(acumulado)
        except IOError:
            sftp.mkdir(acumulado)


def subir_arbol(sftp, origen: Path, destino: str, extra: tuple = ()) -> int:
    """Sube un directorio completo (salvo lo de EXCLUIR y los nombres de `extra`).
    Devuelve la cantidad de archivos subidos."""
    n = 0
    mkdirs(sftp, destino)
    for item in sorted(origen.iterdir()):
        if excluido(item.name) or item.name in extra:
            continue
        remoto = posixpath.join(destino, item.name)
        if item.is_dir():
            n += subir_arbol(sftp, item, remoto, extra)
        else:
            sftp.put(str(item), remoto)
            n += 1
            print(f"  → {remoto}")
    return n


def arbol_local(origen: Path, prefijo: str = "") -> set[str]:
    """Rutas relativas (con «/») de lo que `subir_arbol` sube, carpetas
    incluidas."""
    salida: set[str] = set()
    for item in origen.iterdir():
        if excluido(item.name):
            continue
        rel = prefijo + item.name
        salida.add(rel)
        if item.is_dir():
            salida |= arbol_local(item, rel + "/")
    return salida


# Dentro del webroot, lo que viene del repo y se poda: lo que el repo ya no tiene se borra del armado (si no, un CSS
# renombrado seguiria cargandose: pages/app.php enlaza todo assets/css/*.css). Lo de afuera (.well-known/ y demas)
# no se toca.
RAICES_PODA = ("app", "assets")
# La huella de los assets que escribe `app` (la lee app/web/app/version.php; va en las URL /assets/v/<huella>/ y en
# el header X-Tareas-Version).
ARCHIVO_VERSION = "app/version_assets"


def huella_assets(assets: Path) -> str:
    """10 hex del contenido de assets/ (rutas y bytes): cambia si y solo si cambia algun asset."""
    h = hashlib.sha1()
    archivos = sorted(p for p in assets.rglob("*")
                      if p.is_file() and not any(excluido(x) for x in p.relative_to(assets).parts))
    for f in archivos:
        h.update(f.relative_to(assets).as_posix().encode("utf-8") + b"\0")
        h.update(hashlib.sha1(f.read_bytes()).digest())
    return h.hexdigest()[:10]


def sobrantes(local: set[str], remoto: set[str], raices: tuple = RAICES_PODA) -> list[str]:
    """Rutas del armado (copia de la version activa) que el repo ya no tiene, dentro de `raices`. Nunca algo con
    nombre excluido (configs y secretos no vienen del repo) ni la huella. Solo la ruta mas alta de cada subarbol."""
    fuera = sorted(r for r in remoto - local
                   if "/" in r and r.split("/")[0] in raices and r != ARCHIVO_VERSION
                   and not any(excluido(p) for p in r.split("/")))
    salida: list[str] = []
    for r in fuera:
        if not any(r.startswith(x + "/") for x in salida):
            salida.append(r)
    return salida


def podar_armado(cli, sftp, armado: str) -> None:
    """Borra del armado (nunca del webroot en uso) lo que el repo ya no tiene."""
    remoto: set[str] = set()
    for raiz in RAICES_PODA:
        try:
            remoto |= arbol_remoto(sftp, armado, raiz + "/")
        except IOError:
            pass
    borrar = sobrantes(arbol_local(RAIZ / "app" / "web"), remoto)
    if not borrar:
        return
    for r in borrar:
        print(f"  x {r}")
    rc, _ = ejecutar(cli, f"cd {shlex.quote(armado)} && rm -rf -- " + " ".join(shlex.quote(r) for r in borrar),
                     silencioso=True)
    if rc != 0:
        sys.exit(f"No se pudo podar el armado: el sitio no se toco. Lo armado quedo en {armado}.")
    print(f"{len(borrar)} rutas viejas quitadas del armado.")


def arbol_remoto(sftp, raiz: str, prefijo: str = "") -> set[str]:
    """Rutas relativas de todo lo que hay bajo `raiz` en el servidor."""
    salida: set[str] = set()
    for a in sftp.listdir_attr(posixpath.join(raiz, prefijo) if prefijo else raiz):
        rel = prefijo + a.filename
        salida.add(rel)
        if stat.S_ISDIR(a.st_mode or 0):
            salida |= arbol_remoto(sftp, raiz, rel + "/")
    return salida


# Cuantas versiones reemplazadas se guardan para `app --volver`.
VERSIONES_GUARDADAS = 5


def carpetas_version(sello: str) -> tuple[str, str]:
    """(carpeta donde se arma la version nueva, carpeta de versiones guardadas)."""
    return f"{HOME}/tareas_build/{DESTINO}-{sello}", f"{HOME}/tareas_versiones/{DESTINO}"


def comando_cambio(webroot: str, armado: str, guardada: str) -> str:
    """Los dos renombres que activan la version armada. Si el segundo falla,
    el primero se deshace: el webroot nunca queda vacio."""
    w, a, g = shlex.quote(webroot), shlex.quote(armado), shlex.quote(guardada)
    return (f"mkdir -p {shlex.quote(posixpath.dirname(guardada))} && "
            f"{{ if [ -e {w} ]; then mv {w} {g}; fi; }} && "
            f"{{ mv {a} {w} || {{ [ -e {g} ] && mv {g} {w}; false; }}; }}")


def comando_podar(versiones: str, guardar: int = VERSIONES_GUARDADAS) -> str:
    """Borra las versiones guardadas mas viejas (tambien las descartadas por
    --volver), dejando las `guardar` ultimas. Los nombres son fechas: el orden
    alfabetico es el cronologico."""
    v = shlex.quote(versiones)
    return (f"cd {v} 2>/dev/null && ls -1 | grep -E '^[0-9]{{8}}-[0-9]{{6}}(-descartada)?$' | sort -r "
            f"| tail -n +{guardar + 1} | xargs -r rm -rf --")


def cmd_app(cli, opciones: set[str]) -> None:
    if "--volver" in opciones:
        return cmd_volver(cli)
    sello = time.strftime("%Y%m%d-%H%M%S")
    armado, versiones = carpetas_version(sello)
    rc, _ = ejecutar(cli, f"mkdir -p {shlex.quote(posixpath.dirname(armado))} && "
                          f"if [ -d {shlex.quote(WEBROOT)} ]; then cp -a {shlex.quote(WEBROOT)} {shlex.quote(armado)}; "
                          f"else mkdir -p {shlex.quote(armado)}; fi")
    if rc != 0:
        sys.exit("No se pudo preparar la carpeta de armado: el sitio no se toco.")
    sftp = cli.open_sftp()
    print(f"Armando la version en {armado}")
    n = subir_arbol(sftp, RAIZ / "app" / "web", armado)
    print(f"{n} archivos subidos.")
    podar_armado(cli, sftp, armado)
    huella = huella_assets(RAIZ / "app" / "web" / "assets")
    with sftp.open(f"{armado}/{ARCHIVO_VERSION}", "w") as f:
        f.write(huella + "\n")
    print(f"Version de los assets: {huella}")
    sftp.close()
    _, errores = ejecutar(cli, f"find {shlex.quote(armado)} -name '*.php' -print0 | xargs -0 -n1 php -l "
                               f"| grep -v 'No syntax errors' || true", silencioso=True)
    if errores.strip():
        print(errores.rstrip())
        sys.exit(f"Errores de sintaxis: NO se activo. El sitio sigue igual; lo armado quedo en {armado}.")
    guardada = f"{versiones}/{sello}"
    rc, _ = ejecutar(cli, comando_cambio(WEBROOT, armado, guardada))
    if rc != 0:
        sys.exit(f"No se pudo activar la version: el sitio sigue con la anterior. Lo armado quedo en {armado}.")
    print(f"Version activada. La anterior quedo en {guardada} (se vuelve con `app --volver`).")
    ejecutar(cli, comando_podar(versiones), silencioso=True)
    ejecutar(cli, f"mkdir -p {shlex.quote(DATOS)} && chmod 750 {shlex.quote(DATOS)}")


def cmd_volver(cli) -> None:
    _, versiones = carpetas_version("x")
    _, salida = ejecutar(cli, f"ls -1 {shlex.quote(versiones)} 2>/dev/null | grep -E '^[0-9]{{8}}-[0-9]{{6}}$' "
                              f"| sort -r | head -1", silencioso=True)
    ultima = salida.strip()
    if not ultima:
        sys.exit(f"No hay versiones guardadas en {versiones}.")
    descartada = f"{versiones}/{time.strftime('%Y%m%d-%H%M%S')}-descartada"
    rc, _ = ejecutar(cli, comando_cambio(WEBROOT, f"{versiones}/{ultima}", descartada))
    if rc != 0:
        sys.exit("No se pudo volver: el sitio sigue como estaba.")
    print(f"De nuevo en la version {ultima}. La que estaba en uso quedo en {descartada}.")


def cmd_config(cli) -> None:
    local = config_local()
    if not local.is_file():
        sys.exit(f"No existe {local.relative_to(RAIZ)} (copiá config.example.php y completalo).")
    motivo = config_coincide(DESTINO, local.read_text(encoding="utf-8"))
    if motivo:
        sys.exit(f"No se sube {local.name}: {motivo}.")
    remoto = f"{CONFDIR}/{DESTINOS[DESTINO]['config_remoto']}"
    sftp = cli.open_sftp()
    mkdirs(sftp, CONFDIR)
    sftp.chmod(CONFDIR, stat.S_IRWXU)  # 700
    sftp.put(str(local), remoto)
    sftp.chmod(remoto, stat.S_IRUSR | stat.S_IWUSR)  # 600
    sftp.close()
    print(f"{local.name} desplegado como {remoto} (600).")


def _opciones_mysql(sftp, usuario: str, clave: str, carpeta: str) -> str:
    """Archivo de opciones 600 con la clave (nunca en la linea de comandos)."""
    ruta = f"{carpeta}/.my-{os.getpid()}.cnf"
    with sftp.open(ruta, "w"):
        pass
    sftp.chmod(ruta, stat.S_IRUSR | stat.S_IWUSR)
    with sftp.open(ruta, "w") as f:
        f.write(mysql_defaults(usuario, clave))
    return ruta


def cmd_schema(cli) -> None:
    """Importa schema.sql solo en una base VACIA (instalacion nueva)."""
    local = config_local()
    c = clave_db_de_config(local.read_text(encoding="utf-8")) if local.is_file() else None
    if c is None:
        sys.exit(f"No pude leer la base y la clave de {local.name}.")
    db, us, pw = c
    remoto = f"{MIGRACION}/schema-{os.getpid()}.sql"
    sftp = cli.open_sftp()
    mkdirs(sftp, MIGRACION)
    sftp.chmod(MIGRACION, stat.S_IRWXU)
    opciones = _opciones_mysql(sftp, us, pw, MIGRACION)
    sftp.put(str(RAIZ / "app" / "db" / "schema.sql"), remoto)
    sftp.close()
    mysql = f"mysql --defaults-extra-file={shlex.quote(opciones)} -h 127.0.0.1 {shlex.quote(db)}"
    try:
        rc, salida = ejecutar(cli, f"set -o pipefail; {mysql} -N -e 'SHOW TABLES' | wc -l", silencioso=True)
        tablas = salida.strip().splitlines()[-1].strip() if salida.strip() else ""
        if rc != 0 or not tablas.isdigit():
            print(salida.rstrip())
            sys.exit("No se pudo consultar la base: no se importo nada.")
        if int(tablas) > 0:
            sys.exit(f"La base {db} ya tiene {tablas} tablas: `schema` es solo para una instalacion nueva.")
        rc, _ = ejecutar(cli, f"{mysql} < {shlex.quote(remoto)} && echo OK")
    finally:
        ejecutar(cli, f"rm -f {shlex.quote(opciones)} {shlex.quote(remoto)}", silencioso=True)
    if rc == 0:
        rc = correr_migraciones(cli)
    sys.exit(rc)


def correr_migraciones(cli) -> int:
    """Sube bin/migrar_esquema.php, el codigo que usa y app/db/migraciones a
    ~/tareas_herramientas/<destino> y lo corre con la config del destino.
    Devuelve el codigo de salida."""
    herr = f"{HOME}/tareas_herramientas/{DESTINO}"
    sftp = cli.open_sftp()
    mkdirs(sftp, herr + "/bin")
    sftp.put(str(RAIZ / "bin" / "migrar_esquema.php"), herr + "/bin/migrar_esquema.php")
    subir_arbol_callado(sftp, RAIZ / "app" / "web" / "app", herr + "/app/web/app")
    subir_arbol_callado(sftp, RAIZ / "app" / "db" / "migraciones", herr + "/app/db/migraciones")
    sftp.close()
    cfg = f"{CONFDIR}/{DESTINOS[DESTINO]['config_remoto']}"
    rc, _ = ejecutar(cli, f"TAREAS_CONFIG={shlex.quote(cfg)} php {shlex.quote(herr + '/bin/migrar_esquema.php')}")
    return rc


def cmd_migrar(cli) -> None:
    sys.exit(correr_migraciones(cli))


def cmd_cron(cli) -> None:
    """Sube bin/cron.php a ~/tareas_bin/<destino>/cron.php (fuera del webroot) y lo revisa con php -l."""
    destino = f"{BIN_DIR}/{DESTINO}"
    sftp = cli.open_sftp()
    mkdirs(sftp, destino)
    sftp.put(str(RAIZ / "bin" / "cron.php"), f"{destino}/cron.php")
    sftp.close()
    rc, _ = ejecutar(cli, f"php -l {shlex.quote(destino + '/cron.php')}")
    if rc != 0:
        sys.exit("cron.php no pasa php -l en el servidor.")
    print(f"Subido {destino}/cron.php")
    print(f"Correlo con: php {destino}/cron.php --app {WEBROOT}/app")


def cmd_test(cli) -> None:
    """Sube test/, bin/ y el codigo y corre las baterias contra la base de TESTS
    (db_tests_* de deploy.local.json), que se vacia en cada corrida. Nunca la de pruebas."""
    cred = credenciales()
    for k in ("db_tests_user", "db_tests_name", "db_tests_pass"):
        if not cred.get(k):
            sys.exit(f"Falta {k} en bin/deploy.local.json (base de tests aparte de la de pruebas).")
    if cred["db_tests_name"] == DESTINOS[DESTINO]["db"]:
        sys.exit("La base de tests no puede ser la de pruebas: los tests vacian todas las tablas.")
    remoto = f"{HOME}/tareas_test_{DESTINO}"
    sftp = cli.open_sftp()
    # test/contrato/grabado/ tiene nombres y correos reales de Planka: NUNCA sube al servidor.
    n = subir_arbol(sftp, RAIZ / "test", remoto + "/test", extra=("grabado",))
    n += subir_arbol(sftp, RAIZ / "app" / "web", remoto + "/app/web")
    n += subir_arbol(sftp, RAIZ / "app" / "db", remoto + "/app/db")
    mkdirs(sftp, remoto + "/bin")
    for nombre in ("migrar_planka.php", "generar_meta_presentar.php", "cron.php"):
        sftp.put(str(RAIZ / "bin" / nombre), f"{remoto}/bin/{nombre}")
    # schema_test compara el codigo con config.example.php (solo ese, nunca las configs reales).
    mkdirs(sftp, remoto + "/app/server-config")
    sftp.put(str(RAIZ / "app" / "server-config" / "config.example.php"),
             remoto + "/app/server-config/config.example.php")
    sftp.close()
    # Si una version vieja del comando la subio, se borra (y se verifica que no quede).
    grabado = shlex.quote(f"{remoto}/test/contrato/grabado")
    ejecutar(cli, f"rm -rf {grabado}", silencioso=True)
    _, quedo = ejecutar(cli, f"test -e {grabado} && echo QUEDA || echo OK", silencioso=True)
    if "QUEDA" in quedo:
        sys.exit("No pude borrar test/contrato/grabado del servidor.")
    print(f"{n + 3} archivos subidos.\n")
    # La clave viaja en un archivo 600 que se lee con `.` (no en la linea de
    # comandos, que en un hosting compartido ven los demas procesos).
    env_remoto = f"{MIGRACION}/.env-test-{os.getpid()}"
    sftp = cli.open_sftp()
    mkdirs(sftp, MIGRACION)
    with sftp.open(env_remoto, "w"):
        pass
    sftp.chmod(env_remoto, stat.S_IRUSR | stat.S_IWUSR)
    with sftp.open(env_remoto, "w") as f:
        f.write("export TAREAS_TEST_DB_HOST=127.0.0.1 TAREAS_TEST_DB_PORT=3306\n"
                f"export TAREAS_TEST_DB_USER={shlex.quote(cred['db_tests_user'])}\n"
                f"export TAREAS_TEST_DB_NAME={shlex.quote(cred['db_tests_name'])}\n"
                f"export TAREAS_TEST_DB_PASS={shlex.quote(cred['db_tests_pass'])}\n")
    sftp.close()
    try:
        rc, _ = ejecutar(cli, f"cd {remoto} && . {shlex.quote(env_remoto)} && php test/run_tests.php; echo \"rc=$?\"")
    finally:
        ejecutar(cli, f"rm -f {shlex.quote(env_remoto)}", silencioso=True)
    sys.exit(0 if "rc=0" in _ else 1)


def cmd_check(cli) -> None:
    _, salida = ejecutar(
        cli,
        f"find {shlex.quote(WEBROOT)} -name '*.php' -print0 | xargs -0 -n1 php -l | grep -v 'No syntax errors' || true",
    )
    print("Sintaxis PHP: OK" if not salida.strip() else "Revisar los errores de arriba.")


def subir_arbol_callado(sftp, origen: Path, destino: str) -> int:
    n = 0
    mkdirs(sftp, destino)
    for item in sorted(origen.iterdir()):
        remoto = posixpath.join(destino, item.name)
        if item.is_dir():
            n += subir_arbol_callado(sftp, item, remoto)
        else:
            sftp.put(str(item), remoto)
            n += 1
    return n


def cmd_migrar_planka(cli, sueltos: list[str], opciones: set[str]) -> None:
    sql, datos, tablas = (Path(s) for s in sueltos)
    for p, f in ((sql, Path.is_file), (datos, Path.is_dir), (tablas, Path.is_file)):
        if not f(p):
            sys.exit(f"No existe: {p}")
    herr = f"{HOME}/tareas_herramientas/{DESTINO}"
    sftp = cli.open_sftp()
    mkdirs(sftp, MIGRACION)
    sftp.chmod(MIGRACION, stat.S_IRWXU)
    # Las herramientas: el migrador y el codigo que requiere (../app/web/app/...).
    mkdirs(sftp, herr + "/bin")
    sftp.put(str(RAIZ / "bin" / "migrar_planka.php"), herr + "/bin/migrar_planka.php")
    subir_arbol_callado(sftp, RAIZ / "app" / "web" / "app", herr + "/app/web/app")
    remoto_sql = f"{MIGRACION}/planka.sql"
    sftp.put(str(sql), remoto_sql)
    sftp.chmod(remoto_sql, stat.S_IRUSR | stat.S_IWUSR)
    sftp.put(str(tablas), f"{MIGRACION}/tablas-y-filas.txt")
    n = subir_arbol_callado(sftp, datos, f"{MIGRACION}/data")
    sftp.close()
    print(f"Subidos planka.sql, tablas-y-filas.txt y {n} archivos de data a {MIGRACION}.")
    cfg = f"{CONFDIR}/{DESTINOS[DESTINO]['config_remoto']}"
    forzar = " --forzar" if "--forzar" in opciones else ""
    try:
        rc, _ = ejecutar(cli, f"TAREAS_CONFIG={shlex.quote(cfg)} php {shlex.quote(herr + '/bin/migrar_planka.php')} "
                              f"--sql {shlex.quote(remoto_sql)} --datos {shlex.quote(MIGRACION + '/data')} "
                              f"--destino-datos {shlex.quote(DATOS)} "
                              f"--verificar {shlex.quote(MIGRACION + '/tablas-y-filas.txt')}{forzar}")
    finally:
        # El dump tiene datos reales: no se queda en el servidor pase lo que pase.
        ejecutar(cli, f"rm -f {shlex.quote(remoto_sql)}", silencioso=True)
        print("planka.sql borrado del servidor.")
    sys.exit(rc)


def main(argv=None) -> None:
    argv = sys.argv[1:] if argv is None else argv
    if not argv or argv[0] in ("-h", "--help", "help"):
        print(__doc__)
        sys.exit(0 if argv else 2)
    try:
        accion, destino, sueltos, opciones = leer_argumentos(argv)
    except ErrorUso as e:
        print(f"Error: {e}\n", file=sys.stderr)
        print(__doc__, file=sys.stderr)
        sys.exit(2)
    configurar_destino(destino)
    print(f"Destino: {DESTINO.upper()}  ({URL})")
    cli = conectar("--aceptar-clave-nueva" in opciones)
    try:
        if accion == "app":
            cmd_app(cli, opciones)
        elif accion == "config":
            cmd_config(cli)
        elif accion == "schema":
            cmd_schema(cli)
        elif accion == "migrar":
            cmd_migrar(cli)
        elif accion == "cron":
            cmd_cron(cli)
        elif accion == "test":
            cmd_test(cli)
        elif accion == "check":
            cmd_check(cli)
        elif accion == "migrar-planka":
            cmd_migrar_planka(cli, sueltos, opciones)
        elif accion == "run":
            rc, _ = ejecutar(cli, sueltos[0])
            sys.exit(rc)
    finally:
        cli.close()


if __name__ == "__main__":
    main()
