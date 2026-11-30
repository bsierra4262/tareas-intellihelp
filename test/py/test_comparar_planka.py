"""Pruebas de bin/comparar_planka.py (sin red: estados armados a mano y clientes falsos)."""
from __future__ import annotations

import copy
import importlib.util
import sys
import unittest
from datetime import datetime, timezone
from pathlib import Path

_RUTA = Path(__file__).resolve().parents[2] / "bin" / "comparar_planka.py"
_spec = importlib.util.spec_from_file_location("comparar_planka", _RUTA)
cp = importlib.util.module_from_spec(_spec)
sys.modules["comparar_planka"] = cp
_spec.loader.exec_module(cp)

CORTE = datetime(2026, 11, 30, 3, 39, tzinfo=timezone.utc)
ITHOS = "900"
ANTES = "2026-11-29T10:00:00.000Z"
DESPUES = "2026-12-05T10:00:00.000Z"


def tarjeta(id_="C1", **campos) -> dict:
    t = {"id": id_, "boardId": "B1", "listId": "L1", "name": "Tarjeta", "description": None,
         "position": 65536, "dueDate": None, "isDueCompleted": False, "commentsTotal": 0,
         "creatorUserId": "7", "createdAt": ANTES, "updatedAt": None}
    t.update(campos)
    return t


def estado(**partes) -> dict:
    """Un estado como el de leer_estado: un proyecto P1, un tablero B1, una lista L1 y la tarjeta C1.

    Cada parte que se pase reemplaza a la de por defecto (p. ej. cards={...})."""
    e = {
        "projects": {"P1": {"id": "P1", "name": "Proyecto", "createdAt": ANTES, "updatedAt": None}},
        "boards": {"B1": {"id": "B1", "projectId": "P1", "name": "Tablero", "createdAt": ANTES, "updatedAt": None}},
        "lists": {"L1": {"id": "L1", "boardId": "B1", "name": "Por hacer", "position": 65536, "color": None,
                         "type": "active", "createdAt": ANTES, "updatedAt": None}},
        "cards": {"C1": tarjeta()},
        "cardMemberships": {},
        "conteos": {"B1": {"labels": 1, "cardLabels": 0, "taskLists": 0, "tasks": 0, "attachments": 0,
                           "customFieldValues": 0}},
        "users": {"7": "Ana", "8": "Beto", ITHOS: "ITHOS"},
    }
    e.update(copy.deepcopy(partes))
    return e


def plan(planka: dict, nuevo: dict):
    return cp.planificar(planka, nuevo, CORTE, ITHOS)


