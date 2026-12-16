<?php
/**
 * WP Cron 定时任务管理
 *
 * v2.2.0: 新增 REST API 外部 Cron 端点、execute() 返回值支持
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Cron {

    const CRON_HOOK     = 'lisun_ai_writer_cron';
    const REST_NAMESPACE = 'lisun-ai/v1';
    const REST_ROUTE     = '/cron-trigger';

    private $generator;
    private $scheduler;

    /**
     * @param LISUN_AI_Writer_Article_Generator $generator
     * @param LISUN_AI_Writer_Group_Scheduler   $scheduler
     */
    public function __construct($generator, $scheduler = null) {
        $this->generator = $generator;
        $this->scheduler = $scheduler;
        add_filter('cron_schedules', array($this, 'add_cron_schedules'));
        add_action(self::CRON_HOOK, array($this, 'execute'));
        add_action('rest_api_init', array($this, 'register_rest_routes'));
    }

    /**
     * 注册 REST API 端点（用于外部真实 Cron 调用）
     */
    public function register_rest_routes() {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, array(
            'methods'             => 'GET',
            'callback'            => array($this, 'handle_rest_cron'),
            'permission_callback' => '__return_true',
        ));
    }

    /**
     * REST API Cron 处理
     *
     * GET /wp-json/lisun-ai/v1/cron-trigger?token=XXX
     */
    public function handle_rest_cron($request) {
        $settings = new LISUN_AI_Writer_Settings();
        $configured_token = $settings->get_external_cron_token();

        // Token 认证
        if (empty($configured_token)) {
            return new WP_REST_Response(array(
                'error'   => 'disabled',
                'message' => __('外部 Cron 未启用，请在设置页配置 Token。', 'lisun-ai-writer'),
            ), 403);
        }

        $provided_token = $request->get_param('token') ?? '';
        if (!hash_equals($configured_token, $provided_token)) {
            return new WP_REST_Response(array(
                'error'   => 'invalid_token',
                'message' => __('Token 无效。', 'lisun-ai-writer'),
            ), 401);
        }

        $result = $this->execute();

        return new WP_REST_Response(array(
            'success'   => true,
            'processed' => $result ? count($result) : 0,
            'details'   => $result,
        ), 200);
    }

    public function add_cron_schedules($schedules) {
        $intervals = LISUN_AI_Writer_Settings::get_cron_intervals();
        foreach ($intervals as $key => $data) {
            if (!isset($schedules[$key])) {
                $schedules[$key] = array(
                    'interval' => $data['seconds'],
                    'display'  => $data['label'],
                );
            }
        }
        return $schedules;
    }

    /**
     * 安排全局 cron hook（以最短间隔运行，用于检查各分组）
     */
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
        LISUN_AI_Writer_Logger::info("Cron 已重新安排", array('interval' => $interval));
    }

    public function unschedule() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    /**
     * Cron 执行入口
     *
     * 遍历所有已启用调度的分组，对到期分组各处理一个产品。
     *
     * @return array 执行结果摘要数组
     */
    public function execute() {
        $settings = new LISUN_AI_Writer_Settings();
        if (!$settings->get_api_key()) {
            LISUN_AI_Writer_Logger::warning('Cron 跳过: 未配置 API Key');
            return array();
        }

        LISUN_AI_Writer_Logger::debug('Cron 任务开始');

        $results = array();

        // === 新模式：分组独立调度 ===
        if ($this->scheduler) {
            try {
                $due_groups = $this->scheduler->get_due_groups();

                if (empty($due_groups)) {
                    LISUN_AI_Writer_Logger::debug('Cron: 无到期分组');
                    LISUN_AI_Writer_Logger::debug('Cron 任务结束');
                    return array();
                }

                LISUN_AI_Writer_Logger::info(
                    "Cron: " . count($due_groups) . " 个分组到期，开始处理",
                    array('group_count' => count($due_groups))
                );

                $language = $settings->get_default_language();
                $status   = $settings->get_default_status();
                $processed = 0;

                foreach ($due_groups as $group) {
                    try {
                        // 获取锁，防止并发重复执行
                        if (!$this->scheduler->acquire_lock($group->id)) {
                            LISUN_AI_Writer_Logger::debug("Cron 分组: {$group->name} 已被其他进程处理，跳过");
                            $results[] = array('group' => $group->name, 'status' => 'locked');
                            continue;
                        }

                        $result = $this->generator->generate_next_for_group($group, $language, $status);

                        if (is_null($result)) {
                            $this->scheduler->release_lock($group->id);
                            $results[] = array('group' => $group->name, 'status' => 'no_products');
                            LISUN_AI_Writer_Logger::info(
                                "Cron 分组: {$group->name} 无可处理产品"
                            );
                        } elseif (is_wp_error($result)) {
                            $this->scheduler->release_lock($group->id);
                            $results[] = array('group' => $group->name, 'status' => 'error', 'message' => $result->get_error_message());
                            LISUN_AI_Writer_Logger::error(
                                "Cron 分组: {$group->name} 失败 — {$result->get_error_message()}"
                            );
                        } else {
                            $this->scheduler->mark_run_completed($group->id);
                            $processed++;
                            $results[] = array(
                                'group'     => $group->name,
                                'status'    => 'success',
                                'post_id'   => $result['post_id'],
                                'product'   => $result['product'],
                                'tokens'    => $result['usage']['total_tokens'] ?? 0,
                            );
                            LISUN_AI_Writer_Logger::info(
                                "Cron 分组: {$group->name} 成功 — post_id={$result['post_id']}",
                                array(
                                    'group_id'    => $group->id,
                                    'product_id'  => $result['product_id'] ?? 0,
                                    'post_id'     => $result['post_id'],
                                    'tokens'      => $result['usage']['total_tokens'] ?? 0,
                                )
                            );
                        }

                        // 分组间延迟 1 秒，避免 API 并发压力
                        sleep(1);
                    } catch (Exception $e) {
                        $this->scheduler->release_lock($group->id);
                        $results[] = array('group' => $group->name, 'status' => 'exception', 'message' => $e->getMessage());
                        LISUN_AI_Writer_Logger::error(
                            "Cron 分组异常: {$group->name} — {$e->getMessage()}"
                        );
                    }
                }

                LISUN_AI_Writer_Logger::info(
                    "Cron 完成: 处理 {$processed} 个分组"
                );

            } catch (Exception $e) {
                LISUN_AI_Writer_Logger::error("Cron 异常: {$e->getMessage()}");
            }

            LISUN_AI_Writer_Logger::debug('Cron 任务结束');
            return $results;
        }

        // === 旧模式：全局轮询（向后兼容，无分组调度器时使用）===
        try {
            $result = $this->generator->generate_next_for_cron();

            if (is_null($result)) {
                LISUN_AI_Writer_Logger::info('Cron: 无可处理产品');
                $results[] = array('status' => 'no_products');
            } elseif (is_wp_error($result)) {
                LISUN_AI_Writer_Logger::error("Cron 失败: {$result->get_error_message()}");
                $results[] = array('status' => 'error', 'message' => $result->get_error_message());
            } else {
                LISUN_AI_Writer_Logger::info(
                    "Cron 成功: post_id={$result['post_id']}, product={$result['product']}",
                    array(
                        'product_id' => $result['product_id'] ?? 0,
                        'post_id'    => $result['post_id'],
                        'tokens'     => $result['usage']['total_tokens'] ?? 0,
                    )
                );
                $results[] = array(
                    'status'  => 'success',
                    'post_id' => $result['post_id'],
                    'product' => $result['product'],
                    'tokens'  => $result['usage']['total_tokens'] ?? 0,
                );
            }
        } catch (Exception $e) {
            LISUN_AI_Writer_Logger::error("Cron 异常: {$e->getMessage()}");
            $results[] = array('status' => 'exception', 'message' => $e->getMessage());
        }

        LISUN_AI_Writer_Logger::debug('Cron 任务结束');
        return $results;
    }

    public function get_next_scheduled() {
        return wp_next_scheduled(self::CRON_HOOK);
    }

    /**
     * 手动触发：处理所有到期分组
     *
     * @return array|null
     */
    public function trigger_now() {
        if ($this->scheduler) {
            $due_groups = $this->scheduler->get_due_groups();
            if (empty($due_groups)) {
                return $this->generator->generate_next_for_cron();
            }
            $settings = new LISUN_AI_Writer_Settings();
            $language = $settings->get_default_language();
            $status   = $settings->get_default_status();
            return $this->generator->generate_next_for_group($due_groups[0], $language, $status);
        }
        return $this->generator->generate_next_for_cron();
    }
}
