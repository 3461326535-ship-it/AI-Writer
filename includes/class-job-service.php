<?php
/**
 * Coordinates durable generation jobs: enqueue, claim, run one job, retry.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Job_Service {

    const WORKER_HOOK  = 'lisun_ai_writer_run_next_job';
    const LEASE_SECONDS = 1800;

    /**
     * Resolve and validate provider/model pair. Group overrides must name a
     * model that belongs to that provider.
     *
     * @return array{provider:string,model:string}|WP_Error
     */
    public static function resolve_provider_model($group = null) {
        $settings = new LISUN_AI_Writer_Settings();
        $group = $group ? (is_array($group) ? $group : (array) $group) : array();
        $provider = !empty($group['ai_provider'])
            ? sanitize_key($group['ai_provider'])
            : sanitize_key($settings->get_default_provider());

        $api = LISUN_AI_Writer_AI_Provider::factory($provider, $settings->get_all());
        if (!$api) {
            return new WP_Error('invalid_provider', sprintf(__('不支持的 AI 提供商：%s', 'lisun-ai-writer'), $provider));
        }
        $models = $api->get_models();
        if (!is_array($models) || empty($models)) {
            return new WP_Error('no_models', __('该提供商没有可用模型。', 'lisun-ai-writer'));
        }

        $model = !empty($group['ai_model']) ? trim((string) $group['ai_model']) : '';
        if ($model === '') {
            $keys = array_keys($models);
            $model = (string) $keys[0];
        }
        if (!isset($models[$model])) {
            return new WP_Error(
                'invalid_model',
                sprintf(__('模型 %1$s 不属于提供商 %2$s。', 'lisun-ai-writer'), $model, $provider)
            );
        }

        return array('provider' => $provider, 'model' => $model);
    }

    /**
     * @return array|WP_Error
     */
    public static function build_config($group = null, $language = '', $cycle_no = 1) {
        $settings = new LISUN_AI_Writer_Settings();
        $group = $group ? (is_array($group) ? $group : (array) $group) : array();
        $language = sanitize_key($language ?: $settings->get_default_language());
        if (!in_array($language, array('zh', 'en'), true)) {
            return new WP_Error('invalid_language', __('语言必须是 zh 或 en。', 'lisun-ai-writer'));
        }
        $pm = self::resolve_provider_model($group);
        if (is_wp_error($pm)) {
            return $pm;
        }

        $temperature = (isset($group['ai_temperature']) && $group['ai_temperature'] !== '' && $group['ai_temperature'] !== null)
            ? (float) $group['ai_temperature'] : (float) $settings->get('default_temperature', 0.8);
        $top_p = (isset($group['ai_top_p']) && $group['ai_top_p'] !== '' && $group['ai_top_p'] !== null)
            ? (float) $group['ai_top_p'] : (float) $settings->get('default_top_p', 1.0);

        if ($temperature < 0 || $temperature > 2) {
            return new WP_Error('invalid_temperature', __('temperature 必须在 0–2 之间。', 'lisun-ai-writer'));
        }
        if ($top_p < 0 || $top_p > 1) {
            return new WP_Error('invalid_top_p', __('top_p 必须在 0–1 之间。', 'lisun-ai-writer'));
        }

        return array(
            'language'     => $language,
            'provider'     => $pm['provider'],
            'model'        => $pm['model'],
            'temperature'  => $temperature,
            'top_p'        => $top_p,
            'cycle_no'     => max(1, (int) $cycle_no),
            'post_status'  => $settings->get_default_status(),
        );
    }

    private static function keyword_helper() {
        return new LISUN_AI_Writer_Article_Generator(
            new LISUN_AI_Writer_Product_Fetcher(),
            new LISUN_AI_Writer_Prompt_Builder()
        );
    }

    /**
     * Manual one-product enqueue. Re-clicking while a job is active is
     * idempotent and returns the existing job id.
     *
     * @return array|WP_Error
     */
    public static function enqueue_manual($product_id, $language = '', $args = array()) {
        $settings = new LISUN_AI_Writer_Settings();
        if (!$settings->get('worker_enabled', true)) {
            return new WP_Error('worker_disabled', __('生成 worker 已暂停，请先在设置中启用。', 'lisun-ai-writer'));
        }
        $language = sanitize_key($language ?: $settings->get_default_language());
        if (!in_array($language, array('zh', 'en'), true)) {
            return new WP_Error('invalid_language', __('语言必须是 zh 或 en。', 'lisun-ai-writer'));
        }

        $active = LISUN_AI_Writer_Job_Repository::find_active((int) $product_id, $language);
        if ($active) {
            if ($active->status === LISUN_AI_Writer_Job_Repository::STATUS_FAILED) {
                return new WP_Error('job_requires_action', __('该产品有失败任务，请先在任务页重试或取消。', 'lisun-ai-writer'), array('job_id' => (int) $active->id));
            }
            return array('job_id' => (int) $active->id, 'status' => $active->status, 'existing' => true);
        }

        $fetcher = new LISUN_AI_Writer_Product_Fetcher();
        $product = $fetcher->get_product((int) $product_id);
        if (!$product) {
            return new WP_Error('product_not_found', __('产品不存在或尚未发布。', 'lisun-ai-writer'));
        }
        if (empty($args['force']) && $fetcher->is_product_processed((int) $product_id, $language)) {
            return new WP_Error('already_generated', __('该产品此语言已经生成过文章；如需再生成一篇新草稿，请明确确认重新生成。', 'lisun-ai-writer'));
        }
        if (!LISUN_AI_Writer_Admission_Lock::acquire(10)) {
            return new WP_Error('admission_busy', __('其他任务正在入队，请稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
        }
        try {
            // Re-check inside the database lock: a concurrent request may have
            // created this target's active job between the fast-path check above
            // and acquiring the admission lock.
            $active = LISUN_AI_Writer_Job_Repository::find_active((int) $product_id, $language);
            if ($active) {
                if ($active->status === LISUN_AI_Writer_Job_Repository::STATUS_FAILED) {
                    return new WP_Error('job_requires_action', __('该产品有失败任务，请先在任务页重试或取消。', 'lisun-ai-writer'), array('job_id' => (int) $active->id));
                }
                return array('job_id' => (int) $active->id, 'status' => $active->status, 'existing' => true);
            }
            if (empty($args['force']) && $fetcher->is_product_processed((int) $product_id, $language)) {
                return new WP_Error('already_generated', __('该产品此语言已经生成过文章；如需再生成一篇新草稿，请明确确认重新生成。', 'lisun-ai-writer'));
            }
        $admission = LISUN_AI_Writer_Budget_Guard::check_admission();
        if (is_wp_error($admission)) {
            return $admission;
        }

        $cycle_no = 1;
        $config = self::build_config(null, $language, $cycle_no);
        if (is_wp_error($config)) {
            return $config;
        }
        // The editable row can contain the product's full keyword list. Pick
        // one deterministic target from it; this never edits or consumes stock.
        $override = trim((string) ($args['keyword'] ?? ''));
        $candidates = array();
        if ($override !== '') {
            foreach ((array) preg_split('/[\r\n,，]+/u', $override, -1, PREG_SPLIT_NO_EMPTY) as $candidate) {
                $candidate = mb_substr(trim((string) $candidate), 0, 240);
                if ($candidate !== '') $candidates[] = $candidate;
            }
            $candidates = array_values(array_unique($candidates));
        }
        if (!$candidates && class_exists('LISUN_AI_Writer_Inventory_Planner')) {
            $available = LISUN_AI_Writer_Inventory_Planner::available_keywords_for_products(array($product_id), $language);
            $candidates = $available[$product_id] ?? array();
        }
        $keyword = self::keyword_helper()->select_target_keyword((int) $product_id, array(
            'language' => $language,
            'cycle_no' => $cycle_no,
            'candidate_keywords' => $candidates,
        ));
        $config['target_keyword'] = $keyword;

        $job_id = LISUN_AI_Writer_Job_Repository::enqueue(array(
            'group_id'   => null,
            'product_id' => (int) $product_id,
            'language'   => $language,
            'cycle_no'   => null,
            'trigger_type' => 'manual',
            'requested_by' => get_current_user_id(),
            'provider'   => $config['provider'],
            'model'      => $config['model'],
            'config'     => $config,
        ));
        if (is_wp_error($job_id)) {
            if ($job_id->get_error_code() === 'job_exists') {
                $data = $job_id->get_error_data();
                return array('job_id' => (int) ($data['job_id'] ?? 0), 'status' => $data['status'] ?? 'queued', 'existing' => true);
            }
            return $job_id;
        }

        self::schedule_worker(0);
        return array('job_id' => (int) $job_id, 'status' => LISUN_AI_Writer_Job_Repository::STATUS_QUEUED, 'existing' => false);
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    /**
     * Enqueue the next eligible product for a due group.
     *
     * @return array|WP_Error|null Null means no job is currently available.
     */
    public static function enqueue_next_for_group($group, $language = '', $requested_by = 0, $ignore_schedule = false) {
        $settings = new LISUN_AI_Writer_Settings();
        if (!$settings->get('worker_enabled', true)) {
            return new WP_Error('worker_disabled', __('生成 worker 已暂停。', 'lisun-ai-writer'));
        }
        $group = is_array($group) ? $group : (array) $group;
        if (empty($group['id'])) {
            return new WP_Error('invalid_group', __('分组不存在。', 'lisun-ai-writer'));
        }
        $group_id = (int) $group['id'];
        if (!LISUN_AI_Writer_Admission_Lock::acquire(10)) {
            return new WP_Error('admission_busy', __('其他任务正在入队，请稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
        }
        try {
        // Re-read under the lock: another scheduler tick may have filled the
        // interval/group quota while this request was waiting for the lock.
        $fresh_group = LISUN_AI_Writer_Product_Group::get($group_id);
        if (!$fresh_group) {
            return new WP_Error('invalid_group', __('分组不存在。', 'lisun-ai-writer'));
        }
        $group = (array) $fresh_group;
        $language = sanitize_key($language ?: $settings->get_default_language());
        $cycle_no = max(1, (int) ($group['cycle_no'] ?? 1));
        $scheduler = new LISUN_AI_Writer_Group_Scheduler();
        if (!empty($group['cycle_completed_at_utc'])) {
            return $ignore_schedule
                ? new WP_Error('group_cycle_completed', __('本组已完成当前轮次，请先点击「开始下一轮」再立即运行。', 'lisun-ai-writer'))
                : null;
        }
        if ($ignore_schedule) {
            if ($scheduler->is_max_posts_reached($group)) {
                return new WP_Error('group_max_posts', __('本组已达到篇数上限，未入队。', 'lisun-ai-writer'));
            }
        } elseif (!$scheduler->is_group_due($group)) {
            return null;
        }

        $admission = LISUN_AI_Writer_Budget_Guard::check_admission();
        if (is_wp_error($admission)) {
            return $admission;
        }

        $config = self::build_config($group, $language, $cycle_no);
        if (is_wp_error($config)) {
            return $config;
        }
        $fetcher = new LISUN_AI_Writer_Product_Fetcher();
        $product = $fetcher->get_next_unprocessed_product_in_group($group_id, $language, $cycle_no);
        $now = LISUN_AI_Writer_Job_Repository::utc_now();

        if (!$product) {
            if (LISUN_AI_Writer_Job_Repository::has_active_for_group($group_id, $language)) {
                LISUN_AI_Writer_Product_Group::update($group_id, array('last_scheduled_at_utc' => $now));
                return null;
            }

            $auto_restart = (bool) $settings->get('auto_restart_after_complete', false);
            global $wpdb;
            $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
            if ($auto_restart) {
                $updated = $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET cycle_no = cycle_no + 1, cycle_completed_at_utc = NULL,
                     last_scheduled_at_utc = %s, updated_at = %s
                     WHERE id = %d AND cycle_no = %d AND cycle_completed_at_utc IS NULL",
                    $now,
                    current_time('mysql'),
                    $group_id,
                    $cycle_no
                ));
                if ((int) $updated === 1) {
                    LISUN_AI_Writer_Logger::info("分组 {$group_id} 已完成第 {$cycle_no} 轮，按设置进入下一轮", array('group_id' => $group_id));
                }
            } else {
                $updated = $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET cycle_completed_at_utc = %s, last_scheduled_at_utc = %s
                     WHERE id = %d AND cycle_no = %d AND cycle_completed_at_utc IS NULL",
                    $now,
                    $now,
                    $group_id,
                    $cycle_no
                ));
                if ((int) $updated === 1) {
                    LISUN_AI_Writer_Logger::info("分组 {$group_id} 第 {$cycle_no} 轮已全部完成，自动调度停止", array('group_id' => $group_id));
                }
            }
            return null;
        }

        $workflow = LISUN_AI_Writer_Scheduled_Topics::get($group_id);
        if ($workflow) {
            $config['topic_workflow'] = $workflow;
            $requested_by = (int) $workflow['publisher'];
        } else {
            $config['target_keyword'] = self::keyword_helper()->select_target_keyword((int) $product['id'], array(
                'group_id' => $group_id, 'language' => $language, 'cycle_no' => $cycle_no,
            ));
        }
        $config['group_id'] = $group_id;
        if ($ignore_schedule) {
            // Explicit run-now may prepare a saved research workflow even when
            // the recurring schedule is paused. Publication still checks the
            // live schedule and authorization independently in finish().
            $config['manual_run_once'] = true;
        }
        try {
            $config['media_selection'] = LISUN_AI_Writer_Media_Pool::select_for_group($group, $product);
            LISUN_AI_Writer_Logger::info('Group media pool selection frozen for job.', array(
                'group_id' => $group_id,
                'product_id' => (int) $product['id'],
                'image_source' => $config['media_selection']['image']['source'] ?? 'product',
                'image_fallback_reason' => $config['media_selection']['image']['fallback_reason'] ?? '',
                'video_source' => $config['media_selection']['video']['source'] ?? 'product',
                'video_fallback_reason' => $config['media_selection']['video']['fallback_reason'] ?? '',
            ));
        } catch (Throwable $media_error) {
            // Media selection must never block article generation. Without a
            // snapshot the generator keeps the product's existing media.
            LISUN_AI_Writer_Logger::warning('Group media pool selection failed; product media kept.', array(
                'group_id' => $group_id,
                'product_id' => (int) $product['id'],
                'error' => get_class($media_error),
            ));
        }

        $result = LISUN_AI_Writer_Job_Repository::enqueue(array(
            'group_id'     => $group_id,
            'product_id'   => (int) $product['id'],
            'language'     => $language,
            'cycle_no'     => $cycle_no,
            'trigger_type' => 'schedule',
            'requested_by' => (int) $requested_by,
            'provider'     => $config['provider'],
            'model'        => $config['model'],
            'config'       => $config,
        ));
        if (is_wp_error($result)) {
            if ($result->get_error_code() === 'job_exists') {
                $data = $result->get_error_data();
                return array('job_id' => (int) ($data['job_id'] ?? 0), 'status' => $data['status'] ?? 'queued', 'existing' => true);
            }
            return $result;
        }

        LISUN_AI_Writer_Product_Group::update($group_id, array(
            'last_scheduled_at_utc' => $now,
            'cycle_completed_at_utc' => null,
        ));
        self::schedule_worker(0);
        return array(
            'job_id' => (int) $result,
            'status' => LISUN_AI_Writer_Job_Repository::STATUS_QUEUED,
            'existing' => false,
            'product_id' => (int) $product['id'],
            'group_id' => $group_id,
        );
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    /**
     * Explicit operator action: enqueue the next eligible product for one
     * group even when its schedule is paused or its interval is not due yet.
     * This does not enable or change the schedule and still respects the
     * worker kill switch, budgets, group limits, and the saved workflow's
     * publishing safeguards.
     *
     * @return array|WP_Error
     */
    public static function run_group_once($group_id, $requested_by = 0) {
        $group = LISUN_AI_Writer_Product_Group::get((int) $group_id);
        if (!$group) {
            return new WP_Error('invalid_group', __('分组不存在。', 'lisun-ai-writer'));
        }
        $result = self::enqueue_next_for_group($group, '', $requested_by, true);
        if (is_wp_error($result)) {
            return $result;
        }
        if (!is_array($result) || empty($result['job_id'])) {
            $fresh = LISUN_AI_Writer_Product_Group::get((int) $group_id);
            $active = LISUN_AI_Writer_Job_Repository::active_jobs_for_group((int) $group_id);
            if (!empty($active)) {
                $labels = array('queued' => __('排队中', 'lisun-ai-writer'), 'running' => __('生成中', 'lisun-ai-writer'), 'retry_wait' => __('等待重试', 'lisun-ai-writer'), 'failed' => __('失败待处理', 'lisun-ai-writer'));
                $parts = array();
                foreach ($active as $job) {
                    $status = (string) ($job['status'] ?? '');
                    $parts[] = '#' . (int) $job['id'] . '（' . ($labels[$status] ?? $status) . '）';
                }
                return new WP_Error('group_job_active', sprintf(__('本组已有进行中的任务 %s，未重复入队。它正在排队或生成中，请等任务完成后再运行，不需要另开一轮。', 'lisun-ai-writer'), implode('、', $parts)), array('jobs' => $active));
            }
            if ($fresh && !empty($fresh->cycle_completed_at_utc)) {
                return new WP_Error('group_no_remaining', __('本组当前轮已没有剩余可处理产品，并已标记本轮完成。若要再用同一批产品生成下一篇，请先点「开始下一轮」，再点「立即运行一次」。', 'lisun-ai-writer'));
            }
            if ($fresh && (int) $fresh->cycle_no > (int) $group->cycle_no) {
                return new WP_Error('group_cycle_advanced', __('本轮没有剩余产品，分组已按设置进入下一轮；请再点一次「立即运行一次」。', 'lisun-ai-writer'));
            }
            return new WP_Error('group_run_unavailable', __('本次没有新增任务；请稍后重试。若仍无任务，请查看任务队列和日志。', 'lisun-ai-writer'));
        }
        $job_id = (int) $result['job_id'];
        if (!empty($result['existing'])) {
            $result['message'] = sprintf(__('该组已有进行中的任务 #%d，未重复入队。', 'lisun-ai-writer'), $job_id);
        } else {
            $product_id = (int) ($result['product_id'] ?? 0);
            $result['message'] = sprintf(__('已为「%1$s」入队一次立即运行：产品「%2$s」，任务 #%3$d。稍后可在任务队列查看状态。', 'lisun-ai-writer'), $group->name, get_the_title($product_id), $job_id);
        }
        $result['run_once'] = true;
        return $result;
    }

    /**
     * Legacy global-round fallback deliberately refuses to run. Group
     * scheduling is the only automatic path.
     */
    public static function enqueue_next_for_any_group($trigger = 'cron', $requested_by = 0) {
        return new WP_Error('legacy_dispatch_removed', __('旧的全站轮询已停用，请使用分组调度或手动生成。', 'lisun-ai-writer'));
    }

    public static function enqueue_group_batch($group_id, $language = '', $requested_by = 0) {
        return new WP_Error('legacy_batch_removed', __('同步批量生成已停用，请通过任务队列逐项生成。', 'lisun-ai-writer'));
    }

    /**
     * Explicitly restart one completed group and enqueue only that group.
     * Never runs a global due-group scan, so other due groups cannot consume
     * the operator's last quota slot instead.
     *
     * @return array|WP_Error
     */
    public static function restart_group_cycle($group_id, $requested_by = 0) {
        $scheduler = new LISUN_AI_Writer_Group_Scheduler();
        $cycle = $scheduler->restart_completed_group((int) $group_id);
        if (is_wp_error($cycle)) {
            return $cycle;
        }
        $cycle = (int) $cycle;
        $result = array(
            'cycle_no' => $cycle, 'queued' => false, 'existing' => false,
            'job_id' => 0, 'product_id' => 0, 'message' => '',
        );
        $group = LISUN_AI_Writer_Product_Group::get((int) $group_id);
        if (!$group) {
            return new WP_Error('group_not_found', sprintf(__('已进入第 %d 轮，但读取分组失败。', 'lisun-ai-writer'), $cycle), array('cycle_no' => $cycle));
        }
        if (empty($group->cron_enabled)) {
            $result['message'] = sprintf(__('已进入第 %d 轮。该分组调度当前已暂停，启用后才会开始生成。', 'lisun-ai-writer'), $cycle);
            return $result;
        }
        $enqueued = self::enqueue_next_for_group($group, '', (int) $requested_by);
        if (is_wp_error($enqueued)) {
            $data = $enqueued->get_error_data();
            if (!is_array($data)) {
                $data = array();
            }
            $data['cycle_no'] = $cycle;
            $data['restarted'] = true;
            return new WP_Error(
                $enqueued->get_error_code(),
                sprintf(__('已进入第 %d 轮，但入队失败：%s', 'lisun-ai-writer'), $cycle, $enqueued->get_error_message()),
                $data
            );
        }
        if (!is_array($enqueued) || empty($enqueued['job_id'])) {
            $result['message'] = sprintf(__('已进入第 %d 轮，但当前没有可入队的产品（可能已达到篇数上限，或没有可用产品）。', 'lisun-ai-writer'), $cycle);
            return $result;
        }
        $result['job_id'] = (int) $enqueued['job_id'];
        $result['existing'] = !empty($enqueued['existing']);
        $result['product_id'] = (int) ($enqueued['product_id'] ?? 0);
        if ($result['existing']) {
            $result['message'] = sprintf(__('已进入第 %d 轮；该产品已有活动任务 #%d，未重复入队。', 'lisun-ai-writer'), $cycle, $result['job_id']);
            return $result;
        }
        $result['queued'] = (($enqueued['status'] ?? '') === LISUN_AI_Writer_Job_Repository::STATUS_QUEUED);
        $product_title = $result['product_id'] ? get_the_title($result['product_id']) : '';
        $result['message'] = $product_title !== ''
            ? sprintf(__('已开始第 %d 轮：已为「%s」入队生成任务 #%d。', 'lisun-ai-writer'), $cycle, $product_title, $result['job_id'])
            : sprintf(__('已开始第 %d 轮：已入队生成任务 #%d。', 'lisun-ai-writer'), $cycle, $result['job_id']);
        return $result;
    }

    public static function schedule_worker($delay_seconds = 0) {
        $settings = new LISUN_AI_Writer_Settings();
        if (!$settings->get('worker_enabled', true)) {
            return false;
        }
        $when = time() + max(0, (int) $delay_seconds);
        if ($delay_seconds > 0) {
            if (function_exists('wp_get_scheduled_event') && wp_get_scheduled_event(self::WORKER_HOOK, array(), $when)) {
                return true;
            }
            wp_schedule_single_event($when, self::WORKER_HOOK);
            return true;
        }
        $next = wp_next_scheduled(self::WORKER_HOOK);
        if ($next && $next <= time() + 5) {
            return true;
        }
        wp_schedule_single_event(time(), self::WORKER_HOOK);
        return true;
    }

    /**
     * Recover expired leases and make sure an existing queued/retry job has a
     * future worker event even when the previous single event was lost or the
     * worker was disabled when it fired.
     */
    public static function wake_existing_jobs() {
        $settings = new LISUN_AI_Writer_Settings();
        if (!$settings->get('worker_enabled', true)) {
            return false;
        }
        LISUN_AI_Writer_Job_Repository::recover_expired();
        $next = LISUN_AI_Writer_Job_Repository::next_available_at();
        if (!$next) {
            return false;
        }
        $next_ts = strtotime($next . ' UTC');
        $delay = $next_ts === false ? 0 : max(0, $next_ts - time());
        self::schedule_worker($delay);
        return true;
    }

    /**
     * Run at most one claimed job. Called by WP-Cron/CLI worker.
     *
     * @return array
     */
    public static function run_next($generator) {
        $settings = new LISUN_AI_Writer_Settings();
        if (!$settings->get('worker_enabled', true)) {
            return array('status' => 'disabled');
        }

        $job = LISUN_AI_Writer_Job_Repository::claim_next(self::LEASE_SECONDS);
        if (!$job) {
            return array('status' => 'idle');
        }
        $job_id = (int) $job->id;
        $owner = $job->lease_owner;
        $config = json_decode((string) $job->config_snapshot, true);
        if (!is_array($config)) {
            $config = array();
        }
        $post_status = 'draft';
        try {
            $published = !empty($config['topic_workflow'])
                ? LISUN_AI_Writer_Scheduled_Topics::published_checkpoint($job)
                : LISUN_AI_Writer_Post_Type::published_generated_checkpoint($job);
            $prepared = !empty($config['topic_workflow']) && !$published
                ? LISUN_AI_Writer_Scheduled_Topics::prepare($job, $owner, $config) : $config;
        } catch (Throwable $ignored) {
            $published = 0;
            $prepared = new WP_Error('topic_exception', __('自动选题未完成，请查看配置后重试。', 'lisun-ai-writer'));
        }
        if (is_array($prepared)) $config = $prepared;
        $options = array_merge($config, array(
            'provider'      => $job->provider ?: ($config['provider'] ?? ''),
            'model'         => $job->model ?: ($config['model'] ?? ''),
            'group_id'      => $job->group_id ? (int) $job->group_id : (int) ($config['group_id'] ?? 0),
            'cycle_no'      => $job->cycle_no ? (int) $job->cycle_no : (int) ($config['cycle_no'] ?? 0),
            'job_id'        => $job_id,
            'attempt'       => (int) $job->attempt,
            'lease_owner'   => $owner,
            'requested_by'  => $job->requested_by ? (int) $job->requested_by : 0,
            'target_keyword' => $config['target_keyword'] ?? '',
            'repair_feedback' => !empty($job->last_error_message) ? (string) $job->last_error_message : '',
        ));

        try {
            $generated_by = $job->trigger_type === 'schedule' ? 'cron' : 'manual';
            if ($published) {
                $result = array('post_id' => $published);
                $post_status = 'publish';
            } elseif (is_wp_error($prepared)) {
                $result = $prepared;
            } else {
                $result = $generator->generate((int) $job->product_id, $job->language, 'draft', $generated_by, $options);
                if (!is_wp_error($result) && !empty($result['post_id'])) {
                    if (!empty($config['topic_workflow'])) {
                        $post_status = LISUN_AI_Writer_Scheduled_Topics::finish($job, $owner, $config, (int) $result['post_id']);
                        if (is_wp_error($post_status)) $result = $post_status;
                    } elseif (($config['post_status'] ?? 'draft') === 'publish') {
                        $published_status = LISUN_AI_Writer_Post_Type::publish_generated_article((int) $result['post_id'], $job, $owner);
                        if (is_wp_error($published_status)) $result = $published_status;
                        elseif ($published_status === 'publish') {
                            $post_status = 'publish';
                            $result['status'] = 'publish';
                            $result['view_url'] = get_permalink((int) $result['post_id']);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $result = new WP_Error('exception', $e->getMessage());
        }

        if (is_wp_error($result)) {
            $code = $result->get_error_code();
            $message = $result->get_error_message();
            $data = $result->get_error_data();
            if (!is_array($data)) {
                $data = array();
            }

            if ($code === 'lease_lost') {
                // A new worker may own the job now. The stale worker must not
                // fail, retry, write checkpoints, or otherwise alter that job.
                LISUN_AI_Writer_Logger::warning('旧 Worker 租约已失效，已丢弃其生成结果。', array('job_id' => $job_id));
                return array('status' => 'lease_lost', 'job_id' => $job_id, 'error' => $message, 'error_code' => $code);
            }

            if (in_array($code, array('budget_exceeded', 'job_limit_exceeded', 'topic_limit'), true)) {
                $retry_at = !empty($data['retry_at']) ? (int) $data['retry_at'] : time() + HOUR_IN_SECONDS;
                LISUN_AI_Writer_Job_Repository::park_until($job_id, $owner, $retry_at, $code, $message);
                LISUN_AI_Writer_Logger::warning('生成任务因预算/上限暂停: ' . $message, array('job_id' => $job_id));
                self::schedule_worker(max(60, $retry_at - time()));
                return array('status' => 'paused', 'job_id' => $job_id, 'error' => $message);
            }

            $retryable = !empty($data['retryable']) || in_array($code, array(
                'truncated_response', 'rate_limited', 'invalid_json', 'missing_title', 'missing_html',
                'invalid_draft', 'invalid_title', 'title_too_long', 'unexpected_h1', 'unsafe_html',
                'empty_html', 'missing_sections', 'academic_structure_invalid', 'external_links_not_allowed', 'content_too_short', 'keyword_missing_title',
                'keyword_missing_body', 'keyword_frequency_invalid', 'keyword_placement_invalid', 'keyword_placement_unavailable',
                'evidence_missing', 'unknown_evidence', 'invalid_claim',
                'claim_without_evidence', 'unknown_claim_evidence', 'unresolved_placeholder',
            ), true);
            if ($retryable) {
                $delay = isset($data['retry_after']) && $data['retry_after'] !== null
                    ? max(1, (int) $data['retry_after'])
                    : min(1800, 60 * (int) pow(2, max(0, (int) $job->attempt - 1)));
                $delay = (int) apply_filters('lisun_ai_writer_job_retry_delay', $delay, $job, $result);
                $new_status = LISUN_AI_Writer_Job_Repository::mark_retry($job_id, $owner, $code, $message, $delay);
                LISUN_AI_Writer_Logger::warning(
                    "生成任务失败，状态={$new_status}: {$message}",
                    array('job_id' => $job_id, 'product_id' => (int) $job->product_id, 'error_code' => $code)
                );
                if ($new_status === LISUN_AI_Writer_Job_Repository::STATUS_RETRY) {
                    self::schedule_worker($delay);
                } elseif ($new_status === LISUN_AI_Writer_Job_Repository::STATUS_FAILED && class_exists('LISUN_AI_Writer_Inventory_Planner')) {
                    // The attempt budget was exhausted; release stock and the
                    // product's active slot just like any other terminal fail.
                    LISUN_AI_Writer_Inventory_Planner::release_job($job, 'failed');
                }
                self::schedule_follow_up();
                return array('status' => $new_status ?: 'lease_lost', 'job_id' => $job_id, 'error' => $message, 'error_code' => $code);
            }

            $marked_failed = LISUN_AI_Writer_Job_Repository::mark_failed($job_id, $owner, $code, $message);
            if (!$marked_failed) {
                LISUN_AI_Writer_Logger::warning('失败状态写入被拒绝：租约已失效，保留库存和槽位供当前 Worker 处理。', array('job_id' => $job_id));
                return array('status' => 'lease_lost', 'job_id' => $job_id, 'error' => $message, 'error_code' => $code);
            }
            if (class_exists('LISUN_AI_Writer_Inventory_Planner')) {
                LISUN_AI_Writer_Inventory_Planner::release_job($job, 'failed');
            }
            LISUN_AI_Writer_Logger::error(
                "生成任务永久失败: {$message}",
                array('job_id' => $job_id, 'product_id' => (int) $job->product_id, 'error_code' => $code)
            );
            self::schedule_follow_up();
            return array('status' => LISUN_AI_Writer_Job_Repository::STATUS_FAILED, 'job_id' => $job_id, 'error' => $message, 'error_code' => $code);
        }

        $post_id = (int) ($result['post_id'] ?? 0);
        $marked = $post_id && LISUN_AI_Writer_Job_Repository::mark_succeeded($job_id, $owner, $post_id);
        if (!$marked) {
            LISUN_AI_Writer_Logger::error(
                '生成任务完成但租约写入失败（可能已过期）',
                array('job_id' => $job_id, 'post_id' => $post_id)
            );
        }
        if ($marked && $post_status === 'publish') {
            update_post_meta($post_id, '_lisun_review_status', 'published');
            LISUN_AI_Writer_Logger::info('生成任务已按配置直接发布。', array('job_id' => $job_id, 'post_id' => $post_id));
        }
        if ($marked) {
            if (class_exists('LISUN_AI_Writer_Inventory_Planner')) {
                LISUN_AI_Writer_Inventory_Planner::on_job_succeeded($job, $post_id);
            }
            self::maybe_complete_group_cycle_after_success($job);
        }
        self::schedule_follow_up();
        return array('status' => $marked ? LISUN_AI_Writer_Job_Repository::STATUS_SUCCEEDED : 'lease_lost',
            'job_id' => $job_id, 'post_id' => $post_id, 'post_status' => $post_status);
    }

    private static function schedule_follow_up() {
        if (LISUN_AI_Writer_Job_Repository::has_runnable()) {
            self::schedule_worker(0);
        }
    }

    /**
     * A paused group is never visited by the due-date scheduler, so after its
     * last successful explicit run the UI could stay "in progress" forever.
     * Mark that cycle complete as soon as the final product succeeds and no
     * other job still reserves a product. This only updates cycle bookkeeping;
     * it never enables the schedule or starts another job.
     */
    private static function maybe_complete_group_cycle_after_success($job) {
        $group_id = (int) ($job->group_id ?? 0);
        $cycle_no = (int) ($job->cycle_no ?? 0);
        $language = (string) ($job->language ?? '');
        $snapshot = json_decode((string) ($job->config_snapshot ?? ''), true);
        if (empty($snapshot['manual_run_once'])) {
            return;
        }
        if ($group_id <= 0 || $cycle_no <= 0 || !is_callable(array('LISUN_AI_Writer_Product_Group', 'update'))) {
            return;
        }
        try {
            if (LISUN_AI_Writer_Job_Repository::has_active_for_group($group_id, $language)) {
                return;
            }
            $group = LISUN_AI_Writer_Product_Group::get($group_id);
            if (!$group || (int) ($group->cycle_no ?? 0) !== $cycle_no || !empty($group->cycle_completed_at_utc)) {
                return;
            }
            // Enabled recurring groups go through the scheduler. In particular
            // auto_restart_after_complete must stay reachable: marking them
            // completed here would make is_group_due() skip them forever.
            // This bookkeeping is only for an explicit run on a paused group.
            if (!empty($group->cron_enabled)) {
                return;
            }
            $fetcher = new LISUN_AI_Writer_Product_Fetcher();
            if (!is_callable(array($fetcher, 'get_next_unprocessed_product_in_group'))) {
                return;
            }
            $next = $fetcher->get_next_unprocessed_product_in_group($group_id, $language, $cycle_no);
            if (!empty($next)) {
                return;
            }
            $now = LISUN_AI_Writer_Job_Repository::utc_now();
            if (LISUN_AI_Writer_Product_Group::update($group_id, array(
                'cycle_completed_at_utc' => $now,
                'last_scheduled_at_utc' => $now,
            ))) {
                LISUN_AI_Writer_Logger::info("分组 {$group_id} 第 {$cycle_no} 轮已全部完成，自动调度停止", array('group_id' => $group_id));
            }
        } catch (Throwable $ignored) {
            // Bookkeeping must not turn a successfully written article into a failure.
        }
    }

    public static function retry_job($job_id) {
        $result = LISUN_AI_Writer_Job_Repository::retry_failed((int) $job_id);
        if (!is_wp_error($result)) {
            self::schedule_worker(0);
        }
        return $result;
    }

    public static function cancel_job($job_id) {
        return LISUN_AI_Writer_Job_Repository::cancel((int) $job_id);
    }
}
