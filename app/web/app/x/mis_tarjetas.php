<?php
declare(strict_types=1);

require_once __DIR__ . '/comun.php';
require_once __DIR__ . '/tarjetas.php';

// ============================================================
//  Mis tarjetas: las tarjetas donde el usuario es miembro, fuera de archive/trash y de listas archivadas por la
//  interfaz (x_lista: no se ven en el tablero), de tableros que ve.
// ============================================================

/** GET /api/x/me/cards — {items: card[], included: {boards, lists, projects, xCards}} */
function api_x_mis_tarjetas(array $params): never {
    $u = usuario_api();
    $filas = q("SELECT c.* FROM card c
                JOIN card_membership cm ON cm.card_id = c.id AND cm.user_id = ?
                JOIN list l ON l.id = c.list_id
                WHERE l.type IN ('active', 'closed')
                  AND NOT EXISTS (SELECT 1 FROM x_lista xl WHERE xl.list_id = l.id)
                ORDER BY c.board_id, c.position IS NULL, c.position, c.id", [$u['id']])->fetchAll();
    $veo = [];
    $cards = array_values(array_filter($filas, function ($c) use ($u, &$veo) {
        $b = (string)$c['board_id'];
        return $veo[$b] ??= puede_ver_board($u, $b);
    }));
    $cardIds = array_map(fn($c) => (string)$c['id'], $cards);
    $suscritas = array_flip(array_map('strval', $cardIds === [] ? [] : q('SELECT card_id FROM card_subscription WHERE user_id = ? AND card_id IN ('
        . marcas(count($cardIds)) . ')', [$u['id'], ...$cardIds])->fetchAll(PDO::FETCH_COLUMN)));
    $boards = filas_en('board', 'id', unicos(array_column($cards, 'board_id')), 'position, id');

    json(200, [
        'items' => array_map(function ($c) use ($suscritas) {
            $x = presentar('card', $c);
            $x['isSubscribed'] = isset($suscritas[(string)$c['id']]);
            return $x;
        }, $cards),
        'included' => [
            'boards' => presentar_filas('board', $boards),
            'lists' => presentar_filas('list', filas_en('list', 'id', unicos(array_column($cards, 'list_id')), 'position, id')),
            'projects' => presentar_filas('project', filas_en('project', 'id', unicos(array_column($boards, 'project_id')))),
            'xCards' => x_tarjetas_de($cardIds),
        ],
    ]);
}
