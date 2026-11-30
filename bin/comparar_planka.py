#!/usr/bin/env python3
"""
Compara Planka vivo con lo migrado a tareas-intellihelp y (con --aplicar) pasa las diferencias.

    python bin/comparar_planka.py --planka https://tareas.intellihelp.tech [--planka-ip IP] \\
        --nuevo https://tareas-nuevo.intellihelp.tech [--nuevo-ip IP] \\
        --exportado-el 2026-11-30T03:39:00Z [--aplicar] [--informe ensayo.json] [--estado ids.json]

A Planka solo se le hacen GET (el cliente se crea con solo_lectura=True: cualquier otro método
tira PermissionError antes de abrir la conexión). Con --aplicar se escribe únicamente en la app
nueva, y solo si no hay decisiones pendientes; se niega (código 2) si --nuevo podría ser Planka
(mismo nombre sin IPs explícitas y distintas, una IP de Planka, o tareas.intellihelp.tech sin --nuevo-ip).

Volver a correr es seguro: las tarjetas creadas se anotan en el archivo de --estado (por defecto
comparar_planka-ids.json junto al informe) apenas se crean, y no se vuelven a crear; los
comentarios ya copiados se reconocen por su texto.

--planka-ip / --nuevo-ip abren la conexión a esa IP pero validan el certificado y mandan el
nombre de la URL (SNI y Host): sirve cuando el DNS ya apunta a otro lado o no resuelve.

La API key y el ithos_user_id salen de ITHOS/central/clientes.json (carpeta en ITHOS_DIR) o la
clave de ITHOS_PLANKA_KEY, que manda. La clave nunca se imprime.

Código de salida: 0 iguales (o todo aplicado), 1 error de lectura o de escritura,
2 error de uso, 3 quedan diferencias (sin --aplicar) o hay decisiones.
"""
from __future__ import annotations

import argparse
import http.client
import json
import os
import socket
import sys
from dataclasses import asdict, dataclass, field
from datetime import datetime
from pathlib import Path
from urllib.parse import urlsplit

for _f in (sys.stdout, sys.stderr):
    try:
        _f.reconfigure(encoding="utf-8", errors="replace")
    except AttributeError:
        pass

CAMPOS_TARJETA = ("name", "description", "dueDate", "isDueCompleted", "listId", "position", "boardId")
CAMPOS_LISTA = ("name", "position", "color", "type")
CONTEOS = ("labels", "cardLabels", "taskLists", "tasks", "attachments", "customFieldValues")
CAMPOS_FECHA = ("dueDate", "createdAt", "updatedAt")


# ---------------------------------------------------------------- cliente HTTP

class ErrorApi(Exception):
    """Respuesta HTTP de error. Sin cuerpo ni headers: solo el status y la ruta."""

    def __init__(self, status: int, ruta: str):
        super().__init__(f"HTTP {status} en {ruta}")
        self.status = status
        self.ruta = ruta


class _ConexionIP(http.client.HTTPSConnection):
    """HTTPS a una IP fija, validando el certificado y mandando SNI/Host del nombre."""

    def __init__(self, host: str, ip: str, **kw):
        super().__init__(host, **kw)
        self._ip = ip

    def connect(self):
        sock = socket.create_connection((self._ip, self.port), self.timeout, self.source_address)
        self.sock = self._context.wrap_socket(sock, server_hostname=self.host)