class Planificar(unittest.TestCase):
    def test_iguales_sin_pasos(self):
        self.assertTrue(plan(estado(), estado()).vacio())

    def test_tarjeta_movida_en_planka(self):
        p = plan(estado(cards={"C1": tarjeta(listId="L2", position=131072, updatedAt=DESPUES)}),
                 estado(cards={"C1": tarjeta(listId="L1", updatedAt="2026-11-29T12:00:00Z")}))
        self.assertEqual(len(p.pasos), 1)
        self.assertEqual((p.pasos[0].metodo, p.pasos[0].ruta), ("PATCH", "/api/cards/C1"))
        self.assertEqual(p.pasos[0].cuerpo, {"listId": "L2", "position": 131072})
        self.assertEqual(p.decisiones, [])

    def test_cambio_de_tablero_manda_lista(self):
        p = plan(estado(cards={"C1": tarjeta(boardId="B2", updatedAt=DESPUES)}), estado())
        self.assertEqual(p.pasos[0].cuerpo, {"listId": "L1", "boardId": "B2"})

    def test_conflicto_no_se_aplica(self):
        p = plan(estado(cards={"C1": tarjeta(name="A", updatedAt=DESPUES)}),
                 estado(cards={"C1": tarjeta(name="B", updatedAt=DESPUES)}))
        self.assertEqual(p.pasos, [])
        self.assertEqual(len(p.decisiones), 1)
        self.assertIn("C1", p.decisiones[0])

    def test_distinta_sin_cambios_posteriores_avisa(self):
        p = plan(estado(cards={"C1": tarjeta(name="A")}), estado(cards={"C1": tarjeta(name="B")}))
        self.assertEqual((p.pasos, p.decisiones), ([], []))
        self.assertEqual(len(p.avisos), 1)
        self.assertIn("C1", p.avisos[0])

    def test_cambio_solo_en_nuevo_se_respeta(self):
        p = plan(estado(), estado(cards={"C1": tarjeta(name="B", updatedAt=DESPUES)}))
        self.assertTrue(p.vacio())

    def test_tarjeta_nueva_en_planka(self):
        nueva = tarjeta("C9", name="Nueva", createdAt=DESPUES, creatorUserId="7")
        p = plan(estado(cards={"C1": tarjeta(), "C9": nueva}), estado())
        self.assertEqual(len(p.pasos), 1)
        paso = p.pasos[0]
        self.assertEqual((paso.metodo, paso.ruta), ("POST", "/api/lists/L1/cards"))
        self.assertEqual(paso.cuerpo["type"], "project")
        self.assertEqual(paso.cuerpo["name"], "Nueva")
        self.assertEqual(paso.crea_tarjeta_de, "C9")
        self.assertEqual(p.decisiones, [])

    def test_tarjeta_nueva_de_ithos_frena(self):
        nueva = tarjeta("C9", createdAt=DESPUES, creatorUserId=ITHOS)
        p = plan(estado(cards={"C1": tarjeta(), "C9": nueva}), estado())
        self.assertEqual(p.pasos, [])
        self.assertEqual(len(p.decisiones), 1)

    def test_solo_en_nuevo_posterior_se_respeta(self):
        p = plan(estado(), estado(cards={"C1": tarjeta(), "C5": tarjeta("C5", createdAt=DESPUES)}))
        self.assertTrue(p.vacio())

    def test_borrada_en_planka_pide_decision(self):
        p = plan(estado(), estado(cards={"C1": tarjeta(), "C5": tarjeta("C5")}))
        self.assertEqual(p.pasos, [])
        self.assertEqual(len(p.decisiones), 1)
        self.assertIn("C5", p.decisiones[0])

    def test_falta_migrada_pide_decision(self):
        p = plan(estado(cards={"C1": tarjeta(), "C5": tarjeta("C5")}), estado())
        self.assertEqual(p.pasos, [])
        self.assertEqual(len(p.decisiones), 1)

    def test_tablero_nuevo_en_planka_frena(self):
        base = estado()
        con_board = estado(boards={**base["boards"], "B2": {"id": "B2", "projectId": "P1", "name": "Semana 50",
                                                            "createdAt": DESPUES, "updatedAt": None}})
        con_lista = estado(lists={**base["lists"], "L2": {"id": "L2", "boardId": "B1", "name": "Nueva",
                                                          "position": 131072, "color": None, "type": "active",
                                                          "createdAt": DESPUES, "updatedAt": None}})
        con_proyecto = estado(projects={**base["projects"], "P2": {"id": "P2", "name": "Otro",
                                                                   "createdAt": DESPUES, "updatedAt": None}})
        for planka, id_ in ((con_board, "B2"), (con_lista, "L2"), (con_proyecto, "P2")):
            with self.subTest(id_):
                p = plan(planka, base)
                self.assertEqual(p.pasos, [])
                self.assertEqual(len(p.decisiones), 1)
                self.assertIn(id_, p.decisiones[0])

    def test_lista_cambiada_en_planka(self):
        lista = estado()["lists"]["L1"]
        p = plan(estado(lists={"L1": {**lista, "name": "Hecho", "color": "lagoon-blue", "updatedAt": DESPUES}}),
                 estado())
        self.assertEqual(len(p.pasos), 1)
        self.assertEqual((p.pasos[0].metodo, p.pasos[0].ruta), ("PATCH", "/api/lists/L1"))
        self.assertEqual(p.pasos[0].cuerpo, {"name": "Hecho", "color": "lagoon-blue"})

    def test_miembros(self):
        planka = estado(cardMemberships={"C1:7": {"cardId": "C1", "userId": "7", "createdAt": DESPUES}})
        nuevo = estado(cardMemberships={"C1:8": {"cardId": "C1", "userId": "8", "createdAt": ANTES}})
        p = plan(planka, nuevo)
        self.assertEqual([(x.metodo, x.ruta, x.cuerpo) for x in p.pasos], [
            ("POST", "/api/cards/C1/card-memberships", {"userId": "7"}),
            ("DELETE", "/api/cards/C1/card-memberships/userId:8", None),
        ])
        self.assertEqual(p.decisiones, [])

    def test_comentarios_nuevos(self):
        p = plan(estado(cards={"C1": tarjeta(commentsTotal=2)}), estado(cards={"C1": tarjeta(commentsTotal=1)}))
        self.assertEqual([(x.metodo, x.ruta) for x in p.pasos], [("COPIAR_COMENTARIOS", "/api/cards/C1/comments")])

    def test_conteos_distintos_avisan(self):
        c = estado()["conteos"]["B1"]
        p = plan(estado(conteos={"B1": {**c, "tasks": 3}}), estado(conteos={"B1": {**c, "tasks": 2}}))
        self.assertEqual((p.pasos, p.decisiones), ([], []))
        self.assertEqual(len(p.avisos), 1)
        self.assertIn("B1", p.avisos[0])
        self.assertIn("tasks", p.avisos[0])

    def test_fechas_iso(self):
        self.assertTrue(cp.es_posterior("2026-11-30T03:39:00.123Z", CORTE))
        self.assertFalse(cp.es_posterior("2026-11-30T03:38:59Z", CORTE))
        self.assertFalse(cp.es_posterior("2026-11-30T03:39:00Z", CORTE))
        # updatedAt nulo usa createdAt
        p = plan(estado(cards={"C1": tarjeta(name="A", createdAt=DESPUES, updatedAt=None)}),
                 estado(cards={"C1": tarjeta(name="B", createdAt=DESPUES, updatedAt=None)}))
        self.assertEqual(len(p.decisiones), 1)  # los dos "cambiaron" después del corte: conflicto


