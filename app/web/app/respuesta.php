<?php
declare(strict_types=1);

// ============================================================
//  Respuestas de la API con la misma forma que Planka.
//  json() y error_api() NO hacen exit: tiran una RespuestaApi (tipo `never`).
//  index.php la atrapa y la emite; los tests la atrapan y la inspeccionan.
// ============================================================

/** Respuesta lista para emitir: código HTTP + cuerpo ya armado (array). */
final class RespuestaApi extends Exception {
    public function __construct(public readonly int $status, public readonly array $cuerpo) {
        parent::__construct("HTTP $status");
    }
}

/** Corta el request con un JSON y su código HTTP. */
function json(int $status, array $cuerpo): never {
    throw new RespuestaApi($status, $cuerpo);
}

/** Error al estilo Planka: {"code": "E_NOT_FOUND", "message": "..."}. */
function error_api(int $status, string $code, string $msg): never {
    json($status, ['code' => $code, 'message' => $msg]);
}

/** Manda al cliente la respuesta (la única función que escribe la salida HTTP). */
function emitir_respuesta(RespuestaApi $r): void {
    http_response_code($r->status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($r->cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}
