-- ============================================================
--  Migración 006: una tarjeta tiene a lo sumo un espejo por lista (Plan 3, Task 27, revisión).
--  El 005 ya puede estar aplicado en pruebas: no se edita, se agrega este. DDL idempotente.
--  (Ruling P1 reservaba 006 para push de la Task 29: esa task toma el siguiente número libre.)
-- ============================================================

CREATE UNIQUE INDEX IF NOT EXISTS `x_espejo_card_list_unique` ON `x_espejo` (`card_id`, `list_id`);
