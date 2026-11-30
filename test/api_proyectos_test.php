<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';
require_once __DIR__ . '/../app/web/app/archivos.php';

db_usar(test_db());

// ============================================================
//  Proyectos: GET/PATCH /api/projects/:id, DELETE /api/project-managers/:id y las imágenes de fondo.
// ============================================================

$DATOS = sys_get_temp_dir() . '/tareas_test_proyectos_' . getmypid();
$GLOBALS['_config_app'] = ['datos_dir' => $DATOS, 'base_url' => 'http://t.test'];
$IMG = __DIR__ . '/casos/img';

function pr_borrar_dir(string $d): void {
    if (!is_dir($d)) { return; }
    foreach (scandir($d) as $e) {
        if ($e === '.' || $e === '..') { continue; }
        is_dir("$d/$e") ? pr_borrar_dir("$d/$e") : unlink("$d/$e");
    }
    rmdir($d);
}
function pr_subida(string $origen, string $nombre): array {
    $t = tempnam(sys_get_temp_dir(), 'pr');
    copy($origen, $t);
    return ['file' => ['tmp_name' => $t, 'name' => $nombre, 'size' => filesize($t), 'error' => UPLOAD_ERR_OK]];
}
$campo = fn(array $a, string $k) => array_key_exists($k, $a) ? $a[$k] : 'AUSENTE';
$cuenta = fn(string $tabla, string $donde = '1=1', array $p = []) => (int)qv("SELECT COUNT(*) FROM `$tabla` WHERE $donde", $p);
pr_borrar_dir($DATOS);

fx_usuario(1, 'admin');
fx_usuario(2, 'projectOwner');   // manager de 10 y 11
fx_usuario(3, 'projectOwner');   // segundo manager de 10
fx_usuario(4, 'boardUser');      // miembro de un board de 10
fx_usuario(5, 'boardUser');      // sin relación

fx_proyecto(10, 'Compartido');
fx_manager(100, 10, 2);
fx_manager(101, 10, 3);
fx_proyecto(11, 'Privado');
fx_manager(110, 11, 2);
q('UPDATE project SET owner_project_manager_id = 110 WHERE id = 11');
fx_board(1, 10, 'A');
fx_board(2, 10, 'B', 131072);
fx_membresia(1, 2, 10, 4);

// ---- GET /api/projects/:id ----
$r = fx_llamar('GET', '/api/projects/10', 2);
igual(200, $r->status, 'test_project_show_manager: 200');
igual('10', $r->cuerpo['item']['id'] ?? null, 'test_project_show_manager: item.id');
$claves = array_keys($r->cuerpo['included'] ?? []);
sort($claves);
igual(['backgroundImages', 'baseCustomFieldGroups', 'boardMemberships', 'boards', 'customFields', 'notificationServices', 'projectManagers', 'users'],
    $claves, 'test_project_show_manager: trae las 8 claves de included');
igual(['1', '2'], array_column($r->cuerpo['included']['boards'], 'id'), 'test_project_show_manager: el manager ve todos los boards');
igual(['2', '3'], array_column($r->cuerpo['included']['users'], 'id'), 'test_project_show_manager: users = los managers');
igual(false, $r->cuerpo['item']['isFavorite'] ?? null, 'test_project_show_manager: isFavorite false');

$r = fx_llamar('GET', '/api/projects/10', 4);
igual(200, $r->status, 'test_project_show_miembro: 200');
igual(['2'], array_column($r->cuerpo['included']['boards'], 'id'), 'test_project_show_miembro: sólo el board donde es miembro');
igual(1, count($r->cuerpo['included']['boardMemberships']), 'test_project_show_miembro: su membresía');
igual([], $r->cuerpo['included']['notificationServices'], 'test_project_show_miembro: sin notificationServices');

$r = fx_llamar('GET', '/api/projects/10', 5);
igual(404, $r->status, 'test_project_show_ajeno_404: status');
igual('Project not found', $r->cuerpo['message'] ?? null, 'test_project_show_ajeno_404: mensaje');
$r = fx_llamar('GET', '/api/projects/11', 1);
igual(404, $r->status, 'test_project_show_admin_privado_404: el admin no ve un proyecto con dueño');
$r = fx_llamar('GET', '/api/projects/10', 1);
igual(200, $r->status, 'test_project_show_admin_compartido: 200');
$r = fx_llamar('GET', '/api/projects/999', 1);
igual(404, $r->status, 'test_project_show_inexistente: 404');
$r = fx_llamar('GET', '/api/projects/10', null);
igual(401, $r->status, 'test_project_show_sin_login: 401');

