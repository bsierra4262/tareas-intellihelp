<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/web/app/bootstrap.php';
require_once __DIR__ . '/../app/web/app/permisos.php';
require_once __DIR__ . '/lib/fixtures.php';

db_usar(test_db());

fx_usuario(1, 'admin');
fx_usuario(2, 'projectOwner');   // manager del proyecto 10
fx_usuario(3, 'boardUser');      // miembro editor del board 100
fx_usuario(4, 'boardUser');      // miembro viewer del board 100
fx_usuario(5, 'boardUser');      // sin nada
fx_proyecto(10, 'Compartido');                 // sin dueño -> compartido
fx_proyecto(11, 'Privado', 1001);              // con owner_project_manager_id
fx_manager(1000, 10, 2);
fx_manager(1001, 11, 2);
fx_board(100, 10); fx_board(101, 10); fx_board(110, 11);
fx_membresia(1, 100, 10, 3, 'editor');
fx_membresia(2, 100, 10, 4, 'viewer');

$u = fn(int $id) => q1('SELECT * FROM user_account WHERE id = ?', [$id]);

ok(es_admin($u(1)), 'es_admin: admin');
ok(!es_admin($u(2)), 'es_admin: projectOwner no');
ok(es_manager('2', '10'), 'es_manager: sí');
ok(!es_manager('3', '10'), 'es_manager: no');
igual('3', (string)membresia_board('3', '100')['user_id'], 'membresia_board: devuelve la fila');
igual(null, membresia_board('5', '100'), 'membresia_board: sin membresía es null');

// puede_ver_board: admin ve los de proyectos compartidos; con dueño necesita ser manager o miembro
ok(puede_ver_board($u(1), '100'), 'ver: admin ve board de proyecto compartido sin ser miembro');
ok(!puede_ver_board($u(1), '110'), 'ver: admin NO ve board de proyecto privado ajeno');
ok(puede_ver_board($u(2), '101'), 'ver: manager ve todos los boards de su proyecto');
ok(puede_ver_board($u(3), '100'), 'ver: miembro ve su board');
ok(!puede_ver_board($u(3), '101'), 'ver: miembro no ve otro board');
ok(!puede_ver_board($u(5), '100'), 'ver: sin membresía no ve');
ok(!puede_ver_board($u(1), '999'), 'ver: board inexistente');

// puede_editar_board: sólo membresía con rol editor (como las rutas de escritura de Planka)
ok(puede_editar_board($u(3), '100'), 'editar: editor sí');
ok(!puede_editar_board($u(4), '100'), 'editar: viewer no');
ok(!puede_editar_board($u(1), '100'), 'editar: admin sin membresía no');
ok(!puede_editar_board($u(2), '101'), 'editar: manager sin membresía no');
