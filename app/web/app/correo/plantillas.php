<?php
declare(strict_types=1);

require_once __DIR__ . '/../respuesta.php';

// ============================================================
//  Textos y plantillas de los correos y avisos (notification_service): puro texto, sin base de datos.
//  Textos propios en es y en. Tipos: moveCard, commentCard, addMemberToCard, mentionInComment
//  (los de api/models/Notification.js de Planka) y createCard (solo servicios del board).
//  Todo dato del usuario pasa por h() en el HTML y por escapar_markdown() en el markdown.
// ============================================================

/** Idioma de los textos: es-ES y es-AR usan es, el resto en. */
function idioma_textos(?string $idioma): string {
    return in_array($idioma, ['es-ES', 'es-AR'], true) ? 'es' : 'en';
}

const TEXTOS_AVISO = [
    'es' => [
        'titulo.createCard' => 'Tarjeta creada',
        'titulo.moveCard' => 'Tarjeta movida',
        'titulo.commentCard' => 'Nuevo comentario',
        'titulo.addMemberToCard' => 'Te agregaron a una tarjeta',
        'titulo.mentionInComment' => 'Te mencionaron en un comentario',
        'createCard' => '%s creó %s en %s del tablero %s',
        'moveCard' => '%s movió %s de %s a %s del tablero %s',
        'commentCard' => '%s dejó un comentario nuevo en %s del tablero %s',
        'addMemberToCard' => '%s te agregó a %s del tablero %s',
        'mentionInComment' => '%s te mencionó en %s del tablero %s',
        'prueba.titulo' => 'Título de prueba',
        'prueba.text' => '¡Este es un mensaje de texto de prueba!',
        'prueba.markdown' => '¡Este es un mensaje *de prueba* en **markdown** con `código`!',
        'prueba.html' => '¡Este es un mensaje <i>de prueba</i> en <b>html</b> con <code>código</code>!',
        'lista.archive' => 'Archivo',
        'lista.trash' => 'Papelera',
    ],
    'en' => [
        'titulo.createCard' => 'Card Created',
        'titulo.moveCard' => 'Card Moved',
        'titulo.commentCard' => 'New Comment',
        'titulo.addMemberToCard' => 'You Were Added to Card',
        'titulo.mentionInComment' => 'You Were Mentioned in Comment',
        'createCard' => '%s created %s in %s on %s',
        'moveCard' => '%s moved %s from %s to %s on %s',
        'commentCard' => '%s left a new comment to %s on %s',
        'addMemberToCard' => '%s added you to %s on %s',
        'mentionInComment' => '%s mentioned you in %s on %s',
        'prueba.titulo' => 'Test Title',
        'prueba.text' => 'This is a test text message!',
        'prueba.markdown' => 'This is a *test* **markdown** `message`!',
        'prueba.html' => 'This is a <i>test</i> <b>html</b> <code>message</code>!',
        'lista.archive' => 'Archive',
        'lista.trash' => 'Trash',
    ],
];

/** Texto traducido con %s ya reemplazados por $args (en orden). */
function texto_aviso(string $clave, string $idioma, array $args = []): string {
    $plantilla = TEXTOS_AVISO[idioma_textos($idioma)][$clave] ?? TEXTOS_AVISO['en'][$clave] ?? $clave;
    return $args === [] ? $plantilla : vsprintf($plantilla, array_map('strval', $args));
}

/** Título del aviso o asunto del correo; null si el tipo no se notifica. */
function titulo_aviso(string $tipo, string $idioma): ?string {
    return isset(TEXTOS_AVISO['en']["titulo.$tipo"]) ? texto_aviso("titulo.$tipo", $idioma) : null;
}

/** Nombre de la lista: el suyo, o su tipo traducido (archive, trash) si no tiene (como lists/resolve-name.js). */
function nombre_lista(array $lista, string $idioma): string {
    $nombre = (string)($lista['name'] ?? '');
    if ($nombre !== '') { return $nombre; }
    $tipo = (string)($lista['type'] ?? '');
    $clave = "lista.$tipo";
    return isset(TEXTOS_AVISO['en'][$clave]) ? texto_aviso($clave, $idioma) : ucfirst($tipo);
}

/** Escapa los signos de markdown. */
function escapar_markdown(string $s): string {
    return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~])/', '\\\\$1', $s) ?? $s;
}

/** @[nombre](id) -> @nombre. */
function menciones_a_texto(string $s): string {
    return preg_replace('/@\[(.*?)\]\(.*?\)/', '@$1', $s) ?? $s;
}

/** Recorta a 30 caracteres con "..." (como _.truncate de Planka). */
function recortar_comentario(string $s): string {
    return mb_strlen($s) > 30 ? mb_substr($s, 0, 27) . '...' : $s;
}