class Cliente:
    def __init__(self, base: str, clave: str, ip: str | None = None, solo_lectura: bool = False):
        partes = urlsplit(base)
        if partes.scheme != "https" or not partes.hostname:
            raise ValueError("la URL tiene que ser https:// (la API key viaja en el header)")
        self.base = base.rstrip("/")
        self._host = partes.hostname
        self._puerto = partes.port or 443
        self._prefijo = partes.path.rstrip("/")
        self._clave = clave
        self.ip = ip
        self.solo_lectura = solo_lectura

    def __repr__(self) -> str:
        extra = f", ip={self.ip!r}" if self.ip else ""
        return f"Cliente({self.base!r}{extra}, solo_lectura={self.solo_lectura})"

    def pedir(self, metodo: str, ruta: str, cuerpo: dict | None = None) -> dict:
        if self.solo_lectura and metodo != "GET":
            raise PermissionError(f"{self.base} es de solo lectura: no se permite {metodo} {ruta}")
        if self.ip:
            con = _ConexionIP(self._host, self.ip, port=self._puerto, timeout=30)
        else:
            con = http.client.HTTPSConnection(self._host, self._puerto, timeout=30)
        headers = {"Accept": "application/json", "X-API-Key": self._clave}
        datos = None
        if cuerpo is not None:
            datos = json.dumps(cuerpo).encode("utf-8")
            headers["Content-Type"] = "application/json"
        try:
            con.request(metodo, self._prefijo + ruta, body=datos, headers=headers)
            r = con.getresponse()
            texto = r.read()
            if r.status >= 400:
                raise ErrorApi(r.status, ruta)
        finally:
            con.close()
        return json.loads(texto) if texto.strip() else {}


# ---------------------------------------------------------------- lectura

def _s(v):
    return None if v is None else str(v)


def _tomar(obj: dict, campos: tuple[str, ...], ids: tuple[str, ...] = ()) -> dict:
    d = {k: obj.get(k) for k in campos}
    for k in ids:
        d[k] = _s(d[k])
    return d


def leer_estado(cli) -> dict:
    """Lee proyectos, tableros, listas, tarjetas y miembros de tarjeta (solo GET)."""
    r = cli.pedir("GET", "/api/projects")
    inc = r.get("included") or {}
    e: dict = {"projects": {}, "boards": {}, "lists": {}, "cards": {}, "cardMemberships": {},
               "conteos": {}, "users": {}}
    for p in r.get("items") or []:
        e["projects"][str(p["id"])] = _tomar(p, ("id", "name", "createdAt", "updatedAt"), ("id",))
    for u in inc.get("users") or []:
        e["users"][str(u["id"])] = u.get("name")
    for b0 in sorted(inc.get("boards") or [], key=lambda x: str(x["id"])):
        bid = str(b0["id"])
        rb = cli.pedir("GET", f"/api/boards/{bid}")
        b = rb.get("item") or b0
        ib = rb.get("included") or {}
        e["boards"][bid] = _tomar(b, ("id", "projectId", "name", "createdAt", "updatedAt"), ("id", "projectId"))
        for x in ib.get("lists") or []:
            e["lists"][str(x["id"])] = _tomar(
                x, ("id", "boardId", "name", "position", "color", "type", "createdAt", "updatedAt"), ("id", "boardId"))
        for x in ib.get("cards") or []:
            e["cards"][str(x["id"])] = _tomar(
                x, ("id", "boardId", "listId", "name", "description", "position", "dueDate", "isDueCompleted",
                    "commentsTotal", "creatorUserId", "createdAt", "updatedAt"),
                ("id", "boardId", "listId", "creatorUserId"))
        for m in ib.get("cardMemberships") or []:
            cid, uid = str(m["cardId"]), str(m["userId"])
            e["cardMemberships"][f"{cid}:{uid}"] = {"cardId": cid, "userId": uid, "createdAt": m.get("createdAt")}
        e["conteos"][bid] = {k: len(ib.get(k) or []) for k in CONTEOS}
        for u in ib.get("users") or []:
            e["users"][str(u["id"])] = u.get("name")
    return e


# ---------------------------------------------------------------- planificación

@dataclass
class Paso:
    metodo: str
    ruta: str
    cuerpo: dict | None
    motivo: str
    crea_tarjeta_de: str | None = None


@dataclass
class Plan:
    pasos: list[Paso] = field(default_factory=list)
    decisiones: list[str] = field(default_factory=list)
    avisos: list[str] = field(default_factory=list)

    def vacio(self) -> bool:
        return not (self.pasos or self.decisiones or self.avisos)


