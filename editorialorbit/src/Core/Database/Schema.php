<?php
/**
 * The current schema: the DDL of every free Stage 1 table (data-model.md §3, §9).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Schema::VERSION is the version the code expects; Schema::tables() is the DDL that version needs.
 *
 * DDL rules (data-model.md §1): dbDelta format, one column per line, `PRIMARY KEY  (col)` with two
 * spaces, KEY / UNIQUE KEY only, no foreign keys, no backticks. The 46 tables numbered 1–48 (R74);
 * 24 and 25 (intake) are parked (R41). The Pro Sites, SSO and Agents tables have their own migrations.
 */
final class Schema {

	/**
	 * Schema version of this code. Stored in the `eorb_db_version` option. Version 2 adds
	 * `eorb_label_types.show_by_default` (R257); version 3 adds `sessions` and
	 * `engaged_sessions` to `eorb_metrics_daily` and `eorb_metrics_dims` (R483). dbDelta adds
	 * the columns, no data moves. Version 4 moves task custom field values to post meta
	 * (R893): no table change; Migration0004 queues the batched move.
	 */
	public const VERSION = 4;

	/**
	 * Column and key lines of each table, without the CREATE TABLE wrapper.
	 *
	 * @var array<string, string>
	 */
	private const TABLES = array(
		'eorb_tasks'              => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NULL DEFAULT NULL,
  post_type varchar(20) NOT NULL DEFAULT 'post',
  title varchar(200) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'draft',
  campaign_id bigint(20) unsigned NULL DEFAULT NULL,
  assignee_id bigint(20) unsigned NULL DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  planned_at datetime NULL DEFAULT NULL,
  planned_all_day tinyint(1) unsigned NOT NULL DEFAULT 0,
  due_at datetime NULL DEFAULT NULL,
  current_run_id bigint(20) unsigned NULL DEFAULT NULL,
  has_brief tinyint(1) unsigned NOT NULL DEFAULT 0,
  brief_version_at_draft int(10) unsigned NULL DEFAULT NULL,
  is_sent_back tinyint(1) unsigned NOT NULL DEFAULT 0,
  is_overdue tinyint(1) unsigned NOT NULL DEFAULT 0,
  due_soon_notified_at datetime NULL DEFAULT NULL,
  overdue_notified_at datetime NULL DEFAULT NULL,
  origin varchar(10) NOT NULL DEFAULT 'ui',
  template_id bigint(20) unsigned NULL DEFAULT NULL,
  scheduled_by bigint(20) unsigned NULL DEFAULT NULL,
  published_at datetime NULL DEFAULT NULL,
  completed_at datetime NULL DEFAULT NULL,
  reopened_at datetime NULL DEFAULT NULL,
  archived_at datetime NULL DEFAULT NULL,
  archived_reason text NULL,
  locale varchar(20) NULL DEFAULT NULL,
  translation_group bigint(20) unsigned NULL DEFAULT NULL,
  refresh_of_task_id bigint(20) unsigned NULL DEFAULT NULL,
  ai_assisted tinyint(1) unsigned NOT NULL DEFAULT 0,
  ai_share tinyint(3) unsigned NOT NULL DEFAULT 0,
  ai_disclosure varchar(8) NOT NULL DEFAULT 'auto',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY post_id (post_id),
  KEY status_planned (status,planned_at),
  KEY assignee_status (assignee_id,status),
  KEY campaign_id (campaign_id),
  KEY planned_at (planned_at),
  KEY due_at (due_at),
  KEY created_by (created_by),
  KEY archived_at (archived_at),
  KEY translation_group (translation_group),
  KEY refresh_of_task_id (refresh_of_task_id),
  KEY ai_assisted (ai_assisted)
SQL
		,
		'eorb_task_campaigns'     => <<<'SQL'
  task_id bigint(20) unsigned NOT NULL,
  campaign_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (task_id,campaign_id),
  KEY campaign_id (campaign_id)
SQL
		,
		'eorb_campaigns'          => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  parent_id bigint(20) unsigned NULL DEFAULT NULL,
  path varchar(191) NOT NULL DEFAULT '/',
  depth tinyint(3) unsigned NOT NULL DEFAULT 0,
  title varchar(200) NOT NULL,
  description longtext NULL,
  color char(7) NOT NULL DEFAULT '#3858e9',
  start_date date NULL DEFAULT NULL,
  end_date date NULL DEFAULT NULL,
  owner_id bigint(20) unsigned NULL DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  completed_at datetime NULL DEFAULT NULL,
  health varchar(10) NOT NULL DEFAULT 'on_track',
  health_manual tinyint(1) unsigned NOT NULL DEFAULT 0,
  health_note text NULL,
  health_updated_at datetime NULL DEFAULT NULL,
  inherit_from_parent tinyint(1) unsigned NOT NULL DEFAULT 1,
  members longtext NULL,
  template_id bigint(20) unsigned NULL DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY parent_id (parent_id),
  KEY health (health),
  KEY path (path),
  KEY status_dates (status,start_date,end_date),
  KEY deleted_at (deleted_at)
SQL
		,
		'eorb_workflows'          => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  current_version_id bigint(20) unsigned NULL DEFAULT NULL,
  current_version int(10) unsigned NOT NULL DEFAULT 1,
  is_default tinyint(1) unsigned NOT NULL DEFAULT 0,
  is_active tinyint(1) unsigned NOT NULL DEFAULT 1,
  is_builtin tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY is_default (is_default),
  KEY is_active (is_active)
SQL
		,
		'eorb_workflow_versions'  => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  workflow_id bigint(20) unsigned NOT NULL,
  version int(10) unsigned NOT NULL,
  name varchar(100) NOT NULL,
  description text NULL,
  settings longtext NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY workflow_version (workflow_id,version)
SQL
		,
		'eorb_steps'              => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  workflow_version_id bigint(20) unsigned NOT NULL,
  position smallint(5) unsigned NOT NULL DEFAULT 0,
  step_key varchar(64) NOT NULL,
  name varchar(100) NOT NULL,
  description text NULL,
  assignees longtext NULL,
  assignee_locked tinyint(1) unsigned NOT NULL DEFAULT 0,
  actions longtext NULL,
  required_fields longtext NULL,
  is_approval tinyint(1) unsigned NOT NULL DEFAULT 0,
  due_offset_days smallint(5) NULL DEFAULT NULL,
  due_mode varchar(16) NOT NULL DEFAULT 'after_start',
  escalation_delay_days smallint(5) unsigned NOT NULL DEFAULT 1,
  escalate_to longtext NULL,
  require_skip_comment tinyint(1) unsigned NOT NULL DEFAULT 0,
  reviewers longtext NULL,
  review_mode varchar(8) NOT NULL DEFAULT 'all',
  min_distinct_approvers tinyint(3) unsigned NOT NULL DEFAULT 1,
  run_condition longtext NULL,
  PRIMARY KEY  (id),
  KEY version_position (workflow_version_id,position),
  KEY step_key (step_key)
SQL
		,
		'eorb_workflow_runs'      => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL,
  workflow_id bigint(20) unsigned NOT NULL,
  workflow_version_id bigint(20) unsigned NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'active',
  current_step_id bigint(20) unsigned NULL DEFAULT NULL,
  gate_state varchar(20) NOT NULL DEFAULT 'pending',
  approved_content_hash char(64) NULL DEFAULT NULL,
  approved_at datetime NULL DEFAULT NULL,
  override_token char(32) NULL DEFAULT NULL,
  override_expires_at datetime NULL DEFAULT NULL,
  override_by bigint(20) unsigned NULL DEFAULT NULL,
  override_reason text NULL,
  fallback_free tinyint(1) unsigned NOT NULL DEFAULT 0,
  started_at datetime NOT NULL,
  completed_at datetime NULL DEFAULT NULL,
  closed_at datetime NULL DEFAULT NULL,
  closed_reason varchar(32) NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY task_status (task_id,status),
  KEY workflow_version_id (workflow_version_id),
  KEY gate_state (gate_state)
SQL
		,
		'eorb_step_runs'          => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL,
  step_id bigint(20) unsigned NOT NULL,
  task_id bigint(20) unsigned NOT NULL,
  attempt smallint(5) unsigned NOT NULL DEFAULT 1,
  status varchar(20) NOT NULL DEFAULT 'not_started',
  assignee_id bigint(20) unsigned NULL DEFAULT NULL,
  assignee_role varchar(64) NULL DEFAULT NULL,
  assignee_team_id bigint(20) unsigned NULL DEFAULT NULL,
  started_at datetime NULL DEFAULT NULL,
  due_at datetime NULL DEFAULT NULL,
  completed_at datetime NULL DEFAULT NULL,
  completed_by bigint(20) unsigned NULL DEFAULT NULL,
  skipped_reason text NULL,
  sent_back_to_step_id bigint(20) unsigned NULL DEFAULT NULL,
  comment_id bigint(20) unsigned NULL DEFAULT NULL,
  self_approved tinyint(1) unsigned NOT NULL DEFAULT 0,
  due_soon_notified_at datetime NULL DEFAULT NULL,
  overdue_notified_at datetime NULL DEFAULT NULL,
  escalated_at datetime NULL DEFAULT NULL,
  origin varchar(10) NOT NULL DEFAULT 'ui',
  PRIMARY KEY  (id),
  KEY run_step (run_id,step_id,attempt),
  KEY task_id (task_id),
  KEY assignee_status (assignee_id,status),
  KEY status_due (status,due_at)
SQL
		,
		'eorb_briefs'             => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  campaign_id bigint(20) unsigned NULL DEFAULT NULL,
  kind varchar(12) NOT NULL DEFAULT 'structured',
  document_attachment_id bigint(20) unsigned NULL DEFAULT NULL,
  document_html longtext NULL,
  template_key varchar(64) NOT NULL DEFAULT 'standard',
  sections longtext NOT NULL,
  links longtext NULL,
  section_meta longtext NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY task_id (task_id),
  UNIQUE KEY campaign_id (campaign_id)
SQL
		,
		'eorb_comments'           => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(10) NOT NULL DEFAULT 'task',
  object_id bigint(20) unsigned NOT NULL,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  parent_id bigint(20) unsigned NULL DEFAULT NULL,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  author_label varchar(191) NULL DEFAULT NULL,
  body longtext NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'comment',
  tag varchar(20) NOT NULL DEFAULT '',
  mentions longtext NULL,
  anchor longtext NULL,
  resolved_at datetime NULL DEFAULT NULL,
  resolved_by bigint(20) unsigned NULL DEFAULT NULL,
  edited_at datetime NULL DEFAULT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  deleted_by bigint(20) unsigned NULL DEFAULT NULL,
  origin varchar(10) NOT NULL DEFAULT 'ui',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY object_created (object_type,object_id,created_at),
  KEY task_created (task_id,created_at),
  KEY parent_id (parent_id)
SQL
		,
		'eorb_activity'           => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  campaign_id bigint(20) unsigned NULL DEFAULT NULL,
  workflow_id bigint(20) unsigned NULL DEFAULT NULL,
  action varchar(64) NOT NULL,
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  actor_label varchar(191) NULL DEFAULT NULL,
  source varchar(10) NOT NULL DEFAULT 'ui',
  before_value longtext NULL,
  after_value longtext NULL,
  meta longtext NULL,
  source_event_id varchar(191) NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY object (object_type,object_id,id),
  KEY task_id (task_id,id),
  KEY campaign_id (campaign_id),
  KEY workflow_id (workflow_id),
  KEY actor_id (actor_id),
  KEY action (action),
  KEY created_at (created_at),
  UNIQUE KEY source_event_id (source_event_id)
SQL
		,
		'eorb_saved_views'        => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  owner_id bigint(20) unsigned NOT NULL,
  namespace varchar(20) NOT NULL DEFAULT 'plan',
  name varchar(80) NOT NULL,
  view_type varchar(20) NOT NULL DEFAULT 'list',
  state longtext NOT NULL,
  shared_roles longtext NULL,
  shared_users longtext NULL,
  is_shared tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY owner_namespace (owner_id,namespace),
  KEY is_shared (is_shared,namespace)
SQL
		,
		'eorb_label_types'        => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  slug varchar(25) NOT NULL,
  name varchar(100) NOT NULL,
  taxonomy varchar(32) NOT NULL,
  is_mapped tinyint(1) unsigned NOT NULL DEFAULT 0,
  single_value tinyint(1) unsigned NOT NULL DEFAULT 0,
  required tinyint(1) unsigned NOT NULL DEFAULT 0,
  required_at_upload tinyint(1) unsigned NOT NULL DEFAULT 0,
  helper_text varchar(255) NOT NULL DEFAULT '',
  object_types longtext NOT NULL,
  is_public tinyint(1) unsigned NOT NULL DEFAULT 0,
  include_in_feeds tinyint(1) unsigned NOT NULL DEFAULT 0,
  is_protected tinyint(1) unsigned NOT NULL DEFAULT 0,
  show_by_default tinyint(1) unsigned NOT NULL DEFAULT 0,
  position smallint(5) unsigned NOT NULL DEFAULT 0,
  source_id varchar(191) NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY taxonomy (taxonomy)
SQL
		,
		'eorb_object_terms'       => <<<'SQL'
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  term_taxonomy_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (object_type,object_id,term_taxonomy_id),
  KEY term_taxonomy_id (term_taxonomy_id)
SQL
		,
		'eorb_fields'             => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  field_key varchar(64) NOT NULL,
  label varchar(191) NOT NULL,
  type varchar(20) NOT NULL,
  helper_text varchar(255) NOT NULL DEFAULT '',
  char_limit int(10) unsigned NULL DEFAULT NULL,
  choices longtext NULL,
  targets longtext NOT NULL,
  group_label varchar(100) NOT NULL DEFAULT '',
  acf_field_key varchar(64) NULL DEFAULT NULL,
  include_in_feeds tinyint(1) unsigned NOT NULL DEFAULT 0,
  is_active tinyint(1) unsigned NOT NULL DEFAULT 1,
  position smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY field_key (field_key)
SQL
		,
		'eorb_field_values'       => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  field_id bigint(20) unsigned NOT NULL,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  value longtext NULL,
  value_index varchar(191) NULL DEFAULT NULL,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY field_object (field_id,object_type,object_id),
  KEY object (object_type,object_id),
  KEY field_value (field_id,value_index)
SQL
		,
		'eorb_assets_meta'        => <<<'SQL'
  attachment_id bigint(20) unsigned NOT NULL,
  provider varchar(20) NULL DEFAULT NULL,
  bucket varchar(63) NULL DEFAULT NULL,
  object_key varchar(1024) NULL DEFAULT NULL,
  sizes longtext NULL,
  offload_state varchar(16) NOT NULL DEFAULT 'none',
  local_present tinyint(1) unsigned NOT NULL DEFAULT 1,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_error_code varchar(64) NULL DEFAULT NULL,
  last_error text NULL,
  error_at datetime NULL DEFAULT NULL,
  error_notified_at datetime NULL DEFAULT NULL,
  offloaded_at datetime NULL DEFAULT NULL,
  sha256 char(64) NULL DEFAULT NULL,
  hashed_at datetime NULL DEFAULT NULL,
  rights_type varchar(20) NULL DEFAULT NULL,
  credit varchar(191) NULL DEFAULT NULL,
  source_url text NULL,
  license_notes text NULL,
  expires_on date NULL DEFAULT NULL,
  expiry_notified_at datetime NULL DEFAULT NULL,
  archived_at datetime NULL DEFAULT NULL,
  archived_by bigint(20) unsigned NULL DEFAULT NULL,
  missing_labels tinyint(1) unsigned NOT NULL DEFAULT 0,
  usage_count int(10) unsigned NOT NULL DEFAULT 0,
  last_used_at datetime NULL DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (attachment_id),
  KEY offload_state (offload_state),
  KEY sha256 (sha256),
  KEY expires_on (expires_on),
  KEY archived_at (archived_at),
  KEY usage_recent (usage_count,last_used_at)
SQL
		,
		'eorb_collections'        => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(191) NOT NULL,
  description text NULL,
  campaign_id bigint(20) unsigned NULL DEFAULT NULL,
  owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY campaign_id (campaign_id)
SQL
		,
		'eorb_collection_items'   => <<<'SQL'
  collection_id bigint(20) unsigned NOT NULL,
  attachment_id bigint(20) unsigned NOT NULL,
  position int(10) unsigned NOT NULL DEFAULT 0,
  added_by bigint(20) unsigned NOT NULL DEFAULT 0,
  added_at datetime NOT NULL,
  PRIMARY KEY  (collection_id,attachment_id),
  KEY attachment_id (attachment_id)
SQL
		,
		'eorb_asset_usage'        => <<<'SQL'
  attachment_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  context varchar(20) NOT NULL,
  first_seen_at datetime NOT NULL,
  last_seen_at datetime NOT NULL,
  PRIMARY KEY  (attachment_id,post_id,context),
  KEY post_id (post_id)
SQL
		,
		'eorb_metrics_daily'      => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  metric_date date NOT NULL,
  source varchar(8) NOT NULL,
  pageviews int(10) unsigned NOT NULL DEFAULT 0,
  users int(10) unsigned NOT NULL DEFAULT 0,
  engagement_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
  key_events decimal(14,2) NOT NULL DEFAULT 0,
  sessions int(10) unsigned NOT NULL DEFAULT 0,
  engaged_sessions int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  ctr decimal(7,6) NOT NULL DEFAULT 0,
  position decimal(8,3) NOT NULL DEFAULT 0,
  position_weight bigint(20) unsigned NOT NULL DEFAULT 0,
  url_count smallint(5) unsigned NOT NULL DEFAULT 1,
  synced_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY post_date_source (post_id,metric_date,source),
  KEY date_source (metric_date,source)
SQL
		,
		'eorb_ai_usage'           => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  usage_month char(7) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  feature varchar(32) NOT NULL,
  provider varchar(20) NOT NULL,
  model varchar(100) NOT NULL DEFAULT '',
  input_tokens int(10) unsigned NOT NULL DEFAULT 0,
  output_tokens int(10) unsigned NOT NULL DEFAULT 0,
  cost_usd decimal(12,6) NOT NULL DEFAULT 0,
  status varchar(16) NOT NULL,
  error_code varchar(64) NULL DEFAULT NULL,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  post_id bigint(20) unsigned NULL DEFAULT NULL,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY month_feature (usage_month,feature),
  KEY month_user (usage_month,user_id),
  KEY created_at (created_at)
SQL
		,
		'eorb_notifications'      => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  event_type varchar(32) NOT NULL,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  object_type varchar(20) NULL DEFAULT NULL,
  object_id bigint(20) unsigned NULL DEFAULT NULL,
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  data longtext NULL,
  link varchar(255) NOT NULL DEFAULT '',
  group_key varchar(191) NULL DEFAULT NULL,
  read_at datetime NULL DEFAULT NULL,
  email_status varchar(10) NOT NULL DEFAULT 'none',
  emailed_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_unread (user_id,read_at,id),
  KEY group_key (group_key,email_status),
  KEY created_at (created_at)
SQL
		,
		'eorb_import_runs'        => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  status varchar(16) NOT NULL DEFAULT 'uploading',
  dry_run tinyint(1) unsigned NOT NULL DEFAULT 0,
  overwrite tinyint(1) unsigned NOT NULL DEFAULT 0,
  keep_bundle tinyint(1) unsigned NOT NULL DEFAULT 0,
  run_as_user_id bigint(20) unsigned NOT NULL,
  created_by bigint(20) unsigned NOT NULL,
  origin varchar(10) NOT NULL DEFAULT 'rest',
  bundle_path varchar(255) NULL DEFAULT NULL,
  bundle_size bigint(20) unsigned NOT NULL DEFAULT 0,
  bundle_sha256 char(64) NULL DEFAULT NULL,
  chunks_expected int(10) unsigned NOT NULL DEFAULT 0,
  chunks_received int(10) unsigned NOT NULL DEFAULT 0,
  schema_version varchar(10) NULL DEFAULT NULL,
  source_platform varchar(32) NULL DEFAULT NULL,
  source_tenant varchar(191) NULL DEFAULT NULL,
  progress longtext NULL,
  checkpoint longtext NULL,
  totals longtext NULL,
  report_path varchar(255) NULL DEFAULT NULL,
  error text NULL,
  started_at datetime NULL DEFAULT NULL,
  finished_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
SQL
		,
		'eorb_import_map'         => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_platform varchar(32) NOT NULL,
  entity_type varchar(32) NOT NULL,
  source_id varchar(191) NOT NULL,
  local_type varchar(32) NOT NULL,
  local_id bigint(20) unsigned NOT NULL,
  source_hash char(64) NOT NULL,
  local_hash char(64) NULL DEFAULT NULL,
  import_run_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source (source_platform,entity_type,source_id),
  KEY local (local_type,local_id)
SQL
		,
		'eorb_exports'            => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  type varchar(32) NOT NULL,
  report_id bigint(20) unsigned NULL DEFAULT NULL,
  name varchar(191) NOT NULL DEFAULT '',
  params longtext NULL,
  status varchar(10) NOT NULL DEFAULT 'queued',
  file_path varchar(255) NULL DEFAULT NULL,
  row_count int(10) unsigned NOT NULL DEFAULT 0,
  error text NULL,
  created_at datetime NOT NULL,
  finished_at datetime NULL DEFAULT NULL,
  expires_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY user_status (user_id,status),
  KEY report_id (report_id),
  KEY expires_at (expires_at)
SQL
		,
		'eorb_contents'           => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NULL DEFAULT NULL,
  doc longtext NOT NULL,
  schema_version smallint(5) unsigned NOT NULL DEFAULT 1,
  version int(10) unsigned NOT NULL DEFAULT 1,
  content_hash char(64) NOT NULL DEFAULT '',
  seo longtext NULL,
  analysis longtext NULL,
  featured_image_id bigint(20) unsigned NULL DEFAULT NULL,
  featured_image_alt varchar(250) NOT NULL DEFAULT '',
  featured_image_caption text NULL,
  featured_image_source varchar(10) NULL DEFAULT NULL,
  word_count int(10) unsigned NOT NULL DEFAULT 0,
  open_suggestions smallint(5) unsigned NOT NULL DEFAULT 0,
  sync_state varchar(10) NOT NULL DEFAULT 'pending',
  sync_error text NULL,
  synced_at datetime NULL DEFAULT NULL,
  synced_hash char(64) NULL DEFAULT NULL,
  detached_at datetime NULL DEFAULT NULL,
  detached_by bigint(20) unsigned NULL DEFAULT NULL,
  detach_reason text NULL,
  editing_user_id bigint(20) unsigned NULL DEFAULT NULL,
  editing_at datetime NULL DEFAULT NULL,
  locale varchar(20) NULL DEFAULT NULL,
  translation_group bigint(20) unsigned NULL DEFAULT NULL,
  hold_sync tinyint(1) unsigned NOT NULL DEFAULT 0,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY task_id (task_id),
  KEY post_id (post_id),
  KEY sync_state (sync_state),
  KEY featured_image_id (featured_image_id)
SQL
		,
		'eorb_content_versions'   => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  content_id bigint(20) unsigned NOT NULL,
  version int(10) unsigned NOT NULL,
  doc longtext NOT NULL,
  title varchar(200) NOT NULL DEFAULT '',
  label varchar(100) NOT NULL DEFAULT '',
  step_event varchar(32) NULL DEFAULT NULL,
  step_id bigint(20) unsigned NULL DEFAULT NULL,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY content_version (content_id,version),
  KEY created_at (created_at)
SQL
		,
		'eorb_watchers'           => <<<'SQL'
  object_type varchar(10) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  source varchar(8) NOT NULL DEFAULT 'manual',
  created_at datetime NOT NULL,
  PRIMARY KEY  (object_type,object_id,user_id),
  KEY user_id (user_id,object_type)
SQL
		,
		'eorb_task_links'         => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL,
  linked_task_id bigint(20) unsigned NOT NULL,
  type varchar(12) NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY link (task_id,linked_task_id,type),
  KEY linked_task_id (linked_task_id)
SQL
		,
		'eorb_attachments'        => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(10) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  attachment_id bigint(20) unsigned NOT NULL,
  kind varchar(8) NOT NULL DEFAULT 'upload',
  added_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY object_attachment (object_type,object_id,attachment_id),
  KEY attachment_id (attachment_id)
SQL
		,
		'eorb_templates'          => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(10) NOT NULL,
  name varchar(191) NOT NULL,
  description text NULL,
  payload longtext NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY type_deleted (type,deleted_at)
SQL
		,
		'eorb_preview_copies'     => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL,
  site_id bigint(20) unsigned NOT NULL DEFAULT 0,
  remote_post_id bigint(20) unsigned NULL DEFAULT NULL,
  content_hash char(64) NULL DEFAULT NULL,
  last_previewed_at datetime NOT NULL,
  cleanup_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY task_site (task_id,site_id),
  KEY cleanup_at (cleanup_at,deleted_at)
SQL
		,
		'eorb_metrics_dims'       => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  metric_date date NOT NULL,
  source varchar(8) NOT NULL,
  dimension varchar(20) NOT NULL,
  value varchar(191) NOT NULL,
  pageviews int(10) unsigned NOT NULL DEFAULT 0,
  users int(10) unsigned NOT NULL DEFAULT 0,
  engagement_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
  key_events decimal(14,2) NOT NULL DEFAULT 0,
  sessions int(10) unsigned NOT NULL DEFAULT 0,
  engaged_sessions int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  ctr decimal(7,6) NOT NULL DEFAULT 0,
  position decimal(8,3) NOT NULL DEFAULT 0,
  synced_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY post_date_dim (post_id,metric_date,source,dimension,value),
  KEY dim_date (dimension,metric_date)
SQL
		,
		'eorb_reports'            => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  owner_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL,
  name varchar(80) NOT NULL,
  screen varchar(32) NOT NULL DEFAULT '',
  state longtext NOT NULL,
  shared_roles longtext NULL,
  shared_users longtext NULL,
  is_shared tinyint(1) unsigned NOT NULL DEFAULT 0,
  last_run_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY owner_kind (owner_id,kind),
  KEY is_shared (is_shared,kind)
SQL
		,
		'eorb_brand_terms'        => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL,
  term varchar(191) NOT NULL,
  term_normalized varchar(191) NOT NULL,
  replacement varchar(191) NOT NULL DEFAULT '',
  reason varchar(255) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY kind_term (kind,term_normalized)
SQL
		,
		'eorb_integration_errors' => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(64) NOT NULL,
  site_id bigint(20) unsigned NULL DEFAULT NULL,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  target_id bigint(20) unsigned NULL DEFAULT NULL,
  group_key char(40) NOT NULL,
  message text NOT NULL,
  detail longtext NULL,
  occurrences int(10) unsigned NOT NULL DEFAULT 1,
  first_at datetime NOT NULL,
  last_at datetime NOT NULL,
  resolved_at datetime NULL DEFAULT NULL,
  resolved_by bigint(20) unsigned NULL DEFAULT NULL,
  note text NULL,
  PRIMARY KEY  (id),
  KEY group_open (group_key,resolved_at),
  KEY site_last (site_id,last_at),
  KEY resolved_last (resolved_at,last_at)
SQL
		,
		'eorb_feeds'              => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  slug varchar(60) NOT NULL,
  formats varchar(20) NOT NULL DEFAULT 'rss',
  selection longtext NOT NULL,
  item_count smallint(5) unsigned NOT NULL DEFAULT 20,
  content_mode varchar(8) NOT NULL DEFAULT 'excerpt',
  include_image tinyint(1) unsigned NOT NULL DEFAULT 1,
  extensions longtext NULL,
  visibility varchar(8) NOT NULL DEFAULT 'public',
  token_hash char(64) NULL DEFAULT NULL,
  token_last4 char(4) NULL DEFAULT NULL,
  token_rotated_at datetime NULL DEFAULT NULL,
  settings_version int(10) unsigned NOT NULL DEFAULT 1,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY deleted_at (deleted_at)
SQL
		,
		'eorb_teams'              => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  slug varchar(100) NOT NULL,
  description text NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY deleted_at (deleted_at)
SQL
		,
		'eorb_team_members'       => <<<'SQL'
  team_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  added_by bigint(20) unsigned NOT NULL DEFAULT 0,
  added_at datetime NOT NULL,
  PRIMARY KEY  (team_id,user_id),
  KEY user_id (user_id)
SQL
		,
		'eorb_step_reviews'       => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  step_run_id bigint(20) unsigned NOT NULL,
  reviewer_key varchar(64) NOT NULL,
  name varchar(100) NOT NULL DEFAULT '',
  assignee longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  decided_by bigint(20) unsigned NULL DEFAULT NULL,
  decided_at datetime NULL DEFAULT NULL,
  comment_id bigint(20) unsigned NULL DEFAULT NULL,
  content_hash char(64) NULL DEFAULT NULL,
  rule_result varchar(10) NOT NULL DEFAULT 'applies',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY run_reviewer (step_run_id,reviewer_key),
  KEY decided_by (decided_by),
  KEY status (status)
SQL
		,
		'eorb_check_results'      => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL,
  content_version int(10) unsigned NOT NULL DEFAULT 0,
  content_hash char(64) NOT NULL DEFAULT '',
  check_key varchar(20) NOT NULL,
  run_trigger varchar(10) NOT NULL DEFAULT 'manual',
  status varchar(10) NOT NULL DEFAULT 'ok',
  score smallint(5) unsigned NULL DEFAULT NULL,
  issues smallint(5) unsigned NOT NULL DEFAULT 0,
  result longtext NULL,
  run_by bigint(20) unsigned NOT NULL DEFAULT 0,
  agent_client_id bigint(20) unsigned NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY task_check (task_id,check_key,id),
  KEY content_hash (content_hash)
SQL
		,
		'eorb_disclosure_rules'   => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  slug varchar(100) NOT NULL,
  when_rules longtext NOT NULL,
  text text NOT NULL,
  mode varchar(8) NOT NULL DEFAULT 'check',
  position varchar(5) NOT NULL DEFAULT 'end',
  sort smallint(5) unsigned NOT NULL DEFAULT 0,
  active tinyint(1) unsigned NOT NULL DEFAULT 1,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY active_sort (active,sort)
SQL
		,
		'eorb_ai_provenance'      => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL,
  content_version int(10) unsigned NOT NULL DEFAULT 0,
  feature varchar(32) NOT NULL,
  part varchar(16) NOT NULL,
  chars int(10) unsigned NOT NULL DEFAULT 0,
  accepted_by bigint(20) unsigned NOT NULL DEFAULT 0,
  agent_client_id bigint(20) unsigned NULL DEFAULT NULL,
  provider varchar(20) NOT NULL DEFAULT '',
  model varchar(64) NOT NULL DEFAULT '',
  usage_id bigint(20) unsigned NULL DEFAULT NULL,
  attachment_id bigint(20) unsigned NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY task_id (task_id,id),
  KEY agent_client_id (agent_client_id)
SQL
		,
		'eorb_content_decay'      => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  status varchar(16) NOT NULL DEFAULT 'open',
  flagged_on varchar(6) NOT NULL DEFAULT 'clicks',
  window_days smallint(5) unsigned NOT NULL DEFAULT 28,
  clicks_before int(10) unsigned NOT NULL DEFAULT 0,
  clicks_now int(10) unsigned NOT NULL DEFAULT 0,
  views_before int(10) unsigned NOT NULL DEFAULT 0,
  views_now int(10) unsigned NOT NULL DEFAULT 0,
  position_before decimal(6,2) NULL DEFAULT NULL,
  position_now decimal(6,2) NULL DEFAULT NULL,
  change_pct decimal(5,2) NOT NULL DEFAULT 0,
  seasonal tinyint(1) unsigned NOT NULL DEFAULT 0,
  queries longtext NULL,
  recovered_streak tinyint(3) unsigned NOT NULL DEFAULT 0,
  refresh_task_id bigint(20) unsigned NULL DEFAULT NULL,
  dismissed_by bigint(20) unsigned NULL DEFAULT NULL,
  dismissed_until datetime NULL DEFAULT NULL,
  dismiss_reason text NULL,
  detected_at datetime NOT NULL,
  last_scan_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY post_status (post_id,status),
  KEY status_change (status,change_pct),
  KEY refresh_task_id (refresh_task_id)
SQL
		,
		'eorb_auth_tokens'        => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  purpose varchar(16) NOT NULL,
  token_hash char(64) NOT NULL,
  created_by bigint(20) unsigned NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  used_at datetime NULL DEFAULT NULL,
  revoked_at datetime NULL DEFAULT NULL,
  request_ip_hash char(64) NULL DEFAULT NULL,
  request_agent varchar(120) NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY user_purpose (user_id,purpose,used_at),
  KEY expires_at (expires_at)
SQL
		,
	);

	/**
	 * Unprefixed names of every table in the schema, in data-model order.
	 *
	 * @return array<int, string>
	 */
	public static function table_names(): array {
		return array_keys( self::TABLES );
	}

	/**
	 * The CREATE TABLE statement of every table, keyed by unprefixed name, ready for dbDelta.
	 *
	 * @param string|null $prefix          Table prefix; the current site's `$wpdb->prefix` when null.
	 * @param string|null $charset_collate Charset and collation clause; `$wpdb->get_charset_collate()` when null.
	 * @return array<string, string>
	 */
	public static function tables( ?string $prefix = null, ?string $charset_collate = null ): array {
		global $wpdb;

		$prefix          = $prefix ?? $wpdb->prefix;
		$charset_collate = $charset_collate ?? $wpdb->get_charset_collate();
		$statements      = array();

		foreach ( self::TABLES as $name => $body ) {
			$statements[ $name ] = trim( "CREATE TABLE {$prefix}{$name} (\n{$body}\n) {$charset_collate}" );
		}

		return $statements;
	}
}
