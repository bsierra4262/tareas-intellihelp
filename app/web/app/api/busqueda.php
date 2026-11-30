<?php
declare(strict_types=1);

// ============================================================
//  Búsqueda global (ruta propia, Planka no la tiene): GET /api/search?q=&limit=
//  Tarjetas de listas finitas (archive incluido, sin la papelera) y boards, sólo de los boards que veo.
//  Los filtros del tablero se resuelven en el cliente con GET /api/boards/:id.
// ============================================================

require_once __DIR__ . '/tarjetas.php';

const BUSQUEDA_LIMITE_DEFECTO = 20;

/**
 * SQL (y parámetros) que deja pasar sólo los boards que $u ve, con la misma regla que puede_ver_board():
 * admin en proyecto compartido, manager del proyecto o miembro del board. $b = alias de board, $p = alias de project.
 */
function sql_boards_visibles(array $u, string $b = 'b', string $p = 'p'): array {
    $uid = (string)$u['id'];
    $sql = "(EXISTS (SELECT 1 FROM project_manager pm WHERE pm.project_id = $b.project_id AND pm.user_id = ?)
          OR EXISTS (SELECT 1 FROM board_membership bm WHERE bm.board_id = $b.id AND bm.user_id = ?)";
    $params = [$uid, $uid];
    if (es_admin($u)) { $sql .= " OR $p.owner_project_manager_id IS NULL"; }
    return [$sql . ')', $params];
}

/** GET /api/search */
function api_busqueda(array $params): never {
    $u = usuario_api();
    $in = leer_entrada($_GET, [
        'q' => ['max' => 128, 'requerido' => true, 'custom' => fn($v) => mb_strlen(trim($v)) >= 2],
        'limit' => ['tipo' => 'number', 'min' => 1, 'custom' => fn($v) => $v <= 50 && (int)$v == $v],
    ]);
    $q = trim($in['q']);
    $limite = (int)($in['limit'] ?? BUSQUEDA_LIMITE_DEFECTO);
    $patron = '%' . escapar_like($q) . '%';
    [$visible, $pv] = sql_boards_visibles($u);

    $tarjetas = q("SELECT card.* FROM card
            JOIN list l ON l.id = card.list_id
            JOIN board b ON b.id = card.board_id
            JOIN project p ON p.id = b.project_id
        WHERE l.type IN ('active', 'closed', 'archive') AND $visible
          AND (card.name LIKE ? ESCAPE '!' OR card.description LIKE ? ESCAPE '!')
        ORDER BY COALESCE(card.updated_at, card.created_at) DESC, card.id DESC LIMIT $limite",
        [...$pv, $patron, $patron])->fetchAll();

    $boards = q("SELECT b.* FROM board b JOIN project p ON p.id = b.project_id
        WHERE $visible AND b.name LIKE ? ESCAPE '!' ORDER BY b.name, b.id LIMIT $limite",
        [...$pv, $patron])->fetchAll();

    $listas = filas_en('list', 'id', unicos(array_map('strval', array_column($tarjetas, 'list_id'))));
    $boardsIncl = filas_en('board', 'id', unicos(array_map('strval', [...array_column($tarjetas, 'board_id'), ...array_column($boards, 'id')])));
    $proyectos = filas_en('project', 'id', unicos(array_map('strval', array_column($boardsIncl, 'project_id'))));

    $suscriptas = tarjetas_suscriptas((string)$u['id'], array_map('strval', array_column($tarjetas, 'id')));
    json(200, [
        'items' => [
            'cards' => array_map(fn($c) => presentar_tarjeta_suscripta($c, $suscriptas), $tarjetas),
            'boards' => presentar_filas('board', $boards),
        ],
        'included' => [
            'lists' => presentar_filas('list', $listas),
            'boards' => presentar_filas('board', $boardsIncl),
            'projects' => presentar_filas('project', $proyectos),
        ],
    ]);
}