def fecha(s: str | None) -> datetime | None:
    """ISO 8601 con o sin milisegundos y con Z (o con offset) → datetime con zona."""
    if not s:
        return None
    d = datetime.fromisoformat(str(s).replace("Z", "+00:00"))
    if d.tzinfo is None:
        raise ValueError(f"fecha sin zona: {s}")
    return d


def es_posterior(s: str | None, corte: datetime) -> bool:
    d = fecha(s)
    return d is not None and d > corte


def _cambio(obj: dict, corte: datetime) -> bool:
    return es_posterior(obj.get("updatedAt") or obj.get("createdAt"), corte)


def _igual(campo: str, a, b) -> bool:
    if campo in CAMPOS_FECHA and a and b:
        return fecha(a) == fecha(b)
    if isinstance(a, (int, float)) and isinstance(b, (int, float)) and not isinstance(a, bool):
        return float(a) == float(b)
    return a == b


def _distintos(pl: dict, nu: dict, campos: tuple[str, ...]) -> dict:
    return {k: pl.get(k) for k in campos if not _igual(k, pl.get(k), nu.get(k))}


def _nombre(obj: dict) -> str:
    return f"{obj['id']} «{obj.get('name')}»"


def _con_alias(nuevo: dict, planka: dict, creadas: dict[str, str]) -> tuple[dict, set[str]]:
    """La app nueva vista con los IDs de Planka para las tarjetas que este script ya creó.

    Devuelve (estado, IDs de Planka con alias). Una tarjeta creada por el script sigue a Planka:
    sus diferencias se pasan como si solo hubiera cambiado Planka."""
    if not creadas:
        return nuevo, set()
    nuevo = {**nuevo, "cards": dict(nuevo["cards"]), "cardMemberships": dict(nuevo["cardMemberships"])}
    alias: set[str] = set()
    for pid, nid in creadas.items():
        if pid in planka["cards"] and pid not in nuevo["cards"] and nid in nuevo["cards"]:
            nuevo["cards"][pid] = {**nuevo["cards"].pop(nid), "id": pid}
            for k in [k for k, m in nuevo["cardMemberships"].items() if m["cardId"] == nid]:
                m = nuevo["cardMemberships"].pop(k)
                nuevo["cardMemberships"][f"{pid}:{m['userId']}"] = {**m, "cardId": pid}
            alias.add(pid)
    return nuevo, alias


