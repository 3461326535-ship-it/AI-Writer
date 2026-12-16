<?php
/**
 * Hard cost / job-count limits checked before starting a paid API call.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Budget_Guard {

    public static function periods() {
        $tz = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);
        $day_start = $now->setTime(0, 0, 0);
        $month_start = $now->modify('first day of this month')->setTime(0, 0, 0);
        $next_day = $day_start->modify('+1 day');
        $next_month = $month_start->modify('first day of next month');
        return array(
            'day_start_utc'   => $day_start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'month_start_utc' => $month_start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'next_day_utc'    => $next_day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'next_month_utc'  => $next_month->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'next_day_ts'     => $next_day->getTimestamp(),
            'next_month_ts'   => $next_month->getTimestamp(),
        );
    }

    /**
     * @return true|WP_Error
     */
    public static function check() {
        $settings = new LISUN_AI_Writer_Settings();
        $p = self::periods();

        $daily_budget = (float) $settings->get('daily_budget_cny', 0);
        $monthly_budget = (float) $settings->get('monthly_budget_cny', 0);
        if ($daily_budget > 0) {
            $spent = LISUN_AI_Writer_Api_Ledger::spend_between($p['day_start_utc']);
            if ($spent >= $daily_budget) {
                return new WP_Error(
                    'budget_exceeded',
                    sprintf(__('今日 API 预算已用尽（¥%.2f / ¥%.2f）。', 'lisun-ai-writer'), $spent, $daily_budget),
                    array('retry_at' => $p['next_day_ts'], 'period' => 'daily')
                );
            }
        }
        if ($monthly_budget > 0) {
            $spent = LISUN_AI_Writer_Api_Ledger::spend_between($p['month_start_utc']);
            if ($spent >= $monthly_budget) {
                return new WP_Error(
                    'budget_exceeded',
                    sprintf(__('本月 API 预算已用尽（¥%.2f / ¥%.2f）。', 'lisun-ai-writer'), $spent, $monthly_budget),
                    array('retry_at' => $p['next_month_ts'], 'period' => 'monthly')
                );
            }
        }

        foreach (array('daily' => array('daily_job_limit', $p['day_start_utc']), 'monthly' => array('monthly_job_limit', $p['month_start_utc'])) as $period => $rule) {
            $limit = (int) $settings->get($rule[0], 0);
            if ($limit > 0) {
                $count = LISUN_AI_Writer_Job_Repository::count_jobs_since($rule[1]);
                if ($count >= $limit) {
                    return new WP_Error(
                        'job_limit_exceeded',
                        sprintf(__('%1$s生成任务数已达到上限（%2$d）。', 'lisun-ai-writer'), $period === 'daily' ? __('今日', 'lisun-ai-writer') : __('本月', 'lisun-ai-writer'), $limit),
                        array('retry_at' => $period === 'daily' ? $p['next_day_ts'] : $p['next_month_ts'], 'period' => $period)
                    );
                }
            }
        }

        return true;
    }
}