class Cliente(unittest.TestCase):
    def test_planka_solo_lectura(self):
        cli = cp.Cliente("https://192.0.2.1", "k", solo_lectura=True)
        with self.assertRaises(PermissionError):
            cli.pedir("PATCH", "/api/cards/1", {})

    def test_clave_no_aparece_en_repr(self):
        cli = cp.Cliente("https://ejemplo.test", "clave-secreta-123")
        self.assertNotIn("clave-secreta-123", repr(cli))

    def test_exige_https(self):
        with self.assertRaises(ValueError):
            cp.Cliente("http://ejemplo.test", "k")


# ---------------------------------------------------------------- ejecutar con clientes falsos

def respuestas(e: dict) -> dict:
    """Las respuestas de la API (GET /api/projects y GET /api/boards/:id) que dan el estado `e`."""
    r = {"/api/projects": {"items": list(e["projects"].values()),
                           "included": {"boards": list(e["boards"].values())}}}
    for bid, b in e["boards"].items():
        inc = {"lists": [x for x in e["lists"].values() if x["boardId"] == bid],
               "cards": [x for x in e["cards"].values() if x["boardId"] == bid],
               "cardMemberships": [m for m in e["cardMemberships"].values()
                                   if e["cards"].get(m["cardId"], {}).get("boardId") == bid],
               "users": [{"id": k, "name": v} for k, v in e["users"].items()]}
        for k, n in e["conteos"].get(bid, {}).items():
            inc[k] = [{"id": f"{k}{i}"} for i in range(n)]
        r[f"/api/boards/{bid}"] = {"item": b, "included": inc}
    return r