def planificar(planka: dict, nuevo: dict, corte: datetime, ithos_user: str,
               creadas: dict[str, str] | None = None) -> Plan:
    """`creadas`: {id de Planka: id nuevo} de las tarjetas que este script ya creó en la app nueva
    (sale del archivo de estado): no se vuelven a crear."""
    plan = Plan()
    ithos_user = str(ithos_user)
    creadas = creadas or {}
    nuevo, alias = _con_alias(nuevo, planka, creadas)
    pasos_listas: list[Paso] = []
    pasos_crear: list[Paso] = []
    pasos_tarjetas: list[Paso] = []
    pasos_miembros: list[Paso] = []
    pasos_comentarios: list[Paso] = []

    # Proyectos, tableros y listas que solo están en Planka: ITHOS guarda esos IDs y por la API
    # se crearían con otro ID. Lo que cuelga de ellos queda cubierto por esa decisión.
    proyectos_faltan = set(planka["projects"]) - set(nuevo["projects"])
    for pid in sorted(proyectos_faltan):
        plan.decisiones.append(f"Proyecto {_nombre(planka['projects'][pid])} está solo en Planka "
                               "(ITHOS referencia su ID; no se recrea por API).")
    boards_faltan = set(planka["boards"]) - set(nuevo["boards"])
    for bid in sorted(boards_faltan):
        b = planka["boards"][bid]
        if b.get("projectId") in proyectos_faltan:
            continue
        plan.decisiones.append(f"Tablero {_nombre(b)} está solo en Planka "
                               "(ITHOS referencia su ID; no se recrea por API).")
    listas_faltan = set(planka["lists"]) - set(nuevo["lists"])
    for lid in sorted(listas_faltan):
        lista = planka["lists"][lid]
        if lista.get("boardId") in boards_faltan:
            continue
        plan.decisiones.append(f"Lista {_nombre(lista)} del tablero {lista.get('boardId')} está solo en Planka "
                               "(ITHOS referencia su ID; no se recrea por API).")

    for lid in sorted(set(planka["lists"]) & set(nuevo["lists"])):
        pl, nu = planka["lists"][lid], nuevo["lists"][lid]
        dif = _distintos(pl, nu, CAMPOS_LISTA)
        if not dif:
            continue
        cp_, cn = _cambio(pl, corte), _cambio(nu, corte)
        if cp_ and cn:
            plan.decisiones.append(f"Lista {_nombre(pl)}: conflicto, cambió en los dos después del corte "
                                   f"({', '.join(dif)}).")
        elif cp_:
            pasos_listas.append(Paso("PATCH", f"/api/lists/{lid}", dif, f"lista {_nombre(pl)} cambió en Planka"))
        elif not cn:
            plan.avisos.append(f"Lista {_nombre(pl)} difiere sin cambios posteriores (revisar la migración): "
                               f"{', '.join(dif)}.")

    # Tarjetas
    con_tarjeta: set[str] = set()  # tarjetas que existen (o van a existir) en la app nueva
    for cid in sorted(set(planka["cards"]) | set(nuevo["cards"])):
        pl, nu = planka["cards"].get(cid), nuevo["cards"].get(cid)
        if pl and nu:
            con_tarjeta.add(cid)
            dif = _distintos(pl, nu, CAMPOS_TARJETA)
            if not dif:
                continue
            cp_, cn = _cambio(pl, corte), _cambio(nu, corte) and cid not in alias
            if cp_ and cn:
                plan.decisiones.append(f"Tarjeta {_nombre(pl)}: conflicto, cambió en los dos después del corte "
                                       f"({', '.join(dif)}).")
            elif cp_:
                if "boardId" in dif:
                    dif["listId"] = pl.get("listId")
                pasos_tarjetas.append(Paso("PATCH", f"/api/cards/{cid}", dif, f"tarjeta {_nombre(pl)} cambió en Planka"))
            elif not cn:
                plan.avisos.append(f"Tarjeta {_nombre(pl)} difiere sin cambios posteriores (revisar la migración): "
                                   f"{', '.join(dif)}.")
        elif pl:
            if pl.get("listId") in listas_faltan:
                continue  # cubierta por la decisión de su lista o tablero
            if not es_posterior(pl.get("createdAt"), corte):
                plan.decisiones.append(f"Tarjeta {_nombre(pl)} está solo en Planka y es anterior al corte: "
                                       "debería estar migrada.")
            elif cid in creadas:
                plan.avisos.append(f"Tarjeta {_nombre(pl)} ya se creó en la app nueva como {creadas[cid]} y ahí "
                                   "no está (¿se borró o archivó?): no se vuelve a crear.")
            elif str(pl.get("creatorUserId")) == ithos_user:
                plan.decisiones.append(f"Tarjeta {_nombre(pl)} la creó ITHOS después del corte: ITHOS guarda ese ID "
                                       "(crearla por API le da otro).")
            else:
                cuerpo = {"type": "project", "name": pl.get("name"), "position": pl.get("position"),
                          "description": pl.get("description"), "dueDate": pl.get("dueDate")}
                pasos_crear.append(Paso("POST", f"/api/lists/{pl.get('listId')}/cards", cuerpo,
                                        f"tarjeta {_nombre(pl)} nueva en Planka", crea_tarjeta_de=cid))
                plan.avisos.append(f"Tarjeta {_nombre(pl)} se crea en la app nueva con un ID nuevo.")
                con_tarjeta.add(cid)
        else:
            if not es_posterior(nu.get("createdAt"), corte):
                plan.decisiones.append(f"Tarjeta {_nombre(nu)} está solo en la app nueva y es anterior al corte: "
                                       "borrada (o archivada) en Planka después del export (no se borra sola).")
            # creada después del corte: la hizo alguien en la app nueva, se respeta

    # Miembros de tarjeta
    mp, mn = planka["cardMemberships"], nuevo["cardMemberships"]
    for k in sorted(set(mp) - set(mn)):
        m = mp[k]
        if m["cardId"] not in con_tarjeta:
            continue
        if es_posterior(m.get("createdAt"), corte):
            pasos_miembros.append(Paso("POST", f"/api/cards/{m['cardId']}/card-memberships", {"userId": m["userId"]},
                                       f"miembro {planka['users'].get(m['userId'], m['userId'])} agregado en Planka"))
        else:
            plan.avisos.append(f"Miembro {m['userId']} de la tarjeta {m['cardId']} está solo en Planka y es anterior "
                               "al corte (revisar la migración).")
    for k in sorted(set(mn) - set(mp)):
        m = mn[k]
        if m["cardId"] not in planka["cards"]:
            continue
        if not es_posterior(m.get("createdAt"), corte):
            pasos_miembros.append(Paso("DELETE", f"/api/cards/{m['cardId']}/card-memberships/userId:{m['userId']}",
                                       None, f"miembro {nuevo['users'].get(m['userId'], m['userId'])} "
                                             "sacado en Planka"))

    # Comentarios
    for cid in sorted(con_tarjeta):
        pl = planka["cards"][cid]
        en_nuevo = (nuevo["cards"].get(cid) or {}).get("commentsTotal") or 0
        if (pl.get("commentsTotal") or 0) > en_nuevo:
            pasos_comentarios.append(Paso("COPIAR_COMENTARIOS", f"/api/cards/{cid}/comments", None,
                                          f"tarjeta {_nombre(pl)}: {pl.get('commentsTotal')} comentarios en Planka, "
                                          f"{en_nuevo} en la app nueva"))

    # Conteos de lo que no se pasa solo
    for bid in sorted(set(planka["conteos"]) & set(nuevo["conteos"])):
        cpl, cnu = planka["conteos"][bid], nuevo["conteos"][bid]
        for k in CONTEOS:
            if cpl.get(k, 0) != cnu.get(k, 0):
                plan.avisos.append(f"Tablero {bid} «{planka['boards'].get(bid, {}).get('name')}»: {k} Planka="
                                   f"{cpl.get(k, 0)}, nuevo={cnu.get(k, 0)} (pasar a mano).")

    plan.pasos = pasos_listas + pasos_crear + pasos_tarjetas + pasos_miembros + pasos_comentarios
    return plan


