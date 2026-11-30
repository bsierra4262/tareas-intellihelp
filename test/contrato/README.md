# Contrato de la API de Planka

Acá se graba cómo responde el Planka 2.1.1 real, para que el reemplazo PHP conteste igual y el bot ITHOS siga andando sin tocarlo. Las respuestas grabadas quedan en `test/contrato/grabado/` (gitignored, porque trae nombres y mails reales).

## Cómo volver a grabar

Desde la PC con VPN:

    python bin/grabar_contrato.py --url https://tareas.intellihelp.tech

- Python 3.12, solo librería estándar.
- La API key se lee en runtime del `clientes.json` de ITHOS (objeto `planka`: `api_key` e `ithos_user_id`). Se puede pisar con las variables `PLANKA_API_KEY` y `PLANKA_USER_ID`. Con `--clientes <ruta>` se apunta a otro `clientes.json`. La key nunca se imprime ni se guarda; el script aborta si aparece en un archivo grabado.
- Escribe en Planka de producción, pero solo en un proyecto descartable `ZZ-CONTRATO-<fecha>-<hora>`. Siempre intenta borrarlo (`try/finally`) y al final hace un `GET /api/projects` para verificar que no quede ningún `ZZ-CONTRATO-*`. Si queda alguno, sale con código 1.
- Cada corrida borra los `.json` anteriores de `grabado/` y genera los nuevos.

## Nombres de archivo

`<paso><letra>-<metodo>-<ruta>.json`, con el número de paso del plan. Si un paso hace varias llamadas se agrega una letra: `05a`, `05b`, `11a`, `11b`, `15a` (sin key), `15b` (key mala), `16a`/`16b`/`16c`. Los pasos de una sola llamada no llevan letra.

Extras que no están en el plan:

- `11a2`: crea una lista en el segundo board (hace falta para poder mover la tarjeta, `11b`).
- `16a0`: `DELETE` del proyecto con boards adentro (Planka lo rechaza).
- `17`: el `GET /api/projects` final de verificación.

## Formato

    {"request": {"method", "path", "body"}, "status": 200, "response": ...}

Los valores volátiles se reemplazan por marcadores para comparar la forma y no los valores:

- IDs: `<id:project:1>`, `<id:board:2>`, etc., numerados por tipo en orden de aparición. Lo que ya existía en Planka antes de la corrida lleva `x` (`<id:project:x3>`). El usuario de ITHOS es `<id:user:ithos>` y el board inexistente `<id:board:inexistente>`.
- Fechas ISO: `<fecha>`. El nombre del proyecto descartable queda `ZZ-CONTRATO-<fecha>`.
- Tokens y keys: `<token>`.
