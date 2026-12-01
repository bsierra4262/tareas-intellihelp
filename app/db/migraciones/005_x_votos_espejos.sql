-- ============================================================
--  Migración 005: votos y tarjetas espejo (Plan 3, Task 27).
--  x_voto: un voto por usuario y tarjeta (PK compuesta: votar dos veces no duplica).
--  x_espejo: una tarjeta (origen) mostrada en una lista de otro tablero (o del mismo). board_id es el tablero que
--  MUESTRA el espejo (el de la lista), no el de la tarjeta. Borrar la tarjeta, la lista o el tablero borra el espejo.
--  DDL idempotente (CREATE TABLE IF NOT EXISTS): el script y la anotación en esquema_version no son atómicos.
--  Fechas en UTC.
-- ============================================================

CREATE TABLE IF NOT EXISTS `x_voto` (
  `card_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`card_id`, `user_id`),
  KEY `x_voto_user_id_index` (`user_id`),
  CONSTRAINT `x_voto_card_fk` FOREIGN KEY (`card_id`) REFERENCES `card` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_voto_usuario_fk` FOREIGN KEY (`user_id`) REFERENCES `user_account` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `x_espejo` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `list_id` BIGINT UNSIGNED NOT NULL,
  `posicion` DOUBLE NOT NULL,
  `creador_user_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `x_espejo_card_id_index` (`card_id`),
  KEY `x_espejo_board_id_index` (`board_id`),
  KEY `x_espejo_list_id_index` (`list_id`),
  KEY `x_espejo_creador_index` (`creador_user_id`),
  CONSTRAINT `x_espejo_card_fk` FOREIGN KEY (`card_id`) REFERENCES `card` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_espejo_board_fk` FOREIGN KEY (`board_id`) REFERENCES `board` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_espejo_list_fk` FOREIGN KEY (`list_id`) REFERENCES `list` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_espejo_creador_fk` FOREIGN KEY (`creador_user_id`) REFERENCES `user_account` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
