-- ============================================================
--  Migración 003: automatización estilo Butler (Plan 3, Task 24).
--  x_regla: reglas, botones de tarjeta/tablero, comandos programados y por vencimiento (JSON validado por la API).
--  x_evento: cola de eventos del tablero que disparan reglas (la vacían el fin de cada request y el cron).
--  x_regla_ejecucion: historial de corridas; UNIQUE(regla, tarjeta, clave) hace que un vencimiento corra una vez
--  por tarjeta y fecha (clave = dueDate ISO; NULL no choca con nada).
--  DDL idempotente (CREATE TABLE IF NOT EXISTS): el script y la anotación en esquema_version no son atómicos.
--  Fechas en UTC.
-- ============================================================

CREATE TABLE IF NOT EXISTS `x_regla` (
  `id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `tipo` ENUM('regla','boton_tarjeta','boton_tablero','programado','vencimiento') NOT NULL,
  `nombre` VARCHAR(200) NOT NULL,
  `disparador` JSON NOT NULL,
  `acciones` JSON NOT NULL,
  `activa` TINYINT(1) NOT NULL DEFAULT 1,
  `creador_user_id` BIGINT UNSIGNED NULL,
  `ultima_corrida_at` DATETIME(3) NULL,
  `created_at` DATETIME(3) NOT NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `x_regla_board_tipo_index` (`board_id`, `tipo`, `activa`),
  KEY `x_regla_tipo_activa_index` (`tipo`, `activa`),
  KEY `x_regla_creador_index` (`creador_user_id`),
  CONSTRAINT `x_regla_board_fk` FOREIGN KEY (`board_id`) REFERENCES `board` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_regla_creador_fk` FOREIGN KEY (`creador_user_id`) REFERENCES `user_account` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `x_evento` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tipo` VARCHAR(40) NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NULL,
  `datos` JSON NOT NULL,
  `actor_user_id` BIGINT UNSIGNED NULL,
  `profundidad` TINYINT NOT NULL DEFAULT 0,
  `procesado_at` DATETIME(3) NULL,
  `created_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `x_evento_pendiente_index` (`procesado_at`, `id`),
  CONSTRAINT `x_evento_board_fk` FOREIGN KEY (`board_id`) REFERENCES `board` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `x_regla_ejecucion` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `regla_id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NULL,
  `evento_id` BIGINT UNSIGNED NULL,
  `clave` VARCHAR(64) NULL,
  `estado` ENUM('ok','error','omitida') NOT NULL,
  `detalle` VARCHAR(500) NOT NULL DEFAULT '',
  `created_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `x_regla_ejecucion_unica` (`regla_id`, `card_id`, `clave`),
  KEY `x_regla_ejecucion_regla_fecha_index` (`regla_id`, `created_at`),
  KEY `x_regla_ejecucion_fecha_index` (`created_at`),
  CONSTRAINT `x_regla_ejecucion_regla_fk` FOREIGN KEY (`regla_id`) REFERENCES `x_regla` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
