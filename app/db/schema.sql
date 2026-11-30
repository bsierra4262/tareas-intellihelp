-- ============================================================
--  Esquema MariaDB de tareas-intellihelp.
--  Espejo de Planka 2.1.1 (Documentacion-DC/03-Base-de-datos/planka-esquema.sql):
--  mismas 34 tablas, mismos nombres de tabla/columna, mismas claves únicas e índices.
--
--  Conversiones de tipos respecto de PostgreSQL:
--    bigint -> BIGINT UNSIGNED        integer -> INT
--    text -> TEXT (VARCHAR donde hay índice/único)
--    jsonb y text[] -> JSON           timestamp -> DATETIME(3)
--    boolean -> TINYINT(1)            double precision -> DOUBLE
--  Los DEFAULT next_id() de Postgres no existen acá: los IDs los pone la app con nuevo_id().
--  No se copian los índices GIN trigram de card.name y card.description (no hay equivalente directo).
--  El script se carga sentencia por sentencia (db_cargar_script): cada sentencia termina en ';' al final de línea.
-- ============================================================

CREATE TABLE `action` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `type` TEXT NOT NULL,
  `data` JSON NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `board_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  KEY `action_board_id_index` (`board_id`),
  KEY `action_card_id_index` (`card_id`),
  KEY `action_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `attachment` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `creator_user_id` BIGINT UNSIGNED NULL,
  `type` TEXT NOT NULL,
  `data` JSON NOT NULL,
  `name` TEXT NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `attachment_card_id_index` (`card_id`),
  KEY `attachment_creator_user_id_index` (`creator_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `background_image` (
  `id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `uploaded_file_id` VARCHAR(64) NOT NULL,
  `extension` TEXT NOT NULL,
  `size` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `background_image_project_id_index` (`project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `base_custom_field_group` (
  `id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `base_custom_field_group_project_id_index` (`project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `board` (
  `id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `position` DOUBLE NOT NULL,
  `name` TEXT NOT NULL,
  `default_view` TEXT NOT NULL,
  `default_card_type` TEXT NOT NULL,
  `limit_card_types_to_default_one` TINYINT(1) NOT NULL,
  `always_display_card_creator` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `expand_task_lists_by_default` TINYINT(1) NOT NULL,
  `display_card_ages` TINYINT(1) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `board_position_index` (`position`),
  KEY `board_project_id_index` (`project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `board_membership` (
  `id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `role` TEXT NOT NULL,
  `can_comment` TINYINT(1) NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `board_membership_board_id_user_id_unique` (`board_id`, `user_id`),
  KEY `board_membership_project_id_index` (`project_id`),
  KEY `board_membership_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `board_subscription` (
  `id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `board_subscription_board_id_user_id_unique` (`board_id`, `user_id`),
  KEY `board_subscription_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `card` (
  `id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `list_id` BIGINT UNSIGNED NOT NULL,
  `creator_user_id` BIGINT UNSIGNED NULL,
  `prev_list_id` BIGINT UNSIGNED NULL,
  `cover_attachment_id` BIGINT UNSIGNED NULL,
  `type` TEXT NOT NULL,
  `position` DOUBLE NULL,
  `name` TEXT NOT NULL,
  `description` LONGTEXT NULL,
  `due_date` DATETIME(3) NULL,
  `stopwatch` JSON NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `list_changed_at` DATETIME(3) NULL,
  `comments_total` INT NOT NULL,
  `is_closed` TINYINT(1) NOT NULL,
  `is_due_completed` TINYINT(1) NULL,
  PRIMARY KEY (`id`),
  KEY `card_board_id_index` (`board_id`),
  KEY `card_creator_user_id_index` (`creator_user_id`),
  KEY `card_list_changed_at_index` (`list_changed_at`),
  KEY `card_list_id_index` (`list_id`),
  KEY `card_position_index` (`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `card_label` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `label_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `card_label_card_id_label_id_unique` (`card_id`, `label_id`),
  KEY `card_label_label_id_index` (`label_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `card_membership` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `card_membership_card_id_user_id_unique` (`card_id`, `user_id`),
  KEY `card_membership_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `card_subscription` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `is_permanent` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `card_subscription_card_id_user_id_unique` (`card_id`, `user_id`),
  KEY `card_subscription_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `comment` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `text` LONGTEXT NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `comment_card_id_index` (`card_id`),
  KEY `comment_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `config` (
  `id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `smtp_host` TEXT NULL,
  `smtp_port` INT NULL,
  `smtp_name` TEXT NULL,
  `smtp_secure` TINYINT(1) NOT NULL,
  `smtp_tls_reject_unauthorized` TINYINT(1) NOT NULL,
  `smtp_user` TEXT NULL,
  `smtp_password` TEXT NULL,
  `smtp_from` TEXT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `custom_field` (
  `id` BIGINT UNSIGNED NOT NULL,
  `base_custom_field_group_id` BIGINT UNSIGNED NULL,
  `custom_field_group_id` BIGINT UNSIGNED NULL,
  `position` DOUBLE NOT NULL,
  `name` TEXT NOT NULL,
  `show_on_front_of_card` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `custom_field_base_custom_field_group_id_index` (`base_custom_field_group_id`),
  KEY `custom_field_custom_field_group_id_index` (`custom_field_group_id`),
  KEY `custom_field_position_index` (`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `custom_field_group` (
  `id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NULL,
  `card_id` BIGINT UNSIGNED NULL,
  `base_custom_field_group_id` BIGINT UNSIGNED NULL,
  `position` DOUBLE NOT NULL,
  `name` TEXT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `custom_field_group_base_custom_field_group_id_index` (`base_custom_field_group_id`),
  KEY `custom_field_group_board_id_index` (`board_id`),
  KEY `custom_field_group_card_id_index` (`card_id`),
  KEY `custom_field_group_position_index` (`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `custom_field_value` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `custom_field_group_id` BIGINT UNSIGNED NOT NULL,
  `custom_field_id` BIGINT UNSIGNED NOT NULL,
  `content` TEXT NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `custom_field_value_card_id_custom_field_group_id_custom_field_i` (`card_id`, `custom_field_group_id`, `custom_field_id`),
  KEY `custom_field_value_custom_field_group_id_index` (`custom_field_group_id`),
  KEY `custom_field_value_custom_field_id_index` (`custom_field_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `identity_provider_user` (
  `id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `issuer` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
  `sub` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `identity_provider_user_issuer_sub_unique` (`issuer`, `sub`),
  KEY `identity_provider_user_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `internal_config` (
  `id` BIGINT UNSIGNED NOT NULL,
  `storage_limit` TEXT NULL,
  `active_users_limit` INT NULL,
  `is_initialized` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `label` (
  `id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `position` DOUBLE NOT NULL,
  `name` TEXT NULL,
  `color` TEXT NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `label_board_id_index` (`board_id`),
  KEY `label_position_index` (`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `list` (
  `id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `type` VARCHAR(64) NOT NULL,
  `position` DOUBLE NULL,
  `name` TEXT NULL,
  `color` TEXT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `list_board_id_index` (`board_id`),
  KEY `list_position_index` (`position`),
  KEY `list_type_index` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `migration` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(255) NULL,
  `batch` INT NULL,
  `migration_time` DATETIME(3) NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `migration_lock` (
  `index` INT NOT NULL AUTO_INCREMENT,
  `is_locked` INT NULL,
  PRIMARY KEY (`index`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notification` (
  `id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `creator_user_id` BIGINT UNSIGNED NULL,
  `board_id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `comment_id` BIGINT UNSIGNED NULL,
  `action_id` BIGINT UNSIGNED NULL,
  `type` TEXT NOT NULL,
  `data` JSON NOT NULL,
  `is_read` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `notification_action_id_index` (`action_id`),
  KEY `notification_card_id_index` (`card_id`),
  KEY `notification_comment_id_index` (`comment_id`),
  KEY `notification_creator_user_id_index` (`creator_user_id`),
  KEY `notification_is_read_index` (`is_read`),
  KEY `notification_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notification_service` (
  `id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `board_id` BIGINT UNSIGNED NULL,
  `url` TEXT NOT NULL,
  `format` TEXT NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `notification_service_board_id_index` (`board_id`),
  KEY `notification_service_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `project` (
  `id` BIGINT UNSIGNED NOT NULL,
  `owner_project_manager_id` BIGINT UNSIGNED NULL,
  `background_image_id` BIGINT UNSIGNED NULL,
  `name` TEXT NOT NULL,
  `description` LONGTEXT NULL,
  `background_type` TEXT NULL,
  `background_gradient` TEXT NULL,
  `is_hidden` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `project_owner_project_manager_id_index` (`owner_project_manager_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `project_favorite` (
  `id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `project_favorite_project_id_user_id_unique` (`project_id`, `user_id`),
  KEY `project_favorite_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `project_manager` (
  `id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `project_manager_project_id_user_id_unique` (`project_id`, `user_id`),
  KEY `project_manager_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `session` (
  `id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `access_token` VARCHAR(512) COLLATE utf8mb4_bin NULL,
  `http_only_token` TEXT NULL,
  `remote_address` VARCHAR(255) NOT NULL,
  `user_agent` TEXT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `deleted_at` DATETIME(3) NULL,
  `pending_token` VARCHAR(512) COLLATE utf8mb4_bin NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_access_token_unique` (`access_token`),
  UNIQUE KEY `session_pending_token_unique` (`pending_token`),
  KEY `session_remote_address_index` (`remote_address`),
  KEY `session_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `storage_usage` (
  `id` BIGINT UNSIGNED NOT NULL,
  `total` BIGINT UNSIGNED NOT NULL,
  `user_avatars` BIGINT UNSIGNED NOT NULL,
  `background_images` BIGINT UNSIGNED NOT NULL,
  `attachments` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task` (
  `id` BIGINT UNSIGNED NOT NULL,
  `task_list_id` BIGINT UNSIGNED NOT NULL,
  `assignee_user_id` BIGINT UNSIGNED NULL,
  `position` DOUBLE NOT NULL,
  `name` TEXT NOT NULL,
  `is_completed` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `linked_card_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  KEY `task_assignee_user_id_index` (`assignee_user_id`),
  KEY `task_linked_card_id_index` (`linked_card_id`),
  KEY `task_position_index` (`position`),
  KEY `task_task_list_id_index` (`task_list_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task_list` (
  `id` BIGINT UNSIGNED NOT NULL,
  `card_id` BIGINT UNSIGNED NOT NULL,
  `position` DOUBLE NOT NULL,
  `name` TEXT NOT NULL,
  `show_on_front_of_card` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `hide_completed_tasks` TINYINT(1) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `task_list_card_id_index` (`card_id`),
  KEY `task_list_position_index` (`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `uploaded_file` (
  `id` VARCHAR(64) NOT NULL,
  `references_total` INT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `type` VARCHAR(64) NOT NULL,
  `mime_type` TEXT NULL,
  `size` BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `uploaded_file_references_total_index` (`references_total`),
  KEY `uploaded_file_type_index` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_account` (
  `id` BIGINT UNSIGNED NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `password` TEXT NULL,
  `role` VARCHAR(64) NOT NULL,
  `name` TEXT NOT NULL,
  `username` VARCHAR(255) NULL,
  `avatar` JSON NULL,
  `phone` TEXT NULL,
  `organization` TEXT NULL,
  `language` TEXT NULL,
  `subscribe_to_own_cards` TINYINT(1) NOT NULL,
  `subscribe_to_card_when_commenting` TINYINT(1) NOT NULL,
  `turn_off_recent_card_highlighting` TINYINT(1) NOT NULL,
  `enable_favorites_by_default` TINYINT(1) NOT NULL,
  `default_editor_mode` TEXT NOT NULL,
  `default_home_view` TEXT NOT NULL,
  `default_projects_order` TEXT NOT NULL,
  `is_sso_user` TINYINT(1) NOT NULL,
  `is_deactivated` TINYINT(1) NOT NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  `password_changed_at` DATETIME(3) NULL,
  `terms_signature` TEXT NULL,
  `terms_accepted_at` DATETIME(3) NULL,
  `api_key_prefix` TEXT NULL,
  `api_key_hash` VARCHAR(255) COLLATE utf8mb4_bin NULL,
  `api_key_created_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_account_api_key_hash_unique` (`api_key_hash`),
  UNIQUE KEY `user_account_email_unique` (`email`),
  UNIQUE KEY `user_account_username_unique` (`username`),
  KEY `user_account_is_deactivated_index` (`is_deactivated`),
  KEY `user_account_role_index` (`role`),
  KEY `user_account_username_index` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `webhook` (
  `id` BIGINT UNSIGNED NOT NULL,
  `board_id` BIGINT UNSIGNED NULL,
  `name` TEXT NOT NULL,
  `url` TEXT NOT NULL,
  `access_token` TEXT NULL,
  `events` JSON NULL,
  `excluded_events` JSON NULL,
  `created_at` DATETIME(3) NULL,
  `updated_at` DATETIME(3) NULL,
  PRIMARY KEY (`id`),
  KEY `webhook_board_id_index` (`board_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Tablas propias (no existen en Planka) ----------

-- Secuencia de 10 bits del generador de IDs: nuevo_id() hace UPDATE ... LAST_INSERT_ID(v + 1).
CREATE TABLE `id_secuencia` (
  `v` BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `id_secuencia` (`v`) VALUES (0);

-- Intentos fallidos de autenticación de la API (freno por IP).
CREATE TABLE `api_falla` (
  `ip` VARCHAR(45) NOT NULL,
  `ts` DATETIME(3) NOT NULL,
  KEY `api_falla_ip_ts_index` (`ip`, `ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registro de uso de la API: quién, desde dónde, qué ruta y cuándo.
CREATE TABLE `api_uso` (
  `user_id` BIGINT UNSIGNED NULL,
  `ip` VARCHAR(45) NOT NULL,
  `ruta` VARCHAR(255) NOT NULL,
  `ts` DATETIME(3) NOT NULL,
  KEY `api_uso_user_id_ts_index` (`user_id`, `ts`),
  KEY `api_uso_ts_index` (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
