<?php
declare(strict_types=1);

// ============================================================
//  db_conectar(): reintenta la conexión cuando Hostinger la rechaza por
//  el tope de conexiones nuevas por segundo (SQLSTATE[HY000] [2002]
//  Operation not permitted) o por demasiadas conexiones (1040 / 1203).
//  Cualquier otro error (clave mala, base inexistente) sale enseguida.
// ============================================================

require_once __DIR__ . '/../app/web/app/db.php';

function _rechazo(int $codigo, string $texto): PDOException {
    return new PDOException("SQLSTATE[HY000] [$codigo] $texto", $codigo);
}

// ---- se recupera de rechazos pasajeros ----
$intentos = 0; $esperas = [];
$pdoFalso = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
$r = db_conectar(function () use (&$intentos, $pdoFalso) {
    $intentos++;
    if ($intentos <= 2) { throw _rechazo(2002, 'Operation not permitted'); }
    return $pdoFalso;
}, [100, 300, 700], function (int $ms) use (&$esperas) { $esperas[] = $ms; });
ok($r === $pdoFalso, 'db_conectar devuelve la conexión tras dos rechazos 2002');
igual(3, $intentos, 'db_conectar: tres intentos');
igual(2, count($esperas), 'db_conectar: espera entre intentos');
ok($esperas[0] >= 100 && $esperas[0] <= 150 && $esperas[1] >= 300 && $esperas[1] <= 450, 'db_conectar: esperas crecientes con algo de azar (hasta +50%)');

foreach ([1040 => 'Too many connections', 1203 => 'User already has more than max_user_connections'] as $cod => $txt) {
    $n = 0;
    db_conectar(function () use (&$n, $cod, $txt, $pdoFalso) {
        if (++$n === 1) { throw _rechazo($cod, $txt); }
        return $pdoFalso;
    }, [1], fn() => null);
    igual(2, $n, "db_conectar reintenta el error $cod");
}

// ---- se rinde cuando se acaban las esperas: tira el último error ----
$n = 0; $tiro = null;
try {
    db_conectar(function () use (&$n) { $n++; throw _rechazo(2002, 'Operation not permitted'); }, [1, 1], fn() => null);
} catch (PDOException $e) { $tiro = $e; }
ok($tiro !== null && str_contains($tiro->getMessage(), '[2002]'), 'db_conectar tira el rechazo cuando no se recupera');
igual(3, $n, 'db_conectar: 1 intento + 2 reintentos');

// ---- errores que no son pasajeros: sin reintentar ----
$n = 0; $tiro = null;
try {
    db_conectar(function () use (&$n) { $n++; throw _rechazo(1045, "Access denied for user 'x'"); }, [1, 1], fn() => null);
} catch (PDOException $e) { $tiro = $e; }
ok($tiro !== null, 'db_conectar tira el error de clave');
igual(1, $n, 'db_conectar no reintenta un 1045 (clave mala)');