// ---- PATCH: favoritos por usuario ----
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['isFavorite' => true]);
igual(200, $r->status, 'test_favorito_por_usuario: PATCH 200');
igual(1, $cuenta('project_favorite', 'project_id = 10 AND user_id = 2'), 'test_favorito_por_usuario: escribe project_favorite');
$r = fx_llamar('GET', '/api/projects/10', 2);
igual(true, $r->cuerpo['item']['isFavorite'] ?? null, 'test_favorito_por_usuario: isFavorite true para mí');
$r = fx_llamar('GET', '/api/projects/10', 3);
igual(false, $r->cuerpo['item']['isFavorite'] ?? null, 'test_favorito_por_usuario: false para otro manager');
$r = fx_llamar('PATCH', '/api/projects/10', 4, ['isFavorite' => true]);
igual(200, $r->status, 'test_favorito_miembro: cualquiera que lo vea puede marcarlo');
$r = fx_llamar('PATCH', '/api/projects/10', 5, ['isFavorite' => true]);
igual(404, $r->status, 'test_favorito_ajeno_404: quien no lo ve no lo marca');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['isFavorite' => false]);
igual(0, $cuenta('project_favorite', 'project_id = 10 AND user_id = 2'), 'test_favorito_por_usuario: lo desmarca');
ok(in_array('projectUpdate', q('SELECT evento FROM cambio WHERE user_id = 2')->fetchAll(PDO::FETCH_COLUMN), true),
    'test_favorito_por_usuario: avisa sólo a quien lo marcó');

// ---- PATCH: permisos ----
$r = fx_llamar('PATCH', '/api/projects/10', 4, ['name' => 'X']);
igual(403, $r->status, 'test_project_patch_miembro_403: status');
igual('Not enough rights', $r->cuerpo['message'] ?? null, 'test_project_patch_miembro_403: mensaje');
$r = fx_llamar('PATCH', '/api/projects/10', 1, ['name' => 'X']);
igual(403, $r->status, 'test_project_patch_admin_no_manager_nombre_403: el admin sin ser manager no cambia el nombre');
$r = fx_llamar('PATCH', '/api/projects/10', 1, ['isHidden' => true]);
igual(200, $r->status, 'test_project_patch_admin_oculta: el admin oculta un proyecto compartido');
$r = fx_llamar('PATCH', '/api/projects/11', 2, ['ownerProjectManagerId' => '100']);
igual(403, $r->status, 'test_project_patch_dueno_403: un manager no cambia el dueño de un privado');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['name' => '']);
igual(400, $r->status, 'test_project_patch_nombre_vacio_400');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['backgroundType' => 'foto']);
igual(400, $r->status, 'test_project_patch_tipo_invalido_400');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['backgroundGradient' => 'no-existe']);
igual(400, $r->status, 'test_project_patch_gradiente_invalido_400');

// ---- PATCH: quien no ve el proyecto recibe 404 con cualquier cuerpo; sin cambios no se escribe ni se avisa ----
$antes = q1('SELECT * FROM project WHERE id = 10');
$cambiosAntes = $cuenta('cambio');
$enviosAntes = $cuenta('webhook_envio');
foreach ([[], ['name' => 'Robado'], ['isHidden' => true]] as $cuerpo) {
    $r = fx_llamar('PATCH', '/api/projects/10', 5, $cuerpo);
    igual([404, 'Project not found'], [$r->status, $r->cuerpo['message'] ?? null], 'test_project_patch_ajeno_404: ' . json_encode($cuerpo));
    ok(!isset($r->cuerpo['item']), 'test_project_patch_ajeno_404: no devuelve el proyecto ' . json_encode($cuerpo));
}
$r = fx_llamar('PATCH', '/api/projects/11', 1, []);
igual(404, $r->status, 'test_project_patch_ajeno_404: el admin no toca un proyecto privado ajeno');
igual($antes, q1('SELECT * FROM project WHERE id = 10'), 'test_project_patch_ajeno_404: el proyecto no cambió');
$r = fx_llamar('PATCH', '/api/projects/10', 2, []);
igual([200, '10'], [$r->status, $r->cuerpo['item']['id'] ?? null], 'test_project_patch_sin_cambios: el manager recibe el item');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['name' => $antes['name'], 'backgroundType' => $antes['background_type']]);
igual(200, $r->status, 'test_project_patch_sin_cambios: mismos valores 200');
igual($antes, q1('SELECT * FROM project WHERE id = 10'), 'test_project_patch_sin_cambios: no escribe (updated_at igual)');
igual([$cambiosAntes, $enviosAntes], [$cuenta('cambio'), $cuenta('webhook_envio')], 'test_project_patch_sin_cambios: ni projectUpdate ni webhook');