class Falso:
    def __init__(self, resp: dict, falla_en: str | None = None, crea: dict | None = None):
        self.resp, self.falla_en, self.crea = resp, falla_en, crea or {}
        self.llamadas: list[tuple[str, str, dict | None]] = []

    def pedir(self, metodo, ruta, cuerpo=None):
        self.llamadas.append((metodo, ruta, cuerpo))
        if ruta == self.falla_en:
            raise cp.ErrorApi(500, ruta)
        if metodo == "GET" and "?beforeId=" in ruta:
            return {"items": [], "included": {}}  # una sola página de comentarios
        if metodo == "GET":
            return self.resp.get(ruta, {"items": [], "included": {}})
        return self.crea.get(ruta, {"item": {}})

    def escrituras(self):
        return [x for x in self.llamadas if x[0] != "GET"]


class Ejecutar(unittest.TestCase):
    def setUp(self):
        import contextlib
        import io
        self._salida = contextlib.redirect_stdout(io.StringIO())
        self._salida.__enter__()

    def tearDown(self):
        self._salida.__exit__(None, None, None)

    def test_error_de_lectura_no_escribe(self):
        base = estado()
        dos = estado(boards={**base["boards"], "B2": {"id": "B2", "projectId": "P1", "name": "Otro",
                                                      "createdAt": ANTES, "updatedAt": None}})
        planka = Falso(respuestas(dos), falla_en="/api/boards/B2")
        nuevo = Falso(respuestas(estado(cards={"C1": tarjeta(name="viejo")})))
        self.assertEqual(cp.ejecutar(planka, nuevo, CORTE, ITHOS, aplicar=True, informe=None), 1)
        self.assertEqual(nuevo.escrituras(), [])
        self.assertEqual(planka.escrituras(), [])

    def test_aplicar_usa_id_nuevo(self):
        nueva = tarjeta("C9", name="Nueva", createdAt=DESPUES)
        planka = Falso(respuestas(estado(
            cards={"C1": tarjeta(), "C9": nueva},
            cardMemberships={"C9:7": {"cardId": "C9", "userId": "7", "createdAt": DESPUES}})))
        nuevo = Falso(respuestas(estado()), crea={"/api/lists/L1/cards": {"item": {"id": "N1", "name": "Nueva"}}})
        self.assertEqual(cp.ejecutar(planka, nuevo, CORTE, ITHOS, aplicar=True, informe=None), 0)
        esc = nuevo.escrituras()
        self.assertEqual([(m, r) for m, r, _ in esc], [("POST", "/api/lists/L1/cards"),
                                                       ("POST", "/api/cards/N1/card-memberships")])
        self.assertEqual(esc[1][2], {"userId": "7"})
        self.assertEqual(planka.escrituras(), [])

    def test_copia_comentarios_posteriores(self):
        planka_e = estado(cards={"C1": tarjeta(commentsTotal=2)})
        resp = respuestas(planka_e)
        resp["/api/cards/C1/comments"] = {
            "items": [{"id": "M2", "cardId": "C1", "userId": "7", "text": "nuevo", "createdAt": DESPUES},
                      {"id": "M1", "cardId": "C1", "userId": "8", "text": "viejo", "createdAt": ANTES}],
            "included": {"users": [{"id": "7", "name": "Ana"}, {"id": "8", "name": "Beto"}]}}
        planka = Falso(resp)
        nuevo = Falso(respuestas(estado(cards={"C1": tarjeta(commentsTotal=1)})))
        self.assertEqual(cp.ejecutar(planka, nuevo, CORTE, ITHOS, aplicar=True, informe=None), 0)
        esc = nuevo.escrituras()
        self.assertEqual(len(esc), 1)
        self.assertEqual(esc[0][:2], ("POST", "/api/cards/C1/comments"))
        texto = esc[0][2]["text"]
        self.assertTrue(texto.startswith("(De Planka · Ana · "), texto)
        self.assertTrue(texto.endswith(") nuevo"), texto)

    def test_con_decisiones_no_aplica(self):
        planka = Falso(respuestas(estado(cards={"C1": tarjeta(name="otro", updatedAt=DESPUES),
                                                "C5": tarjeta("C5")})))
        nuevo = Falso(respuestas(estado()))
        self.assertEqual(cp.ejecutar(planka, nuevo, CORTE, ITHOS, aplicar=True, informe=None), 3)
        self.assertEqual(nuevo.escrituras(), [])

    def test_sin_aplicar_con_diferencias_da_3_y_no_escribe(self):
        planka = Falso(respuestas(estado(cards={"C1": tarjeta(name="otro", updatedAt=DESPUES)})))
        nuevo = Falso(respuestas(estado()))
        self.assertEqual(cp.ejecutar(planka, nuevo, CORTE, ITHOS, aplicar=False, informe=None), 3)
        self.assertEqual(nuevo.escrituras(), [])

    def test_iguales_da_0(self):
        self.assertEqual(cp.ejecutar(Falso(respuestas(estado())), Falso(respuestas(estado())), CORTE, ITHOS,
                                     aplicar=False, informe=None), 0)


