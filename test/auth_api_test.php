<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/auth_api.php';

$pdo = test_db();
db_usar($pdo);

/** Inserta un usuario de prueba con la clave dada (se guarda su sha256). */
function auth_usuario(int $id, string $clave, int $desactivado = 0): void {
    q("INSERT INTO user_account (id,email,role,name,subscribe_to_own_cards,subscribe_to_card_when_commenting,
        turn_off_recent_card_highlighting,enable_favorites_by_default,default_editor_mode,default_home_view,
        default_projects_order,is_sso_user,is_deactivated,api_key_hash)
        VALUES (?,?,?,?,0,0,0,0,'wysiwyg','groupedProjects','byDefault',0,?,?)",
        [$id, "u$id@x.com", 'admin', "U$id", $desactivado, hash('sha256', $clave)]);
}
/** Corre usuario_api() con headers/IP simulados; devuelve la fila o la RespuestaApi. */
function auth_llamar(array $srv): array|RespuestaApi {
    $_SERVER = array_merge(['REMOTE_ADDR' => '9.9.9.9', 'REQUEST_URI' => '/api/projects'], $srv);
    try { return usuario_api(); } catch (RespuestaApi $r) { return $r; }
}

auth_usuario(1, 'ithos_prueba');
auth_usuario(2, 'ithos_baja', 1);

// test_key_valida
$r = auth_llamar(['HTTP_X_API_KEY' => 'ithos_prueba']);
igual(1, is_array($r) ? (int)$r['id'] : null, 'auth: X-API-Key válida devuelve el usuario');

// test_registra_uso
igual(1, (int)qv('SELECT COUNT(*) FROM api_uso WHERE user_id = 1'), 'auth: llamada válida registra una fila en api_uso');
igual('/api/projects', qv('SELECT ruta FROM api_uso WHERE user_id = 1'), 'auth: api_uso guarda la ruta');
auth_llamar(['HTTP_X_API_KEY' => 'ithos_prueba']);
igual(2, (int)qv('SELECT COUNT(*) FROM api_uso WHERE user_id = 1'), 'auth: cada llamada válida suma una fila');

// test_key_desactivado
$r = auth_llamar(['HTTP_X_API_KEY' => 'ithos_baja']);
igual(401, $r instanceof RespuestaApi ? $r->status : null, 'auth: usuario desactivado da 401');

// 401 idéntico a Planka (sin credenciales y con clave mala)
$a = contrato('15a'); $b = contrato('15b');
$sin = auth_llamar([]);
igual(401, $sin instanceof RespuestaApi ? $sin->status : null, 'auth: sin credenciales da 401');
if ($a) { igual($a['response'], $sin instanceof RespuestaApi ? $sin->cuerpo : null, 'auth: 401 sin clave calza con Planka'); }
$mala = auth_llamar(['HTTP_X_API_KEY' => 'nope']);
if ($b) { igual($b['response'], $mala instanceof RespuestaApi ? $mala->cuerpo : null, 'auth: 401 clave mala calza con Planka'); }

// Sin credenciales NO cuenta para el límite
igual(2, (int)qv('SELECT COUNT(*) FROM api_falla'), 'auth: cuentan la clave desactivada y la mala, no la ausente');

// Bearer
q("INSERT INTO session (id,user_id,access_token,remote_address,created_at) VALUES (1,1,?,'1.1.1.1',NOW())", [hash('sha256', 'tok123')]);
$r = auth_llamar(['HTTP_AUTHORIZATION' => 'Bearer tok123']);
igual(1, is_array($r) ? (int)$r['id'] : null, 'auth: Bearer válido autentica');
q("UPDATE session SET deleted_at = NOW() WHERE id = 1");
$r = auth_llamar(['HTTP_AUTHORIZATION' => 'Bearer tok123']);
igual(401, $r instanceof RespuestaApi ? $r->status : null, 'auth: Bearer de sesión borrada da 401');
// Bearer vía REDIRECT_ (FastCGI)
q("UPDATE session SET deleted_at = NULL WHERE id = 1");
$r = auth_llamar(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer tok123']);
igual(1, is_array($r) ? (int)$r['id'] : null, 'auth: Bearer por REDIRECT_HTTP_AUTHORIZATION');
// Usuario desactivado con Bearer
q("UPDATE user_account SET is_deactivated = 1 WHERE id = 1");
$r = auth_llamar(['HTTP_AUTHORIZATION' => 'Bearer tok123']);
igual(401, $r instanceof RespuestaApi ? $r->status : null, 'auth: Bearer de usuario desactivado da 401');
q("UPDATE user_account SET is_deactivated = 0 WHERE id = 1");

// test_limite_intentos
q('DELETE FROM api_falla');
for ($i = 0; $i < 20; $i++) { auth_llamar(['REMOTE_ADDR' => '1.2.3.4', 'HTTP_X_API_KEY' => "mala$i"]); }
$r = auth_llamar(['REMOTE_ADDR' => '1.2.3.4', 'HTTP_X_API_KEY' => 'otra']);
igual(429, $r instanceof RespuestaApi ? $r->status : null, 'auth: la falla 21 desde la misma IP da 429');
igual(['code' => 'E_TOO_MANY_REQUESTS', 'message' => 'Too many requests'], $r instanceof RespuestaApi ? $r->cuerpo : null, 'auth: cuerpo del 429');
$r = auth_llamar(['REMOTE_ADDR' => '1.2.3.4', 'HTTP_X_API_KEY' => 'ithos_prueba']);
igual(429, $r instanceof RespuestaApi ? $r->status : null, 'auth: IP bloqueada no entra ni con clave buena');
$r = auth_llamar(['REMOTE_ADDR' => '5.6.7.8', 'HTTP_X_API_KEY' => 'ithos_prueba']);
ok(is_array($r), 'auth: la clave buena desde otra IP sigue andando');
ok(bloqueada('1.2.3.4') && !bloqueada('5.6.7.8'), 'auth: bloqueada() por IP');

// Ventana de 10 minutos y purga
q("UPDATE api_falla SET ts = UTC_TIMESTAMP(3) - INTERVAL 11 MINUTE WHERE ip = '1.2.3.4'");
ok(!bloqueada('1.2.3.4'), 'auth: fallas de hace más de 10 min no cuentan');
registrar_falla('7.7.7.7');
igual(0, (int)qv("SELECT COUNT(*) FROM api_falla WHERE ip = '1.2.3.4'"), 'auth: registrar_falla purga las viejas');
igual(1, (int)qv("SELECT COUNT(*) FROM api_falla WHERE ip = '7.7.7.7'"), 'auth: registrar_falla guarda la nueva');
db_usar(null);
