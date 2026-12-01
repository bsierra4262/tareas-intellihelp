-- ============================================================
--  Migración 009: carpetas de proyectos del menú lateral (compartidas: todos ven las mismas).
--  x_carpeta: la carpeta (nombre y posición en el lateral).
--  x_carpeta_proyecto: en qué carpeta está cada proyecto (a lo sumo una). Borrar el proyecto borra su fila;
--  borrar la carpeta borra sus filas y los proyectos quedan sueltos.
--  DDL idempotente (CREATE TABLE IF NOT EXISTS): el script y la anotación en esquema_version no son atómicos.
--  007 y 008 viven en otra rama: los huecos se permiten. Fechas en UTC.
-- ============================================================

CREATE TABLE IF NOT EXISTS `x_carpeta` (
  `id` BIGINT UNSIGNED NOT NULL,
  `nombre` VARCHAR(128) NOT NULL,
  `posicion` DOUBLE NOT NULL,
  `created_at` DATETIME(3) NOT NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `x_carpeta_proyecto` (
  `project_id` BIGINT UNSIGNED NOT NULL,
  `carpeta_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`project_id`),
  KEY `x_carpeta_proyecto_carpeta_index` (`carpeta_id`),
  CONSTRAINT `x_carpeta_proyecto_project_fk` FOREIGN KEY (`project_id`) REFERENCES `project` (`id`) ON DELETE CASCADE,
  CONSTRAINT `x_carpeta_proyecto_carpeta_fk` FOREIGN KEY (`carpeta_id`) REFERENCES `x_carpeta` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