class AppNueva:
    """App nueva falsa con estado: las escrituras cambian lo que devuelven los GET siguientes.

    `falla` = (método, prefijo de ruta): la primera llamada que coincide tira ErrorApi(500) sin hacer nada."""
    AHORA = "2026-12-06T10:00:00.000Z"

    def __init__(self, e: dict, falla: tuple[str, str] | None = None):
        self.e = copy.deepcopy(e)
        self.e["cardMemberships"] = dict(self.e["cardMemberships"])
        self.comentarios: dict[str, list[dict]] = {}
        self.falla = falla
        self.llamadas: list[tuple[str, str, dict | None]] = []
        self._n = 0

    def escrituras(self):
        return [x for x in self.llamadas if x[0] != "GET"]

    def pedir(self, metodo, ruta, cuerpo=None):
        self.llamadas.append((metodo, ruta, cuerpo))
        if self.falla and metodo == self.falla[0] and ruta.startswith(self.falla[1]):
            self.falla = None
            raise cp.ErrorApi(500, ruta)
        p = ruta.split("?")[0].strip("/").split("/")  # ["api", ...]
        if metodo == "GET" and p[1:2] == ["cards"] and p[-1] == "comments":
            if "?beforeId=" in ruta:
                return {"items": [], "included": {}}  # una sola página
            return {"items": list(reversed(self.comentarios.get(p[2], []))), "included": {"users": []}}
        if metodo == "GET":
            return respuestas(self.e).get(ruta, {"items": [], "included": {}})
        if metodo == "POST" and p[1] == "lists":
            self._n += 1
            nid = f"N{self._n}"
            self.e["cards"][nid] = tarjeta(nid, listId=p[2], boardId=self.e["lists"][p[2]]["boardId"],
                                           name=cuerpo["name"], position=cuerpo["position"],
                                           description=cuerpo["description"], dueDate=cuerpo["dueDate"],
                                           creatorUserId=ITHOS, createdAt=self.AHORA)
            return {"item": self.e["cards"][nid]}
        if metodo == "POST" and p[-1] == "card-memberships":
            self.e["cardMemberships"][f"{p[2]}:{cuerpo['userId']}"] = {
                "cardId": p[2], "userId": cuerpo["userId"], "createdAt": self.AHORA}
            return {"item": {}}
        if metodo == "DELETE" and p[3] == "card-memberships":
            del self.e["cardMemberships"][f"{p[2]}:{p[4].split(':')[1]}"]
            return {"item": {}}
        if metodo == "PATCH" and p[1] == "cards":
            self.e["cards"][p[2]].update(cuerpo, updatedAt=self.AHORA)
            return {"item": self.e["cards"][p[2]]}
        if metodo == "POST" and p[-1] == "comments":
            self.comentarios.setdefault(p[2], []).append({"id": f"K{len(self.llamadas)}", "text": cuerpo["text"],
                                                          "createdAt": self.AHORA})
            self.e["cards"][p[2]]["commentsTotal"] = (self.e["cards"][p[2]]["commentsTotal"] or 0) + 1
            self.e["cards"][p[2]]["updatedAt"] = self.AHORA
            return {"item": {}}
        raise AssertionError(f"ruta no prevista en el falso: {metodo} {ruta}")


