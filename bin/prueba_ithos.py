#!/usr/bin/env python3
"""
Prueba de humo con el cliente REAL de ITHOS (comun/planka.py) contra tareas-intellihelp.

    python bin/prueba_ithos.py --url https://tareas-nuevo.intellihelp.tech [--comparar-con https://tareas.intellihelp.tech]

Usa `comun/planka.py` de C:\\Users\\bsierra\\Pictures\\jarvis-cloud\\ITHOS SIN modificarlo
(se agrega al sys.path). Crea un proyecto descartable «ZZ-PRUEBA-ITHOS-<fecha>», pasa por
todos los metodos que usa ITHOS y lo borra al final (try/finally). Despues compara las
listas y la cantidad de tarjetas del board real de ITHOS (board_id) con el Planka vivo
(solo GET). Si hay diferencias las informa; no las trata como falla porque Planka sigue
recibiendo actividad despues del dump.

La API key sale de ITHOS/central/clientes.json (planka.api_key) o de la variable
ITHOS_PLANKA_KEY, que manda. Nunca se imprime.

Codigo de salida: 0 si todos los metodos respondieron sin PlankaError, 1 si no.
"""
from __future__ import annotations

import argparse
import json
import os
import socket
import sys
import time
from pathlib import Path

ITHOS = Path(os.getenv("ITHOS_DIR", r"C:\Users\bsierra\Pictures\jarvis-cloud\ITHOS"))
sys.path.insert(0, str(ITHOS))
from comun.planka import Planka, PlankaError  # noqa: E402  (se importa sin tocarlo)

for _f in (sys.stdout, sys.stderr):
    try:
        _f.reconfigure(encoding="utf-8", errors="replace")
    except AttributeError:
        pass

RESULTADOS: list[tuple[str, bool, str]] = []


def paso(nombre, fn):
    """Corre un metodo del cliente y anota si respondio sin PlankaError."""
    try:
        r = fn()
        RESULTADOS.append((nombre, True, ""))
        print(f"  [OK] {nombre}")
        return r
    except PlankaError as e:
        RESULTADOS.append((nombre, False, str(e)))
        print(f"  [XX] {nombre}: {e}")
        return None


def datos_ithos() -> dict:
    j = json.loads((ITHOS / "central" / "clientes.json").read_text(encoding="utf-8"))
    pl = j["clientes"][0]["planka"]
    return pl


