<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

// ============================================================
//  Búsqueda global: GET /api/search?q=&limit=
// ============================================================

/** Base: usuario 1 editor del board 1 (proyecto 1); usuario 2 sin acceso al board 1; board 2 (proyecto 2) es de usuario 2. */
function bu_base(): void {
    foreach (['notification', 'action', 'card_subscription', 'board_subscription', 'card_membership', 'card', 'list',
              'board_membership', 'board', 'project_manager', 'project', 'user_account', 'cambio'] as $t) {
        q("DELETE FROM `$t`");
    }
    fx_usuario(1); fx_usuario(2); fx_usuario(3, 'admin');
    fx_proyecto(1); fx_proyecto(2, 'Ajeno', 1);
    fx_manager(1, 2, 2);
    fx_board(1, 1, 'Flota'); fx_board(2, 2, 'Flota secreta', 65536);
    fx_membresia(1, 1, 1, 1);
    fx_lista(10, 1, 'active'); fx_lista(11, 1, 'archive'); fx_lista(12, 1, 'trash'); fx_lista(20, 2, 'active');
}

function bu_get(string $q, int $usuario): array {
    $r = fx_llamar('GET', '/api/search?' . $q, $usuario);
    return [$r->status, json_decode(json_encode($r->cuerpo), true)];
}

function bu_nombres(array $c): array { return array_column($c['items']['cards'] ?? [], 'name'); }

// --- test_busca_por_nombre ---
bu_base();
fx_card(1, 1, 10, 'Reparar camión'); fx_card(2, 1, 10, 'Otra cosa');
[$st, $c] = bu_get('q=repar', 1);
igual(200, $st, 'test_busca_por_nombre: 200');
igual(['Reparar camión'], bu_nombres($c), 'test_busca_por_nombre: encuentra por nombre');
igual(['10'], array_column($c['included']['lists'], 'id'), 'test_busca_por_nombre: included.lists');
igual(['1'], array_column($c['included']['boards'], 'id'), 'test_busca_por_nombre: included.boards');
igual(['1'], array_column($c['included']['projects'], 'id'), 'test_busca_por_nombre: included.projects');
igual('1', $c['items']['cards'][0]['id'], 'test_busca_por_nombre: id como texto');

// --- test_busca_en_descripcion ---
bu_base();
fx_card(1, 1, 10, 'Sin match'); q('UPDATE card SET description = ? WHERE id = 1', ['Llamar al proveedor']);
[, $c] = bu_get('q=proveedor', 1);
igual(['Sin match'], bu_nombres($c), 'test_busca_en_descripcion: encuentra por descripción');

// --- test_busca_sin_acento ---
bu_base();
fx_card(1, 1, 10, 'Camión nuevo');
[, $c] = bu_get('q=camion', 1);
igual(['Camión nuevo'], bu_nombres($c), 'test_busca_sin_acento: camion encuentra Camión');
[, $c] = bu_get('q=CAMIÓN', 1);
igual(['Camión nuevo'], bu_nombres($c), 'test_busca_sin_acento: sin distinguir mayúsculas');

// --- listas: archive sí, trash no; orden por más nueva ---
bu_base();
fx_card(1, 1, 10, 'zeta vieja'); fx_card(2, 1, 11, 'zeta archivada'); fx_card(3, 1, 12, 'zeta basura'); fx_card(4, 1, 10, 'zeta nueva');
q("UPDATE card SET updated_at = '2026-03-01 10:00:00.000' WHERE id = 4");
q("UPDATE card SET updated_at = '2026-02-01 10:00:00.000' WHERE id = 2");
[, $c] = bu_get('q=zeta', 1);
igual(['zeta nueva', 'zeta archivada', 'zeta vieja'], bu_nombres($c), 'test_busca_listas: archive incluido, trash no, más nueva primero');
[, $c] = bu_get('q=zeta&limit=2', 1);
igual(2, count($c['items']['cards']), 'test_busca_listas: limit');
[$st] = bu_get('q=zeta&limit=51', 1);
igual(400, $st, 'test_busca_listas: limit > 50 es 400');

// --- test_no_ve_ajenas ---
bu_base();
fx_card(1, 1, 10, 'secreto propio'); fx_card(2, 2, 20, 'secreto ajeno');
[, $c] = bu_get('q=secreto', 1);
igual(['secreto propio'], bu_nombres($c), 'test_no_ve_ajenas: no aparece la tarjeta del board sin acceso');
[, $b] = bu_get('q=flota', 1);
igual(['Flota'], array_column($b['items']['boards'], 'name'), 'test_no_ve_ajenas: ni el board ajeno');
igual(['1'], array_column($c['included']['projects'], 'id'), 'test_no_ve_ajenas: ni el proyecto ajeno');
[, $c] = bu_get('q=secreto', 2);
igual(['secreto ajeno'], bu_nombres($c), 'test_no_ve_ajenas: el manager del proyecto 2 ve la suya y no la del board 1');
[, $c] = bu_get('q=secreto', 3);
igual(['secreto propio'], bu_nombres($c), 'test_no_ve_ajenas: el admin ve el proyecto compartido, no el privado ajeno');

// --- test_busca_boards ---
bu_base();
fx_card(1, 1, 10, 'nada');
[, $c] = bu_get('q=flota', 1);
igual(['Flota'], array_column($c['items']['boards'], 'name'), 'test_busca_boards: encuentra por nombre de board');
igual([], $c['items']['cards'], 'test_busca_boards: sin tarjetas');
igual(['1'], array_column($c['included']['projects'], 'id'), 'test_busca_boards: included.projects del board hallado');

// --- test_comodines_escapados ---
bu_base();
fx_card(1, 1, 10, 'Meta 1000'); fx_card(2, 1, 10, 'Meta 100% lista'); fx_card(3, 1, 10, 'a_b'); fx_card(4, 1, 10, 'axb'); fx_card(5, 1, 10, 'c!d');
[, $c] = bu_get('q=' . rawurlencode('100%'), 1);
igual(['Meta 100% lista'], bu_nombres($c), 'test_comodines_escapados: 100% no matchea 1000');
[, $c] = bu_get('q=' . rawurlencode('a_b'), 1);
igual(['a_b'], bu_nombres($c), 'test_comodines_escapados: _ literal');
[, $c] = bu_get('q=' . rawurlencode('c!d'), 1);
igual(['c!d'], bu_nombres($c), 'test_comodines_escapados: ! literal');
fx_card(6, 1, 10, 'x\y'); fx_card(7, 1, 10, 'xy');
[, $c] = bu_get('q=' . rawurlencode('x\y'), 1);
igual(['x\y'], bu_nombres($c), 'test_comodines_escapados: \ literal');

// --- test_q_corta_400 ---
bu_base();
[$st, $c] = bu_get('q=a', 1);
igual(400, $st, 'test_q_corta_400: una letra es 400');
igual('E_MISSING_OR_INVALID_PARAMS', $c['code'] ?? null, 'test_q_corta_400: código');
[$st] = bu_get('', 1);
igual(400, $st, 'test_q_corta_400: sin q es 400');
[$st] = bu_get('q=' . str_repeat('a', 129), 1);
igual(400, $st, 'test_q_corta_400: más de 128 es 400');
[$st] = bu_get('q=' . str_repeat('a', 128), 1);
igual(200, $st, 'test_q_corta_400: 128 es válido');
$r = fx_llamar('GET', '/api/search?q=hola', null);
igual(401, $r->status, 'test_q_corta_400: sin credenciales 401');
