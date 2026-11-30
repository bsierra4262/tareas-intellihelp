# Task 18 - Perfil, API key y administracion

## Implementado
- `pantallas/perfil.js`: avatar (subir con recorte cuadrado en canvas, max 512 px, PNG/JPEG; quitar), nombre, usuario (pide contrasena actual al cambiarlo), correo (solo lectura siempre), telefono, organizacion, idioma (recarga al cambiar), tema, ajustes de aviso (`montarAjustes` de T17) y clave de API. Campos de `lockedFieldNames` (usuarios ITHub/SSO) quedan de solo lectura. La barra superior refresca nombre y foto al guardar.
- Clave de API (ruling P20): solo se ve en Perfil si `role=admin`; Admin tiene "Generar/Regenerar" por usuario. Se muestra UNA vez en una modal (campo + Copiar), nunca se guarda en el navegador (el campo se vacia al cerrar). Si ya hay `apiKeyPrefix`, boton "Regenerar" en peligro con confirmacion; si el usuario parece ITHOS (usuario/nombre/correo con "ithos") el aviso es fuerte (la advertencia de ITHOS). Aviso general siempre visible.
- `pantallas/admin.js`: solo `role=admin` (otro ve "Esta pagina no existe" sin pedir nada). Pestanas Usuarios (rol, desactivar con confirmacion, reactivar, clave; uno mismo y roles bloqueados por SSO deshabilitados; ultimo ingreso solo si la API trae `lastLoginAt`) y Webhooks (listar, crear, editar, borrar; eventos/excluidos como texto con comas).
- `css/perfil.css`, rutas `perfil`/`admin` en `main.js`, i18n `perfil.*`, `clave.*`, `admin.*` es/en.

## TDD
- RED: `bash bin/test-js.sh test/js/perfil.test.js` -> test failed (modulos inexistentes).
- GREEN: `bin/test-js.sh` 266 pasan, 1 falla ajena: `sw.test.js` (PRECACHE: falta `assets/css/celular.css`; es de la Task de PWA/celular en curso, no mia).
- No toque PHP.

## Humo (preview18 local en scratchpad, puertos 8788/8789, detenidos; agent-browser)
Perfil: guardar nombre/telefono (PATCH correcto, barra muestra el nombre nuevo), subir avatar (multipart image/png recortado), generar clave (se ve una vez, Copiar), regenerar pide confirmacion peligro. Admin: lista, cambiar rol, desactivar con confirmacion, reactivar, aviso fuerte al regenerar clave de "ITHOS Bot", webhooks crear/editar (eventos "a, b" -> "a,b"), 360 px sin scroll horizontal (tabla pasa a tarjetas), usuario no admin en /admin ve "Esta pagina no existe". Sin errores de consola salvo el service worker que la preview no sirve. El humo real (curl con X-API-Key -> 200, regenerar -> 401 la vieja) contra el servidor queda para Brian, por ruling P20 y el ruling de vista previa local.

## Decisiones / concerns
- "Probar" webhook: no existe endpoint en el servidor; no se implemento.
- Ultimo ingreso: la API no lo trae; la columna muestra "—" (se llena si aparece `lastLoginAt`).
- `GET /api/webhooks` entrega `accessToken`; se precarga en un campo password al editar y solo se reenvia si cambia.
- `css/perfil.css` no esta en la lista PRECACHE de `sw.js` (lo edita otra tarea); sumarlo ahi.
- `git diff` de `main.js`, `es.js`, `en.js` tenia hunks de otra tarea (PWA); se stagearon solo los mios.

## Fix round 1
- Webhooks: texto libre reemplazado por modo (todos / sólo los elegidos / todos menos los elegidos) + lista de casillas con los 63 eventos conocidos (`nucleo/eventos_webhook.js`, espejo de `EVENTOS_WEBHOOK` de `eventos.php`; test que compara ambos). "Sólo estos" sin ninguno no se guarda (aviso). `textoAlcance` muestra "Sin eventos (no se dispara nunca)" si `events` es `[]`.
- Modal de la clave: `abrirModal` suma `cerrarFuera` y `antesDeCerrar`; el fondo no la cierra y Esc/X piden confirmar "¿Ya copiaste la clave?" (no pregunta si ya se copió); "Ya la guardé" cierra directo.
- Perfil: el usuario se guarda primero (verifica la contraseña); si falla no se manda nada más ("No se guardó nada."); si falla lo demás tras guardar el usuario, "Se guardó el nombre de usuario, pero no los demás datos."; validación de formato (`usernameValido`, misma regex que el servidor) antes de enviar.
- `bloqueClave`/`generarClave` sin el parámetro `propio` (la clave pasa por `store.upsert` dentro de `generarClave`).
- Tests: `bash bin/test-js.sh` -> 273 pass, 0 fail. Se sumó `js/nucleo/eventos_webhook.js` al PRECACHE de `app/web/sw.js` (archivo sin commitear de la Task 19: debe commitearlo ella con esa línea; sin ella `sw.test.js` falla).
