<?php
/**
 * Scheduling trigger + single-job worker + authenticated external trigger.
 *
 * Cron only enqueues durable jobs. A separate single event processes at most
 * one job per invocation; no multi-minute provider loop runs inside a tick.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Cron {

    const CRON_HOOK      = 'lisun_ai_writer_cron';
    const REST_NAMESPACE = 'lisun-ai/v1';
    const REST_ROUTE     = '/cron/run';

    private $generator;
    private $scheduler;

    public function __construct($generator, $scheduler = null) {
        $this->generator = $generator;
        $this->scheduler = $scheduler;
        add_filter('cron_schedules', array($this, 'add_cron_schedules'));
        add_action(self::CRON_HOOK, array($this, 'execute'));
        add_action(LISUN_AI_Writer_Job_Service::WORKER_HOOK, array($this, 'handle_worker'));
        add_action('rest_api_init', array($this, 'register_rest_routes'));
    }

    public function register_rest_routes() {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, array(
            'methods'             => 'POST',
            'callback'            => array($this, 'handle_rest_cron'),
            'permission_callback' => '__return_true',
        ));
    }

    /**
     * POST /wp-json/lisun-ai/v1/cron/run
     * Authorization: Bearer <token> (or X-Lisun-Cron-Token).
     * The token is never accepted from a URL query string.
     */
    public function handle_rest_cron($request) {
        $settings = new LISUN_AI_Writer_Settings();
        $configured_hash = (string) $settings->get('external_cron_token_hash', '');
        if ($configured_hash === '') {
            return new WP_REST_Response(array('error' => 'disabled', 'message' => __('外部 Cron 未启用。', 'lisun-ai-writer')), 403);
        }

        $provided = '';
        $auth = (string) $request->get_header('authorization');
        if (stripos($auth, 'Bearer ') === 0) {
            $provided = trim(substr($auth, 7));
        }
        if ($provided === '') {
            $provided = trim((string) $request->get_header('x_lisun_cron_token'));
        }
        if ($provided === '' || !hash_equals($configured_hash, hash('sha256', $provided))) {
            return new WP_REST_Response(array('error' => 'invalid_token', 'message' => __('Token 无效。', 'lisun-ai-writer')), 401);
        }

        $rate_key = 'lisun_ai_writer_rest_' . substr(hash('sha256', $provided), 0, 16);
        if (get_transient($rate_key)) {
            return new WP_REST_Response(array('error' => 'rate_limited', 'message' => __('请求过于频繁，请稍后再试。', 'lisun-ai-writer')), 429);
        }
        set_transient($rate_key, 1, 5);

        $results = $this->execute();
        $queued = 0;
        foreach ((array) $results as $item) {
            if (!empty($item['job_id']) && ($item['status'] ?? '') === 'queued') {
                $queued++;
            }
        }
        return new WP_REST_Response(array(
            'success' => true,
            'queued'  => $queued,
            'results' => $results,
        ), 202);
    }

    public function add_cron_schedules($schedules) {
        $intervals = LISUN_AI_Writer_Settings::get_cron_intervals();
        foreach ($intervals as $key => $data) {
            if (!isset($schedules[$key])) {
                $schedules[$key] = array('interval' => $data['seconds'], 'display' => $data['label']);
            }
        }
        return $schedules;
    }

    public function schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'every10minutes', self::CRON_HOOK);
            LISUN_AI_Writer_Logger::info('Cron 已安排 (每10分钟检查分组)');
        }
    }

    public function reschedule($new_interval = null) {
        $this->unschedule();
        $interval = $new_interval ?: 'every10minutes';
        wp_schedule_event(time(), $interval, self::CRON_HOOK);
        LISUN_AI_Writer_Logger::info('Cron 已重新安排', array('interval' => $interval));
    }

    public function unschedule() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    /**
     * Scheduler tick. Finds due groups and creates durable jobs only.
     *
     * @return array
     */
    public function execute() {
        $settings = new LISUN_AI_Writer_Settings();
        if (!$settings->get('worker_enabled', true)) {
            return array(array('status' => 'disabled', 'message' => __('生成 worker 已暂停。', 'lisun-ai-writer')));
        }

        // Recover expired jobs and re-arm their worker even if this tick has
        // no new due group/product to enqueue.
        LISUN_AI_Writer_Job_Service::wake_existing_jobs();

        // v2.13 cutover: automatic enqueueing is driven only by product
        // keyword inventory and the central content plan. Legacy groups and
        // their cycles are no longer auto-scheduled.
        if (get_option(LISUN_AI_Writer_Inventory_Planner::CUTOVER_OPTION, '0') === '1') {
            return class_exists('LISUN_AI_Writer_Inventory_Planner') ? LISUN_AI_Writer_Inventory_Planner::run_due() : array();
        }

        $budget = LISUN_AI_Writer_Budget_Guard::check_admission();
        if (is_wp_error($budget)) {
            LISUN_AI_Writer_Logger::warning('Cron 跳过: ' . $budget->get_error_message());
            return array(array('status' => 'paused', 'message' => $budget->get_error_message()));
        }

        $results = array();
        $due_groups = $this->scheduler ? $this->scheduler->get_due_groups() : array();
        if (empty($due_groups)) {
            return $results;
        }

        $language = $settings->get_default_language();
        foreach ($due_groups as $group) {
            $group = is_array($group) ? $group : (array) $group;
            $result = LISUN_AI_Writer_Job_Service::enqueue_next_for_group($group, $language, 0);
            if (is_wp_error($result)) {
                $results[] = array('group' => $group['name'] ?? ('#' . ($group['id'] ?? 0)), 'status' => 'error', 'message' => $result->get_error_message());
                LISUN_AI_Writer_Logger::error('分组调度失败: ' . $result->get_error_message(), array('group_id' => $group['id'] ?? 0));
            } elseif (is_array($result) && !empty($result['job_id'])) {
                $results[] = array(
                    'group'      => $group['name'] ?? ('#' . ($group['id'] ?? 0)),
                    'status'     => 'queued',
                    'job_id'     => (int) $result['job_id'],
                    'product_id' => (int) ($result['product_id'] ?? 0),
                    'existing'   => !empty($result['existing']),
                );
            } else {
                $results[] = array('group' => $group['name'] ?? ('#' . ($group['id'] ?? 0)), 'status' => 'no_job');
            }
        }
        return $results;
    }

    /**
     * WP-Cron single-event callback. Processes exactly one claimed job.
     */
    public function handle_worker() {
        return LISUN_AI_Writer_Job_Service::run_next($this->generator);
    }

    public function get_next_scheduled() {
        return wp_next_scheduled(self::CRON_HOOK);
    }

    /**
     * Admin "run due groups now" is only a scheduler tick: same due checks,
     * same job queue, no direct generation and no legacy fallback.
     */
    public function trigger_now() {
        return $this->execute();
    }
}
