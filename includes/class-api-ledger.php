<?php
/**
 * Append-only API usage ledger.
 *
 * Diagnostic log lines are not a billing source. Every logical provider call
 * goes through this ledger with input/output token counts and actual model.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Api_Ledger {

    public static function table() {
        return LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_API_CALLS);
    }

    public static function utc_now() {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * @param array $data Keys: job_id, post_id, product_id, operation, provider,
     *                    model_requested, model_returned, attempt_count, http_code,
     *                    status, finish_reason, usage(array), latency_ms, error_code,
     *                    error_message.
     * @return int|false
     */
    public static function record($data) {
        global $wpdb;

        $usage = isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : array();
        $provider = sanitize_key($data['provider'] ?? '');
        $model_requested = (string) ($data['model_requested'] ?? '');
        $model_returned  = (string) ($data['model_returned'] ?? $usage['model'] ?? $model_requested);
        $prompt = isset($usage['prompt_tokens']) ? max(0, (int) $usage['prompt_tokens']) : null;
        $completion = isset($usage['completion_tokens']) ? max(0, (int) $usage['completion_tokens']) : null;
        $total = isset($usage['total_tokens']) ? max(0, (int) $usage['total_tokens']) : null;
        if ($total === null && ($prompt !== null || $completion !== null)) {
            $total = (int) $prompt + (int) $completion;
        }

        $created_at = self::utc_now();
        $cached = isset($usage['cached_tokens']) ? max(0, (int) $usage['cached_tokens']) : 0;
        $operation = sanitize_key($data['operation'] ?? 'article');
        $status = sanitize_key($data['status'] ?? 'failed');
        $cost = self::estimate_cost(
            $provider,
            $model_returned ?: $model_requested,
            $prompt ?: 0,
            $completion ?: 0,
            $total ?: 0,
            $model_requested,
            $cached,
            $created_at
        );
        if ('deepseek' === $provider && in_array($operation, array('topic_search', 'topic_fetch'), true)) {
            $cost = 'succeeded' === $status
                ? array('cost' => '0.005000', 'basis' => 'deepseek_tool_per_success_20261222')
                : array('cost' => '0.000000', 'basis' => 'deepseek_tool_failed_no_charge');
        }

        $row = array(
            'job_id'            => !empty($data['job_id']) ? (int) $data['job_id'] : null,
            'post_id'           => !empty($data['post_id']) ? (int) $data['post_id'] : null,
            'product_id'        => !empty($data['product_id']) ? (int) $data['product_id'] : null,
            'operation'         => $operation,
            'provider'          => $provider,
            'model_requested'   => sanitize_text_field($model_requested),
            'model_returned'    => sanitize_text_field($model_returned),
            'attempt_count'     => max(1, (int) ($data['attempt_count'] ?? 1)),
            'http_code'         => isset($data['http_code']) && $data['http_code'] > 0 ? (int) $data['http_code'] : null,
            'status'            => $status,
            'finish_reason'     => isset($data['finish_reason']) ? substr(sanitize_text_field((string) $data['finish_reason']), 0, 50) : null,
            'prompt_tokens'     => $prompt,
            'completion_tokens' => $completion,
            'cached_tokens'     => isset($usage['cached_tokens']) ? max(0, (int) $usage['cached_tokens']) : null,
            'total_tokens'      => $total,
            'latency_ms'        => isset($data['latency_ms']) ? max(0, (int) $data['latency_ms']) : null,
            'error_code'        => !empty($data['error_code']) ? substr(sanitize_key($data['error_code']), 0, 64) : null,
            'error_message'     => !empty($data['error_message']) ? wp_strip_all_tags((string) $data['error_message']) : null,
            'estimated_cost_cny' => $cost['cost'],
            'cost_basis'        => $cost['basis'],
            'created_at_utc'    => $created_at,
        );

        $formats = array(
            '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s',
            '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%f', '%s', '%s',
        );
        $result = $wpdb->insert(self::table(), $row, $formats);
        if ($result === false) {
            error_log('[LISUN AI Writer] API ledger insert failed: ' . $wpdb->last_error);
            return false;
        }
        return (int) $wpdb->insert_id;
    }

    /**
     * Price rules may be supplied through the option `pricing_rules`:
     * ['provider' => ['model' => ['input'=>CNY, 'output'=>CNY], ...], ...].
     * The old provider-level number is a legacy blended fallback only.
     *
     * @return array{cost:?string,basis:?string}
     */
    public static function estimate_cost($provider, $model, $prompt_tokens, $completion_tokens, $total_tokens, $fallback_model = '', $cached_tokens = 0, $at_utc = '') {
        $settings = new LISUN_AI_Writer_Settings();
        $rules = $settings->get('pricing_rules', array());
        if (!is_array($rules)) {
            $rules = array();
        }

        $rule = null;
        if (isset($rules[$provider][$model]) && is_array($rules[$provider][$model])) {
            $rule = $rules[$provider][$model];
        } elseif ($fallback_model !== '' && isset($rules[$provider][$fallback_model]) && is_array($rules[$provider][$fallback_model])) {
            $rule = $rules[$provider][$fallback_model];
        } elseif (isset($rules[$provider]) && is_array($rules[$provider]) && isset($rules[$provider]['input'])) {
            $rule = $rules[$provider];
        }

        if ($rule && isset($rule['input'], $rule['output'])) {
            $cost = ($prompt_tokens / 1000000) * (float) $rule['input']
                + ($completion_tokens / 1000000) * (float) $rule['output'];
            return array('cost' => number_format($cost, 6, '.', ''), 'basis' => 'input_output');
        }

        // DeepSeek Flash official CNY list prices (2026-12-22).
        // Peak is Beijing Mon-Fri 09:00-12:00 and 14:00-18:00; other hours are
        // off-peak. Public-holiday exceptions are not known to the plugin.
        if ($provider === 'deepseek' && $model === 'deepseek-flash') {
            try {
                $local = (new DateTimeImmutable($at_utc !== '' ? $at_utc : gmdate('Y-m-d H:i:s'), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Shanghai'));
                $hm = $local->format('H:i');
                $peak = (int) $local->format('N') <= 5 && (($hm >= '09:00' && $hm < '12:00') || ($hm >= '14:00' && $hm < '18:00'));
            } catch (Exception $e) {
                $peak = false;
            }
            $prompt = max(0, (int) $prompt_tokens);
            $cached = min($prompt, max(0, (int) $cached_tokens));
            $miss = $prompt - $cached;
            $cost = ($cached / 1000000) * ($peak ? 0.04 : 0.02)
                + ($miss / 1000000) * ($peak ? 2.00 : 1.00)
                + (max(0, (int) $completion_tokens) / 1000000) * ($peak ? 8.00 : 4.00);
            return array('cost' => number_format($cost, 6, '.', ''), 'basis' => $peak ? 'deepseek_flash_official_peak_20261222' : 'deepseek_flash_official_offpeak_20261222');
        }

        $legacy = (float) $settings->get('pricing_' . $provider, 0);
        if ($legacy > 0) {
            return array(
                'cost'  => number_format(($total_tokens / 1000000) * $legacy, 6, '.', ''),
                'basis' => 'legacy_provider_blended',
            );
        }

        return array('cost' => null, 'basis' => null);
    }

    /** Recompute stored estimates after adopting official split pricing. */
    public static function refresh_estimated_costs() {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results("SELECT id, operation, provider, model_returned, status, prompt_tokens, completion_tokens, total_tokens, COALESCE(cached_tokens,0) AS cached_tokens, created_at_utc FROM {$table}", ARRAY_A);
        $updated = 0;
        foreach ((array) $rows as $row) {
            $cost = self::estimate_cost(
                (string) $row['provider'], (string) $row['model_returned'],
                (int) $row['prompt_tokens'], (int) $row['completion_tokens'], (int) $row['total_tokens'],
                '', (int) $row['cached_tokens'], (string) $row['created_at_utc']
            );
            if ('deepseek' === $row['provider'] && in_array($row['operation'], array('topic_search', 'topic_fetch'), true)) {
                $cost = 'succeeded' === $row['status']
                    ? array('cost' => '0.005000', 'basis' => 'deepseek_tool_per_success_20261222')
                    : array('cost' => '0.000000', 'basis' => 'deepseek_tool_failed_no_charge');
            }
            if ($cost['cost'] === null) continue;
            $wpdb->update($table, array('estimated_cost_cny' => $cost['cost'], 'cost_basis' => $cost['basis']), array('id' => (int) $row['id']), array('%f', '%s'), array('%d'));
            $updated++;
        }
        return $updated;
    }

    public static function attach_post($job_id, $post_id) {
        global $wpdb;
        return $wpdb->update(
            self::table(),
            array('post_id' => (int) $post_id),
            array('job_id' => (int) $job_id, 'post_id' => null),
            array('%d'),
            array('%d')
        );
    }

    /**
     * Aggregate API call metrics. This is deliberately separate from Logger
     * because lifecycle messages are not API calls.
     */
    public static function summary($from_utc = null, $to_utc = null) {
        global $wpdb;
        $table = self::table();
        $where = array('1=1');
        $values = array();
        if ($from_utc) {
            $where[] = 'created_at_utc >= %s';
            $values[] = $from_utc;
        }
        if ($to_utc) {
            $where[] = 'created_at_utc <= %s';
            $values[] = $to_utc;
        }
        $where_sql = implode(' AND ', $where);
        $sql = "SELECT COUNT(*) AS calls,
            COALESCE(SUM(CASE WHEN status = 'succeeded' THEN 1 ELSE 0 END), 0) AS succeeded,
            COALESCE(SUM(CASE WHEN status <> 'succeeded' THEN 1 ELSE 0 END), 0) AS failed,
            COALESCE(SUM(prompt_tokens), 0) AS prompt_tokens,
            COALESCE(SUM(completion_tokens), 0) AS completion_tokens,
            COALESCE(SUM(total_tokens), 0) AS total_tokens,
            COALESCE(SUM(estimated_cost_cny), 0) AS estimated_cost
            FROM {$table} WHERE {$where_sql}";
        $row = $values
            ? $wpdb->get_row($wpdb->prepare($sql, $values), ARRAY_A)
            : $wpdb->get_row($sql, ARRAY_A);
        $row = $row ?: array();
        $calls = (int) ($row['calls'] ?? 0);
        $failed = (int) ($row['failed'] ?? 0);

        return array(
            'calls'             => $calls,
            'succeeded'         => (int) ($row['succeeded'] ?? 0),
            'failed'            => $failed,
            'prompt_tokens'     => (int) ($row['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($row['completion_tokens'] ?? 0),
            'total_tokens'      => (int) ($row['total_tokens'] ?? 0),
            'estimated_cost'    => round((float) ($row['estimated_cost'] ?? 0), 4),
            'error_rate'        => $calls > 0 ? round(($failed / $calls) * 100, 2) : 0,
        );
    }

    public static function spend_between($from_utc, $to_utc = null) {
        global $wpdb;
        $table = self::table();
        if ($to_utc) {
            return (float) $wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(SUM(estimated_cost_cny), 0) FROM {$table} WHERE created_at_utc >= %s AND created_at_utc < %s",
                $from_utc,
                $to_utc
            ));
        }
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(estimated_cost_cny), 0) FROM {$table} WHERE created_at_utc >= %s",
            $from_utc
        ));
    }
}