/** Los datos (data) pueden venir ya decodificados o como JSON de la base. */
function datos_de(array $notif): array {
    $d = $notif['data'] ?? [];
    if (is_string($d)) { $d = json_decode($d, true); }
    return is_array($d) ? $d : [];
}

/** Dirección de la tarjeta o del board. */
function enlace_tarjeta(array $card): string { return rtrim((string)(config_app()['base_url'] ?? ''), '/') . '/cards/' . $card['id']; }
function enlace_board(array $board): string { return rtrim((string)(config_app()['base_url'] ?? ''), '/') . '/boards/' . $board['id']; }

/**
 * Textos de un aviso en los 3 formatos {text, markdown, html}, o null si el tipo no se notifica.
 * $notif: {type, data}. Sirve para notificaciones y también para acciones (createCard, moveCard).
 */
function cuerpos_aviso(array $notif, array $actor, array $card, array $board, string $idioma): ?array {
    $tipo = (string)($notif['type'] ?? '');
    if (titulo_aviso($tipo, $idioma) === null) { return null; }
    $d = datos_de($notif);
    $nombreActor = (string)$actor['name'];
    $nombreCard = (string)$card['name'];
    $nombreBoard = (string)$board['name'];
    $mdCard = '[' . escapar_markdown($nombreCard) . '](' . enlace_tarjeta($card) . ')';
    $htmlCard = '<a href="' . h(enlace_tarjeta($card)) . '">' . h($nombreCard) . '</a>';
    $t = fn(array $a) => texto_aviso($tipo, $idioma, $a);

    switch ($tipo) {
        case 'createCard':
            $lista = nombre_lista((array)($d['list'] ?? []), $idioma);
            return [
                'text' => $t([$nombreActor, $nombreCard, $lista, $nombreBoard]),
                'markdown' => $t([escapar_markdown($nombreActor), $mdCard, '**' . escapar_markdown($lista) . '**', escapar_markdown($nombreBoard)]),
                'html' => $t([h($nombreActor), $htmlCard, '<b>' . h($lista) . '</b>', h($nombreBoard)]),
            ];
        case 'moveCard':
            $de = nombre_lista((array)($d['fromList'] ?? []), $idioma);
            $a = nombre_lista((array)($d['toList'] ?? []), $idioma);
            return [
                'text' => $t([$nombreActor, $nombreCard, $de, $a, $nombreBoard]),
                'markdown' => $t([escapar_markdown($nombreActor), $mdCard, '**' . escapar_markdown($de) . '**', '**' . escapar_markdown($a) . '**', escapar_markdown($nombreBoard)]),
                'html' => $t([h($nombreActor), $htmlCard, '<b>' . h($de) . '</b>', '<b>' . h($a) . '</b>', h($nombreBoard)]),
            ];
        case 'addMemberToCard':
            return [
                'text' => $t([$nombreActor, $nombreCard, $nombreBoard]),
                'markdown' => $t([escapar_markdown($nombreActor), $mdCard, escapar_markdown($nombreBoard)]),
                'html' => $t([h($nombreActor), $htmlCard, h($nombreBoard)]),
            ];
        default:   // commentCard, mentionInComment
            $comentario = recortar_comentario(menciones_a_texto((string)($d['text'] ?? '')));
            return [
                'text' => $t([$nombreActor, $nombreCard, $nombreBoard]) . ":\n" . $comentario,
                'markdown' => $t([escapar_markdown($nombreActor), $mdCard, escapar_markdown($nombreBoard)]) . ":\n\n*" . escapar_markdown($comentario) . '*',
                'html' => $t([h($nombreActor), $htmlCard, h($nombreBoard)]) . ":\n\n<i>" . h($comentario) . '</i>',
            ];
    }
}

/** Aviso para los servicios (notification_service): {titulo, cuerpos: {text, markdown, html}}, o null si el tipo no se notifica. */
function aviso_notificacion(array $notif, array $actor, array $card, array $board, string $idioma): ?array {
    $cuerpos = cuerpos_aviso($notif, $actor, $card, $board, $idioma);
    return $cuerpos === null ? null : ['titulo' => (string)titulo_aviso((string)$notif['type'], $idioma), 'cuerpos' => $cuerpos];
}

/**
 * Correo de una notificación: {asunto, html, texto}. Los textos del usuario van escapados;
 * el comentario completo (sin recortar) como en Planka. Tipo que no se manda por correo: todo vacío.
 */