def resumen_board(inc: dict) -> dict:
    """{nombre de lista: cantidad de tarjetas} del included de board()."""
    listas = {str(l["id"]): l.get("name") for l in inc.get("lists", [])}
    cuenta: dict[str, int] = {}
    for n in listas.values():
        cuenta[n] = 0
    for c in inc.get("cards", []):
        n = listas.get(str(c.get("listId")))
        if n is not None:
            cuenta[n] = cuenta.get(n, 0) + 1
    return cuenta


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("--url", required=True)
    ap.add_argument("--comparar-con", default="https://tareas.intellihelp.tech")
    ap.add_argument("--resolver", action="append", default=[], metavar="HOST=IP",
                    help="fuerza la IP de un host (si el DNS local todavia no lo conoce)")
    a = ap.parse_args()
    for opcion, valor in (("--url", a.url), ("--comparar-con", a.comparar_con)):
        if not valor.startswith("https://"):
            sys.exit(f"{opcion} tiene que ser https:// (la API key viaja en el header).")

    if a.resolver:
        fijos = dict(r.split("=", 1) for r in a.resolver)
        orig = socket.getaddrinfo

        def gai(host, *args, **kw):
            return orig(fijos.get(host, host), *args, **kw)
        socket.getaddrinfo = gai

    cfg = datos_ithos()
    clave = os.getenv("ITHOS_PLANKA_KEY") or cfg["api_key"]
    yo = str(cfg["ithos_user_id"])
    board_real = str(cfg["board_id"])
    otro = next((str(u["planka_id"]) for u in cfg.get("usuarios", []) if str(u["planka_id"]) != yo), yo)

    nuevo = Planka(a.url, clave)
    fecha = time.strftime("%Y%m%d-%H%M%S")
    pid = None
    print(f"Prueba contra {a.url}")
    try:
        items, inc = paso("proyectos()", nuevo.proyectos) or ([], {})
        print(f"       {len(items)} proyectos, {len(inc.get('boards', []))} boards visibles")
        p = paso("crear_proyecto", lambda: nuevo.crear_proyecto(f"ZZ-PRUEBA-ITHOS-{fecha}"))
        if not p:
            raise SystemExit
        pid = p["id"]
        b1 = paso("crear_board", lambda: nuevo.crear_board(pid, "Semana A"))
        b2 = paso("crear_board (segundo)", lambda: nuevo.crear_board(pid, "Semana B"))
        if not (b1 and b2):
            raise SystemExit
        paso("asegurar_acceso", lambda: nuevo.asegurar_acceso(pid, b1["id"], yo))
        paso("asegurar_acceso (segundo board)", lambda: nuevo.asegurar_acceso(pid, b2["id"], yo))
        l1 = paso("crear_lista", lambda: nuevo.crear_lista(b1["id"], "Por hacer", position=65536, color="berry-red"))
        l2 = paso("crear_lista (segunda)", lambda: nuevo.crear_lista(b1["id"], "Haciendo", position=131072))
        l3 = paso("crear_lista (otro board)", lambda: nuevo.crear_lista(b2["id"], "Por hacer", position=65536))
        if not (l1 and l2 and l3):
            raise SystemExit
        r = paso("actualizar_lista", lambda: nuevo.actualizar_lista(l2["id"], name="En curso", color="lagoon-blue"))
        if r and r.get("name") != "En curso":
            RESULTADOS.append(("actualizar_lista devuelve el nombre nuevo", False, str(r.get("name"))))
            print("  [XX] actualizar_lista no devolvio el nombre nuevo")
        t = paso("crear_tarjeta", lambda: nuevo.crear_tarjeta(l1["id"], "Tarjeta de prueba", "descripcion"))
        if not t:
            raise SystemExit
        r = paso("mover_tarjeta", lambda: nuevo.mover_tarjeta(t["id"], l2["id"], 65536))
        if r and str(r.get("listId")) != str(l2["id"]):
            RESULTADOS.append(("mover_tarjeta cambia de lista", False, str(r.get("listId"))))
            print("  [XX] mover_tarjeta no cambio la lista")
        paso("agregar_miembro_board", lambda: nuevo.agregar_miembro_board(b1["id"], otro))
        paso("agregar_miembro_board (segundo)", lambda: nuevo.agregar_miembro_board(b2["id"], otro))
        ok = paso("asignar", lambda: nuevo.asignar(t["id"], otro))
        if ok is False:
            RESULTADOS.append(("asignar devolvio False", False, ""))
            print("  [XX] asignar devolvio False (no se pudo asignar)")
        r = paso("mover_a_board", lambda: nuevo.mover_a_board(t["id"], b2["id"], l3["id"], 65536))
        if r and (str(r.get("boardId")) != str(b2["id"]) or str(r.get("listId")) != str(l3["id"])):
            RESULTADOS.append(("mover_a_board cambia de board", False, ""))
            print("  [XX] mover_a_board no cambio de board/lista")
        inc2 = paso("board() del board de la prueba", lambda: nuevo.board(b2["id"])) or {}
        mem = [m for m in inc2.get("cardMemberships", []) if str(m.get("cardId")) == str(t["id"])]
        print(f"       la tarjeta conserva {len(mem)} asignado(s) tras mover_a_board")
        if len(mem) != 1:
            RESULTADOS.append(("la tarjeta conserva su asignado al cambiar de board", False, str(len(mem))))
    except SystemExit:
        pass
    finally:
        if pid is not None:
            paso("borrar_proyecto", lambda: nuevo.borrar_proyecto(pid))
            try:
                _i, _inc = nuevo.proyectos()
                quedan = [x for x in _i if str(x["id"]) == str(pid)]
                print(f"       el proyecto de prueba {'SIGUE' if quedan else 'ya no esta'} en proyectos()")
                if quedan:
                    RESULTADOS.append(("borrar_proyecto lo borra", False, ""))
            except Exception as e:  # noqa: BLE001  (la verificacion no puede tapar los resultados)
                RESULTADOS.append(("verificar borrado", False, str(e)))
                print(f"  [XX] no pude verificar el borrado: {e}")

    # ---- comparacion del board real de ITHOS con Planka vivo (solo GET) ----
    print(f"\nComparacion del board real ({board_real}) con {a.comparar_con}")
    try:
        mio = resumen_board(nuevo.board(board_real))
        vivo = resumen_board(Planka(a.comparar_con, clave).board(board_real))
        print(f"  nuevo : {json.dumps(mio, ensure_ascii=False)}")
        print(f"  vivo  : {json.dumps(vivo, ensure_ascii=False)}")
        if mio == vivo:
            print("  [OK] mismas listas y misma cantidad de tarjetas")
        else:
            dif = {k: (mio.get(k), vivo.get(k)) for k in sorted(set(mio) | set(vivo)) if mio.get(k) != vivo.get(k)}
            print(f"  [DIF] (nuevo, vivo): {json.dumps(dif, ensure_ascii=False)}")
            print("        Planka vivo puede haber cambiado despues del dump: revisar si es actividad nueva.")
    except Exception as e:  # noqa: BLE001  (PlankaError, red caida o JSON roto: el resumen tiene que salir igual)
        RESULTADOS.append(("comparacion de board", False, str(e)))
        print(f"  [XX] {e}")

    fallas = [r for r in RESULTADOS if not r[1]]
    print(f"\n{len(RESULTADOS)} pasos · {len(RESULTADOS) - len(fallas)} bien · {len(fallas)} con error")
    sys.exit(1 if fallas else 0)


if __name__ == "__main__":
    main()
