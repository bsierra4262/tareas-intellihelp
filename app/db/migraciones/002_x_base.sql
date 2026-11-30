-- ============================================================
--  Migración 002: extensiones propias de la interfaz (Plan 3, Task 3).
--  Lo que Planka no guarda vive en tablas x_* con FK a las tablas de Planka (ON DELETE CASCADE):
--  al borrar la fila de Planka se va su extensión. La API de Planka no cambia; esto sale por /api/x/*.
--  DDL idempotente (CREATE TABLE IF NOT EXISTS): el script y la anotación en esquema_version no son atómicos.
--  Fechas en UTC.
-- ============================================================

-- Tarjeta: fecha de inicio, color de portada (nombre de COLORES_ETIQUETA) y plantilla.
CREATE TABLE IF NOT EXISTS `x_tarjeta` (
  `card_id` BIGINT UNSIGNED NOT NULL,
  `fecha_inicio` DATETIME(3) NULL,
  `color_portada` VARCHAR(32) NULL,
  `es_plantilla` TINYINT(1) NOT NULL DEFAULT 0,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`card_id`),
  CONSTRAINT `x_tarjeta_card_fk` FOREIGN KEY (`card_id`) REFERENCES `card` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ítem de checklist: vencimiento.
CREATE TABLE IF NOT EXISTS `x_tarea` (
  `task_id` BIGINT UNSIGNED NOT NULL,
  `vence` DATETIME(3) NULL,
  PRIMARY KEY (`task_id`),
  CONSTRAINT `x_tarea_task_fk` FOREIGN KEY (`task_id`) REFERENCES `task` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lista archivada (Planka no archiva listas): con fila = archivada; restaurar borra la fila.
CREATE TABLE IF NOT EXISTS `x_lista` (
  `list_id` BIGINT UNSIGNED NOT NULL,
  `archivada_at` DATETIME(3) NOT NULL,
  `archivada_por` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`list_id`),
  KEY `x_lista_archivada_por_index` (`archivada_por`),
  CONSTRAINT `x_lista_list_fk` FOREIGN KEY (`list_id`) REFERENCES `list` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_lista_usuario_fk` FOREIGN KEY (`archivada_por`) REFERENCES `user_account` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tablero: fondo propio, votos, plantilla y token del correo a tablero (Task 26).
CREATE TABLE IF NOT EXISTS `x_tablero` (
  `board_id` BIGINT UNSIGNED NOT NULL,
  `fondo_tipo` ENUM('color','degradado','imagen') NULL,
  `fondo_valor` VARCHAR(40) NULL,
  `fondo_imagen_id` BIGINT UNSIGNED NULL,
  `votos` ENUM('desactivados','miembros') NOT NULL DEFAULT 'desactivados',
  `es_plantilla` TINYINT(1) NOT NULL DEFAULT 0,
  `correo_token` CHAR(16) NULL,
  PRIMARY KEY (`board_id`),
  UNIQUE KEY `x_tablero_correo_token_unique` (`correo_token`),
  KEY `x_tablero_fondo_imagen_id_index` (`fondo_imagen_id`),
  CONSTRAINT `x_tablero_board_fk` FOREIGN KEY (`board_id`) REFERENCES `board` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_tablero_imagen_fk` FOREIGN KEY (`fondo_imagen_id`) REFERENCES `background_image` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Estrellas de tablero (personales).
CREATE TABLE IF NOT EXISTS `x_estrella` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `posicion` DOUBLE NOT NULL,
  `created_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`user_id`, `board_id`),
  KEY `x_estrella_board_id_index` (`board_id`),
  CONSTRAINT `x_estrella_usuario_fk` FOREIGN KEY (`user_id`) REFERENCES `user_account` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_estrella_board_fk` FOREIGN KEY (`board_id`) REFERENCES `board` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preferencias personales: tema y correo.
CREATE TABLE IF NOT EXISTS `x_preferencia` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `tema` ENUM('sistema','claro','oscuro') NOT NULL DEFAULT 'sistema',
  `correo` ENUM('instantaneo','nunca') NOT NULL DEFAULT 'instantaneo',
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `x_preferencia_usuario_fk` FOREIGN KEY (`user_id`) REFERENCES `user_account` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tipo de campo personalizado (Planka sólo guarda texto) y opciones de la lista desplegable.
CREATE TABLE IF NOT EXISTS `x_campo` (
  `custom_field_id` BIGINT UNSIGNED NOT NULL,
  `tipo` ENUM('texto','numero','fecha','casilla','lista') NOT NULL DEFAULT 'texto',
  `opciones` JSON NULL,
  PRIMARY KEY (`custom_field_id`),
  CONSTRAINT `x_campo_custom_field_fk` FOREIGN KEY (`custom_field_id`) REFERENCES `custom_field` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