class Reintentos(unittest.TestCase):
    """Volver a correr --aplicar (entero o después de un corte) no duplica nada."""

    def setUp(self):
        import contextlib
        import io
        import tempfile
        self._salida = contextlib.redirect_stdout(io.StringIO())
        self._salida.__enter__()
        self._tmp = tempfile.TemporaryDirectory()
        self.estado_ids = Path(self._tmp.name) / "ids.json"

    def tearDown(self):
        self._salida.__exit__(None, None, None)
        self._tmp.cleanup()

    def planka_con_novedades(self):
        """Planka: C9 nueva (con un miembro y un comentario posteriores) y C1 movida."""
        e = estado(cards={"C1": tarjeta(position=131072, updatedAt=DESPUES),
                          "C9": tarjeta("C9", name="Nueva", createdAt=DESPUES, commentsTotal=1)},
                   cardMemberships={"C9:7": {"cardId": "C9", "userId": "7", "createdAt": DESPUES}})
        r = respuestas(e)
        r["/api/cards/C9/comments"] = {
            "items": [{"id": "M1", "cardId": "C9", "userId": "7", "text": "hola", "createdAt": DESPUES}],
            "included": {"users": [{"id": "7", "name": "Ana"}]}}
        return Falso(r)

    def correr(self, planka, nuevo, aplicar=True):
        return cp.ejecutar(planka, nuevo, CORTE, ITHOS, aplicar=aplicar, informe=None, estado=self.estado_ids)

    def test_aplicar_y_volver_a_planificar_da_0(self):
        planka, nuevo = self.planka_con_novedades(), AppNueva(estado())
        self.assertEqual(self.correr(planka, nuevo), 0)
        self.assertEqual(sum(1 for m, r, _ in nuevo.escrituras() if r == "/api/lists/L1/cards"), 1)
        self.assertEqual(cp.leer_creadas(self.estado_ids, ""), {"C9": "N1"})
        antes = len(nuevo.escrituras())
        self.assertEqual(self.correr(planka, nuevo, aplicar=False), 0)  # plan vacío
        self.assertEqual(self.correr(planka, nuevo), 0)
        self.assertEqual(len(nuevo.escrituras()), antes)
        self.assertEqual(planka.escrituras(), [])

    def test_corte_y_reintento_no_duplica(self):
        planka = self.planka_con_novedades()
        nuevo = AppNueva(estado(), falla=("POST", "/api/cards/N1/card-memberships"))
        self.assertEqual(self.correr(planka, nuevo), 1)
        self.assertEqual(cp.leer_creadas(self.estado_ids, ""), {"C9": "N1"})  # anotada antes del corte
        self.assertEqual(self.correr(planka, nuevo), 0)
        crear = [r for m, r, _ in nuevo.escrituras() if r == "/api/lists/L1/cards"]
        self.assertEqual(len(crear), 1)
        self.assertEqual(set(nuevo.e["cards"]), {"C1", "N1"})
        self.assertIn("N1:7", nuevo.e["cardMemberships"])
        self.assertEqual(len(nuevo.comentarios["N1"]), 1)
        self.assertEqual(self.correr(planka, nuevo, aplicar=False), 0)

    def test_estado_es_por_app_nueva(self):
        cp.guardar_creadas(self.estado_ids, "https://otra.test", {"C9": "X1"})
        self.assertEqual(cp.leer_creadas(self.estado_ids, ""), {})
        cp.guardar_creadas(self.estado_ids, "", {"C9": "N1"})
        self.assertEqual(cp.leer_creadas(self.estado_ids, "https://otra.test"), {"C9": "X1"})

    def test_comentarios_ya_copiados_no_se_repiten(self):
        # La app nueva ya tiene el comentario copiado y además uno propio: commentsTotal 2 vs Planka 3.
        planka_e = estado(cards={"C1": tarjeta(commentsTotal=3)})
        r = respuestas(planka_e)
        r["/api/cards/C1/comments"] = {"items": [
            {"id": "M3", "userId": "7", "text": "tercero", "createdAt": "2026-12-05T11:00:00Z"},
            {"id": "M2", "userId": "7", "text": "segundo", "createdAt": DESPUES},
            {"id": "M1", "userId": "8", "text": "viejo", "createdAt": ANTES}],
            "included": {"users": [{"id": "7", "name": "Ana"}, {"id": "8", "name": "Beto"}]}}
        planka = Falso(r)
        nuevo = AppNueva(estado(cards={"C1": tarjeta(commentsTotal=0)}))
        nuevo.comentarios["C1"] = [
            {"id": "K1", "text": "viejo", "createdAt": ANTES},
            {"id": "K2", "text": cp._texto_copiado({"createdAt": DESPUES, "text": "segundo"}, "Ana"),
             "createdAt": "2026-12-06T09:00:00Z"}]
        nuevo.e["cards"]["C1"]["commentsTotal"] = 2
        self.assertEqual(self.correr(planka, nuevo), 0)
        posts = [c["text"] for m, ruta, c in nuevo.escrituras()]
        self.assertEqual(len(posts), 1)
        self.assertTrue(posts[0].endswith(") tercero"), posts)

    def test_paginacion_de_comentarios_tiene_tope(self):
        class SinFin:
            def pedir(self, metodo, ruta, cuerpo=None):
                return {"items": [{"id": "X", "createdAt": DESPUES, "text": "t"}]}
        with self.assertRaises(ValueError):
            cp._leer_comentarios(SinFin(), "/api/cards/C1/comments", CORTE)

    def test_datos_raros_salen_con_1(self):
        class Roto:
            def pedir(self, metodo, ruta, cuerpo=None):
                return {"items": [{"id": "P1"}], "included": {"boards": [{"id": "B1"}]}} \
                    if ruta == "/api/projects" else {"item": None, "included": {"cards": [None]}}
        self.assertEqual(cp.ejecutar(Roto(), Roto(), CORTE, ITHOS, aplicar=True, informe=None), 1)