// ---- PATCH: nombre y fondos ----
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['name' => 'Nuevo', 'description' => 'Desc']);
igual(200, $r->status, 'test_project_patch_nombre: 200');
igual(['Nuevo', 'Desc'], [$r->cuerpo['item']['name'] ?? null, $r->cuerpo['item']['description'] ?? null], 'test_project_patch_nombre: item');
ok(!array_key_exists('isFavorite', $r->cuerpo['item']), 'test_project_patch_nombre: el item no lleva isFavorite');

$r = fx_llamar('PATCH', '/api/projects/10', 2, ['backgroundType' => 'gradient']);
igual(422, $r->status, 'test_fondo_gradiente_sin_valor_422: status');
igual('Background gradient must be present', $r->cuerpo['message'] ?? null, 'test_fondo_gradiente_sin_valor_422: mensaje');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['backgroundType' => 'image']);
igual(422, $r->status, 'test_fondo_imagen_sin_valor_422: status');
igual('Background image must be present', $r->cuerpo['message'] ?? null, 'test_fondo_imagen_sin_valor_422: mensaje');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['backgroundType' => 'gradient', 'backgroundGradient' => 'ocean-dive']);
igual(200, $r->status, 'test_fondo_gradiente: 200');
igual(['gradient', 'ocean-dive'], [$r->cuerpo['item']['backgroundType'] ?? null, $r->cuerpo['item']['backgroundGradient'] ?? null], 'test_fondo_gradiente: item');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['backgroundImageId' => '999']);
igual(404, $r->status, 'test_fondo_imagen_ajena_404: status');
igual('Background image not found', $r->cuerpo['message'] ?? null, 'test_fondo_imagen_ajena_404: mensaje');
$r = fx_llamar('PATCH', '/api/projects/10', 2, ['backgroundType' => null]);
igual([null, null, null], [$campo($r->cuerpo['item'], 'backgroundType'), $campo($r->cuerpo['item'], 'backgroundGradient'), $campo($r->cuerpo['item'], 'backgroundImageId')],
    'test_fondo_null: limpia tipo, degradado e imagen');

// ---- PATCH: dueño ----
$r = fx_llamar('PATCH', '/api/projects/10', 1, ['ownerProjectManagerId' => '100']);
igual(422, $r->status, 'test_dueno_con_otro_manager_422: status');
igual('Owner project manager must be last manager', $r->cuerpo['message'] ?? null, 'test_dueno_con_otro_manager_422: mensaje');
$r = fx_llamar('PATCH', '/api/projects/10', 1, ['ownerProjectManagerId' => '110']);
igual(404, $r->status, 'test_dueno_de_otro_proyecto_404: status');
igual('Owner project manager not found', $r->cuerpo['message'] ?? null, 'test_dueno_de_otro_proyecto_404: mensaje');

// ---- DELETE /api/project-managers/:id ----
$r = fx_llamar('DELETE', '/api/project-managers/110', 2);
igual(403, $r->status, 'test_manager_proyecto_privado_403: un proyecto con dueño no admite borrar managers');
$r = fx_llamar('DELETE', '/api/project-managers/100', 5);
igual(404, $r->status, 'test_manager_borrar_ajeno_404: status');
igual('Project manager not found', $r->cuerpo['message'] ?? null, 'test_manager_borrar_ajeno_404: mensaje');
$r = fx_llamar('DELETE', '/api/project-managers/101', 2);
igual(200, $r->status, 'test_manager_borrar: 200');
igual('101', $r->cuerpo['item']['id'] ?? null, 'test_manager_borrar: item');
igual(0, $cuenta('project_manager', 'id = 101'), 'test_manager_borrar: borra la fila');
$ev = array_map('strval', q('SELECT user_id FROM cambio WHERE evento = ?', ['projectManagerDelete'])->fetchAll(PDO::FETCH_COLUMN));
ok(in_array('3', $ev, true), 'test_manager_borrar: el manager que se va también recibe projectManagerDelete');
$r = fx_llamar('DELETE', '/api/project-managers/100', 2);
igual(422, $r->status, 'test_ultimo_manager_422: status');
igual('Must not be last', $r->cuerpo['message'] ?? null, 'test_ultimo_manager_422: mensaje');
igual(1, $cuenta('project_manager', 'id = 100'), 'test_ultimo_manager_422: no lo borra');

