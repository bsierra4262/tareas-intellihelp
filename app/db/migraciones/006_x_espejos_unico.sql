-- ============================================================
--  Migración 006: una tarjeta tiene a lo sumo un espejo por lista (Plan 3, Task 27, revisión).
--  Antes del índice se borran los duplicados que pudiera haber (queda el de id más bajo). DDL idempotente.
--  (Ruling P1 reservaba 006 para push de la Task 29: esa task toma el siguiente número libre.)
-- ============================================================

DELETE e1 FROM `x_espejo` e1
  JOIN `x_espejo` e2 ON e1.card_id = e2.card_id AND e1.list_id = e2.list_id AND e1.id > e2.id;

CREATE UNIQUE INDEX IF NOT EXISTS `x_espejo_card_list_unique` ON `x_espejo` (`card_id`, `list_id`);