class Destino(unittest.TestCase):
    def test_mismo_nombre_sin_ips_se_niega(self):
        u = "https://tareas.intellihelp.tech"
        self.assertIsNotNone(cp.destino_inseguro(u, "152.171.145.3", u, None))
        self.assertIsNotNone(cp.destino_inseguro(u, None, u, "91.108.127.212"))
        self.assertIsNotNone(cp.destino_inseguro(u, "91.108.127.212", u, "91.108.127.212"))
        self.assertIsNone(cp.destino_inseguro(u, "152.171.145.3", u, "91.108.127.212"))

    def test_ip_de_planka_o_nombre_vivo_sin_ip(self):
        self.assertIsNotNone(cp.destino_inseguro("https://a.test", None, "https://b.test", "100.64.0.3"))
        self.assertIsNotNone(cp.destino_inseguro("https://a.test", None, "https://tareas.intellihelp.tech", None))
        self.assertIsNone(cp.destino_inseguro("https://tareas.intellihelp.tech", None,
                                              "https://tareas-nuevo.intellihelp.tech", "91.108.127.212"))


class ConexionIP(unittest.TestCase):
    def test_conecta_a_la_ip_con_sni_y_host_del_nombre(self):
        from unittest import mock
        visto = {}

        class Contexto:
            def wrap_socket(self, sock, server_hostname=None):
                visto["sni"] = server_hostname
                return sock

        con = cp._ConexionIP("tareas.example", "192.0.2.5", port=443, timeout=5)
        con._context = Contexto()
        with mock.patch.object(cp.socket, "create_connection", return_value=object()) as cc:
            con.connect()
        self.assertEqual(cc.call_args[0][0], ("192.0.2.5", 443))
        self.assertEqual(visto["sni"], "tareas.example")
        con.putrequest("GET", "/api/projects")
        self.assertIn(b"Host: tareas.example", b"\r\n".join(con._buffer))
        con.sock = None


if __name__ == "__main__":
    unittest.main()
