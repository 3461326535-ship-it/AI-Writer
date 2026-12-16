<?php
/**
 * 日志系统
 *
 * 四级日志：DEBUG < INFO < WARNING < ERROR
 * 支持按级别、产品、时间筛选
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Logger {

    const LEVEL_DEBUG   = 'debug';
    const LEVEL_INFO    = 'info';
    const LEVEL_WARNING = 'warning';
    const LEVEL_ERROR   = 'error';

    /**
     * 级别权重（用于筛选）
     */
    private static $level_weights = array(
        'debug'   => 0,
        'info'    => 1,
        'warning' => 2,
        'error'   => 3,
    );

    /**
     * 日志开关缓存（避免每次 log() 都 new Settings + get_option）
     * null = 未初始化，之后为 bool
     */
    private static $logging_enabled = null;

    /**
     * 记录日志
     *
     * @param string $level      级别
     * @param string $message    消息文本
     * @param array  $context    上下文数据（产品ID、文章ID、额外信息）
     * @return int|false         日志ID
     */
    public static function log($level, $message, $context = array()) {
        global $wpdb;

        $level = strtolower($level);
        if (!isset(self::$level_weights[$level])) {
            $level = self::LEVEL_INFO;
        }

        // 检查日志开关：关闭时仅 ERROR/WARNING 写入 error_log，不写 DB
        // 使用静态缓存避免每次调用都 new Settings + get_option
        if (self::$logging_enabled === null) {
            $settings = new LISUN_AI_Writer_Settings();
            self::$logging_enabled = $settings->is_logging_enabled();
        }
        if (!self::$logging_enabled && !in_array($level, array(self::LEVEL_ERROR, self::LEVEL_WARNING), true)) {
            return false;
        }

        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_LOGS);

        // 从 context 中提取 tokens（用于高性能聚合统计）
        $tokens = null;
        if (!empty($context['tokens'])) {
            $tokens = (int) $context['tokens'];
        }

        $data = array(
            'level'      => $level,
            'message'    => $message,
            'context'    => !empty($context) ? wp_json_encode($context, JSON_UNESCAPED_UNICODE) : null,
            'product_id' => isset($context['product_id']) ? (int) $context['product_id'] : null,
            'post_id'    => isset($context['post_id']) ? (int) $context['post_id'] : null,
            'tokens'     => $tokens,
            'created_at' => current_time('mysql'),
        );

        $result = $wpdb->insert($table, $data);

        if ($result === false) {
            error_log('[LISUN AI Writer Logger] DB Insert Error: ' . $wpdb->last_error);
            return false;
        }

        // Debug 模式也写入 error_log
        if ($level === self::LEVEL_ERROR || $level === self::LEVEL_WARNING) {
            $ctx_str = !empty($context) ? ' | ' . wp_json_encode($context, JSON_UNESCAPED_UNICODE) : '';
            error_log("[LISUN AI Writer] [{$level}] {$message}{$ctx_str}");
        }

        return $wpdb->insert_id;
    }

    // ==================== 便捷方法 ====================

    public static function debug($message, $context = array()) {
        return self::log(self::LEVEL_DEBUG, $message, $context);
    }

    public static function info($message, $context = array()) {
        return self::log(self::LEVEL_INFO, $message, $context);
    }

    public static function warning($message, $context = array()) {
        return self::log(self::LEVEL_WARNING, $message, $context);
    }

    public static function error($message, $context = array()) {
        return self::log(self::LEVEL_ERROR, $message, $context);
    }

    // ==================== 查询方法 ====================

    /**
     * 获取日志列表（分页+筛选）
     *
     * @param array $filters level, product_id, post_id, date_from, date_to, search
     * @param int   $page
     * @param int   $per_page
     * @return array ['logs' => [...], 'total' => int, 'pages' => int]
     */
    public static function get_logs($filters = array(), $page = 1, $per_page = 50) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_LOGS);

        $where = array('1=1');
        $values = array();

        // 级别筛选
        if (!empty($filters['level'])) {
            if (is_array($filters['level'])) {
                $placeholders = array_fill(0, count($filters['level']), '%s');
                $where[] = 'level IN (' . implode(',', $placeholders) . ')';
                $values = array_merge($values, $filters['level']);
            } else {
                $where[] = 'level = %s';
                $values[] = $filters['level'];
            }
        }

        // 产品筛选
        if (!empty($filters['product_id'])) {
            $where[] = 'product_id = %d';
            $values[] = (int) $filters['product_id'];
        }

        // 文章筛选
        if (!empty($filters['post_id'])) {
            $where[] = 'post_id = %d';
            $values[] = (int) $filters['post_id'];
        }

        // 日期范围
        if (!empty($filters['date_from'])) {
            $where[] = 'created_at >= %s';
            $values[] = $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'created_at <= %s';
            $values[] = $filters['date_to'] . ' 23:59:59';
        }

        // 搜索
        if (!empty($filters['search'])) {
            $where[] = 'message LIKE %s';
            $values[] = '%' . $wpdb->esc_like($filters['search']) . '%';
        }

        $where_clause = implode(' AND ', $where);

        // 总数
        $total = $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where_clause}", $values)
        );

        // 分页
        $offset = ($page - 1) * $per_page;
        $logs = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE {$where_clause} ORDER BY id DESC LIMIT %d OFFSET %d",
                array_merge($values, array($per_page, $offset))
            ),
            ARRAY_A
        );

        return array(
            'logs'       => $logs ?: array(),
            'total'      => (int) $total,
            'pages'      => (int) ceil($total / $per_page),
            'page'       => $page,
        );
    }

    /**
     * 重置日志开关缓存（Settings 变更后调用）
     */
    public static function reset_logging_cache() {
        self::$logging_enabled = null;
    }

    /**
     * 获取日志统计信息
     *
     * @param string $date_from
     * @param string $date_to
     * @return array
     */
    public static function get_stats($date_from = '', $date_to = '') {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_LOGS);

        $where = array('1=1');
        $values = array();

        if ($date_from) {
            $where[] = 'created_at >= %s';
            $values[] = $date_from . ' 00:00:00';
        }
        if ($date_to) {
            $where[] = 'created_at <= %s';
            $values[] = $date_to . ' 23:59:59';
        }

        $where_clause = implode(' AND ', $where);

        // 按级别统计
        $by_level = $wpdb->get_results(
            $wpdb->prepare("SELECT level, COUNT(*) as cnt FROM {$table} WHERE {$where_clause} GROUP BY level", $values),
            ARRAY_A
        );

        // 总数
        $total = $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where_clause}", $values)
        );

        // 成功生成数
        $success = $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where_clause} AND level = 'info'", $values)
        );

        // 失败数
        $errors = $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where_clause} AND level = 'error'", $values)
        );

        // Token 总用量（直接 SQL SUM，避免加载全部 context 到 PHP 内存）
        $total_tokens = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(tokens), 0) FROM {$table} WHERE {$where_clause} AND level = 'info' AND tokens IS NOT NULL",
                $values
            )
        );

        // API 总调用次数（info + error 级别）
        $total_calls = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE {$where_clause} AND level IN ('info','error')",
                $values
            )
        );

        // 错误率
        $error_rate = ($total_calls > 0) ? round(($errors / $total_calls) * 100, 2) : 0;

        // Token 成本估算
        $settings = new LISUN_AI_Writer_Settings();
        $default_provider = $settings->get_default_provider();
        $cost = $settings->calculate_cost($total_tokens, $default_provider);

        return array(
            'total'            => (int) $total,
            'success'          => (int) $success,
            'errors'           => (int) $errors,
            'total_tokens'     => $total_tokens,
            'total_calls'      => $total_calls,
            'error_rate'       => $error_rate,
            'estimated_cost'   => round($cost, 2),
            'currency'         => 'CNY',
            'default_provider' => $default_provider,
            'by_level'         => $by_level ?: array(),
        );
    }

    /**
     * 清理旧日志
     *
     * @param int $days 保留天数
     * @return int      删除条数
     */
    public static function cleanup($days = 30) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_LOGS);

        return $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY) AND level = 'debug'",
                $days
            )
        );
    }

    /**
     * 获取日志级别列表
     */
    public static function get_levels() {
        return array(
            self::LEVEL_DEBUG   => __('Debug', 'lisun-ai-writer'),
            self::LEVEL_INFO    => __('Info', 'lisun-ai-writer'),
            self::LEVEL_WARNING => __('Warning', 'lisun-ai-writer'),
            self::LEVEL_ERROR   => __('Error', 'lisun-ai-writer'),
        );
    }

    /**
     * 级别对应的CSS class
     */
    public static function get_level_class($level) {
        $classes = array(
            'debug'   => 'lisun-log-debug',
            'info'    => 'lisun-log-info',
            'warning' => 'lisun-log-warning',
            'error'   => 'lisun-log-error',
        );
        return $classes[$level] ?? 'lisun-log-info';
    }

    /**
     * 级别对应的图标
     */
    public static function get_level_icon($level) {
        $icons = array(
            'debug'   => '🔍',
            'info'    => '✅',
            'warning' => '⚠️',
            'error'   => '❌',
        );
        return $icons[$level] ?? '📝';
    }
}