// Ahora que queda un solo manager, el admin puede hacerlo dueño.
$r = fx_llamar('PATCH', '/api/projects/10', 1, ['ownerProjectManagerId' => '100']);
igual(200, $r->status, 'test_dueno_ultimo_manager: 200');
igual('100', $r->cuerpo['item']['ownerProjectManagerId'] ?? null, 'test_dueno_ultimo_manager: item.ownerProjectManagerId');
$r = fx_llamar('PATCH', '/api/projects/10', 1, ['ownerProjectManagerId' => '100']);
igual(404, $r->status, 'test_dueno_admin_ya_sin_acceso: tras ser privado el admin ya no lo ve (404)');

// ---- Imágenes de fondo ----
$r = fx_llamar('POST', '/api/projects/10/background-images', 4, null, pr_subida("$IMG/chico.png", 'f.png'));
igual(404, $r->status, 'test_fondo_subida_no_manager_404: status');
$r = fx_llamar('POST', '/api/projects/10/background-images', 2, null, pr_subida("$IMG/falso.png", 'falso.png'));
igual(422, $r->status, 'test_fondo_no_imagen_422: status');
igual('File is not image', $r->cuerpo['message'] ?? null, 'test_fondo_no_imagen_422: mensaje');
igual(0, $cuenta('uploaded_file'), 'test_fondo_no_imagen_422: no deja uploaded_file');
$r = fx_llamar('POST', '/api/projects/10/background-images', 2);
igual('No file was uploaded', $r->cuerpo['message'] ?? null, 'test_fondo_sin_archivo_422');