function correo_notificacion(array $notif, array $actor, array $card, array $board, string $idioma): array {
    $tipo = (string)($notif['type'] ?? '');
    $asunto = $tipo === 'createCard' ? null : titulo_aviso($tipo, $idioma);
    if ($asunto === null) { return ['asunto' => '', 'html' => '', 'texto' => '']; }
    $d = datos_de($notif);
    $nombreActor = (string)$actor['name'];
    $nombreCard = (string)$card['name'];
    $nombreBoard = (string)$board['name'];
    $linkCard = '<a href="' . h(enlace_tarjeta($card)) . '">' . h($nombreCard) . '</a>';
    $linkBoard = '<a href="' . h(enlace_board($board)) . '">' . h($nombreBoard) . '</a>';
    $t = fn(array $a) => texto_aviso($tipo, $idioma, $a);

    $comentario = menciones_a_texto((string)($d['text'] ?? ''));
    switch ($tipo) {
        case 'moveCard':
            $de = nombre_lista((array)($d['fromList'] ?? []), $idioma);
            $a = nombre_lista((array)($d['toList'] ?? []), $idioma);
            $html = '<p>' . $t([h($nombreActor), $linkCard, h($de), h($a), $linkBoard]) . '</p>';
            $texto = $t([$nombreActor, $nombreCard, $de, $a, $nombreBoard]) . "\n" . enlace_tarjeta($card);
            break;
        case 'addMemberToCard':
            $html = '<p>' . $t([h($nombreActor), $linkCard, $linkBoard]) . '</p>';
            $texto = $t([$nombreActor, $nombreCard, $nombreBoard]) . "\n" . enlace_tarjeta($card);
            break;
        default:   // commentCard, mentionInComment
            $html = '<p>' . $t([h($nombreActor), $linkCard, $linkBoard]) . '</p><p>' . h($comentario) . '</p>';
            $texto = $t([$nombreActor, $nombreCard, $nombreBoard]) . ":\n" . $comentario . "\n" . enlace_tarjeta($card);
    }
    return ['asunto' => $asunto, 'html' => marco_correo($asunto, $html), 'texto' => $texto];
}

/** Marco HTML de los correos con la marca IntelliHelp (violeta #663399, lima #98CC32). $cuerpo ya viene escapado. */
function marco_correo(string $titulo, string $cuerpo): string {
    return '<!doctype html><html><head><meta charset="utf-8"><title>' . h($titulo) . '</title></head>'
        . '<body style="margin:0;background:#f6f4f9;font-family:Arial,Helvetica,sans-serif;color:#2A2A2A">'
        . '<div style="max-width:36rem;margin:0 auto">'
        . '<div style="background:#663399;color:#fff;padding:14px 20px;border-bottom:4px solid #98CC32;font-weight:bold">Tareas IntelliHelp</div>'
        . '<div style="background:#fff;padding:20px">' . $cuerpo . '</div></div></body></html>';
}

const TEXTOS_RECORDATORIO = [
    'es' => [
        'antes.asunto' => 'Vence pronto: %s',
        'antes.cuerpo' => 'La tarjeta %s del tablero %s vence el %s.',
        'vencida.asunto' => 'Venció: %s',
        'vencida.cuerpo' => 'La tarjeta %s del tablero %s venció el %s.',
    ],
    'en' => [
        'antes.asunto' => 'Due soon: %s',
        'antes.cuerpo' => 'The card %s on %s is due on %s.',
        'vencida.asunto' => 'Overdue: %s',
        'vencida.cuerpo' => 'The card %s on %s was due on %s.',
    ],
];

/** Correo de recordatorio de vencimiento ($tipo: antes|vencida): {asunto, html, texto}. Los textos del usuario van escapados. */
function correo_recordatorio(string $tipo, array $card, array $board, string $idioma): array {
    $tipo = $tipo === 'vencida' ? 'vencida' : 'antes';
    $t = TEXTOS_RECORDATORIO[idioma_textos($idioma)];
    $fecha = gmdate('Y-m-d H:i', (int)strtotime((string)$card['due_date'] . ' UTC')) . ' UTC';
    $asunto = sprintf($t["$tipo.asunto"], (string)$card['name']);
    $linkCard = '<a href="' . h(enlace_tarjeta($card)) . '">' . h((string)$card['name']) . '</a>';
    $linkBoard = '<a href="' . h(enlace_board($board)) . '">' . h((string)$board['name']) . '</a>';
    return [
        'asunto' => $asunto,
        'html' => marco_correo($asunto, '<p>' . sprintf($t["$tipo.cuerpo"], $linkCard, $linkBoard, h($fecha)) . '</p>'),
        'texto' => sprintf($t["$tipo.cuerpo"], (string)$card['name'], (string)$board['name'], $fecha) . "\n" . enlace_tarjeta($card),
    ];
}
