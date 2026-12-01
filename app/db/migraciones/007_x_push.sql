-- ============================================================
--  Migración 007: notificaciones push del navegador (Plan 3, Task 29).
--  x_push: una suscripción (Push API) por navegador; el endpoint es único (si otra persona se suscribe desde el
--  mismo navegador, la fila pasa a ser suya). Se borra con el usuario. ultimo_error = la última respuesta mala
--  del servicio de push (404/410 borran la fila directamente).
--  x_cursor ya lo crea la 004; se repite por si acaso (ruling P8). DDL idempotente.
-- ============================================================

CREATE TABLE IF NOT EXISTS `x_cursor` (
  `nombre` VARCHAR(40) NOT NULL,
  `valor` VARCHAR(64) NOT NULL,
  PRIMARY KEY (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `x_push` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `endpoint` VARCHAR(500) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `p256dh` VARCHAR(100) NOT NULL,
  `auth` VARCHAR(50) NOT NULL,
  `created_at` DATETIME(3) NOT NULL,
  `ultimo_error` VARCHAR(255) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `x_push_endpoint_unique` (`endpoint`),
  KEY `x_push_user_index` (`user_id`),
  CONSTRAINT `x_push_user_fk` FOREIGN KEY (`user_id`) REFERENCES `user_account` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
