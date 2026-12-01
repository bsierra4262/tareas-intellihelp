-- ============================================================
--  Migración 008: poda de suscripciones push muertas (Plan 3, Task 29, revisión).
--  fallas_seguidas: envíos fallidos seguidos (un 2xx la vuelve a 0); falla_desde: cuándo empezó la racha.
--  Con 5 seguidas o fallando hace más de 7 días, la suscripción se borra. DDL idempotente.
-- ============================================================

ALTER TABLE `x_push` ADD COLUMN IF NOT EXISTS `fallas_seguidas` INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE `x_push` ADD COLUMN IF NOT EXISTS `falla_desde` DATETIME(3) NULL;
