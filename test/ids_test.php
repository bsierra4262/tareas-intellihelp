<?php
declare(strict_types=1);

// Generador de IDs compatible con Planka (snowflake de 64 bits).
require_once __DIR__ . '/../app/web/app/db.php';
require_once __DIR__ . '/../app/web/app/ids.php';

db_usar(test_db());

// Estructura: (ms desde la época << 23) | (shard 1 << 10) | secuencia.
$id = nuevo_id();
ok(is_string($id) && ctype_digit($id), 'test_id_es_texto_numerico');
$ms = ((int)$id >> 23) + 1567191600000;
ok(abs($ms - (int)(microtime(true) * 1000)) <= 2000, 'test_id_estructura: timestamp a ±2000 ms');
igual(1, ((int)$id >> 10) & 0x1FFF, 'test_id_estructura: shard = 1');

// 2000 IDs seguidos tienen que ser estrictamente crecientes (cruza varias vueltas de la secuencia).
$prev = 0;
$crece = true;
for ($i = 0; $i < 2000; $i++) {
    $n = (int)nuevo_id();
    if ($n <= $prev) { $crece = false; break; }
    $prev = $n;
}
ok($crece, 'test_id_creciente: 2000 llamadas estrictamente crecientes');

// Tiene que quedar por encima de los IDs que vienen migrados de Planka.
ok((int)nuevo_id() > 1830712394741974703, 'test_id_mayor_que_migrados');
