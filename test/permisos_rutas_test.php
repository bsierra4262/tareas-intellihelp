<?php
declare(strict_types=1);

// ============================================================
//  Endurecimiento antes de salir (Task 24 del Plan 2):
//  - las rutas de Planka (config/routes.js) están todas registradas;
//  - un usuario sin membresías llama a CADA ruta registrada con ids reales y nunca ve nada;
//  - un viewer sin canComment no escribe;
//  - cabeceras de seguridad y HTML del servidor escapado.
// ============================================================

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/archivos.php';
require_once __DIR__ . '/../app/web/app/correo/plantillas.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

$DATOS_PR = sys_get_temp_dir() . '/tareas_test_permisos_' . getmypid();
$GLOBALS['_config_app'] = ['datos_dir' => $DATOS_PR, 'base_url' => 'http://t.test', 'secret_key' => 'clave-de-prueba'];

/**
 * Arma un path concreto a partir de un patrón de Planka (mismo marcador temporal que endurecimiento_test.php):
 * '::nombre' -> ':' + valor, '[:]' se protege con un marcador y ':nombre' -> valor.
 * @param array<string,string> $ids parámetro => valor
 */
function ruta_con_ids(string $patron, array $ids): string {
    $p = preg_replace_callback('/::([A-Za-z_]\w*)/', fn($m) => ':' . ($ids[$m[1]] ?? '1'), $patron);
    $p = str_replace('[:]', "\x01", $p);
    $p = preg_replace_callback('/:([A-Za-z_]\w*)/', fn($m) => $ids[$m[1]] ?? '1', $p);
    return str_replace("\x01", ':', $p);
}

/** Ids del mundo según el texto que precede al parámetro (el segmento anterior o 'userId:' en el mismo segmento). */
const IDS_MUNDO = [
    'projects' => '10', 'project-managers' => '20', 'background-images' => '30', 'boards' => '100',
    'board-memberships' => '1001', 'lists' => '200', 'cards' => '300', 'labels' => '400', 'labelId:' => '400',
    'task-lists' => '500', 'tasks' => '510', 'attachments' => '600', 'comments' => '700',
    'base-custom-field-groups' => '800', 'custom-field-groups' => '810', 'customFieldGroupId:' => '810',
    'custom-fields' => '820', 'customFieldId:' => '820', 'notifications' => '900', 'notification-services' => '950',
    'webhooks' => '960', 'users' => '1', 'userId:' => '1', 'rules' => '1100', 'mirrors' => '1200', 'folders' => '1300',
    'user-avatars' => '11111111-1111-4111-8111-111111111111', 'background-images-archivo' => '22222222-2222-4222-8222-222222222222',
];

/**
 * Valor real de cada parámetro del patrón, elegido según lo que lo precede.
 * @return array<string,string> nombre del parámetro => id
 */
