#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Graba el contrato de la API de Planka 2.1.1 real: hace la misma secuencia de llamadas que usa
ITHOS (comun/planka.py) contra un proyecto descartable ZZ-CONTRATO-<fecha> y guarda un JSON por
llamada en test/contrato/grabado/ (gitignored). Los IDs, fechas y tokens se reemplazan por
marcadores estables para comparar la FORMA de las respuestas, no los valores.

Solo stdlib (urllib). Uso:
    python bin/grabar_contrato.py --url https://tareas.intellihelp.tech

La API key se lee en runtime (nunca se imprime ni se guarda):
  1) variable de entorno PLANKA_API_KEY (pisa a todo), o
  2) clientes.json de ITHOS -> objeto "planka" -> "api_key" (y "ithos_user_id" como usuario).
Siempre intenta limpiar lo que creo (try/finally) y verifica al final que no quede ningun
proyecto ZZ-CONTRATO-*.
"""

import argparse
import json
import os
import re
import sys
import time
import urllib.error
import urllib.request
from datetime import datetime

RAIZ = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SALIDA = os.path.join(RAIZ, "test", "contrato", "grabado")
CLIENTES_JSON = r"C:/Users/bsierra/Pictures/jarvis-cloud/ITHOS/central/clientes.json"
POS = 65536
ID_INEXISTENTE = "1000000000000000000"

TIPOS = ["project", "board", "list", "card", "user", "projectManager", "boardMembership",
         "cardMembership", "label", "cardLabel", "taskList", "task", "attachment", "comment",
         "action", "notification", "notificationService", "customFieldGroup", "customField",
         "customFieldValue", "baseCustomFieldGroup", "backgroundImage", "webhook", "session"]
RE_ID = re.compile(r"\b\d{15,20}\b")
RE_FECHA = re.compile(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})")
CLAVES_TOKEN = {"token", "accesstoken", "apikey", "api_key", "refreshtoken", "password"}


# --------------------------------------------------------------------------- normalizacion
class Normalizador:
    def __init__(self):
        self.mapa = {}          # id real -> marcador
        self.cont = {}          # (tipo, externo) -> contador
        self.externo = False    # True mientras se normaliza el estado previo (GET inicial)

    def registrar(self, tipo, id_real, etiqueta=None):
        id_real = str(id_real)
        if id_real in self.mapa:
            return self.mapa[id_real]
        if etiqueta:
            m = f"<id:{tipo}:{etiqueta}>"
        else:
            pref = "x" if self.externo else ""
            n = self.cont.get((tipo, self.externo), 0) + 1
            self.cont[(tipo, self.externo)] = n
            m = f"<id:{tipo}:{pref}{n}>"
        self.mapa[id_real] = m
        return m

    @staticmethod
    def _singular(clave):
        if clave.endswith("ies"):
            return clave[:-3] + "y"
        return clave[:-1] if clave.endswith("s") else clave

    def _tipo_de_clave(self, clave):
        """listId -> list, creatorUserId -> user, ownerProjectManagerId -> projectManager."""
        if not clave.endswith("Id") or clave == "Id":
            return None
        low = clave.lower()
        mejor = None
        for t in TIPOS:
            if low.endswith(t.lower() + "id") and (mejor is None or len(t) > len(mejor)):
                mejor = t
        return mejor

    def _cadena(self, s, tipo=None):
        if RE_FECHA.fullmatch(s):
            return "<fecha>"
        s = RE_FECHA.sub("<fecha>", s)
        s = re.sub(r"ZZ-CONTRATO-[\w-]+", "ZZ-CONTRATO-<fecha>", s)
        if tipo and RE_ID.fullmatch(s):
            return self.registrar(tipo, s)
        return RE_ID.sub(lambda m: self.registrar("id", m.group(0)), s)

    def valor(self, o, hint=None, clave=None):
        if isinstance(o, dict):
            salida = {}
            for k, v in o.items():
                if k.lower() in CLAVES_TOKEN and isinstance(v, str):
                    salida[k] = "<token>"
                    continue
                if k == "id":
                    h = hint
                elif k in ("item", "items"):
                    h = hint
                elif self._tipo_de_clave(k):
                    h = self._tipo_de_clave(k)
                else:
                    h = self._singular(k)
                    if h not in TIPOS:
                        h = None
                salida[k] = self.valor(v, h, k)
            return salida
        if isinstance(o, list):
            return [self.valor(v, hint, clave) for v in o]
        if isinstance(o, (str, int)) and not isinstance(o, bool):
            s = str(o)
            if isinstance(o, str):
                return self._cadena(s, hint if (clave == "id" or (clave and clave.endswith("Id"))
                                                or clave in ("item", "items")) else None)
            return o
        return o

    def ruta(self, path):
        return self._cadena(path)


# --------------------------------------------------------------------------- cliente HTTP
class Cliente:
    def __init__(self, base, key):
        self.base = base.rstrip("/")
        self.key = key

    def llamar(self, metodo, path, body=None, key="usar"):
        headers = {"Accept": "application/json"}
        k = self.key if key == "usar" else key
        if k:
            headers["X-API-Key"] = k
        data = None
        if body is not None:
            headers["Content-Type"] = "application/json"
            data = json.dumps(body).encode("utf-8")
        req = urllib.request.Request(self.base + path, data=data, headers=headers, method=metodo)
        try:
            with urllib.request.urlopen(req, timeout=30) as r:
                status, raw = r.status, r.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            status, raw = e.code, e.read().decode("utf-8", "replace")
        try:
            resp = json.loads(raw) if raw else {}
        except ValueError:
            resp = {"_texto": raw}
        return status, resp


def cargar_credenciales(ruta_clientes):
    key = os.environ.get("PLANKA_API_KEY")
    user = os.environ.get("PLANKA_USER_ID")
    if not key or not user:
        try:
            with open(ruta_clientes, encoding="utf-8") as f:
                datos = json.load(f)
        except OSError:
            datos = None

        def buscar(o):
            if isinstance(o, dict):
                if isinstance(o.get("planka"), dict):
                    return o["planka"]
                for v in o.values():
                    r = buscar(v)
                    if r:
                        return r
            elif isinstance(o, list):
                for v in o:
                    r = buscar(v)
                    if r:
                        return r
            return None

        pl = buscar(datos) if datos else None
        if pl:
            key = key or pl.get("api_key")
            user = user or pl.get("ithos_user_id")
    if not key or not user:
        sys.exit("Falta la API key o el user id: definí PLANKA_API_KEY y PLANKA_USER_ID, "
                 "o dejá accesible clientes.json de ITHOS (--clientes).")
    return key, str(user)


# --------------------------------------------------------------------------- grabador
class Grabador:
    def __init__(self, cli, key):
        self.cli = cli
        self.key = key
        self.norm = Normalizador()
        self.registros = []     # (archivo_base, request, status, response, hint)
        self.n_archivos = 0

    def call(self, nombre, metodo, path, body=None, hint=None, key="usar", externo=False):
        """Hace la llamada, la guarda en memoria (se normaliza al escribir) y devuelve (status, resp)."""
        status, resp = self.cli.llamar(metodo, path, body, key)
        self.registros.append((nombre, metodo, path, body, status, resp, hint, externo))
        print(f"  {nombre}: {metodo} -> HTTP {status}")
        return status, resp

    def escribir(self):
        os.makedirs(SALIDA, exist_ok=True)
        for f in os.listdir(SALIDA):
            if f.endswith(".json"):
                os.remove(os.path.join(SALIDA, f))
        lista = []
        for nombre, metodo, path, body, status, resp, hint, externo in self.registros:
            self.norm.externo = externo
            n_resp = self.norm.valor(resp, hint)
            n_body = self.norm.valor(body) if body is not None else None
            n_path = self.norm.ruta(path)
            slug = re.sub(r"[^a-z0-9]+", "-", re.sub(r"<id:[^>]+>", "id", n_path).lower()).strip("-")
            archivo = f"{nombre}-{metodo.lower()}-{slug}.json"
            texto = json.dumps({"request": {"method": metodo, "path": n_path, "body": n_body},
                                "status": status, "response": n_resp},
                               ensure_ascii=False, indent=2, sort_keys=False)
            if self.key in texto:
                sys.exit("ABORTADO: la API key aparece en un archivo a grabar")
            with open(os.path.join(SALIDA, archivo), "w", encoding="utf-8") as f:
                f.write(texto + "\n")
            lista.append((archivo, status))
        return lista


def item_id(resp):
    return (resp.get("item") or {}).get("id")


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--url", required=True)
    ap.add_argument("--clientes", default=CLIENTES_JSON)
    a = ap.parse_args()

    key, ithos = cargar_credenciales(a.clientes)
    g = Grabador(Cliente(a.url, key), key)
    g.norm.registrar("user", ithos, "ithos")
    g.norm.registrar("board", ID_INEXISTENTE, "inexistente")

    marca = datetime.now().strftime("%Y%m%d-%H%M%S")
    nombre_proy = f"ZZ-CONTRATO-{marca}"
    proy = None
    boards, borrados = [], set()
    fallo = None
    print(f"Grabando contra {a.url} (proyecto {nombre_proy})")
    try:
        st, r = g.call("01", "GET", "/api/projects", hint="project", externo=True)
        st, r = g.call("02", "POST", "/api/projects", {"name": nombre_proy, "type": "private"}, "project")
        proy = item_id(r)
        if not proy:
            raise RuntimeError("no se pudo crear el proyecto descartable")
        g.norm.registrar("project", proy)

        st, r = g.call("03", "POST", f"/api/projects/{proy}/boards",
                       {"name": "Contrato", "position": POS}, "board")
        b1 = item_id(r)
        if not b1:
            raise RuntimeError("no se pudo crear el board")
        boards.append(b1)
        g.norm.registrar("board", b1)

        g.call("04", "GET", f"/api/boards/{b1}", hint="board")

        st, r = g.call("05a", "POST", f"/api/boards/{b1}/lists",
                       {"type": "active", "name": "Por hacer", "position": POS}, "list")
        l1 = item_id(r)
        st, r = g.call("05b", "POST", f"/api/boards/{b1}/lists",
                       {"type": "active", "name": "Haciendo", "position": POS * 2, "color": "berry-red"}, "list")
        l2 = item_id(r)
        if not (l1 and l2):
            raise RuntimeError("no se pudieron crear las listas")
        g.norm.registrar("list", l1)
        g.norm.registrar("list", l2)

        g.call("06", "PATCH", f"/api/lists/{l1}", {"name": "Por hacer (renombrada)"}, "list")
        g.call("07", "POST", f"/api/boards/{b1}/board-memberships",
               {"userId": ithos, "role": "editor"}, "boardMembership")
        g.call("08", "POST", f"/api/projects/{proy}/project-managers", {"userId": ithos}, "projectManager")

        st, r = g.call("09", "POST", f"/api/lists/{l1}/cards",
                       {"type": "project", "name": "Tarjeta de contrato",
                        "description": "Descripcion de prueba", "position": POS}, "card")
        card = item_id(r)
        if not card:
            raise RuntimeError("no se pudo crear la tarjeta")
        g.norm.registrar("card", card)

        g.call("10", "PATCH", f"/api/cards/{card}", {"listId": l2, "position": POS}, "card")

        st, r = g.call("11a", "POST", f"/api/projects/{proy}/boards",
                       {"name": "Contrato 2", "position": POS * 2}, "board")
        b2 = item_id(r)
        if not b2:
            raise RuntimeError("no se pudo crear el segundo board")
        boards.append(b2)
        g.norm.registrar("board", b2)
        # el board nuevo no trae listas: hace falta una para mover la tarjeta (no esta en el brief)
        st, r = g.call("11a2", "POST", f"/api/boards/{b2}/lists",
                       {"type": "active", "name": "Destino", "position": POS}, "list")
        l3 = item_id(r)
        if not l3:
            raise RuntimeError("no se pudo crear la lista del segundo board")
        g.norm.registrar("list", l3)
        g.call("11b", "PATCH", f"/api/cards/{card}",
               {"boardId": b2, "listId": l3, "position": POS}, "card")

        g.call("12", "POST", f"/api/cards/{card}/card-memberships", {"userId": ithos}, "cardMembership")
        g.call("13", "POST", f"/api/cards/{card}/card-memberships", {"userId": ithos}, "cardMembership")
        g.call("14", "GET", f"/api/boards/{ID_INEXISTENTE}", hint="board")
        g.call("15a", "GET", "/api/projects", hint="project", key=None)
        g.call("15b", "GET", "/api/projects", hint="project", key="clave-invalida")

        # DELETE del proyecto con boards adentro (Planka lo rechaza: "Must not have boards")
        g.call("16a0", "DELETE", f"/api/projects/{proy}", hint="project")
        st, _ = g.call("16a", "DELETE", f"/api/boards/{b1}", hint="board")
        if st < 300:
            borrados.add(b1)
        st, _ = g.call("16b", "DELETE", f"/api/boards/{b2}", hint="board")
        if st < 300:
            borrados.add(b2)
        st, _ = g.call("16c", "DELETE", f"/api/projects/{proy}", hint="project")
        if st < 300:
            proy_borrado = True
            proy = None
    except Exception as e:  # noqa: BLE001
        fallo = e
        print(f"ERROR durante la grabacion: {e}")
    finally:
        # limpieza silenciosa de lo que haya quedado (no se graba)
        if proy:
            for b in boards:
                if b not in borrados:
                    s, _ = g.cli.llamar("DELETE", f"/api/boards/{b}")
                    print(f"  limpieza: DELETE board -> HTTP {s}")
            s, _ = g.cli.llamar("DELETE", f"/api/projects/{proy}")
            print(f"  limpieza: DELETE proyecto -> HTTP {s}")
        # verificacion final (se graba como 17)
        try:
            st, r = g.call("17", "GET", "/api/projects", hint="project", externo=True)
            restos = [p for p in (r.get("items") or []) if str(p.get("name", "")).startswith("ZZ-CONTRATO-")]
        except Exception as e:  # noqa: BLE001
            restos = ["?"]
            print(f"No se pudo verificar la limpieza: {e}")
        lista = g.escribir()

    print(f"\nArchivos grabados: {len(lista)} en {SALIDA}")
    for archivo, st in lista:
        print(f"  {st}  {archivo}")
    print("Limpieza verificada: " + ("NO, quedan proyectos ZZ-CONTRATO-*" if restos else "si, no queda ningun ZZ-CONTRATO-*"))
    if fallo or restos:
        sys.exit(1)


if __name__ == "__main__":
    main()
