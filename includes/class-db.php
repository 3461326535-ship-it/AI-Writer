<?php
/**
 * 数据库管理：版本化迁移、表结构校验与一次性升级。
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_DB {

    const TABLE_GROUPS         = 'lisun_ai_writer_groups';
    const TABLE_GROUP_PRODUCTS = 'lisun_ai_writer_group_products';
    const TABLE_LOGS           = 'lisun_ai_writer_logs';
    const TABLE_JOBS           = 'lisun_ai_writer_jobs';
const TABLE_API_CALLS      = 'lisun_ai_writer_api_calls';
const TABLE_INVENTORY      = 'lisun_ai_writer_inventory';
const TABLE_PLAN_SLOTS     = 'lisun_ai_writer_plan_slots';
const TABLE_PLAN_PRODUCTS  = 'lisun_ai_writer_plan_products';

const DB_VERSION = '2.15.0';

    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . $name;
    }

    /**
     * Expected columns and indexes are checked after dbDelta because dbDelta
     * returns messages but does not fail loudly on every DDL error.
     */
    private static function expected_schema() {
        return array(
            self::TABLE_GROUPS => array(
                'columns' => array(
                    'id', 'name', 'slug', 'description', 'keywords', 'sort_order',
                    'cron_enabled', 'cron_interval', 'cron_max_posts', 'cron_last_run',
                    'schedule_time', 'schedule_weekday',
                    'cycle_no', 'cycle_completed_at_utc', 'last_scheduled_at_utc',
                    'ai_provider', 'ai_model', 'ai_temperature', 'ai_top_p', 'ai_max_tokens',
                    'image_source_mode', 'image_folder_fallback', 'youtube_playlist',
                    'created_at', 'updated_at',
                ),
                'indexes' => array('PRIMARY', 'slug'),
            ),
            self::TABLE_GROUP_PRODUCTS => array(
                'columns' => array('id', 'group_id', 'product_id', 'added_at'),
                'indexes' => array('PRIMARY', 'group_product', 'product_id'),
            ),
            self::TABLE_LOGS => array(
                'columns' => array('id', 'level', 'message', 'context', 'product_id', 'post_id', 'tokens', 'created_at'),
                'indexes' => array('PRIMARY', 'level', 'product_id', 'post_id', 'created_at'),
            ),
            self::TABLE_JOBS => array(
                'columns' => array(
                    'id', 'active_key', 'group_id', 'product_id', 'language', 'cycle_no',
                    'trigger_type', 'requested_by', 'status', 'attempt', 'max_attempts',
                    'available_at_utc', 'lease_owner', 'lease_expires_at_utc', 'provider', 'model',
                    'config_snapshot', 'post_id', 'last_error_code', 'last_error_message',
                    'created_at_utc', 'updated_at_utc',
                ),
                'indexes' => array('PRIMARY', 'active_key', 'status_available', 'lease_expiry', 'product_language', 'group_cycle', 'post_id'),
            ),
            self::TABLE_API_CALLS => array(
                'columns' => array(
                    'id', 'job_id', 'post_id', 'product_id', 'operation', 'provider',
                    'model_requested', 'model_returned', 'attempt_count', 'http_code', 'status',
                    'finish_reason', 'prompt_tokens', 'completion_tokens', 'cached_tokens',
                    'total_tokens', 'latency_ms', 'error_code', 'error_message',
                    'estimated_cost_cny', 'cost_basis', 'created_at_utc',
                ),
                'indexes' => array('PRIMARY', 'job_id', 'post_id', 'provider_model', 'created_at_utc', 'operation_status'),
            ),
            self::TABLE_INVENTORY => array(
                'columns' => array(
                    'id', 'product_id', 'language', 'keyword', 'keyword_hash', 'status', 'is_sample',
                    'reserved_job_id', 'used_post_id', 'used_at_utc', 'created_at_utc', 'updated_at_utc',
                ),
                'indexes' => array('PRIMARY', 'product_language_hash', 'status_product'),
            ),
            self::TABLE_PLAN_SLOTS => array(
                'columns' => array('id', 'plan_date', 'slot_key', 'slot_time', 'status', 'reason', 'job_id', 'product_id', 'inventory_id', 'retry_count', 'last_retry_at_utc', 'created_at_utc', 'updated_at_utc'),
                'indexes' => array('PRIMARY', 'date_slot', 'job_id'),
            ),
            self::TABLE_PLAN_PRODUCTS => array(
                'columns' => array('id', 'product_id', 'language', 'active', 'created_at_utc', 'updated_at_utc'),
                'indexes' => array('PRIMARY', 'product_language', 'active_language'),
            ),
        );
    }

    /**
     * 创建/升级所有表。只有完整校验通过才返回 true。
     */
    public static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $groups_table  = $wpdb->prefix . self::TABLE_GROUPS;
        $gp_table      = $wpdb->prefix . self::TABLE_GROUP_PRODUCTS;
        $logs_table    = $wpdb->prefix . self::TABLE_LOGS;
        $jobs_table    = $wpdb->prefix . self::TABLE_JOBS;
        $calls_table   = $wpdb->prefix . self::TABLE_API_CALLS;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql_groups = "CREATE TABLE {$groups_table} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            slug VARCHAR(100) NOT NULL,
            description TEXT,
            keywords TEXT,
            sort_order INT DEFAULT 0,
            cron_enabled TINYINT(1) DEFAULT 0,
            cron_interval VARCHAR(20) DEFAULT 'daily',
            cron_max_posts INT DEFAULT 0,
            cron_last_run DATETIME DEFAULT NULL,
            schedule_time VARCHAR(5) NOT NULL DEFAULT '09:00',
            schedule_weekday TINYINT UNSIGNED NOT NULL DEFAULT 1,
            cycle_no INT UNSIGNED NOT NULL DEFAULT 1,
            cycle_completed_at_utc DATETIME DEFAULT NULL,
            last_scheduled_at_utc DATETIME DEFAULT NULL,
            ai_provider VARCHAR(20) DEFAULT '',
            ai_model VARCHAR(100) DEFAULT '',
            ai_temperature DECIMAL(3,2) DEFAULT NULL,
            ai_top_p DECIMAL(3,2) DEFAULT NULL,
            ai_max_tokens INT DEFAULT NULL,
            image_source_mode VARCHAR(20) NOT NULL DEFAULT 'product',
            image_folder_fallback TINYINT(1) NOT NULL DEFAULT 1,
            youtube_playlist VARCHAR(500) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY  slug (slug)
        ) {$charset_collate}";

        $sql_group_products = "CREATE TABLE {$gp_table} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_id INT UNSIGNED NOT NULL,
            product_id BIGINT(20) UNSIGNED NOT NULL,
            added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY  group_product (group_id, product_id),
            KEY  product_id (product_id)
        ) {$charset_collate}";

        $sql_logs = "CREATE TABLE {$logs_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            level VARCHAR(20) NOT NULL DEFAULT 'info',
            message TEXT NOT NULL,
            context LONGTEXT,
            product_id BIGINT(20) UNSIGNED DEFAULT NULL,
            post_id BIGINT(20) UNSIGNED DEFAULT NULL,
            tokens INT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY  level (level),
            KEY  product_id (product_id),
            KEY  post_id (post_id),
            KEY  created_at (created_at)
        ) {$charset_collate}";

        $sql_jobs = "CREATE TABLE {$jobs_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            active_key CHAR(64) DEFAULT NULL,
            group_id INT UNSIGNED DEFAULT NULL,
            product_id BIGINT(20) UNSIGNED NOT NULL,
            language VARCHAR(10) NOT NULL DEFAULT 'en',
            cycle_no INT UNSIGNED DEFAULT NULL,
            trigger_type VARCHAR(20) NOT NULL DEFAULT 'manual',
            requested_by BIGINT(20) UNSIGNED DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            attempt SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 3,
            available_at_utc DATETIME NOT NULL,
            lease_owner CHAR(36) DEFAULT NULL,
            lease_expires_at_utc DATETIME DEFAULT NULL,
            provider VARCHAR(30) NOT NULL DEFAULT '',
            model VARCHAR(100) NOT NULL DEFAULT '',
            config_snapshot LONGTEXT,
            post_id BIGINT(20) UNSIGNED DEFAULT NULL,
            last_error_code VARCHAR(64) DEFAULT NULL,
            last_error_message TEXT,
            created_at_utc DATETIME NOT NULL,
            updated_at_utc DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY  active_key (active_key),
            KEY  status_available (status, available_at_utc),
            KEY  lease_expiry (lease_expires_at_utc),
            KEY  product_language (product_id, language),
            KEY  group_cycle (group_id, cycle_no),
            KEY  post_id (post_id)
        ) {$charset_collate}";

        $sql_calls = "CREATE TABLE {$calls_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_id BIGINT(20) UNSIGNED DEFAULT NULL,
            post_id BIGINT(20) UNSIGNED DEFAULT NULL,
            product_id BIGINT(20) UNSIGNED DEFAULT NULL,
            operation VARCHAR(20) NOT NULL DEFAULT 'article',
            provider VARCHAR(30) NOT NULL DEFAULT '',
            model_requested VARCHAR(100) NOT NULL DEFAULT '',
            model_returned VARCHAR(100) NOT NULL DEFAULT '',
            attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            http_code SMALLINT DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'failed',
            finish_reason VARCHAR(50) DEFAULT NULL,
            prompt_tokens INT UNSIGNED DEFAULT NULL,
            completion_tokens INT UNSIGNED DEFAULT NULL,
            cached_tokens INT UNSIGNED DEFAULT NULL,
            total_tokens INT UNSIGNED DEFAULT NULL,
            latency_ms INT UNSIGNED DEFAULT NULL,
            error_code VARCHAR(64) DEFAULT NULL,
            error_message TEXT,
            estimated_cost_cny DECIMAL(16,6) DEFAULT NULL,
            cost_basis VARCHAR(100) DEFAULT NULL,
            created_at_utc DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY  job_id (job_id),
            KEY  post_id (post_id),
            KEY  provider_model (provider, model_returned),
            KEY  created_at_utc (created_at_utc),
            KEY  operation_status (operation, status)
        ) {$charset_collate}";

        $inventory_table = $wpdb->prefix . self::TABLE_INVENTORY;
        $slots_table = $wpdb->prefix . self::TABLE_PLAN_SLOTS;
        $sql_inventory = "CREATE TABLE {$inventory_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            language VARCHAR(10) NOT NULL DEFAULT 'zh',
            keyword VARCHAR(255) NOT NULL,
            keyword_hash CHAR(64) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'available',
            is_sample TINYINT(1) NOT NULL DEFAULT 0,
            reserved_job_id BIGINT UNSIGNED DEFAULT NULL,
            used_post_id BIGINT UNSIGNED DEFAULT NULL,
            used_at_utc DATETIME DEFAULT NULL,
            created_at_utc DATETIME NOT NULL,
            updated_at_utc DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY product_language_hash (product_id, language, keyword_hash),
            KEY status_product (status, product_id)
        ) {$charset_collate}";
        $sql_slots = "CREATE TABLE {$slots_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            plan_date DATE NOT NULL,
            slot_key VARCHAR(32) NOT NULL,
            slot_time VARCHAR(8) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'planning',
            reason VARCHAR(255) DEFAULT NULL,
            job_id BIGINT UNSIGNED DEFAULT NULL,
            product_id BIGINT UNSIGNED DEFAULT NULL,
            inventory_id BIGINT UNSIGNED DEFAULT NULL,
            retry_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_retry_at_utc DATETIME DEFAULT NULL,
            created_at_utc DATETIME NOT NULL,
            updated_at_utc DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY date_slot (plan_date, slot_key),
            KEY job_id (job_id)
        ) {$charset_collate}";
        $members_table = $wpdb->prefix . self::TABLE_PLAN_PRODUCTS;
        $sql_members = "CREATE TABLE {$members_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            language VARCHAR(10) NOT NULL DEFAULT 'zh',
            active TINYINT(1) NOT NULL DEFAULT 0,
            created_at_utc DATETIME NOT NULL,
            updated_at_utc DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY product_language (product_id, language),
            KEY active_language (active, language)
        ) {$charset_collate}";

        dbDelta($sql_groups);
        dbDelta($sql_group_products);
        dbDelta($sql_logs);
        dbDelta($sql_jobs);
        dbDelta($sql_calls);
        dbDelta($sql_inventory);
        dbDelta($sql_slots);
        dbDelta($sql_members);

        delete_transient('lisun_ai_writer_tables_ok');
        return self::verify_schema();
    }

    /**
     * Verify actual tables/columns/indexes rather than trusting dbDelta.
     */
    public static function verify_schema() {
        global $wpdb;

        foreach (self::expected_schema() as $name => $expected) {
            $table = $wpdb->prefix . $name;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($found !== $table) {
                return false;
            }

            $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0);
            foreach ($expected['columns'] as $column) {
                if (!in_array($column, $columns, true)) {
                    error_log("[LISUN AI Writer] schema missing column {$table}.{$column}");
                    return false;
                }
            }

            $index_rows = $wpdb->get_results("SHOW INDEX FROM `{$table}`", ARRAY_A);
            $indexes = array();
            foreach ((array) $index_rows as $row) {
                if (isset($row['Key_name'])) {
                    $indexes[] = $row['Key_name'];
                }
            }
            foreach ($expected['indexes'] as $index) {
                if (!in_array($index, $indexes, true)) {
                    error_log("[LISUN AI Writer] schema missing index {$table}.{$index}");
                    return false;
                }
            }
        }

        return true;
    }

    public static function maybe_create_tables() {
        global $wpdb;

        $stored_version = (string) get_option('lisun_ai_writer_db_version', '0');
        $cached = get_transient('lisun_ai_writer_tables_ok');
        if ($cached === '1' && version_compare($stored_version, self::DB_VERSION, '>=')) {
            return true;
        }

        $ok = self::verify_schema();
        if (!$ok || version_compare($stored_version, self::DB_VERSION, '<')) {
            $previous_suppress = $wpdb->suppress_errors(false);
            $ok = self::create_tables();
            $wpdb->suppress_errors($previous_suppress);

            if (!$ok) {
                error_log('[LISUN AI Writer] 数据库结构升级失败，版本号未推进。');
                delete_transient('lisun_ai_writer_tables_ok');
                return false;
            }

            try {
                self::run_upgrades($stored_version);
            } catch (Throwable $e) {
                error_log('[LISUN AI Writer] 数据升级异常: ' . $e->getMessage());
                delete_transient('lisun_ai_writer_tables_ok');
                return false;
            }

            update_option('lisun_ai_writer_db_version', self::DB_VERSION);
        }

        if (class_exists('LISUN_AI_Writer_Capabilities')) {
            LISUN_AI_Writer_Capabilities::install();
        }

        set_transient('lisun_ai_writer_tables_ok', '1', HOUR_IN_SECONDS);
        return true;
    }

    /**
     * One-time data migrations. All operations are idempotent.
     */
    private static function run_upgrades($from_version) {
        global $wpdb;

        if (version_compare($from_version, '2.8.0', '<')) {
            $groups_table = $wpdb->prefix . self::TABLE_GROUPS;
            $groups = $wpdb->get_results("SELECT * FROM `{$groups_table}`", ARRAY_A);
            foreach ((array) $groups as $group) {
                if (!empty($group['cron_last_run']) && empty($group['last_scheduled_at_utc'])) {
                    try {
                        $dt = new DateTimeImmutable($group['cron_last_run'], wp_timezone());
                        $utc = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                        $wpdb->update(
                            $groups_table,
                            array('last_scheduled_at_utc' => $utc),
                            array('id' => (int) $group['id']),
                            array('%s'),
                            array('%d')
                        );
                    } catch (Exception $e) {
                        // An unparseable legacy date leaves the group due immediately.
                    }
                }
            }

            // Resolve legacy model-only group rows into an explicit provider/model pair.
            $groups = $wpdb->get_results("SELECT * FROM `{$groups_table}`", ARRAY_A);
            $provider_models = array();
            foreach (array_keys(LISUN_AI_Writer_AI_Provider::get_available_providers()) as $provider_key) {
                $api = LISUN_AI_Writer_AI_Provider::factory($provider_key, array());
                if ($api) {
                    $provider_models[$provider_key] = array_keys($api->get_models());
                }
            }
            foreach ((array) $groups as $group) {
                $provider = sanitize_key($group['ai_provider'] ?? '');
                $model = trim((string) ($group['ai_model'] ?? ''));
                if ($provider !== '' && !isset($provider_models[$provider])) {
                    $provider = '';
                }
                if ($provider === '' && $model !== '') {
                    $matches = array();
                    foreach ($provider_models as $pkey => $models) {
                        if (in_array($model, $models, true)) {
                            $matches[] = $pkey;
                        }
                    }
                    if (count($matches) === 1) {
                        $provider = $matches[0];
                    } else {
                        $model = '';
                    }
                }
                if ($provider !== '' && $model !== '' && !in_array($model, $provider_models[$provider], true)) {
                    $model = '';
                }
                if ($provider !== ($group['ai_provider'] ?? '') || $model !== ($group['ai_model'] ?? '')) {
                    $wpdb->update(
                        $groups_table,
                        array('ai_provider' => $provider, 'ai_model' => $model),
                        array('id' => (int) $group['id']),
                        array('%s', '%s'),
                        array('%d')
                    );
                }
            }

            // Hash an existing external cron token; the raw token is never retained.
            $options = get_option('lisun_ai_writer_settings', array());
            if (is_array($options)) {
                $changed = false;
                if (!empty($options['external_cron_token']) && empty($options['external_cron_token_hash'])) {
                    $options['external_cron_token_hash'] = hash('sha256', (string) $options['external_cron_token']);
                    $options['external_cron_token'] = '';
                    $changed = true;
                }
                if (!empty($options['default_status']) && $options['default_status'] !== 'draft') {
                    $options['default_status'] = 'draft';
                    $changed = true;
                }
                if ($changed) {
                    update_option('lisun_ai_writer_settings', $options);
                }
            }

            self::backfill_group_meta();
        }

        if (version_compare($from_version, '2.10.0', '<')) {
            // Move the former global image-pool choice onto each existing group
            // once, preserving what the operator had already selected.
            $options = get_option('lisun_ai_writer_settings', array());
            if (!is_array($options)) {
                $options = array();
            }
            $mode = isset($options['image_source_mode']) && in_array($options['image_source_mode'], array('product', 'wpmf_model'), true)
                ? $options['image_source_mode'] : 'product';
            $fallback = array_key_exists('image_folder_fallback', $options) ? (!empty($options['image_folder_fallback']) ? 1 : 0) : 1;
            $groups_table = $wpdb->prefix . self::TABLE_GROUPS;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$groups_table}` SET image_source_mode = %s, image_folder_fallback = %d",
                $mode,
                $fallback
            ));
            unset($options['image_source_mode'], $options['image_folder_fallback']);
            update_option('lisun_ai_writer_settings', $options);
        }
        if (version_compare($from_version, '2.12.0', '<') && class_exists('LISUN_AI_Writer_Api_Ledger')) {
            LISUN_AI_Writer_Api_Ledger::refresh_estimated_costs();
        }
        if (version_compare($from_version, '2.13.0', '<')) {
            update_option('lisun_ai_writer_inventory_cutover', '1', false);
            if (class_exists('LISUN_AI_Writer_Inventory_Planner')) {
                LISUN_AI_Writer_Inventory_Planner::migrate_legacy_product_keywords();
            }
        }
        if (version_compare($from_version, '2.14.0', '<')) {
            // Existing inventory must be explicitly opted into the plan.
            $inv = $wpdb->prefix . self::TABLE_INVENTORY;
            $members = $wpdb->prefix . self::TABLE_PLAN_PRODUCTS;
            $existing = $wpdb->get_results("SELECT DISTINCT product_id, language FROM {$inv}", ARRAY_A);
            $now = gmdate('Y-m-d H:i:s');
            foreach ((array) $existing as $r) {
                $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$members} (product_id,language,active,created_at_utc,updated_at_utc) VALUES (%d,%s,0,%s,%s)", (int) $r['product_id'], $r['language'], $now, $now));
            }
        }
        if (version_compare($from_version, '2.15.0', '<')) {
            self::migrate_legacy_group_playlists();
        }
    }

    /** Carry retired group playlists to each member product, without overwriting product-specific values. */
    public static function migrate_legacy_group_playlists() {
        global $wpdb;
        $groups = $wpdb->prefix . self::TABLE_GROUPS;
        $members = $wpdb->prefix . self::TABLE_GROUP_PRODUCTS;
        $rows = $wpdb->get_results("SELECT id,youtube_playlist FROM {$groups} WHERE youtube_playlist IS NOT NULL AND youtube_playlist <> ''", ARRAY_A);
        foreach ((array) $rows as $group) {
            $playlist = trim((string) $group['youtube_playlist']);
            if ($playlist === '') continue;
            $ids = (array) $wpdb->get_col($wpdb->prepare("SELECT product_id FROM {$members} WHERE group_id=%d", (int) $group['id']));
            foreach ($ids as $pid) {
                $pid = (int) $pid;
                if ($pid <= 0 || get_post_meta($pid, '_lisun_ai_youtube_playlist', true) === '') {
                    if ($pid > 0 && get_post($pid)) update_post_meta($pid, '_lisun_ai_youtube_playlist', $playlist);
                }
            }
        }
    }

    /**
     * New posts record the group that produced them. For old posts we can only
     * infer safely when the product belongs to exactly one group.
     */
    private static function backfill_group_meta() {
        global $wpdb;
        $posts = $wpdb->get_results(
            "SELECT p.ID, pm.meta_value AS product_id
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_lisun_product_id'
             LEFT JOIN {$wpdb->postmeta} pg ON p.ID = pg.post_id AND pg.meta_key = '_lisun_group_id'
             WHERE pg.post_id IS NULL",
            ARRAY_A
        );
        if (!$posts) {
            return;
        }
        foreach ($posts as $row) {
            $product_id = (int) $row['product_id'];
            $groups = LISUN_AI_Writer_Product_Group::get_groups_for_product($product_id);
            if (count($groups) === 1) {
                update_post_meta((int) $row['ID'], '_lisun_group_id', (int) $groups[0]['id']);
            }
        }
    }
}
