<?php
/**
 * 分组调度器
 *
 * 管理每个产品分组的独立调度：判断到期、检查上限、更新执行时间
 * 借鉴 wpauto-pro 的 Campaign 调度模式 — 一个全局 cron hook 遍历所有分组
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Group_Scheduler {

    const LOCK_PREFIX = 'lisun_ai_group_lock_';
    const LOCK_TTL    = 300; // 5 分钟，单次 API 调用足够

    /**
     * 获取所有到期且可执行的分组
     *
     * @return array 到期分组的对象数组
     */
    public function get_due_groups() {
        $all_groups = LISUN_AI_Writer_Product_Group::get_all(false);
        $due = array();
        foreach ($all_groups as $group) {
            if ($this->is_group_due($group)) {
                $due[] = $group;
            }
        }
        return $due;
    }

    /**
     * 判断分组是否到期
     *
     * @param object $group
     * @return bool
     */
    public function is_group_due($group) {
        // 1. 未启用则跳过
        if (empty($group->cron_enabled)) {
            return false;
        }

        // 2. 检查是否正在被另一个进程处理
        if (get_transient(self::LOCK_PREFIX . $group->id)) {
            return false;
        }

        // 3. 检查最大帖子数
        if ($this->is_max_posts_reached($group)) {
            return false;
        }

        // 3. 从未执行过 → 立即执行
        if (empty($group->cron_last_run) || $group->cron_last_run === '0000-00-00 00:00:00') {
            return true;
        }

        // 4. 检查间隔是否已过
        $interval_seconds = $this->get_interval_seconds($group->cron_interval);
        $last_run = strtotime($group->cron_last_run);
        $next_run = $last_run + $interval_seconds;

        return time() >= $next_run;
    }

    /**
     * 根据 cron_interval 字符串获取秒数
     *
     * @param string $interval
     * @return int
     */
    public function get_interval_seconds($interval) {
        $map = array(
            'every10minutes' => 10 * MINUTE_IN_SECONDS,
            'every30minutes' => 30 * MINUTE_IN_SECONDS,
            'hourly'         => HOUR_IN_SECONDS,
            'twicedaily'     => 12 * HOUR_IN_SECONDS,
            'daily'          => DAY_IN_SECONDS,
            'every3days'     => 3 * DAY_IN_SECONDS,
            'weekly'         => WEEK_IN_SECONDS,
        );
        return isset($map[$interval]) ? $map[$interval] : DAY_IN_SECONDS;
    }

    /**
     * 检查是否达到最大帖子数上限
     *
     * @param object $group
     * @return bool
     */
    public function is_max_posts_reached($group) {
        if (empty($group->cron_max_posts) || (int) $group->cron_max_posts <= 0) {
            return false; // 0 = 不限制
        }

        // 统计该分组已生成的文章数（通过关联的产品）
        global $wpdb;
        $gp_table  = $wpdb->prefix . LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS;
        $postmeta  = $wpdb->postmeta;
        $posts     = $wpdb->posts;

        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT pm.post_id)
                 FROM {$postmeta} pm
                 INNER JOIN {$posts} p ON pm.post_id = p.ID
                 WHERE pm.meta_key = '_lisun_product_id'
                   AND pm.meta_value IN (
                       SELECT product_id FROM {$gp_table} WHERE group_id = %d
                   )
                   AND p.post_status IN ('publish','draft','pending')",
                $group->id
            )
        );

        return $count >= (int) $group->cron_max_posts;
    }

    /**
     * 获取分组处理锁（防止并发重复执行）
     *
     * @param int $group_id
     * @return bool 获取成功返回 true，已被锁定返回 false
     */
    public function acquire_lock($group_id) {
        $lock_key = self::LOCK_PREFIX . $group_id;
        if (get_transient($lock_key)) {
            return false;
        }
        set_transient($lock_key, time(), self::LOCK_TTL);
        return true;
    }

    /**
     * 释放分组处理锁
     *
     * @param int $group_id
     */
    public function release_lock($group_id) {
        delete_transient(self::LOCK_PREFIX . $group_id);
    }

    /**
     * 标记分组已完成一次执行
     *
     * @param int $group_id
     */
    public function mark_run_completed($group_id) {
        $this->release_lock($group_id);
        global $wpdb;
        $table = $wpdb->prefix . LISUN_AI_Writer_DB::TABLE_GROUPS;
        $wpdb->update(
            $table,
            array('cron_last_run' => current_time('mysql')),
            array('id' => $group_id),
            array('%s'),
            array('%d')
        );
    }

    /**
     * 计算分组的预计下次执行时间（用于 UI 显示）
     *
     * @param object $group
     * @return string|null 下次执行时间的本地化字符串，若无上次执行则返回 null
     */
    public function get_next_run_display($group) {
        if (empty($group->cron_last_run) || $group->cron_last_run === '0000-00-00 00:00:00') {
            return null;
        }
        $interval = $this->get_interval_seconds($group->cron_interval);
        $next = strtotime($group->cron_last_run) + $interval;
        return wp_date('Y-m-d H:i:s', $next);
    }
}
