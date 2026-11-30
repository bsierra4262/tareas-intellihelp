# Task 7 - Rutas de escritura que usa ITHOS (+ registro de actividad)

Estado: DONE (con notas). Suite completa: 384 pruebas, 384 correctas, 0 fallidas. RED previo: el test tiraba TypeError (rutas inexistentes, 404) antes de implementar.

## Rutas (status que produce y efectos)

| Ruta | Status | Efectos / reglas |
|---|---|---|
| POST /api/projects | 200; 400 params; 404 pelado si no es admin/projectOwner; 401 | crea project + project_manager del creador; si `type=private` setea `owner_project_manager_id` (por eso updatedAt viene con fecha, como la grabacion 02); `shared` queda sin dueno |
| DELETE /api/projects/:id | 200; 404 "Project not found" (no existe o no es manager); 422 "Must not have boards" | borra favoritos, managers, imagenes de fondo, grupos base de campos y el proyecto |
| POST /api/projects/:id/boards | 200; 404 "Project not found"; 400 | board con defaults de Planka, membresia editor del creador, listas archive y trash (sin posicion), reposiciona boards vecinos (insertToPositionables portado) |
| DELETE /api/boards/:id | 200 `{item}`; 404 "Board not found" | borra listas, tarjetas y todo lo que cuelga (membresias, suscripciones, etiquetas, tareas, adjuntos, comentarios, acciones de tarjetas, notificaciones, campos personalizados), board_membership/subscription, notification_service; las action que queden sueltas pierden board_id |
| POST /api/projects/:id/project-managers | 200; 404 proyecto/usuario; **403 "Not enough rights"** si el proyecto es privado (owner_project_manager_id no null: esa es la regla que explica el 08); 409 ya manager; 422 "User must be admin or project owner" | admin puede sumar aunque no sea manager; usuario desactivado = 404 |
| POST /api/boards/:id/lists | 200; 404 "Board not found" (sin membresia); 403 viewer; 400 | `type` solo active/closed; **el color se ignora al crear** (la grabacion 05b lo confirma) ; reposiciona |
| PATCH /api/lists/:id | 200; 404 "List not found"; 403 (viewer o lista archive/trash); 400 | name/type/position/color; siempre toca updated_at |
| POST /api/boards/:id/board-memberships | 200; 404 Board/User not found; 403 (manager comun que suma a otro); **409 "User already board member"**; 400 rol invalido | editor => can_comment null; viewer => false por defecto |
| POST /api/lists/:id/cards | 200; 404 "List not found"; 403 viewer; 422 "Position must be present"; 400 | defaults (comments_total 0, is_closed true si lista closed, creator, list_changed_at, due date => is_due_completed false), suscribe al creador si `subscribe_to_own_cards`, action `createCard` |
| PATCH /api/cards/:id | 200; 404 Card/Board/List/Cover not found; 403 (viewer con algo que no sea isSubscribed); 422 (List must be present / Position must be present / cover sin imagen); 400 | ver abajo |
| POST /api/cards/:id/card-memberships | 200; 404 "User not found" (no existe o no es miembro del board); 403 viewer; **409 "User already card member"** | suscribe al asignado (is_permanent 0), action `addMemberToCard` |

PATCH card: cambio de lista => `list_changed_at`, `prev_list_id` (a archive/trash guarda la lista de origen; saliendo de trash/archive o cambiando de board lo limpia), cierre/apertura segun tipo de lista, posicion NULL en archive/trash, reposicion, action `moveCard` (data card.name, fromList, toList). Mover a otro board: mismo id, `board_id` y `list_id` nuevos; se van card_membership y card_subscription de quien no es miembro del board destino; tareas asignadas a no miembros quedan sin asignar; etiquetas recreadas por nombre en el destino; campos personalizados del board viejo "despegados" a la tarjeta.

## Registro de actividad
`registrar_accion(string $cardId, ?string $userId, string $tipo, array $data, string $boardId): void` en `app/web/app/acciones.php`. Tipos y data como Planka: createCard {card:{name}, list:{id,type,name}}, moveCard {card, fromList, toList}, addMemberToCard {user:{id,name}, card:{name}}. Hook de notificaciones: TODO (Plan 3) dentro de la funcion.

## Desvios y notas
- **moveCard al cambiar de board**: Planka 2.1.1 NO registra action (TODO suyo). Corregido en la ronda de fixes: paridad estricta, solo se registra en el mismo board.
- **prev_list_id al mover de board**: queda null (Planka), no la lista vieja como sugiere el brief; la grabacion 11b tambien lo muestra null. Gana la grabacion/fuente.
- **card_membership al mover de board**: siguen los de quienes son miembros del board destino; los demas se borran (regla de Planka). El brief decia "siguen ahi" a secas.
- PATCH list ignora `boardId` (mover listas entre boards no lo usa ITHOS). Mover tarjeta entre proyectos distintos se trata como entre boards del mismo proyecto (sin resolver grupos base de campos).
- Los archivos subidos (uploaded_file de adjuntos e imagenes de fondo) no se limpian al borrar: queda para el plan que haga adjuntos.
- Validacion de entrada propia (`leer_entrada`) que replica el 400 E_MISSING_OR_INVALID_PARAMS de Sails (code, problems, message).
- Archivos extra no listados en el brief: `app/web/app/api/escritura.php` (transacciones, INSERT/UPDATE, posiciones, caminos a proyecto) y funciones nuevas en `validar.php` (`cuerpo_request`, `leer_entrada`, `parametros_invalidos`, `es_fecha_iso`, `fecha_a_db`, `es_stopwatch`). `test/lib/fixtures.php`: `fx_llamar` acepta un 4to parametro `?array $cuerpo`.
- Tests de contrato: el flujo 02 a 16c compara status y forma (comparar_forma estricto) contra las grabaciones; ninguna quedo salteada.

## Fix round 1
1. moveCard solo si `$listaNueva !== null && $boardNuevo === null`; el test ahora afirma 0 acciones moveCard tras el PATCH entre boards.
2. PATCH lista con cambio de type active<->closed: en la misma transaccion cierra/reabre todas sus tarjetas y marca is_completed en las tareas con linked_card_id de esas tarjetas.
3. PATCH tarjeta con is_closed en los valores (p. ej. mover a lista closed): is_completed de las tareas vinculadas = is_closed, en la misma transaccion.
Tests nuevos al final de test/api_escritura_test.php (cascada tarjeta, lista active->closed, closed->active, renombrar no toca).
Comando: `bin/test.sh` -> `388 pruebas · 388 correctas · 0 fallidas`.