$r = fx_llamar('POST', '/api/projects/10/background-images', 2, null, pr_subida("$IMG/chico.png", 'f.png'));
igual(200, $r->status, 'test_fondo_subida: 200');
$fondo = $r->cuerpo['item'] ?? [];
ok(str_ends_with($fondo['url'] ?? '', '/original.png'), 'test_fondo_subida: url termina en /original.png');
ok(str_ends_with($fondo['thumbnailUrls']['outside360'] ?? '', '/outside-360.png'), 'test_fondo_subida: miniatura outside360');
ok(!array_key_exists('uploadedFileId', $fondo) && !array_key_exists('extension', $fondo), 'test_fondo_subida: sin datos internos');
$fila = q1('SELECT * FROM background_image WHERE id = ?', [$fondo['id']]);
$dir = dir_uploaded_file('backgroundImage', $fila['uploaded_file_id']);
ok(is_file("$dir/original.png") && is_file("$dir/outside-360.png"), 'test_fondo_subida: original y outside-360 existen en datos_dir');
$p = q1('SELECT * FROM project WHERE id = 10');
igual(['image', (string)$fondo['id']], [$p['background_type'], (string)$p['background_image_id']], 'test_fondo_subida: pasa a ser el fondo del proyecto');
igual(1, $cuenta('uploaded_file', 'id = ?', [$fila['uploaded_file_id']]), 'test_fondo_subida: fila de uploaded_file');
$evs = q('SELECT evento FROM cambio WHERE project_id = 10 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('backgroundImageCreate', $evs, true), 'test_fondo_eventos: backgroundImageCreate');

$r = fx_llamar('GET', '/api/projects/10', 2);
igual([(string)$fondo['id']], array_column($r->cuerpo['included']['backgroundImages'], 'id'), 'test_project_show_fondo: included.backgroundImages');

$r = fx_llamar('DELETE', '/api/background-images/' . $fondo['id'], 4);
igual(404, $r->status, 'test_fondo_borrar_no_manager_404: status');
igual('Background image not found', $r->cuerpo['message'] ?? null, 'test_fondo_borrar_no_manager_404: mensaje');
$r = fx_llamar('DELETE', '/api/background-images/' . $fondo['id'], 2);
igual(200, $r->status, 'test_borrar_fondo_en_uso: 200');
$r = fx_llamar('GET', '/api/projects/10', 2);
igual([null, null], [$campo($r->cuerpo['item'], 'backgroundType'), $campo($r->cuerpo['item'], 'backgroundImageId')], 'test_borrar_fondo_en_uso: el proyecto queda con backgroundType=null');
igual(0, $cuenta('background_image'), 'test_borrar_fondo_en_uso: borra la fila');
igual(0, $cuenta('uploaded_file'), 'test_borrar_fondo_en_uso: suelta el uploaded_file');
ok(!is_dir($dir), 'test_borrar_fondo_en_uso: borra la carpeta');
$evs = q('SELECT evento FROM cambio WHERE project_id = 10 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('backgroundImageDelete', $evs, true), 'test_fondo_eventos: backgroundImageDelete');

// POST /api/x/projects/:projectId/background-images (Plan 3): guarda igual, pero no cambia el fondo del proyecto.
q("UPDATE project SET background_type = 'gradient', background_gradient = 'ocean-dive' WHERE id = 10");
$desde = (int)qv('SELECT COALESCE(MAX(id), 0) FROM cambio');
$r = fx_llamar('POST', '/api/x/projects/10/background-images', 4, null, pr_subida("$IMG/chico.png", 'f.png'));
igual(404, $r->status, 'test_x_fondo_no_manager_404');
$r = fx_llamar('POST', '/api/x/projects/10/background-images', 2, null, pr_subida("$IMG/falso.png", 'falso.png'));
igual(422, $r->status, 'test_x_fondo_no_imagen_422');
$r = fx_llamar('POST', '/api/x/projects/10/background-images', 2, null, pr_subida("$IMG/chico.png", 'f.png'));
igual(200, $r->status, 'test_x_fondo_subida: 200');
$xf = $r->cuerpo['item'] ?? [];
ok(str_ends_with($xf['url'] ?? '', '/original.png') && isset($xf['thumbnailUrls']['outside360']), 'test_x_fondo_subida: misma forma que la de Planka');
$xfila = q1('SELECT * FROM background_image WHERE id = ?', [$xf['id'] ?? 0]);
ok($xfila !== null && is_file(dir_uploaded_file('backgroundImage', $xfila['uploaded_file_id']) . '/outside-360.png'), 'test_x_fondo_subida: guarda la imagen y la miniatura');
$p = q1('SELECT * FROM project WHERE id = 10');
igual(['gradient', 'ocean-dive', null], [$p['background_type'], $p['background_gradient'], $p['background_image_id']],
    'test_x_fondo_subida: el fondo del proyecto no cambia');
$evs = q('SELECT evento FROM cambio WHERE id > ? ORDER BY id', [$desde])->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('backgroundImageCreate', $evs, true), 'test_x_fondo_eventos: backgroundImageCreate');
ok(!in_array('projectUpdate', $evs, true), 'test_x_fondo_eventos: sin projectUpdate');
fx_llamar('DELETE', '/api/background-images/' . $xf['id'], 2);
q('UPDATE project SET background_type = NULL, background_gradient = NULL WHERE id = 10');

// Un fondo que no está en uso no toca el del proyecto; borrar el proyecto suelta sus fondos.
$r = fx_llamar('POST', '/api/projects/11/background-images', 2, null, pr_subida("$IMG/foto.jpg", 'a.jpg'));
igual('/original.jpg', substr($r->cuerpo['item']['url'] ?? '', -13), 'test_fondo_jpg: original.jpg');
$f1 = q1('SELECT * FROM background_image WHERE project_id = 11');
$dir2 = dir_uploaded_file('backgroundImage', $f1['uploaded_file_id']);
$r = fx_llamar('POST', '/api/projects/11/background-images', 2, null, pr_subida("$IMG/chico.png", 'b.png'));
$f2 = q1('SELECT * FROM background_image WHERE project_id = 11 AND id <> ?', [$f1['id']]);
$r = fx_llamar('DELETE', '/api/background-images/' . $f1['id'], 2);
$p = q1('SELECT * FROM project WHERE id = 11');
igual(['image', (string)$f2['id']], [$p['background_type'], (string)$p['background_image_id']], 'test_borrar_fondo_sin_uso: no toca el fondo vigente');
$dir3 = dir_uploaded_file('backgroundImage', $f2['uploaded_file_id']);
ok(is_dir($dir3) && !is_dir($dir2), 'test_borrar_fondo_sin_uso: sólo borra su carpeta');
$r = fx_llamar('DELETE', '/api/projects/11', 2);
igual(200, $r->status, 'test_borrar_proyecto_suelta_fondos: 200');
igual(0, $cuenta('uploaded_file'), 'test_borrar_proyecto_suelta_fondos: sin uploaded_file');
ok(!is_dir($dir3), 'test_borrar_proyecto_suelta_fondos: sin carpeta');

pr_borrar_dir($DATOS);