# ---------------------------------------------------------------- ejecución

def _resumen(nombre: str, e: dict) -> str:
    return (f"{nombre}: {len(e['projects'])} proyectos, {len(e['boards'])} tableros, {len(e['lists'])} listas, "
            f"{len(e['cards'])} tarjetas, {len(e['cardMemberships'])} miembros de tarjeta")


def _con_ids_nuevos(ruta: str, ids: dict[str, str]) -> str:
    partes = ruta.split("/")
    for i in range(1, len(partes)):
        if partes[i - 1] == "cards" and partes[i] in ids:
            partes[i] = ids[partes[i]]
    return "/".join(partes)


def _fecha_local(s: str) -> str:
    return fecha(s).astimezone().strftime("%d/%m/%Y %H:%M")


MAX_PAGINAS_COMENTARIOS = 200  # 50 por página: 10.000 comentarios por tarjeta como mucho
ERRORES = (ErrorApi, OSError, http.client.HTTPException, ValueError, KeyError, TypeError, AttributeError)


def _leer_comentarios(cli, ruta: str, corte: datetime | None = None) -> tuple[list[dict], dict]:
    """Comentarios de una tarjeta (paginados con beforeId, del más nuevo al más viejo).

    Con `corte`, solo los posteriores (y deja de paginar al primero anterior). Devuelve
    (comentarios, {userId: nombre})."""
    todos: list[dict] = []
    nombres: dict = {}
    antes_de = None
    for _ in range(MAX_PAGINAS_COMENTARIOS):
        r = cli.pedir("GET", ruta + (f"?beforeId={antes_de}" if antes_de else ""))
        items = r.get("items") or []
        for u in (r.get("included") or {}).get("users") or []:
            nombres[str(u["id"])] = u.get("name")
        utiles = [c for c in items if corte is None or es_posterior(c.get("createdAt"), corte)]
        todos += utiles
        if not items or len(utiles) < len(items):
            return todos, nombres
        antes_de = items[-1]["id"]
    raise ValueError(f"{ruta}: más de {MAX_PAGINAS_COMENTARIOS} páginas de comentarios")


