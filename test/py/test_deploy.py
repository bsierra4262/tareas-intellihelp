"""Pruebas de bin/deploy.py (sin red: solo argumentos, destinos y config)."""
from __future__ import annotations

import importlib.util
import sys
import unittest
from pathlib import Path

_RUTA = Path(__file__).resolve().parents[2] / "bin" / "deploy.py"
_spec = importlib.util.spec_from_file_location("deploy", _RUTA)
dp = importlib.util.module_from_spec(_spec)
sys.modules["deploy"] = dp
_spec.loader.exec_module(dp)


def _config(base: str) -> str:
    return f"<?php return ['db' => ['name' => '{base}', 'user' => 'x', 'pass' => 'y']];"


class DestinoProduccion(unittest.TestCase):
    def test_produccion_existe(self):
        self.assertEqual(dp.leer_argumentos(["check", "--produccion"])[1], "produccion")

    def test_datos_de_produccion(self):
        d = dp.DESTINOS["produccion"]
        self.assertEqual(d["webroot"], dp.BASE_HTML + "/tareas")
        self.assertEqual(d["datos"], dp.HOME + "/tareas_datos/produccion")
        self.assertEqual(d["db"], "u566451014_tareas_pd")
        self.assertEqual(d["url"], "https://tareas.intellihelp.tech")
        self.assertEqual(d["config"], "tareas-produccion.php")
        self.assertEqual(d["config_remoto"], "tareas.php")

    def test_config_de_pruebas_no_sube_a_produccion(self):
        self.assertIsNotNone(dp.config_coincide("produccion", _config("u566451014_tareas_pr")))
        self.assertIsNone(dp.config_coincide("produccion", _config("u566451014_tareas_pd")))

    def test_no_sube_config_produccion(self):
        self.assertTrue(dp.excluido("tareas-produccion.php"))

    def test_un_solo_destino(self):
        with self.assertRaises(dp.ErrorUso):
            dp.leer_argumentos(["app", "--pruebas", "--produccion"])

    def test_sin_destino_pide_uno(self):
        with self.assertRaises(dp.ErrorUso) as e:
            dp.leer_argumentos(["app"])
        self.assertIn("--pruebas o --produccion", str(e.exception))


if __name__ == "__main__":
    unittest.main()
