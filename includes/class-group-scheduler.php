<?php
/**
 * Group due-date and limit checks. Scheduling uses jobs as the durable queue;
 * there is no transient-based processing lock here anymore.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Group_Scheduler {

    /**
     * @return array Array of associative group rows that are due.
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

    public function is_group_due($group) {
        $group = is_array($group) ? $group : (array) $group;
        if (empty($group['cron_enabled'])) {
            return false;
        }
        if (!empty($group['cycle_completed_at_utc'])) {
            return false;
        }
        if ($this->is_max_posts_reached($group)) {
            return false;
        }

        $last = $group['last_scheduled_at_utc'] ?? '';
        if (empty($last) || $last === '0000-00-00 00:00:00') {
            return true;
        }
        $last_ts = strtotime($last . ' UTC');
        if ($last_ts === false) {
            return true;
        }
        return time() >= $last_ts + $this->get_interval_seconds($group['cron_interval'] ?? 'daily');
    }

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
     * Count articles explicitly attributed to this group. New jobs write
     * _lisun_group_id; migration backfills old posts only when unambiguous.
     */
    public function is_max_posts_reached($group) {
        $group = is_array($group) ? $group : (array) $group;
        $limit = isset($group['cron_max_posts']) ? (int) $group['cron_max_posts'] : 0;
        if ($limit <= 0) {
            return false;
        }
        global $wpdb;
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID)
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pg ON p.ID = pg.post_id AND pg.meta_key = '_lisun_group_id'
             WHERE pg.meta_value = %d
               AND p.post_status IN ('publish','draft','pending','private','future')",
            (int) ($group['id'] ?? 0)
        ));
        $reserved = LISUN_AI_Writer_Job_Repository::count_unmaterialized_active_for_group((int) ($group['id'] ?? 0));
        return ($count + $reserved) >= $limit;
    }

    /**
     * Explicit operator action for a group stopped at cycle completion.
     * Other completed groups are not touched. The next cycle becomes due now;
     * the caller may run a scheduler tick to enqueue its first product.
     *
     * @return int|WP_Error New cycle number.
     */
    public function restart_completed_group($group_id) {
        global $wpdb;
        $group = LISUN_AI_Writer_Product_Group::get((int) $group_id);
        if (!$group) {
            return new WP_Error('group_not_found', __('分组不存在。', 'lisun-ai-writer'));
        }
        if (empty($group->cycle_completed_at_utc)) {
            return new WP_Error('group_not_completed', __('只有已完成一轮的分组才需要手动开始下一轮。', 'lisun-ai-writer'));
        }
        $cycle = max(1, (int) $group->cycle_no);
        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET cycle_no = cycle_no + 1, cycle_completed_at_utc = NULL, last_scheduled_at_utc = NULL
             WHERE id = %d AND cycle_no = %d AND cycle_completed_at_utc IS NOT NULL",
            (int) $group_id,
            $cycle
        ));
        if ((int) $updated !== 1) {
            return new WP_Error('group_restart_conflict', __('分组状态已变化，请刷新后重试。', 'lisun-ai-writer'));
        }
        LISUN_AI_Writer_Logger::info(
            "管理员手动将分组 {$group_id} 从第 {$cycle} 轮重启到第 " . ($cycle + 1) . ' 轮',
            array('group_id' => (int) $group_id)
        );
        return $cycle + 1;
    }

    public function get_next_run_display($group) {
        $group = is_array($group) ? $group : (array) $group;
        if (!empty($group['cycle_completed_at_utc'])) {
            return null;
        }
        if (empty($group['last_scheduled_at_utc']) || $group['last_scheduled_at_utc'] === '0000-00-00 00:00:00') {
            return null;
        }
        $interval = $this->get_interval_seconds($group['cron_interval'] ?? 'daily');
        $last_ts = strtotime($group['last_scheduled_at_utc'] . ' UTC');
        if ($last_ts === false) {
            return null;
        }
        return wp_date('Y-m-d H:i:s', $last_ts + $interval, wp_timezone());
    }
}