function id_para_ruta(string $patron): array {
    $ids = [];
    $segs = explode('/', trim($patron, '/'));
    foreach ($segs as $i => $seg) {
        // Cada parámetro del segmento, con el texto literal que tiene justo antes.
        preg_match_all('/(::|(?<!:):)([A-Za-z_]\w*)/', str_replace('[:]', "\x01", $seg), $mm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($mm as $m) {
            $nombre = $m[2][0];
            if ($m[1][0] === '::') {
                $antes = $nombre . ':';   // 'userId::userId' -> 'userId:'
            } else {
                $antes = $segs[$i - 1] ?? '';
            }
            $valor = IDS_MUNDO[$antes] ?? null;
            if (str_starts_with($patron, '/background-images/') && $nombre === 'archivoId') { $valor = IDS_MUNDO['background-images-archivo']; }
            if ($valor === null) {
                // Nombres de archivo (descargas): los del mundo.
                $valor = match ($nombre) {
                    'filename' => 'a.txt', 'archivo' => 'outside-360.png', 'nombre' => str_contains($patron, 'favicons') ? 'mundo.example.png' : 'original.png',
                    // Una ruta nueva no puede pasar con un id inventado: hay que sumar su recurso al mundo y a IDS_MUNDO.
                    default => throw new LogicException("id_para_ruta: el parámetro :$nombre de $patron va después de '$antes', que no está en IDS_MUNDO"),
                };
            }
            $ids[$nombre] = $valor;
        }
    }
    return $ids;
}

/** Llama como fx_llamar pero también atrapa las respuestas web (HTML / redirecciones). */
function prr_llamar(string $metodo, string $path, ?int $usuario, ?array $cuerpo = null): RespuestaApi|RespuestaArchivo|RespuestaWeb {
    try {
        return fx_llamar($metodo, $path, $usuario, $cuerpo);
    } catch (RespuestaWeb $r) {
        return $r;
    }
}

/** Cuerpo mínimo válido de cada ruta de escritura (para que la validación no corte antes del permiso). */
const CUERPOS_MINIMOS = [
    'POST /api/projects' => ['type' => 'shared', 'name' => 'x'],
    'PATCH /api/projects/:id' => ['name' => 'x'],
    'POST /api/x/folders' => ['name' => 'x'],
    'PATCH /api/x/folders/:id' => ['name' => 'x'],
    'PUT /api/x/projects/:id/folder' => ['folderId' => null],
    'POST /api/projects/:projectId/project-managers' => ['userId' => '9'],
    'POST /api/projects/:projectId/base-custom-field-groups' => ['name' => 'x'],
    'PATCH /api/base-custom-field-groups/:id' => ['name' => 'x'],
    'POST /api/projects/:projectId/boards' => ['position' => 65536, 'name' => 'x'],
    'PATCH /api/boards/:id' => ['name' => 'x'],
    'POST /api/boards/:boardId/board-memberships' => ['userId' => '9', 'role' => 'editor'],
    'PATCH /api/board-memberships/:id' => ['role' => 'editor'],
    'POST /api/boards/:boardId/labels' => ['position' => 65536, 'color' => 'berry-red'],
    'PATCH /api/labels/:id' => ['name' => 'x'],
    'POST /api/boards/:boardId/lists' => ['type' => 'active', 'position' => 65536, 'name' => 'x'],
    'PATCH /api/lists/:id' => ['name' => 'x'],
    'POST /api/lists/:id/sort' => ['fieldName' => 'name'],
    'POST /api/lists/:id/move-cards' => ['listId' => '201'],
    'POST /api/lists/:listId/cards' => ['type' => 'project', 'position' => 65536, 'name' => 'x'],
    'PATCH /api/cards/:id' => ['name' => 'x'],
    'POST /api/cards/:id/duplicate' => ['position' => 65536, 'name' => 'x'],
    'POST /api/cards/:cardId/card-memberships' => ['userId' => '1'],
    'POST /api/cards/:cardId/card-labels' => ['labelId' => '400'],
    'POST /api/cards/:cardId/task-lists' => ['position' => 65536, 'name' => 'x'],
    'PATCH /api/task-lists/:id' => ['name' => 'x'],
    'POST /api/task-lists/:taskListId/tasks' => ['position' => 65536, 'name' => 'x'],
    'PATCH /api/tasks/:id' => ['name' => 'x'],
    'POST /api/cards/:cardId/attachments' => ['type' => 'link', 'url' => 'https://ejemplo.com/x', 'name' => 'x'],
    'PATCH /api/attachments/:id' => ['name' => 'x'],
    'POST /api/boards/:boardId/custom-field-groups' => ['position' => 65536, 'name' => 'x'],
    'POST /api/cards/:cardId/custom-field-groups' => ['position' => 65536, 'name' => 'x'],
    'PATCH /api/custom-field-groups/:id' => ['name' => 'x'],
    'POST /api/base-custom-field-groups/:baseCustomFieldGroupId/custom-fields' => ['position' => 65536, 'name' => 'x'],
    'POST /api/custom-field-groups/:customFieldGroupId/custom-fields' => ['position' => 65536, 'name' => 'x'],
    'PATCH /api/custom-fields/:id' => ['name' => 'x'],
    'PATCH /api/cards/:cardId/custom-field-values/customFieldGroupId::customFieldGroupId[:]customFieldId::customFieldId' => ['content' => 'x'],
    'POST /api/cards/:cardId/comments' => ['text' => 'x'],
    'PATCH /api/comments/:id' => ['text' => 'x'],
    'PATCH /api/notifications/:id' => ['isRead' => true],
    'POST /api/users/:userId/notification-services' => ['url' => 'https://ejemplo.com/x', 'format' => 'text'],
    'POST /api/boards/:boardId/notification-services' => ['url' => 'https://ejemplo.com/x', 'format' => 'text'],
    'PATCH /api/notification-services/:id' => ['format' => 'text'],
    'POST /api/webhooks' => ['name' => 'x', 'url' => 'https://ejemplo.com/x'],
    'PATCH /api/webhooks/:id' => ['name' => 'x'],
    'POST /api/users' => ['email' => 'n@x.com', 'password' => 'Clave-Muy-Larga-123', 'role' => 'boardUser', 'name' => 'x'],
    'PATCH /api/users/:id' => ['name' => 'x'],
    'PATCH /api/users/:id/email' => ['email' => 'n@x.com'],
    'PATCH /api/users/:id/password' => ['password' => 'Clave-Muy-Larga-123'],
    'PATCH /api/users/:id/username' => ['username' => 'nuevo'],
    'POST /api/x/invitations' => ['email' => 'n@x.com', 'boardId' => '100', 'role' => 'editor'],
    'POST /api/x/boards/:id/copy' => ['projectId' => '10', 'name' => 'x', 'includeCards' => true],
    'POST /api/x/boards/:id/rules' => ['type' => 'boton_tarjeta', 'name' => 'x', 'trigger' => [], 'actions' => [['tipo' => 'seguir']]],
    'PATCH /api/x/rules/:id' => ['name' => 'x'],
    'POST /api/x/rules/:id/run' => ['cardId' => '300'],
    'POST /api/x/cards/:id/mirrors' => ['boardId' => '100', 'listId' => '200', 'position' => 65536],
    'PATCH /api/x/mirrors/:id' => ['position' => 1],
];

/** Nombres únicos de los objetos del mundo: ninguno puede aparecer en una respuesta al que no es miembro. */
const NOMBRES_MUNDO = ['MUNDOcarpeta', 'MUNDOproyecto', 'MUNDOfondo', 'MUNDOboard', 'MUNDOlista', 'MUNDOcerrada', 'MUNDOtarjeta', 'MUNDOetiqueta',
    'MUNDOchecklist', 'MUNDOtarea', 'MUNDOadjunto', 'MUNDOcomentario', 'MUNDOgrupobase', 'MUNDOgrupo', 'MUNDOcampo',
    'MUNDOvalor', 'MUNDOnotif', 'mundo-servicio', 'MUNDOwebhook', 'MUNDOaccion', 'MUNDOregla'];

/** Arma el mundo: un objeto de cada recurso, todo del usuario 1 (admin); 8 es viewer sin canComment; 9 no tiene nada. */
function prr_mundo(string $datos): void {
    $f = '2026-01-01 10:00:00.000';
    fx_usuario(1, 'admin');
    fx_usuario(8, 'boardUser');
    fx_usuario(9, 'boardUser');
    fx_proyecto(10, 'MUNDOproyecto');
    fx_manager(20, 10, 1);
    q('UPDATE project SET owner_project_manager_id = 20 WHERE id = 10');   // proyecto con dueño
    fx_insertar('background_image', ['id' => 30, 'project_id' => 10, 'uploaded_file_id' => '22222222-2222-4222-8222-222222222222',
        'extension' => 'png', 'size' => 3, 'created_at' => $f]);
    q("UPDATE project SET background_type = 'image', background_image_id = 30 WHERE id = 10");
    fx_board(100, 10, 'MUNDOboard');
    fx_membresia(1001, 100, 10, 1, 'editor');
    fx_membresia(1008, 100, 10, 8, 'viewer');
    q('UPDATE board_membership SET can_comment = 0 WHERE id = 1008');
    fx_lista(200, 100, 'active', 65536, 'MUNDOlista'); fx_lista(201, 100, 'closed', 131072, 'MUNDOcerrada');
    fx_lista(202, 100, 'archive', null, null); fx_lista(203, 100, 'trash', null, null);
    fx_card(300, 100, 200, 'MUNDOtarjeta', 65536, 1);
    fx_insertar('label', ['id' => 400, 'board_id' => 100, 'position' => 65536, 'name' => 'MUNDOetiqueta', 'color' => 'berry-red', 'created_at' => $f]);
    fx_insertar('card_label', ['id' => 401, 'card_id' => 300, 'label_id' => 400, 'created_at' => $f]);
    fx_insertar('card_membership', ['id' => 402, 'card_id' => 300, 'user_id' => 1, 'created_at' => $f]);
    fx_insertar('task_list', ['id' => 500, 'card_id' => 300, 'position' => 65536, 'name' => 'MUNDOchecklist',
        'show_on_front_of_card' => 0, 'hide_completed_tasks' => 0, 'created_at' => $f]);
    fx_insertar('task', ['id' => 510, 'task_list_id' => 500, 'position' => 65536, 'name' => 'MUNDOtarea', 'is_completed' => 0, 'created_at' => $f]);
    $uf = '33333333-3333-4333-8333-333333333333';
    fx_insertar('uploaded_file', ['id' => $uf, 'references_total' => 1, 'created_at' => $f, 'type' => 'attachment', 'size' => 3]);
    fx_insertar('attachment', ['id' => 600, 'card_id' => 300, 'creator_user_id' => 1, 'type' => 'file', 'name' => 'MUNDOadjunto',
        'data' => json_encode(['uploadedFileId' => $uf, 'filename' => 'a.txt', 'mimeType' => 'text/plain', 'sizeInBytes' => 3,
            'image' => ['width' => 1, 'height' => 1, 'thumbnailsExtension' => 'png']]),
        'created_at' => $f]);
    @mkdir(dir_uploaded_file('attachment', $uf), 0777, true);
    file_put_contents(dir_uploaded_file('attachment', $uf) . '/a.txt', 'abc');
    @mkdir(dir_uploaded_file('attachment', $uf) . '/thumbnails', 0777, true);
    file_put_contents(dir_uploaded_file('attachment', $uf) . '/thumbnails/outside-360.png', 'png');
    fx_insertar('comment', ['id' => 700, 'card_id' => 300, 'user_id' => 1, 'text' => 'MUNDOcomentario', 'created_at' => $f]);
    fx_insertar('base_custom_field_group', ['id' => 800, 'project_id' => 10, 'name' => 'MUNDOgrupobase', 'created_at' => $f]);
    fx_insertar('custom_field_group', ['id' => 810, 'board_id' => 100, 'position' => 65536, 'name' => 'MUNDOgrupo', 'created_at' => $f]);
    fx_insertar('custom_field', ['id' => 820, 'custom_field_group_id' => 810, 'position' => 65536, 'name' => 'MUNDOcampo',
        'show_on_front_of_card' => 0, 'created_at' => $f]);
    fx_insertar('custom_field_value', ['id' => 830, 'card_id' => 300, 'custom_field_group_id' => 810, 'custom_field_id' => 820,
        'content' => 'MUNDOvalor', 'created_at' => $f]);
    fx_insertar('notification', ['id' => 900, 'user_id' => 1, 'creator_user_id' => 1, 'board_id' => 100, 'card_id' => 300,
        'type' => 'moveCard', 'data' => json_encode(['card' => ['name' => 'MUNDOnotif']]), 'is_read' => 0, 'created_at' => $f]);
    fx_insertar('notification_service', ['id' => 950, 'board_id' => 100, 'url' => 'https://mundo-servicio.example/b', 'format' => 'text', 'created_at' => $f]);
    fx_insertar('notification_service', ['id' => 951, 'user_id' => 1, 'url' => 'https://mundo-servicio.example/u', 'format' => 'text', 'created_at' => $f]);
    fx_insertar('webhook', ['id' => 960, 'name' => 'MUNDOwebhook', 'url' => 'https://mundo-servicio.example/w', 'created_at' => $f]);
    fx_insertar('action', ['id' => 970, 'board_id' => 100, 'card_id' => 300, 'user_id' => 1, 'type' => 'createCard',
        'data' => json_encode(['card' => ['name' => 'MUNDOaccion'], 'list' => ['id' => '200', 'type' => 'active', 'name' => 'MUNDOlista']]),
        'created_at' => $f]);
    fx_insertar('x_regla', ['id' => 1100, 'board_id' => 100, 'tipo' => 'boton_tarjeta', 'nombre' => 'MUNDOregla', 'disparador' => '{}',
        'acciones' => json_encode([['tipo' => 'seguir']]), 'activa' => 1, 'creador_user_id' => 1, 'created_at' => $f]);
    q('INSERT INTO x_espejo (id, card_id, board_id, list_id, posicion, creador_user_id, created_at) VALUES (1200, 300, 100, 201, 65536, 1, ?)', [$f]);
    // Votación activada con un voto: el no miembro no la ve ni vota (404); el viewer sí vota (excepción abajo).
    q("INSERT INTO x_tablero (board_id, votos) VALUES (100, 'miembros')");
    q('INSERT INTO x_voto (card_id, user_id, created_at) VALUES (300, 1, ?)', [$f]);
    // Carpeta del lateral con el proyecto adentro: quien no ve el proyecto no la ve ni la toca.
    q("INSERT INTO x_carpeta (id, nombre, posicion, created_at) VALUES (1300, 'MUNDOcarpeta', 65536, ?)", [$f]);
    q('INSERT INTO x_carpeta_proyecto (project_id, carpeta_id, created_at) VALUES (10, 1300, ?)', [$f]);
    // Archivos públicos del mundo (avatar del usuario 1, fondo y favicon).
    foreach (['protected/user-avatars/11111111-1111-4111-8111-111111111111/original.png',
        'protected/background-images/22222222-2222-4222-8222-222222222222/original.png', 'protected/favicons/mundo.example.png'] as $a) {
        @mkdir(dirname("$datos/$a"), 0777, true);
        file_put_contents("$datos/$a", 'png');
    }
    q("UPDATE user_account SET avatar = ? WHERE id = 1", [json_encode(['uploadedFileId' => '11111111-1111-4111-8111-111111111111', 'extension' => 'png'])]);
    // Comentario del propio viewer: editarlo o borrarlo le da 403 (sin canComment), no 404 (no es el autor).
    fx_insertar('comment', ['id' => 708, 'card_id' => 300, 'user_id' => 8, 'text' => 'MUNDOcomentario8', 'created_at' => $f]);
}

function prr_borrar_dir(string $d): void {
    if (!is_dir($d)) { return; }
    foreach (scandir($d) as $e) {
        if ($e === '.' || $e === '..') { continue; }
        is_dir("$d/$e") ? prr_borrar_dir("$d/$e") : unlink("$d/$e");
    }
    rmdir($d);
}

/** Nombres del mundo que aparecen en el cuerpo de una respuesta. */
function prr_nombres_en(RespuestaApi|RespuestaArchivo|RespuestaWeb $r): array {
    $texto = match (true) {
        $r instanceof RespuestaApi => (string)json_encode($r->cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $r instanceof RespuestaWeb => $r->html,
        default => (string)@file_get_contents($r->ruta),
    };
    return array_values(array_filter(NOMBRES_MUNDO, fn($n) => str_contains($texto, $n)));
}

prr_borrar_dir($DATOS_PR);
prr_mundo($DATOS_PR);

// ---- test_rutas_planka_completas ----
fx_llamar('GET', '/api/projects', 1);   // carga la tabla de rutas
$lineas = array_values(array_filter(array_map('trim', file(__DIR__ . '/casos/rutas_planka.txt'))));
igual(109, count($lineas), 'test_rutas_planka_completas: rutas_planka.txt tiene las 109 rutas de routes.js');
igual(102, count(array_filter($lineas, fn($l) => str_contains($l, ' /api/'))), 'test_rutas_planka_completas: 102 de ellas son /api/');
$registradas = array_map(fn($r) => "$r[0] $r[3]", $GLOBALS['_rutas']);
$faltan = [];
foreach ($lineas as $l) {
    [$metodo, $patron] = explode(' ', $l, 2);
    if ($l === 'GET /*') { continue; }   // la interfaz (Plan 3)
    if (str_contains($patron, '*') || str_starts_with($patron, 'r|')) {
        // Comodín o regex de Planka: alcanza con que una ruta registrada atienda un path de ejemplo.
        $ejemplos = str_starts_with($patron, 'r|') ? ['/attachments/1/download/thumbnails/cover-256.png']
            : [str_replace('*', 'x.png', $patron), str_replace('*', '1/x.png', $patron)];
        $atiende = false;
        foreach ($GLOBALS['_rutas'] as [$m, [$re]]) {
            foreach ($ejemplos as $e) { if ($m === $metodo && preg_match($re, $e)) { $atiende = true; } }
        }
        if (!$atiende) { $faltan[] = $l; }
        continue;
    }
    if (!in_array($l, $registradas, true)) { $faltan[] = $l; }
}
igual([], $faltan, 'test_rutas_planka_completas: toda ruta de Planka (salvo GET /*) está registrada');

// ---- los paths armados son de verdad de su ruta ----
// Cada path armado con id_para_ruta() lo atiende su propia ruta (la primera que calza, como despachar()), así ningún
// 403/404 de abajo viene de un path que cae en otra ruta o en ninguna.
$ajenos = [];
foreach ($GLOBALS['_rutas'] as [$metodo, , , $patron]) {
    $path = ruta_con_ids($patron, id_para_ruta($patron));
    $atiende = null;
    foreach ($GLOBALS['_rutas'] as [$m2, [$re2], , $p2]) {
        if ($m2 === $metodo && preg_match($re2, $path)) { $atiende = $p2; break; }
    }
    if ($atiende !== $patron) { $ajenos[] = "$metodo $path -> " . ($atiende ?? 'ninguna'); }
}
igual([], $ajenos, 'test_no_miembro_nunca_ve: el router resuelve cada path armado a su propio patrón');
$e = null;
try { id_para_ruta('/api/recurso-nuevo/:id'); } catch (LogicException $x) { $e = $x; }
ok($e instanceof LogicException, 'test_no_miembro_nunca_ve: un segmento fuera de IDS_MUNDO hace fallar el test (no se inventa un id)');

// ---- test_no_miembro_nunca_ve ----
/** Pantallas web (SPA): van con cookie, no con clave de API. */
const PANTALLAS_WEB = ['GET /projects/:id', 'GET /boards/:id', 'GET /cards/:id', 'GET /mis-tarjetas', 'GET /buscar',
    'GET /notificaciones', 'GET /perfil', 'GET /admin'];
$LISTA_BLANCA = array_merge(RUTAS_PUBLICAS, PANTALLAS_WEB, [
    'GET /api/projects', 'GET /api/notifications', 'POST /api/notifications/read-all', 'GET /api/search', 'GET /api/changes',
    'DELETE /api/access-tokens/me',
    // Extensiones personales (sólo lo propio de quien llama: estrellas de tableros que ve, preferencias, sus tarjetas)
    'GET /api/x/stars', 'GET /api/x/boards', 'GET /api/x/me/preferences', 'PATCH /api/x/me/preferences', 'GET /api/x/me/cards',
    // Plantillas de tablero: sólo las de los tableros que ve (Task 23)
    'GET /api/x/templates/boards',
    // Push del navegador: sólo las suscripciones propias de quien llama (Task 29)
    'GET /api/x/push/key', 'POST /api/x/push/subscriptions', 'DELETE /api/x/push/subscriptions',
    // Carpetas del lateral: sólo las que tienen algún proyecto que ve (para él, ninguna)
    'GET /api/x/folders',
    'GET /', 'GET /oidc-callback', 'POST /logout', 'POST /oidc-backchannel-logout',   // web: no usan credenciales de la API
    // Planka sirve protected/ (avatares, fondos y favicons) a cualquier usuario autenticado (protectedStaticDirServer
    // de routes.js): el path lleva un UUID que solo conoce quien ve el objeto. Se mantiene igual.
    'GET /user-avatars/:archivoId/:nombre', 'GET /background-images/:archivoId/:nombre', 'GET /favicons/:nombre',
]);
/** Query string de las GET que la necesitan para no cortar en la validación. */
const QUERIES = ['GET /api/search' => '?q=MUNDO', 'GET /api/changes' => '?since=0', 'GET /api/boards/:id/changes' => '?since=0'];
/** Segundas variantes de cuerpo: las claves que Planka deja tocar a cualquiera que VEA el objeto. */
const CUERPOS_EXTRA = [
    ['PATCH', '/api/projects/:id', ['isFavorite' => true]],
    ['PATCH', '/api/projects/:id', []],   // sin claves: antes pasaba el filtro de permitidas y devolvía el proyecto
    ['PATCH', '/api/boards/:id', ['isSubscribed' => true]],
    ['PATCH', '/api/cards/:id', ['isSubscribed' => true]],
    ['PATCH', '/api/cards/:id', ['listId' => '201', 'position' => 65536]],
    ['PATCH', '/api/notifications/:id', ['isRead' => false]],
    ['POST', '/api/projects/:projectId/project-managers', ['userId' => '9']],
    ['POST', '/api/boards/:boardId/board-memberships', ['userId' => '9', 'role' => 'viewer']],
];
$fugas = []; $conNombres = []; $vistas = 0;
$llamadas = [];
foreach ($GLOBALS['_rutas'] as [$metodo, , , $patron]) { $llamadas[] = [$metodo, $patron, CUERPOS_MINIMOS["$metodo $patron"] ?? []]; }
foreach (CUERPOS_EXTRA as $extra) { $llamadas[] = $extra; }
foreach ($llamadas as [$metodo, $patron, $cuerpo]) {
    $path = ruta_con_ids($patron, id_para_ruta($patron)) . (QUERIES["$metodo $patron"] ?? '');
    $r = prr_llamar($metodo, $path, 9, $cuerpo);
    $vistas++;
    $st = $r->status ?? 200;
    if (!in_array("$metodo $patron", $LISTA_BLANCA, true) && !in_array($st, [403, 404], true)) {
        $fugas[] = "$metodo $path " . json_encode($cuerpo) . " -> $st " . ($r instanceof RespuestaApi ? (string)($r->cuerpo['message'] ?? '') : get_class($r));
    }
    if ($st < 300 && ($n = prr_nombres_en($r)) !== []) { $conNombres[] = "$metodo $path: " . implode(',', $n); }
}
ok($vistas >= 120, "test_no_miembro_nunca_ve: recorre todas las rutas registradas ($vistas)");
igual([], $fugas, 'test_no_miembro_nunca_ve: el usuario sin membresías recibe 403/404 en toda ruta fuera de la lista blanca');
igual([], $conNombres, 'test_no_miembro_nunca_ve: ninguna respuesta 2xx trae nombres de objetos del mundo');
$r = fx_llamar('GET', '/api/projects', 9);
igual([200, []], [$r->status, $r->cuerpo['items'] ?? null], 'test_no_miembro_nunca_ve: GET /api/projects da items vacío');
$r = fx_llamar('GET', '/api/users/me', 9);
igual([200, '9'], [$r->status, $r->cuerpo['item']['id'] ?? null], 'test_no_miembro_nunca_ve: GET /api/users/me es él mismo');
$r = fx_llamar('GET', '/api/notifications', 9);
igual([200, []], [$r->status, $r->cuerpo['items'] ?? null], 'test_no_miembro_nunca_ve: GET /api/notifications vacío');
$r = fx_llamar('POST', '/api/users/9/notification-services', 9, ['url' => 'https://ejemplo.com/propio', 'format' => 'text']);
igual(200, $r->status, 'test_no_miembro_nunca_ve: POST /api/users/9/notification-services (propio) 200');
$r = fx_llamar('GET', '/api/search?q=MUNDO', 9);
igual([200, []], [$r->status, prr_nombres_en($r)], 'test_no_miembro_nunca_ve: GET /api/search no trae nada del mundo');
// El mundo sigue entero (ninguna escritura del no miembro pasó).
igual(['MUNDOproyecto', 'MUNDOboard', 'MUNDOtarjeta', 'MUNDOcomentario', 'MUNDOwebhook'],
    [qv('SELECT name FROM project WHERE id = 10'), qv('SELECT name FROM board WHERE id = 100'), qv('SELECT name FROM card WHERE id = 300'),
     qv('SELECT text FROM comment WHERE id = 700'), qv('SELECT name FROM webhook WHERE id = 960')],
    'test_no_miembro_nunca_ve: el mundo sigue sin cambios');

// Control: con el dueño (usuario 1, admin, manager y editor) las mismas GET dan 200, así que los ids del mundo son reales
// y los 404 de arriba son por permiso, no por un path mal armado.
$noLlegan = [];
foreach ($GLOBALS['_rutas'] as [$metodo, , , $patron]) {
    if ($metodo !== 'GET' || in_array($patron, ['/', '/oidc-callback'], true) || in_array("GET $patron", PANTALLAS_WEB, true)) { continue; }   // web: cookie, no clave de API
    $r = prr_llamar('GET', ruta_con_ids($patron, id_para_ruta($patron)) . (QUERIES["GET $patron"] ?? ''), 1);
    $st = $r instanceof RespuestaArchivo ? 200 : $r->status;
    if ($st !== 200) { $noLlegan[] = "GET $patron -> $st"; }
}
igual([], $noLlegan, 'test_no_miembro_nunca_ve: control, el dueño recibe 200 en toda GET con los mismos ids');

// ---- test_viewer_no_escribe ----
// Rutas de escritura de board, lista, tarjeta, etiqueta, checklist, adjunto, comentario y campo.
$PREFIJOS_VIEWER = ['/api/boards/', '/api/lists/', '/api/cards/', '/api/labels/', '/api/task-lists/', '/api/tasks/',
    '/api/attachments/', '/api/comments/', '/api/custom-field-groups/', '/api/custom-fields/',
    // Extensiones propias (Plan 3)
    '/api/x/boards/', '/api/x/lists/', '/api/x/cards/', '/api/x/tasks/', '/api/x/custom-fields/', '/api/x/rules/', '/api/x/mirrors/'];
// La estrella es personal: cualquiera que ve el tablero la pone o la saca.
// Votar (T27) sólo pide ver el tablero: los lectores también votan.
$EXCEPCIONES_VIEWER = ['POST /api/cards/:id/read-notifications', 'PUT /api/x/boards/:id/star', 'DELETE /api/x/boards/:id/star',
    'POST /api/x/cards/:id/vote', 'DELETE /api/x/cards/:id/vote'];
// Solo del manager del proyecto: Planka contesta 404 (Board not found) a quien no lo es, aunque sea miembro.
$SOLO_MANAGER = ['DELETE /api/boards/:id', 'POST /api/boards/:boardId/board-memberships', 'POST /api/boards/:boardId/notification-services'];
$malViewer = []; $vistasViewer = 0;
foreach ($GLOBALS['_rutas'] as [$metodo, , , $patron]) {
    if ($metodo === 'GET' || in_array("$metodo $patron", $EXCEPCIONES_VIEWER, true)) { continue; }
    $es = false;
    foreach ($PREFIJOS_VIEWER as $p) { if (str_starts_with($patron, $p)) { $es = true; } }
    if (!$es) { continue; }
    $vistasViewer++;
    $esperado = in_array("$metodo $patron", $SOLO_MANAGER, true) ? 404 : 403;
    $ids = id_para_ruta($patron);
    if (str_starts_with($patron, '/api/comments/')) { $ids['id'] = '708'; }   // su propio comentario (el ajeno da 404, como Planka)
    $r = prr_llamar($metodo, ruta_con_ids($patron, $ids), 8, CUERPOS_MINIMOS["$metodo $patron"] ?? []);
    if ($r->status !== $esperado) {
        $malViewer[] = "$metodo $patron -> {$r->status} (esperado $esperado) " . ($r instanceof RespuestaApi ? (string)($r->cuerpo['message'] ?? '') : '');
    }
}
ok($vistasViewer >= 40, "test_viewer_no_escribe: recorre las rutas de escritura ($vistasViewer)");
igual([], $malViewer, 'test_viewer_no_escribe: el viewer sin canComment recibe 403 en cada escritura');
$r = fx_llamar('PATCH', '/api/cards/300', 8, ['isSubscribed' => true]);
igual(200, $r->status, 'test_viewer_no_escribe: PATCH /api/cards/:id {isSubscribed} sí');
$r = fx_llamar('PATCH', '/api/boards/100', 8, ['isSubscribed' => true]);
igual(200, $r->status, 'test_viewer_no_escribe: PATCH /api/boards/:id {isSubscribed} sí');
$r = fx_llamar('POST', '/api/cards/300/read-notifications', 8);
igual(200, $r->status, 'test_viewer_no_escribe: POST /api/cards/:id/read-notifications sí');
$r = fx_llamar('POST', '/api/x/invitations', 8, ['email' => 'n@x.com', 'boardId' => '100', 'role' => 'editor']);
igual(403, $r->status, 'test_viewer_no_escribe: POST /api/x/invitations 403');
igual(0, (int)qv("SELECT COUNT(*) FROM user_account WHERE email = 'n@x.com'"), 'test_viewer_no_escribe: la invitación no creó la cuenta');
$r = fx_llamar('PUT', '/api/x/boards/100/star', 8);
igual(200, $r->status, 'test_viewer_no_escribe: PUT /api/x/boards/:id/star (personal) sí');
$r = fx_llamar('POST', '/api/x/cards/300/vote', 8);
igual([200, 1], [$r->status, (int)qv('SELECT COUNT(*) FROM x_voto WHERE card_id = 300 AND user_id = 8')], 'test_viewer_no_escribe: POST /api/x/cards/:id/vote (votar sólo pide ver) sí');
$r = fx_llamar('DELETE', '/api/x/cards/300/vote', 8);
igual([200, 0], [$r->status, (int)qv('SELECT COUNT(*) FROM x_voto WHERE card_id = 300 AND user_id = 8')], 'test_viewer_no_escribe: DELETE /api/x/cards/:id/vote sí');
igual(['MUNDOboard', 'MUNDOtarjeta', 'MUNDOcomentario8', 'MUNDOetiqueta'],
    [qv('SELECT name FROM board WHERE id = 100'), qv('SELECT name FROM card WHERE id = 300'),
     qv('SELECT text FROM comment WHERE id = 708'), qv('SELECT name FROM label WHERE id = 400')],
    'test_viewer_no_escribe: nada cambió');

// ---- test_headers_seguridad (función pura, ruling F24) ----
$base = ['X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'same-origin', 'X-Content-Type-Options' => 'nosniff'];
$c = cabeceras_seguridad('api', false);
$esperadas = $base + ['Content-Security-Policy' => "frame-ancestors 'none'"];
$vistasCab = array_intersect_key($c, $esperadas);
ksort($esperadas); ksort($vistasCab);
igual($esperadas, $vistasCab,
    'test_headers_seguridad: api manda X-Frame-Options, frame-ancestors, Referrer-Policy y nosniff');
ok(!isset($c['Strict-Transport-Security']), 'test_headers_seguridad: sin HTTPS no hay HSTS');
igual('max-age=31536000', cabeceras_seguridad('api', true)['Strict-Transport-Security'] ?? null, 'test_headers_seguridad: con HTTPS, HSTS de un año');
$w = cabeceras_seguridad('web', true);
preg_match('#<style>(.*?)</style>#s', pagina_html('x', ''), $mEstilo);
$hashEstilo = "'sha256-" . base64_encode(hash('sha256', $mEstilo[1] ?? '', true)) . "'";
igual("default-src 'self'; style-src 'self' $hashEstilo; img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
    $w['Content-Security-Policy'] ?? null, 'test_headers_seguridad: web lleva el CSP completo, con el hash del <style> que manda pagina_html()');
ok(!str_contains($w['Content-Security-Policy'] ?? '', 'unsafe-inline'), 'test_headers_seguridad: web sin unsafe-inline');
ok(!str_contains($w['Content-Security-Policy'] ?? '', 'script-src'), 'test_headers_seguridad: web no habilita scripts (caen en default-src self)');
igual('DENY', $w['X-Frame-Options'] ?? null, 'test_headers_seguridad: web manda X-Frame-Options DENY');
$a = cabeceras_seguridad('archivo', false);
igual("sandbox; default-src 'none'; frame-ancestors 'none'", $a['Content-Security-Policy'] ?? null, 'test_headers_seguridad: archivo con un solo CSP (sandbox, ruling F12)');
igual('DENY', $a['X-Frame-Options'] ?? null, 'test_headers_seguridad: archivo manda X-Frame-Options DENY');
$ra = new RespuestaArchivo(__FILE__, 'text/plain', false, 'private', 'x.txt');
igual("sandbox; default-src 'none'; frame-ancestors 'none'", cabeceras_archivo($ra, 3)['Content-Security-Policy'] ?? null,
    'test_headers_seguridad: cabeceras_archivo usa el CSP de seguridad');
igual('DENY', cabeceras_archivo($ra, 3)['X-Frame-Options'] ?? null, 'test_headers_seguridad: cabeceras_archivo lleva X-Frame-Options');
$_SERVER = ['HTTPS' => 'on'];
ok(request_https(), 'test_headers_seguridad: HTTPS=on cuenta como HTTPS');
$_SERVER = ['HTTPS' => 'off'];
ok(!request_https(), 'test_headers_seguridad: HTTPS=off no');
$ht = (string)file_get_contents(__DIR__ . '/../app/web/.htaccess');
ok(str_contains($ht, 'X-Frame-Options') && str_contains($ht, "frame-ancestors 'none'") && str_contains($ht, 'Referrer-Policy')
    && str_contains($ht, 'nosniff'), 'test_headers_seguridad: .htaccess manda los mismos headers a los estáticos');
// /assets/v/<huella>/: caché inmutable con Apache (REDIRECT_ASSET_V, tras el rewrite interno) y con LiteSpeed
// (Hostinger: la variable queda sin prefijo). Visto en pruebas: sólo con REDIRECT_ no salía la cabecera.
foreach (['ASSET_V', 'REDIRECT_ASSET_V'] as $var) {
    ok(preg_match('/^\s*Header set Cache-Control "public, max-age=31536000, immutable" env=' . $var . '\s*$/m', $ht) === 1,
        "test_assets_versionados: .htaccess pone la caché inmutable con env=$var");
}
// Un asset que no existe no lleva la variable (si no, el 404 del front controller saldría immutable, M5): la regla
// de /assets/v/ va condicionada a que el archivo exista, y es la única que pone ASSET_V.
ok(preg_match('#^RewriteCond %\{DOCUMENT_ROOT\}/assets/\$1 -f\R^RewriteRule \^assets/v/\[\^/\]\+/\(\.\+\)\$ assets/\$1 \[L,E=ASSET_V:1\]\s*$#m', $ht) === 1,
    'test_assets_versionados: la regla de /assets/v/ sólo aplica (y marca ASSET_V) si el archivo existe');
igual(1, preg_match_all('/E=ASSET_V:/', $ht), 'test_assets_versionados: ninguna otra regla pone ASSET_V');

// ---- test_html_servidor_escapa ----
$_COOKIE = []; $_SERVER = ['REMOTE_ADDR' => '8.8.8.8'];
$tok = iniciar_sesion(['id' => 9], false);
q("UPDATE user_account SET name = '<script>alert(1)</script>' WHERE id = 9");
$_COOKIE = [SESION_COOKIE => $tok];
$html = '';
try { web_app(); } catch (RespuestaWeb $r) { $html = $r->html; }
ok(str_contains($html, '\u003Cscript\u003E') && !str_contains($html, '<script>alert'), 'test_html_servidor_escapa: pages/app.php escapa el nombre');
$_COOKIE = [];
$correo = correo_notificacion(['type' => 'moveCard', 'data' => json_encode(['fromList' => ['name' => '<script>a', 'type' => 'active'],
    'toList' => ['name' => '<script>b', 'type' => 'active']])], ['name' => '<script>actor'], ['id' => '300', 'name' => '<script>card'],
    ['id' => '100', 'name' => '<script>board'], 'es-ES');
ok(str_contains($correo['html'] ?? '', '&lt;script&gt;') && !str_contains($correo['html'] ?? '', '<script>'), 'test_html_servidor_escapa: plantillas.php escapa en el HTML del correo');

prr_borrar_dir($DATOS_PR);