def _texto_copiado(c: dict, autor: str) -> str:
    return f"(De Planka · {autor} · {_fecha_local(c['createdAt'])}) {c.get('text', '')}"


def _copiar_comentarios(planka, nuevo, paso: Paso, ruta_nueva: str, corte: datetime, usuarios: dict) -> int:
    """Copia los comentarios de Planka posteriores al corte que la app nueva todavía no tiene.

    Uno ya copiado se reconoce por el texto completo «(De Planka · autor · fecha) texto» entre los
    comentarios de la app nueva (no por la cantidad: alguien pudo comentar ahí también).
    Devuelve cuántos copió."""
    posteriores, nombres = _leer_comentarios(planka, paso.ruta, corte)
    nombres = {**usuarios, **nombres}
    ya, _ = _leer_comentarios(nuevo, ruta_nueva)
    copiados = {c.get("text") for c in ya if str(c.get("text", "")).startswith("(De Planka · ")}
    posteriores.sort(key=lambda c: (fecha(c["createdAt"]), str(c["id"])))
    n = 0
    for c in posteriores:
        texto = _texto_copiado(c, nombres.get(str(c.get("userId")), str(c.get("userId"))))
        if texto in copiados:
            continue
        nuevo.pedir("POST", ruta_nueva, {"text": texto})
        copiados.add(texto)
        n += 1
    return n


# ---------------------------------------------------------------- archivo de estado (IDs creados)

def leer_creadas(ruta: Path | None, base_nuevo: str) -> dict[str, str]:
    """{id de Planka: id nuevo} de las tarjetas ya creadas en la app nueva `base_nuevo`."""
    if not ruta or not ruta.exists():
        return {}
    datos = json.loads(ruta.read_text(encoding="utf-8"))
    return {str(k): str(v) for k, v in (datos.get(base_nuevo) or {}).items()}


def guardar_creadas(ruta: Path | None, base_nuevo: str, creadas: dict[str, str]) -> None:
    """Reescribe el archivo de estado (por un temporal + replace: un corte no lo deja a medias)."""
    if not ruta:
        return
    datos = json.loads(ruta.read_text(encoding="utf-8")) if ruta.exists() else {}
    datos[base_nuevo] = creadas
    ruta.parent.mkdir(parents=True, exist_ok=True)
    tmp = ruta.with_name(ruta.name + ".tmp")
    tmp.write_text(json.dumps(datos, ensure_ascii=False, indent=2), encoding="utf-8")
    os.replace(tmp, ruta)


