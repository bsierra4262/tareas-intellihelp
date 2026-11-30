-- ============================================================
--  Migración 001: tablas propias de los servicios (Plan 2).
--  Se aplica encima de schema.sql con aplicar_migraciones() (app/web/app/migraciones.php).
--  CREATE TABLE IF NOT EXISTS: si una corrida se corta a mitad, la siguiente la completa.
--  Ninguna de estas tablas sale por la API: usan AUTO_INCREMENT. Fechas en UTC.
-- ============================================================

-- Versiones de migración aplicadas.
CREATE TABLE IF NOT EXISTS `esquema_version` (
  `version` INT NOT NULL,
  `aplicada` DATETIME(3) NOT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registro de cambios para la consulta de cada 4 s: una fila por board, por proyecto o por usuario.
-- datos = JSON {item, included?} ya presentado.
CREATE TABLE IF NOT EXISTS `cambio` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_id` BIGINT UNSIGNED NULL,
  `project_id` BIGINT UNSIGNED NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `evento` VARCHAR(64) NOT NULL,
  `datos` LONGTEXT NOT NULL,
  `creado` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `cambio_board_id_id_index` (`board_id`, `id`),
  KEY `cambio_user_id_id_index` (`user_id`, `id`),
  KEY `cambio_project_id_id_index` (`project_id`, `id`),
  KEY `cambio_creado_index` (`creado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cola de webhooks salientes. cuerpo = el JSON tal cual se manda. estado: pendiente|enviando|enviado|fallido.
CREATE TABLE IF NOT EXISTS `webhook_envio` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `webhook_id` BIGINT UNSIGNED NOT NULL,
  `cuerpo` LONGTEXT NOT NULL,
  `intentos` INT NOT NULL DEFAULT 0,
  `proximo` DATETIME(3) NOT NULL,
  `estado` VARCHAR(16) NOT NULL DEFAULT 'pendiente',
  `ultimo_error` TEXT NULL,
  `creado` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `webhook_envio_estado_proximo_index` (`estado`, `proximo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cola de correos. estado: pendiente|enviando|enviado|fallido.
CREATE TABLE IF NOT EXISTS `correo_cola` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `para` VARCHAR(255) NOT NULL,
  `asunto` TEXT NOT NULL,
  `html` LONGTEXT NOT NULL,
  `texto` LONGTEXT NOT NULL,
  `intentos` INT NOT NULL DEFAULT 0,
  `proximo` DATETIME(3) NOT NULL,
  `estado` VARCHAR(16) NOT NULL DEFAULT 'pendiente',
  `ultimo_error` TEXT NULL,
  `creado` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `correo_cola_estado_proximo_index` (`estado`, `proximo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cola de avisos a servicios de notificación (notification_service). cuerpos = JSON {text, markdown, html}.
CREATE TABLE IF NOT EXISTS `servicio_envio` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `url` TEXT NOT NULL,
  `formato` VARCHAR(16) NOT NULL,
  `titulo` TEXT NOT NULL,
  `cuerpos` LONGTEXT NOT NULL,
  `intentos` INT NOT NULL DEFAULT 0,
  `proximo` DATETIME(3) NOT NULL,
  `estado` VARCHAR(16) NOT NULL DEFAULT 'pendiente',
  `ultimo_error` TEXT NULL,
  `creado` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `servicio_envio_estado_proximo_index` (`estado`, `proximo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Recordatorios de vencimiento ya mandados (tipo: antes|vencida); evita repetirlos.
CREATE TABLE IF NOT EXISTS `recordatorio_enviado` (
  `card_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `tipo` VARCHAR(16) NOT NULL,
  `due_date` DATETIME(3) NOT NULL,
  `enviado` DATETIME(3) NOT NULL,
  PRIMARY KEY (`card_id`, `user_id`, `tipo`, `due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Última corrida de cada tarea del cron.
CREATE TABLE IF NOT EXISTS `cron_estado` (
  `tarea` VARCHAR(64) NOT NULL,
  `ultima` DATETIME(3) NOT NULL,
  PRIMARY KEY (`tarea`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
