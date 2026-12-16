<?php
/**
 * 数据库管理
 *
 * 创建插件所需的数据库表，在激活时运行
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_DB {

    /**
     * 表名常量（不含前缀）
     */
    const TABLE_GROUPS         = 'lisun_ai_writer_groups';
    const TABLE_GROUP_PRODUCTS = 'lisun_ai_writer_group_products';
    const TABLE_LOGS           = 'lisun_ai_writer_logs';

    /**
     * 数据库版本（用于升级）
     */
    const DB_VERSION = '2.7.0';

    /**
     * 创建/升级所有表
     *
     * dbDelta() 对 SQL 格式极其严格：
     * - 每个字段独占一行
     * - PRIMARY KEY / KEY / UNIQUE KEY 后必须 两个空格 再跟括号
     * - 语句末尾不要分号（dbDelta 会自行处理）
     */
    public static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $groups_table  = $wpdb->prefix . self::TABLE_GROUPS;
        $gp_table      = $wpdb->prefix . self::TABLE_GROUP_PRODUCTS;
        $logs_table    = $wpdb->prefix . self::TABLE_LOGS;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // 1. 产品分组表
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
            ai_provider VARCHAR(20) DEFAULT '',
            ai_model VARCHAR(50) DEFAULT '',
            ai_temperature DECIMAL(3,2) DEFAULT NULL,
            ai_top_p DECIMAL(3,2) DEFAULT NULL,
            ai_max_tokens INT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY  slug (slug)
        ) {$charset_collate}";

        dbDelta($sql_groups);

        // 2. 分组-产品关联表
        $sql_group_products = "CREATE TABLE {$gp_table} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            group_id INT UNSIGNED NOT NULL,
            product_id BIGINT(20) UNSIGNED NOT NULL,
            added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY  group_product (group_id, product_id),
            KEY  product_id (product_id)
        ) {$charset_collate}";

        dbDelta($sql_group_products);

        // 3. 生成日志表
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

        dbDelta($sql_logs);

        // 记录版本 + 清除表状态缓存（确保下次 maybe_create_tables 重新检查）
        update_option('lisun_ai_writer_db_version', self::DB_VERSION);
        delete_transient('lisun_ai_writer_tables_ok');
    }

    /**
     * 获取带前缀的完整表名
     */
    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . $name;
    }

    /**
     * 检查所有表是否存在 + 版本是否最新，缺一则全建（后台加载 + AJAX 前调用）
     *
     * @return bool 所有表是否已就绪
     */
    public static function maybe_create_tables() {
        global $wpdb;

        // 短暂存缓存（1 小时），避免每次 admin_init 都执行 SHOW TABLES 查询
        $cache_key = 'lisun_ai_writer_tables_ok';
        $cached = get_transient($cache_key);
        if ($cached === '1') {
            return true;
        }

        $stored_version = get_option('lisun_ai_writer_db_version', '0');

        $tables = array(
            self::TABLE_GROUPS,
            self::TABLE_GROUP_PRODUCTS,
            self::TABLE_LOGS,
        );

        $all_ok = true;
        foreach ($tables as $name) {
            $full = $wpdb->prefix . $name;
            // esc_like() 防止 $wpdb->prefix 中的 _ 被当作 LIKE 单字符通配符
            $exists = $wpdb->get_var(
                $wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($full))
            );
            if ($exists !== $full) {
                $all_ok = false;
                break;
            }
        }

        // 表缺失 或 版本落后 → 运行 create_tables（dbDelta 幂等，可重复执行）
        if (!$all_ok || version_compare($stored_version, self::DB_VERSION, '<')) {
            $wpdb->suppress_errors(false);
            self::create_tables();
            $wpdb->suppress_errors(true);

            // 二次确认
            foreach ($tables as $name) {
                $full = $wpdb->prefix . $name;
                $exists = $wpdb->get_var(
                    $wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($full))
                );
                if ($exists !== $full) {
                    error_log('[LISUN AI Writer] 建表失败: ' . $full . ' — 请检查 MySQL 权限');
                    delete_transient($cache_key);
                    return false;
                }
            }
        }

        // 缓存成功结果，减少后续开销（每次 dbDelta 或设置变更时由 create_tables 隐式刷新）
        set_transient($cache_key, '1', HOUR_IN_SECONDS);
        return true;
    }
}