def ejecutar(planka, nuevo, corte: datetime, ithos_user: str, aplicar: bool, informe: Path | None,
             estado: Path | None = None) -> int:
    """`estado`: archivo JSON con los IDs de las tarjetas ya creadas por --aplicar (por URL de la
    app nueva). Se lee antes de planificar y se reescribe después de cada tarjeta creada."""
    base_nuevo = getattr(nuevo, "base", "")
    try:
        creadas = leer_creadas(estado, base_nuevo)
    except (OSError, ValueError, AttributeError) as e:
        print(f"[XX] No pude leer el archivo de estado {estado}: {type(e).__name__}: {e}. No se escribió nada.")
        return 1
    estados = {}
    for nombre, cli in (("Planka", planka), ("App nueva", nuevo)):
        try:
            estados[nombre] = leer_estado(cli)
        except ERRORES as e:
            print(f"[XX] No pude leer {nombre}: {type(e).__name__}: {e}. No se escribió nada.")
            return 1
    ep, en = estados["Planka"], estados["App nueva"]
    try:
        plan = planificar(ep, en, corte, ithos_user, creadas)
    except ERRORES as e:
        print(f"[XX] Datos inesperados al comparar: {type(e).__name__}: {e}. No se escribió nada.")
        return 1

    print(_resumen("Planka   ", ep))
    print(_resumen("App nueva", en))
    if creadas:
        print(f"Tarjetas ya creadas por una corrida anterior: {len(creadas)} (de {estado})")
    print(f"\n{len(plan.pasos)} pasos · {len(plan.decisiones)} decisiones · {len(plan.avisos)} avisos")
    for p in plan.pasos:
        cuerpo = f" {json.dumps(p.cuerpo, ensure_ascii=False)}" if p.cuerpo is not None else ""
        print(f"  [PASO] {p.metodo} {p.ruta}{cuerpo} — {p.motivo}")
    for d in plan.decisiones:
        print(f"  [DECIDIR] {d}")
    for a in plan.avisos:
        print(f"  [AVISO] {a}")

    if informe:
        informe.parent.mkdir(parents=True, exist_ok=True)
        informe.write_text(json.dumps({
            "corte": corte.isoformat(),
            "planka": {k: len(ep[k]) for k in ("projects", "boards", "lists", "cards", "cardMemberships")},
            "nuevo": {k: len(en[k]) for k in ("projects", "boards", "lists", "cards", "cardMemberships")},
            "pasos": [asdict(p) for p in plan.pasos], "decisiones": plan.decisiones, "avisos": plan.avisos,
        }, ensure_ascii=False, indent=2), encoding="utf-8")
        print(f"\nInforme: {informe}")

    if not aplicar:
        return 0 if plan.vacio() else 3
    if plan.decisiones:
        print("\nHay decisiones pendientes: no se aplica nada.")
        return 3
    if not plan.pasos:
        return 0

    print("\nAplicando en la app nueva…")
    ids = dict(creadas)
    for i, p in enumerate(plan.pasos, 1):
        ruta = _con_ids_nuevos(p.ruta, ids)
        try:
            if p.metodo == "COPIAR_COMENTARIOS":
                n = _copiar_comentarios(planka, nuevo, p, ruta, corte, ep["users"])
                print(f"  [OK] {i}/{len(plan.pasos)} {n} comentario(s) copiados a {ruta}")
                continue
            r = nuevo.pedir(p.metodo, ruta, p.cuerpo)
            if p.crea_tarjeta_de:
                nid = str((r.get("item") or {}).get("id") or "")
                if not nid:
                    print(f"  [XX] {i}/{len(plan.pasos)} {p.metodo} {ruta}: la respuesta no trae el ID nuevo.")
                    return 1
                ids[p.crea_tarjeta_de] = nid
                guardar_creadas(estado, base_nuevo, ids)
                print(f"  [OK] {i}/{len(plan.pasos)} {p.metodo} {ruta} → tarjeta {p.crea_tarjeta_de} es ahora {nid}")
            else:
                print(f"  [OK] {i}/{len(plan.pasos)} {p.metodo} {ruta}")
        except ERRORES as e:
            print(f"  [XX] {i}/{len(plan.pasos)} {p.metodo} {ruta}: {type(e).__name__}: {e}. Se corta acá "
                  "(volver a correr: lo ya hecho no se repite).")
            return 1
    return 0


# ---------------------------------------------------------------- CLI

PLANKA_VIVO = "tareas.intellihelp.tech"
IPS_PLANKA = {"152.171.145.3", "100.64.0.3"}  # la pública de la oficina y la de la VPN


