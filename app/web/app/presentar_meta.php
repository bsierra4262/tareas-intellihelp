<?php
// GENERADO por bin/generar_meta_presentar.php desde app/db/schema.sql. No editar a mano.
return array (
  'action' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'user_id' => 'id',
    'data' => 'json',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'board_id' => 'id',
  ),
  'attachment' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'creator_user_id' => 'id',
    'data' => 'json',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'background_image' => 
  array (
    'id' => 'id',
    'project_id' => 'id',
    'size' => 'int',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'base_custom_field_group' => 
  array (
    'id' => 'id',
    'project_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'board' => 
  array (
    'id' => 'id',
    'project_id' => 'id',
    'position' => 'float',
    'limit_card_types_to_default_one' => 'bool',
    'always_display_card_creator' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'expand_task_lists_by_default' => 'bool',
    'display_card_ages' => 'bool',
  ),
  'board_membership' => 
  array (
    'id' => 'id',
    'project_id' => 'id',
    'board_id' => 'id',
    'user_id' => 'id',
    'can_comment' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'board_subscription' => 
  array (
    'id' => 'id',
    'board_id' => 'id',
    'user_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'card' => 
  array (
    'id' => 'id',
    'board_id' => 'id',
    'list_id' => 'id',
    'creator_user_id' => 'id',
    'prev_list_id' => 'id',
    'cover_attachment_id' => 'id',
    'position' => 'float',
    'due_date' => 'fecha',
    'stopwatch' => 'json',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'list_changed_at' => 'fecha',
    'comments_total' => 'int',
    'is_closed' => 'bool',
    'is_due_completed' => 'bool',
  ),
  'card_label' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'label_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'card_membership' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'user_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'card_subscription' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'user_id' => 'id',
    'is_permanent' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'comment' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'user_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'config' => 
  array (
    'id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'smtp_port' => 'int',
    'smtp_secure' => 'bool',
    'smtp_tls_reject_unauthorized' => 'bool',
  ),
  'custom_field' => 
  array (
    'id' => 'id',
    'base_custom_field_group_id' => 'id',
    'custom_field_group_id' => 'id',
    'position' => 'float',
    'show_on_front_of_card' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'custom_field_group' => 
  array (
    'id' => 'id',
    'board_id' => 'id',
    'card_id' => 'id',
    'base_custom_field_group_id' => 'id',
    'position' => 'float',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'custom_field_value' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'custom_field_group_id' => 'id',
    'custom_field_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'identity_provider_user' => 
  array (
    'id' => 'id',
    'user_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'internal_config' => 
  array (
    'id' => 'id',
    'active_users_limit' => 'int',
    'is_initialized' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'label' => 
  array (
    'id' => 'id',
    'board_id' => 'id',
    'position' => 'float',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'list' => 
  array (
    'id' => 'id',
    'board_id' => 'id',
    'position' => 'float',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'migration' => 
  array (
    'id' => 'int',
    'batch' => 'int',
    'migration_time' => 'fecha',
  ),
  'migration_lock' => 
  array (
    'index' => 'int',
    'is_locked' => 'int',
  ),
  'notification' => 
  array (
    'id' => 'id',
    'user_id' => 'id',
    'creator_user_id' => 'id',
    'board_id' => 'id',
    'card_id' => 'id',
    'comment_id' => 'id',
    'action_id' => 'id',
    'data' => 'json',
    'is_read' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'notification_service' => 
  array (
    'id' => 'id',
    'user_id' => 'id',
    'board_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'project' => 
  array (
    'id' => 'id',
    'owner_project_manager_id' => 'id',
    'background_image_id' => 'id',
    'is_hidden' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'project_favorite' => 
  array (
    'id' => 'id',
    'project_id' => 'id',
    'user_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'project_manager' => 
  array (
    'id' => 'id',
    'project_id' => 'id',
    'user_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'session' => 
  array (
    'id' => 'id',
    'user_id' => 'id',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'deleted_at' => 'fecha',
  ),
  'storage_usage' => 
  array (
    'id' => 'id',
    'total' => 'int',
    'user_avatars' => 'int',
    'background_images' => 'int',
    'attachments' => 'int',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'task' => 
  array (
    'id' => 'id',
    'task_list_id' => 'id',
    'assignee_user_id' => 'id',
    'position' => 'float',
    'is_completed' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'linked_card_id' => 'id',
  ),
  'task_list' => 
  array (
    'id' => 'id',
    'card_id' => 'id',
    'position' => 'float',
    'show_on_front_of_card' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'hide_completed_tasks' => 'bool',
  ),
  'uploaded_file' => 
  array (
    'references_total' => 'int',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'size' => 'int',
  ),
  'user_account' => 
  array (
    'id' => 'id',
    'avatar' => 'json',
    'subscribe_to_own_cards' => 'bool',
    'subscribe_to_card_when_commenting' => 'bool',
    'turn_off_recent_card_highlighting' => 'bool',
    'enable_favorites_by_default' => 'bool',
    'is_sso_user' => 'bool',
    'is_deactivated' => 'bool',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
    'password_changed_at' => 'fecha',
    'terms_accepted_at' => 'fecha',
    'api_key_created_at' => 'fecha',
  ),
  'webhook' => 
  array (
    'id' => 'id',
    'board_id' => 'id',
    'events' => 'json',
    'excluded_events' => 'json',
    'created_at' => 'fecha',
    'updated_at' => 'fecha',
  ),
  'id_secuencia' => 
  array (
    'v' => 'int',
  ),
  'api_falla' => 
  array (
    'ts' => 'fecha',
  ),
  'api_uso' => 
  array (
    'user_id' => 'id',
    'ts' => 'fecha',
  ),
);
