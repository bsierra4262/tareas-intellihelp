-- ============================================================
--  Migración 004: correo a tablero (Plan 3, Task 26).
--  x_cursor: marcas de lectura de procesos del cron (imap_uid, imap_uidvalidity; la Task 29 también la usa).
--  x_tablero.correo_lista_id: lista destino elegida (NULL = la primera lista activa). Sin FK: si la lista se borra,
--  se archiva o se mueve de tablero, el correo cae en la primera activa (se valida al usarla).
--  x_correo_procesado: un renglón por (token, Message-ID) ya visto, con lo que pasó: hace idempotente la lectura
--  sin marcar nada en la casilla (que es la de ITHOS) y sirve de registro de lo ignorado.
--  DDL idempotente: el script y la anotación en esquema_version no son atómicos.
-- ============================================================

CREATE TABLE IF NOT EXISTS `x_cursor` (
  `nombre` VARCHAR(40) NOT NULL,
  `valor` VARCHAR(64) NOT NULL,
  PRIMARY KEY (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `x_tablero` ADD COLUMN IF NOT EXISTS `correo_lista_id` BIGINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS `x_correo_procesado` (
  `clave` CHAR(64) NOT NULL,
  `message_id` VARCHAR(255) NOT NULL,
  `board_id` BIGINT UNSIGNED NULL,
  `card_id` BIGINT UNSIGNED NULL,
  `remitente` VARCHAR(255) NULL,
  `resultado` VARCHAR(20) NOT NULL,
  `created_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`clave`),
  KEY `x_correo_procesado_board_index` (`board_id`),
  KEY `x_correo_procesado_created_index` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
