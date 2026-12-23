<?php
/**
 * 产品分组管理
 *
 * 自有数据库表，与产品关联，支持 CRUD 操作
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Product_Group {

    /**
     * 获取所有分组
     *
     * @param bool $with_counts 是否包含产品数量
     * @return array
     */
    public static function get_all($with_counts = true) {
        global $wpdb;
        $groups_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
        $gp_table     = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);

        if ($with_counts) {
            $sql = "SELECT g.*, COUNT(gp.product_id) as product_count
                FROM {$groups_table} g
                LEFT JOIN {$gp_table} gp ON g.id = gp.group_id
                GROUP BY g.id
                ORDER BY g.sort_order ASC, g.name ASC";
            $results = $wpdb->get_results($sql, ARRAY_A);
        } else {
            $sql = "SELECT * FROM {$groups_table} ORDER BY sort_order ASC, name ASC";
            $results = $wpdb->get_results($sql, ARRAY_A);
        }

        return $results ?: array();
    }

    /**
     * 获取单个分组
     *
     * @param int $id
     * @return object|null
     */
    public static function get($id) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id)
        );
    }

    /**
     * 通过 slug 获取分组
     */
    public static function get_by_slug($slug) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE slug = %s", $slug)
        );
    }

    /**
     * 创建分组
     *
     * @param array $data name, description, slug (可选，自动从 name 生成)
     * @return int|false 分组ID 或 false
     */
    public static function create($data) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);

        $name = sanitize_text_field($data['name']);
        if (empty($name)) {
            error_log('[LISUN AI Writer] create() 失败: name 为空');
            return false;
        }

        $slug = !empty($data['slug'])
            ? sanitize_title($data['slug'])
            : sanitize_title($name);

        // 回退：sanitize_title() 对纯中文名称会返回空字符串
        // 使用 md5 前 8 位生成确定性短标识符，比 time() 更稳定
        if (empty($slug)) {
            $slug = 'group-' . substr(md5($name . time()), 0, 8);
        }

        // 检查 slug 唯一性
        $existing = self::get_by_slug($slug);
        if ($existing) {
            $slug .= '-' . time();
        }

        $description = isset($data['description']) ? sanitize_textarea_field($data['description']) : '';
        $keywords    = isset($data['keywords']) ? sanitize_textarea_field($data['keywords']) : '';
        $sort_order  = isset($data['sort_order']) ? (int) $data['sort_order'] : 0;

        // 直接用 query() 替代 insert()，便于输出完整 SQL 进行诊断
        $sql = $wpdb->prepare(
            "INSERT INTO `{$table}` (`name`, `slug`, `description`, `keywords`, `sort_order`, `cron_interval`, `ai_provider`)
             VALUES (%s, %s, %s, %s, %d, %s, %s)",
            $name, $slug, $description, $keywords, $sort_order, 'daily', ''
        );

        $prev_suppress = $wpdb->suppress_errors(false);
        $rows = $wpdb->query($sql);
        $last_error  = $wpdb->last_error;
        $insert_id   = $wpdb->insert_id;
        $wpdb->suppress_errors($prev_suppress);

        if ($rows === false || $rows === 0) {
            error_log(
                '[LISUN AI Writer] create() INSERT 失败: '
                . 'rows=' . var_export($rows, true)
                . ' | insert_id=' . var_export($insert_id, true)
                . ' | error=' . $last_error
                . ' | SQL=' . $sql
                . ' | table=' . $table
            );
            LISUN_AI_Writer_Logger::error('分组插入失败', array(
                'table'     => $table,
                'sql'       => $sql,
                'db_error'  => $last_error,
                'name'      => $name,
                'slug'      => $slug,
                'rows'      => $rows,
            ));
            return false;
        }

        return $insert_id;
    }

    /**
     * 更新分组
     *
     * @param int   $id
     * @param array $data
     * @return bool
     */
    public static function update($id, $data) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);

        $update_data = array();

        if (isset($data['name'])) {
            $update_data['name'] = sanitize_text_field($data['name']);
        }
        if (isset($data['description'])) {
            $update_data['description'] = sanitize_textarea_field($data['description']);
        }
        if (isset($data['keywords'])) {
            $update_data['keywords'] = sanitize_textarea_field($data['keywords']);
        }
        if (isset($data['sort_order'])) {
            $update_data['sort_order'] = (int) $data['sort_order'];
        }

        // 调度字段
        if (isset($data['cron_enabled'])) {
            $update_data['cron_enabled'] = (int) $data['cron_enabled'];
        }
        if (isset($data['cron_interval'])) {
            $update_data['cron_interval'] = sanitize_text_field($data['cron_interval']);
        }
        if (isset($data['cron_max_posts'])) {
            $update_data['cron_max_posts'] = (int) $data['cron_max_posts'];
        }
        if (isset($data['schedule_time'])) {
            $time = trim((string) $data['schedule_time']);
            if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
                $update_data['schedule_time'] = $time;
            }
        }
        if (isset($data['schedule_weekday'])) {
            $update_data['schedule_weekday'] = max(1, min(7, (int) $data['schedule_weekday']));
        }
        if (isset($data['cycle_no'])) {
            $update_data['cycle_no'] = max(1, (int) $data['cycle_no']);
        }
        if (array_key_exists('cycle_completed_at_utc', $data)) {
            $update_data['cycle_completed_at_utc'] = $data['cycle_completed_at_utc'] ?: null;
        }
        if (array_key_exists('last_scheduled_at_utc', $data)) {
            $update_data['last_scheduled_at_utc'] = $data['last_scheduled_at_utc'] ?: null;
        }

        // AI 配置字段
        if (isset($data['ai_provider'])) {
            $update_data['ai_provider'] = sanitize_text_field($data['ai_provider']);
        }
        if (isset($data['ai_model'])) {
            $update_data['ai_model'] = sanitize_text_field($data['ai_model']);
        }
        if (isset($data['ai_temperature'])) {
            $val = $data['ai_temperature'];
            $update_data['ai_temperature'] = ($val === '' || $val === null) ? null : round((float) $val, 2);
        }
        if (isset($data['ai_top_p'])) {
            $val = $data['ai_top_p'];
            $update_data['ai_top_p'] = ($val === '' || $val === null) ? null : round((float) $val, 2);
        }
        if (isset($data['youtube_playlist'])) {
            $update_data['youtube_playlist'] = substr(sanitize_text_field((string) $data['youtube_playlist']), 0, 500);
        }
        if (isset($data['image_source_mode'])) {
            $update_data['image_source_mode'] = in_array($data['image_source_mode'], array('product', 'wpmf_model'), true)
                ? $data['image_source_mode'] : 'product';
        }
        if (array_key_exists('image_folder_fallback', $data)) {
            $update_data['image_folder_fallback'] = empty($data['image_folder_fallback']) ? 0 : 1;
        }

        if (empty($update_data)) {
            return false;
        }

        return $wpdb->update($table, $update_data, array('id' => $id)) !== false;
    }

    /**
     * 删除分组
     *
     * @param int $id
     * @return bool
     */
    public static function delete($id) {
        global $wpdb;
        $table    = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
        $gp_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);

        // 先删除关联
        $wpdb->delete($gp_table, array('group_id' => $id));

        // 删除分组
        return $wpdb->delete($table, array('id' => $id)) !== false;
    }

    // ==================== 产品-分组关联 ====================

    /**
     * 获取分组内的产品 ID
     *
     * @param int $group_id
     * @return array
     */
    public static function get_product_ids($group_id) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);

        $results = $wpdb->get_col(
            $wpdb->prepare("SELECT product_id FROM {$table} WHERE group_id = %d ORDER BY id ASC", $group_id)
        );

        return array_map('intval', $results ?: array());
    }

    /**
     * 添加产品到分组
     *
     * @param int $group_id
     * @param int $product_id
     * @return bool
     */
    public static function add_product($group_id, $product_id) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);

        // 检查是否已存在
        $exists = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE group_id = %d AND product_id = %d",
                $group_id, $product_id
            )
        );

        if ($exists) {
            return true; // 已存在，不算失败
        }

        $inserted = $wpdb->insert($table, array(
            'group_id'   => $group_id,
            'product_id' => $product_id,
        ));
        if ($inserted !== false) {
            // A completed cycle must become schedulable again when a product is added.
            $groups_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
            $wpdb->query($wpdb->prepare(
                "UPDATE {$groups_table} SET cycle_completed_at_utc = NULL WHERE id = %d AND cycle_completed_at_utc IS NOT NULL",
                (int) $group_id
            ));
        }
        return $inserted !== false;
    }

    /**
     * 批量添加产品到分组
     *
     * @param int   $group_id
     * @param array $product_ids
     * @return int 成功添加数
     */
    public static function add_products($group_id, $product_ids) {
        $count = 0;
        foreach ($product_ids as $pid) {
            if (self::add_product($group_id, (int) $pid)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * 从分组移除产品
     *
     * @param int $group_id
     * @param int $product_id
     * @return bool
     */
    public static function remove_product($group_id, $product_id) {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);

        return $wpdb->delete($table, array(
            'group_id'   => $group_id,
            'product_id' => $product_id,
        )) !== false;
    }

    /**
     * 获取产品所属的分组
     *
     * @param int $product_id
     * @return array
     */
    public static function get_groups_for_product($product_id) {
        global $wpdb;
        $groups_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
        $gp_table     = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);

        return $wpdb->get_results(
            $wpdb->prepare("
                SELECT g.* FROM {$groups_table} g
                INNER JOIN {$gp_table} gp ON g.id = gp.group_id
                WHERE gp.product_id = %d
                ORDER BY g.name ASC
            ", $product_id),
            ARRAY_A
        ) ?: array();
    }

    /**
     * 生成分组 slug => name 的 map（用于下拉菜单等）
     */
    public static function get_group_options() {
        $groups = self::get_all(false);
        $options = array();
        foreach ($groups as $group) {
            $options[$group['id']] = $group['name'];
        }
        return $options;
    }

    /**
     * 获取所有已启用调度的分组
     *
     * @return array
     */
    public static function get_enabled_groups() {
        global $wpdb;
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
        return $wpdb->get_results("SELECT * FROM {$table} WHERE cron_enabled = 1 ORDER BY sort_order ASC, name ASC") ?: array();
    }

    /**
     * 仅更新分组的调度字段
     *
     * @param int   $id
     * @param array $schedule_data
     * @return bool
     */
    public static function update_schedule($id, $schedule_data) {
        $data = array();
        if (isset($schedule_data['cron_enabled']))    $data['cron_enabled']    = (int) $schedule_data['cron_enabled'];
        if (isset($schedule_data['cron_interval']))   $data['cron_interval']   = sanitize_text_field($schedule_data['cron_interval']);
        if (isset($schedule_data['cron_max_posts']))  $data['cron_max_posts']  = (int) $schedule_data['cron_max_posts'];
        return self::update($id, $data);
    }
}