def destino_inseguro(planka_url: str, planka_ip: str | None, nuevo_url: str, nuevo_ip: str | None) -> str | None:
    """Motivo para no escribir (con --aplicar) en `nuevo`, o None si está claro que no es Planka."""
    hp, hn = urlsplit(planka_url).hostname, urlsplit(nuevo_url).hostname
    if nuevo_ip in IPS_PLANKA:
        return f"--nuevo-ip {nuevo_ip} es una IP de Planka."
    if hn == hp:
        if not (planka_ip and nuevo_ip):
            return ("--planka y --nuevo tienen el mismo nombre: hacen falta --planka-ip y --nuevo-ip "
                    "explícitas para saber a qué servidor va cada uno.")
        if planka_ip == nuevo_ip:
            return "--planka y --nuevo apuntan al mismo nombre y a la misma IP."
    if hn == PLANKA_VIVO and not nuevo_ip:
        return (f"--nuevo es {PLANKA_VIVO} sin --nuevo-ip: según el DNS podría ser Planka. "
                "Pasar --nuevo-ip con la IP de Hostinger.")
    return None


def _datos_ithos() -> dict:
    carpeta = Path(os.getenv("ITHOS_DIR", r"C:\Users\bsierra\Pictures\jarvis-cloud\ITHOS"))
    j = json.loads((carpeta / "central" / "clientes.json").read_text(encoding="utf-8"))
    return j["clientes"][0]["planka"]


def main() -> None:
    ap = argparse.ArgumentParser(description="Compara Planka vivo con la app nueva y pasa las diferencias.")
    ap.add_argument("--planka", required=True)
    ap.add_argument("--planka-ip")
    ap.add_argument("--nuevo", required=True)
    ap.add_argument("--nuevo-ip")
    ap.add_argument("--exportado-el", required=True, help="momento del export, ISO con zona (2026-11-30T03:39:00Z)")
    ap.add_argument("--aplicar", action="store_true", help="escribe los pasos en la app nueva (nunca en Planka)")
    ap.add_argument("--informe", type=Path)
    ap.add_argument("--estado", type=Path,
                    help="IDs de las tarjetas ya creadas por --aplicar (por defecto comparar_planka-ids.json "
                         "en la carpeta del informe, o en la carpeta actual)")
    a = ap.parse_args()

    for opcion, valor in (("--planka", a.planka), ("--nuevo", a.nuevo)):
        if not valor.startswith("https://"):
            ap.error(f"{opcion} tiene que ser https:// (la API key viaja en el header).")
    try:
        corte = fecha(a.exportado_el)
    except ValueError:
        ap.error("--exportado-el tiene que ser ISO 8601 con zona (por ejemplo 2026-11-30T03:39:00Z).")

    if a.aplicar:
        motivo = destino_inseguro(a.planka, a.planka_ip, a.nuevo, a.nuevo_ip)
        if motivo:
            ap.error(f"no aplico: {motivo}")
    estado = a.estado or (a.informe.parent if a.informe else Path(".")) / "comparar_planka-ids.json"

    try:
        cfg = _datos_ithos()
        ithos_user = str(cfg["ithos_user_id"])
        clave = os.getenv("ITHOS_PLANKA_KEY") or cfg["api_key"]
    except (OSError, ValueError, KeyError, IndexError) as e:
        ap.error(f"no pude leer ITHOS/central/clientes.json ({type(e).__name__}).")

    planka = Cliente(a.planka, clave, ip=a.planka_ip, solo_lectura=True)
    nuevo = Cliente(a.nuevo, clave, ip=a.nuevo_ip)
    print(f"Planka: {a.planka}{' por ' + a.planka_ip if a.planka_ip else ''} (solo lectura)")
    print(f"Nuevo : {a.nuevo}{' por ' + a.nuevo_ip if a.nuevo_ip else ''}{' (APLICA)' if a.aplicar else ''}")
    print(f"Corte : {corte.isoformat()}\n")
    sys.exit(ejecutar(planka, nuevo, corte, ithos_user, a.aplicar, a.informe, estado))


if __name__ == "__main__":
    main()
