<?php
/**
 * 后台页面渲染
 *
 * 从 class-admin-ui.php 拆分出来的纯页面渲染逻辑
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Admin_Pages {

    private $generator;
    private $product_fetcher;

    public function __construct($generator, $product_fetcher) {
        $this->generator       = $generator;
        $this->product_fetcher = $product_fetcher;
    }

    // ==================== 仪表盘（v2.7.0） ====================

    public function render_dashboard_page() {
        $settings  = new LISUN_AI_Writer_Settings();
        $logs_data = LISUN_AI_Writer_Logger::get_logs(array(), 1, 15);
        $stats     = LISUN_AI_Writer_Logger::get_stats();
        $groups    = LISUN_AI_Writer_Product_Group::get_all();
        $fetcher   = new LISUN_AI_Writer_Product_Fetcher();

        // 产品总数
        $total_products = 0;
        $pt = LISUN_AI_Writer_Product_Fetcher::get_product_post_type();
        $counts = wp_count_posts($pt);
        $total_products = isset($counts->publish) ? (int) $counts->publish : 0;

        // 已生成文章数
        global $wpdb;
        $generated_articles = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_lisun_product_id'"
            )
        );

        // 分组状态
        $enabled_groups  = 0;
        $paused_groups   = 0;
        $total_products_in_groups = 0;
        foreach ($groups as $g) {
            $total_products_in_groups += (int) ($g['product_count'] ?? 0);
            if (!empty($g['cron_enabled'])) {
                $enabled_groups++;
            } else {
                $paused_groups++;
            }
        }

        $provider = $settings->get_default_provider();
        $provider_label = LISUN_AI_Writer_AI_Provider::get_available_providers()[$provider] ?? $provider;
        $language = $settings->get_default_language() === 'en' ? 'EN' : 'CN';
        ?>
        <div class="wrap lisun-ai-writer-wrap lisun-dashboard">
            <div class="lisun-page-header">
                <div class="lisun-page-header-left">
                    <h1>📊 <?php esc_html_e('LISUN AI Writer 仪表盘', 'lisun-ai-writer'); ?></h1>
                    <p class="description">v<?php echo esc_html(LISUN_AI_WRITER_VERSION); ?> — <?php esc_html_e('AI 自动生成学术论文格式行业文章', 'lisun-ai-writer'); ?></p>
                </div>
                <div class="lisun-page-header-right">
                    <a href="<?php echo admin_url('admin.php?page=lisun-ai-writer-products'); ?>" class="button button-primary">
                        ✍️ <?php esc_html_e('生成文章', 'lisun-ai-writer'); ?>
                    </a>
                </div>
            </div>

            <!-- 统计卡片 -->
            <div class="lisun-stats-row lisun-dashboard-stats">
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo number_format($total_products); ?></span>
                    <span class="lisun-stat-label">📦 <?php esc_html_e('产品总数', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card lisun-stat-success">
                    <span class="lisun-stat-num"><?php echo number_format($generated_articles); ?></span>
                    <span class="lisun-stat-label">📄 <?php esc_html_e('已生成文章', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo count($groups); ?></span>
                    <span class="lisun-stat-label">📁 <?php esc_html_e('产品分组', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card lisun-stat-warning">
                    <span class="lisun-stat-num"><?php echo (int) $enabled_groups; ?>/<?php echo (int) $paused_groups; ?></span>
                    <span class="lisun-stat-label">⏰ <?php esc_html_e('启用/暂停调度', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo number_format((int) $stats['total_tokens']); ?></span>
                    <span class="lisun-stat-label">🔢 <?php esc_html_e('Token 总用量', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num">¥<?php echo number_format($stats['estimated_cost'] ?? 0, 2); ?></span>
                    <span class="lisun-stat-label">💰 <?php esc_html_e('预估成本', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card <?php echo ($stats['error_rate'] ?? 0) > 10 ? 'lisun-stat-error' : ''; ?>">
                    <span class="lisun-stat-num"><?php echo esc_html($stats['error_rate'] ?? 0); ?>%</span>
                    <span class="lisun-stat-label">⚠️ <?php esc_html_e('API 错误率', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo (int) $stats['total_calls']; ?></span>
                    <span class="lisun-stat-label">🔄 <?php esc_html_e('API 调用次数', 'lisun-ai-writer'); ?></span>
                </div>
            </div>

            <!-- 当前配置概览 -->
            <div class="lisun-dashboard-grid">
                <div class="lisun-card lisun-dashboard-config">
                    <div class="lisun-card-header">
                        <h3>⚙️ <?php esc_html_e('当前配置', 'lisun-ai-writer'); ?></h3>
                    </div>
                    <table class="lisun-config-table">
                        <tr><td><?php esc_html_e('默认 AI', 'lisun-ai-writer'); ?></td><td><strong><?php echo esc_html($provider_label); ?></strong></td></tr>
                        <tr><td><?php esc_html_e('默认语言', 'lisun-ai-writer'); ?></td><td><strong><?php echo esc_html($language); ?></strong></td></tr>
                        <tr><td><?php esc_html_e('发布状态', 'lisun-ai-writer'); ?></td><td><strong><?php echo $settings->get_default_status() === 'publish' ? esc_html__('直接发布', 'lisun-ai-writer') : esc_html__('草稿', 'lisun-ai-writer'); ?></strong></td></tr>
                        <tr><td><?php esc_html_e('字数范围', 'lisun-ai-writer'); ?></td><td><strong><?php echo (int) $settings->get('article_min_words', 800); ?> – <?php echo (int) $settings->get('article_max_words', 1500); ?></strong></td></tr>
                        <tr><td><?php esc_html_e('SEO 元数据', 'lisun-ai-writer'); ?></td><td><strong><?php echo $settings->get('seo_metadata_enabled', true) ? '✅ ' . esc_html__('启用', 'lisun-ai-writer') : '❌ ' . esc_html__('禁用', 'lisun-ai-writer'); ?></strong></td></tr>
                        <tr><td><?php esc_html_e('循环策略', 'lisun-ai-writer'); ?></td><td><strong><?php echo $settings->get('auto_restart_after_complete', false) ? '🔄 ' . esc_html__('自动重新轮询', 'lisun-ai-writer') : '⏹️ ' . esc_html__('完成后停止', 'lisun-ai-writer'); ?></strong></td></tr>
                    </table>
                    <div style="padding:10px 14px">
                        <a href="<?php echo admin_url('admin.php?page=lisun-ai-writer-settings'); ?>" class="button button-small"><?php esc_html_e('修改设置', 'lisun-ai-writer'); ?></a>
                    </div>
                </div>

                <div class="lisun-card lisun-dashboard-groups">
                    <div class="lisun-card-header">
                        <h3>📁 <?php esc_html_e('分组概览', 'lisun-ai-writer'); ?></h3>
                        <a href="<?php echo admin_url('admin.php?page=lisun-ai-writer-groups'); ?>" class="button button-small"><?php esc_html_e('管理分组', 'lisun-ai-writer'); ?></a>
                    </div>
                    <?php if (empty($groups)): ?>
                        <p style="padding:10px 14px;color:#999"><?php esc_html_e('暂无分组。创建分组并添加产品即可开始自动生成。', 'lisun-ai-writer'); ?></p>
                    <?php else: ?>
                    <table class="lisun-dashboard-groups-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('分组', 'lisun-ai-writer'); ?></th>
                                <th><?php esc_html_e('产品数', 'lisun-ai-writer'); ?></th>
                                <th><?php esc_html_e('调度', 'lisun-ai-writer'); ?></th>
                                <th><?php esc_html_e('上次运行', 'lisun-ai-writer'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($groups as $g): ?>
                            <tr>
                                <td>
                                    <strong><?php echo esc_html($g['name']); ?></strong>
                                    <?php if (!empty($g['ai_model'])): ?>
                                        <br><small style="color:var(--lisun-gray-600)"><?php echo esc_html($g['ai_model']); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo (int) $g['product_count']; ?></td>
                                <td>
                                    <?php if (!empty($g['cron_enabled'])): ?>
                                        <span style="color:#1a7d2c">● <?php echo esc_html($g['cron_interval'] ?? 'daily'); ?></span>
                                    <?php else: ?>
                                        <span style="color:#999">○ <?php esc_html_e('暂停', 'lisun-ai-writer'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $last = $g['last_scheduled_at_utc'] ?? '';
                                    if ($last && $last !== '0000-00-00 00:00:00') {
                                        echo esc_html(wp_date('Y-m-d H:i', strtotime($last . ' UTC'), wp_timezone()));
                                    } else {
                                        echo '<span style="color:#999">—</span>';
                                    }
                                    ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                </div>
            </div>

            <!-- 最近活动 -->
            <div class="lisun-card lisun-dashboard-activity">
                <div class="lisun-card-header">
                    <h3>📋 <?php esc_html_e('最近活动', 'lisun-ai-writer'); ?></h3>
                    <a href="<?php echo admin_url('admin.php?page=lisun-ai-writer-logs'); ?>" class="button button-small"><?php esc_html_e('查看全部日志', 'lisun-ai-writer'); ?></a>
                </div>
                <?php if (empty($logs_data['logs'])): ?>
                    <p style="padding:10px 14px;color:#999"><?php esc_html_e('暂无活动记录。', 'lisun-ai-writer'); ?></p>
                <?php else: ?>
                <table class="lisun-dashboard-logs-table">
                    <thead>
                        <tr>
                            <th style="width:60px"><?php esc_html_e('级别', 'lisun-ai-writer'); ?></th>
                            <th style="width:130px"><?php esc_html_e('时间', 'lisun-ai-writer'); ?></th>
                            <th><?php esc_html_e('消息', 'lisun-ai-writer'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs_data['logs'] as $log): ?>
                        <tr class="<?php echo esc_attr(LISUN_AI_Writer_Logger::get_level_class($log['level'])); ?>">
                            <td>
                                <span class="lisun-log-level"><?php echo LISUN_AI_Writer_Logger::get_level_icon($log['level']); ?> <?php echo esc_html(strtoupper($log['level'])); ?></span>
                            </td>
                            <td><?php echo esc_html(wp_date('m-d H:i:s', strtotime($log['created_at']))); ?></td>
                            <td><?php echo esc_html($log['message']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    // ==================== 生成任务 ====================

    public function render_jobs_page() {
        if (!LISUN_AI_Writer_Capabilities::can_manage()) {
            wp_die(esc_html__('没有权限。', 'lisun-ai-writer'));
        }
        $labels = array(
            'queued'    => __('排队', 'lisun-ai-writer'),
            'running'   => __('运行中', 'lisun-ai-writer'),
            'retry_wait'=> __('等待重试', 'lisun-ai-writer'),
            'succeeded' => __('已成功', 'lisun-ai-writer'),
            'failed'    => __('失败', 'lisun-ai-writer'),
            'cancelled' => __('已取消', 'lisun-ai-writer'),
        );
        $filter_status = sanitize_key($_GET['job_status'] ?? '');
        if (!isset($labels[$filter_status])) {
            $filter_status = '';
        }
        $filter_search = sanitize_text_field(wp_unslash($_GET['job_search'] ?? ''));
        $page_no = max(1, (int) ($_GET['job_page'] ?? 1));
        $result = LISUN_AI_Writer_Job_Repository::query(array(
            'page' => $page_no, 'per_page' => 20, 'status' => $filter_status, 'search' => $filter_search,
        ));
        $jobs = $result['jobs'];
        $counts = LISUN_AI_Writer_Job_Repository::status_counts();
        ?>
        <div class="wrap lisun-ai-writer-wrap">
            <h1><?php esc_html_e('生成任务', 'lisun-ai-writer'); ?></h1>
            <p class="description"><?php esc_html_e('每次生成先进入任务队列；任务成功只生成待审草稿，不会自动发布。', 'lisun-ai-writer'); ?></p>
            <form method="get" class="lisun-toolbar">
                <input type="hidden" name="page" value="lisun-ai-writer-jobs">
                <select name="job_status">
                    <option value=""><?php esc_html_e('全部状态', 'lisun-ai-writer'); ?></option>
                    <?php foreach ($labels as $key => $label): ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($filter_status, $key); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="search" name="job_search" value="<?php echo esc_attr($filter_search); ?>"
                       placeholder="<?php esc_attr_e('搜索产品名称或 ID…', 'lisun-ai-writer'); ?>">
                <button type="submit" class="button"><?php esc_html_e('筛选', 'lisun-ai-writer'); ?></button>
                <span class="description"><?php printf(esc_html__('共 %d 条任务；失败任务可筛选查看并处理。', 'lisun-ai-writer'), (int) $result['total']); ?></span>
            </form>
            <div class="lisun-stats-row">
                <?php foreach ($labels as $key => $label): ?>
                    <div class="lisun-stat-card">
                        <span class="lisun-stat-num"><?php echo (int) ($counts[$key] ?? 0); ?></span>
                        <span class="lisun-stat-label"><?php echo esc_html($label); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <table class="wp-list-table widefat fixed striped">
                <thead><tr>
                    <th><?php esc_html_e('ID', 'lisun-ai-writer'); ?></th>
                    <th><?php esc_html_e('产品', 'lisun-ai-writer'); ?></th>
                    <th><?php esc_html_e('状态', 'lisun-ai-writer'); ?></th>
                    <th><?php esc_html_e('模型', 'lisun-ai-writer'); ?></th>
                    <th><?php esc_html_e('尝试', 'lisun-ai-writer'); ?></th>
                    <th><?php esc_html_e('文章', 'lisun-ai-writer'); ?></th>
                    <th><?php esc_html_e('最后错误', 'lisun-ai-writer'); ?></th>
                    <th><?php esc_html_e('操作', 'lisun-ai-writer'); ?></th>
                </tr></thead>
                <tbody>
                <?php if (empty($jobs)): ?>
                    <tr><td colspan="8"><?php esc_html_e('暂无任务。', 'lisun-ai-writer'); ?></td></tr>
                <?php else: foreach ($jobs as $job): ?>
                    <tr>
                        <td>#<?php echo (int) $job->id; ?></td>
                        <td><?php echo esc_html((isset($job->product_title) && $job->product_title !== '' ? $job->product_title : get_the_title((int) $job->product_id)) ?: ('#' . (int) $job->product_id)); ?><br><small><?php echo esc_html(strtoupper($job->language)); ?></small></td>
                        <td><span class="lisun-job-status lisun-job-<?php echo esc_attr($job->status); ?>"><?php echo esc_html($labels[$job->status] ?? $job->status); ?></span></td>
                        <td><?php echo esc_html(($job->provider ?: '—') . ' / ' . ($job->model ?: '—')); ?></td>
                        <td><?php echo (int) $job->attempt; ?>/<?php echo (int) $job->max_attempts; ?></td>
                        <td><?php if ($job->post_id): ?><a href="<?php echo esc_url(get_edit_post_link((int) $job->post_id)); ?>"><?php esc_html_e('编辑草稿', 'lisun-ai-writer'); ?></a><?php else: ?>—<?php endif; ?></td>
                        <td><?php echo $job->last_error_message ? esc_html($job->last_error_message) : '—'; ?></td>
                        <td>
                            <?php if ($job->status === 'failed'): ?>
                                <button class="button button-small lisun-retry-job" data-job-id="<?php echo (int) $job->id; ?>"><?php esc_html_e('重试', 'lisun-ai-writer'); ?></button>
                            <?php endif; ?>
                            <?php if (in_array($job->status, array('queued','retry_wait','failed'), true)): ?>
                                <button class="button button-small lisun-cancel-job" data-job-id="<?php echo (int) $job->id; ?>"><?php esc_html_e('取消', 'lisun-ai-writer'); ?></button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
            <?php if ((int) $result['pages'] > 1): ?>
                <div class="tablenav"><div class="tablenav-pages">
                    <?php
                    for ($i = 1; $i <= (int) $result['pages']; $i++) {
                        $url = add_query_arg(array(
                            'page' => 'lisun-ai-writer-jobs',
                            'job_status' => $filter_status,
                            'job_search' => $filter_search,
                            'job_page' => $i,
                        ), admin_url('admin.php'));
                        printf('<a class="button %s" href="%s">%d</a> ', $i === (int) $result['page'] ? 'button-primary' : '', esc_url($url), $i);
                    }
                    ?>
                </div></div>
            <?php endif; ?>
        </div>
        <?php
    }

    // ==================== 主页面：产品列表 + 生成 ====================

    public function render_main_page() {
        $settings   = new LISUN_AI_Writer_Settings();
        $lang       = sanitize_key($_GET['lang'] ?? $settings->get_default_language());
        if (!in_array($lang, array('zh', 'en'), true)) {
            $lang = 'zh';
        }
        $status     = 'draft';
        $search     = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $group_id   = (int) ($_GET['group_id'] ?? 0);
        $page       = max(1, (int) ($_GET['paged'] ?? 1));

        $result   = $this->product_fetcher->get_products($page, 20, array('search' => $search));
        $products = $result['products'];
        $total    = $result['total'];
        $pages    = $result['pages'];

        $processed_ids = $this->product_fetcher->get_processed_product_ids($lang);
        $groups        = LISUN_AI_Writer_Product_Group::get_all();

        if ($group_id) {
            $group_product_ids = LISUN_AI_Writer_Product_Group::get_product_ids((int) $group_id);
            $products = array_filter($products, function ($p) use ($group_product_ids) {
                return in_array($p['id'], $group_product_ids);
            });
            $total = count($products);
            $pages = 1;
        }

        include LISUN_AI_WRITER_DIR . 'templates/admin-page.php';
    }

    // ==================== 分组管理页面 ====================

    public function render_groups_page() {
        if (!LISUN_AI_Writer_Capabilities::can_manage()) {
            wp_die(esc_html__('没有权限。', 'lisun-ai-writer'));
        }
        $groups = LISUN_AI_Writer_Product_Group::get_all();

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lisun_group_action'])) {
            check_admin_referer('lisun_group_action');
            $tables_ok = LISUN_AI_Writer_DB::maybe_create_tables();
            $action = $_POST['lisun_group_action'];

            if ($action === 'create' && !empty($_POST['group_name'])) {
                global $wpdb;
                $name = sanitize_text_field($_POST['group_name']);
                if (!$tables_ok) {
                    echo '<div class="notice notice-error"><p>❌ ' .
                        esc_html__('数据库表未就绪，请检查 MySQL 权限或手动执行 install.php。', 'lisun-ai-writer') .
                        '</p></div>';
                } else {
                    $insert_data = array(
                        'name'        => $name,
                        'description' => $_POST['group_description'] ?? '',
                        'keywords'    => $_POST['group_keywords'] ?? '',
                    );
                    $gid = LISUN_AI_Writer_Product_Group::create($insert_data);
                    if ($gid) {
                        echo '<div class="notice notice-success"><p>✅ ' . esc_html__('分组已创建', 'lisun-ai-writer') . ' (ID:' . (int)$gid . ')</p></div>';
                    } else {
                        $table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUPS);
                        echo '<div class="notice notice-error"><p>❌ <strong>' . esc_html__('创建失败', 'lisun-ai-writer') . '</strong></p>';
                        echo '<table style="font-size:12px;margin:5px 0">';
                        echo '<tr><td style="padding:2px 8px">name</td><td><code>' . esc_html($insert_data['name'] ?? '') . '</code></td></tr>';
                        echo '<tr><td style="padding:2px 8px">description</td><td><code>' . esc_html($insert_data['description'] ?? '') . '</code></td></tr>';
                        echo '<tr><td style="padding:2px 8px">keywords</td><td><code>' . esc_html($insert_data['keywords'] ?? '') . '</code></td></tr>';
                        echo '<tr><td style="padding:2px 8px">db_error</td><td><code>' . esc_html($wpdb->last_error) . '</code></td></tr>';
                        echo '<tr><td style="padding:2px 8px">last_query</td><td><code>' . esc_html($wpdb->last_query) . '</code></td></tr>';
                        echo '<tr><td style="padding:2px 8px">prefix</td><td><code>' . esc_html($wpdb->prefix) . '</code></td></tr>';
                        echo '<tr><td style="padding:2px 8px">target_table</td><td><code>' . esc_html($table) . '</code></td></tr>';
                        echo '</table>';
                        echo '<p style="font-size:11px;color:#666">' . esc_html__('请将上方信息反馈给开发者。', 'lisun-ai-writer') . '</p>';
                        echo '</div>';
                    }
                }
                $groups = LISUN_AI_Writer_Product_Group::get_all();
            }

            if ($action === 'add_product' && !empty($_POST['group_id']) && !empty($_POST['product_ids'])) {
                $ids = array_map('intval', explode(',', $_POST['product_ids']));
                $count = LISUN_AI_Writer_Product_Group::add_products((int) $_POST['group_id'], $ids);
                echo '<div class="notice notice-success"><p>' .
                    sprintf(__('已添加 %d 个产品到分组。', 'lisun-ai-writer'), $count) .
                    '</p></div>';
                $groups = LISUN_AI_Writer_Product_Group::get_all();
            }
        }

        // 输出分组 ID JSON（供 JS 初始化使用）
        $group_ids_json = json_encode(array_map(function($g) { return (int) $g['id']; }, $groups));

        // 统计信息
        $total_products = array_sum(array_column($groups, 'product_count'));
        $enabled_count = count(array_filter($groups, function($g) { return !empty($g['cron_enabled']); }));

        ?>
        <div class="wrap lisun-ai-writer-wrap">
            <div class="lisun-page-header">
                <div class="lisun-page-header-left">
                    <h1>⚙️ <?php esc_html_e('产品分组管理', 'lisun-ai-writer'); ?></h1>
                    <p class="description"><?php esc_html_e('创建产品分组，配置独立调度策略，AI 按分组自动生成行业文章。', 'lisun-ai-writer'); ?></p>
                </div>
                <div class="lisun-page-header-right">
                    <button class="button button-primary lisun-toggle-create" id="lisun-toggle-create-btn">
                        ➕ <?php esc_html_e('新建分组', 'lisun-ai-writer'); ?>
                    </button>
                    <button class="button lisun-toggle-import" id="lisun-toggle-import-btn">
                        📥 <?php esc_html_e('导入分组', 'lisun-ai-writer'); ?>
                    </button>
                </div>
            </div>

            <!-- 统计卡片 -->
            <div class="lisun-stats-row lisun-group-stats">
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo count($groups); ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('分组总数', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo (int) $total_products; ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('关联产品', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card lisun-stat-success">
                    <span class="lisun-stat-num"><?php echo $enabled_count; ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('已启用调度', 'lisun-ai-writer'); ?></span>
                </div>
            </div>

            <!-- 导入分组（默认折叠） -->
            <div class="lisun-card lisun-import-card" id="lisun-import-card" style="display:none">
                <div class="lisun-card-header">
                    <h3>📥 <?php esc_html_e('导入分组', 'lisun-ai-writer'); ?></h3>
                    <button type="button" class="lisun-card-close" id="lisun-import-close">&times;</button>
                </div>
                <div class="lisun-import-form">
                    <textarea id="lisun-import-json" rows="6" class="large-text" style="width:100%" placeholder="<?php esc_attr_e('粘贴导出的 JSON 数据...', 'lisun-ai-writer'); ?>"></textarea>
                    <div style="margin-top:10px">
                        <button type="button" class="button button-primary" id="lisun-import-submit">✅ <?php esc_html_e('导入', 'lisun-ai-writer'); ?></button>
                        <span id="lisun-import-result" style="margin-left:10px;font-size:13px"></span>
                    </div>
                </div>
            </div>

            <!-- 新建分组（默认折叠） -->
            <div class="lisun-card lisun-create-card" id="lisun-create-card" style="display:none">
                <div class="lisun-card-header">
                    <h3>📝 <?php esc_html_e('新建产品分组', 'lisun-ai-writer'); ?></h3>
                    <button type="button" class="lisun-card-close" id="lisun-create-close">&times;</button>
                </div>
                <form method="post" class="lisun-create-form">
                    <?php wp_nonce_field('lisun_group_action'); ?>
                    <input type="hidden" name="lisun_group_action" value="create">
                    <div class="lisun-create-grid">
                        <div class="lisun-create-field">
                            <label><?php esc_html_e('分组名称 *', 'lisun-ai-writer'); ?></label>
                            <input type="text" name="group_name" placeholder="<?php esc_attr_e('如：EMC 电磁兼容测试', 'lisun-ai-writer'); ?>" required>
                        </div>
                        <div class="lisun-create-field">
                            <label><?php esc_html_e('描述（可选）', 'lisun-ai-writer'); ?></label>
                            <input type="text" name="group_description" placeholder="<?php esc_attr_e('简短说明此分组的用途', 'lisun-ai-writer'); ?>">
                        </div>
                        <div class="lisun-create-field lisun-create-field-full">
                            <label><?php esc_html_e('SEO 关键词', 'lisun-ai-writer'); ?></label>
                            <input type="text" name="group_keywords" placeholder="<?php esc_attr_e('逗号分隔，如：EMC tester, EMI receiver, electromagnetic compatibility', 'lisun-ai-writer'); ?>">
                        </div>
                    </div>
                    <div class="lisun-create-actions">
                        <button type="submit" class="button button-primary button-hero">✅ <?php esc_html_e('创建分组', 'lisun-ai-writer'); ?></button>
                    </div>
                </form>
            </div>

            <!-- 分组列表 -->
            <?php if (empty($groups)): ?>
                <div class="lisun-card lisun-empty-card">
                    <h3><?php esc_html_e('暂无分组', 'lisun-ai-writer'); ?></h3>
                    <p><?php esc_html_e('点击上方「新建分组」按钮创建第一个产品分组，开始自动生成。', 'lisun-ai-writer'); ?></p>
                </div>
            <?php endif; ?>

            <?php foreach ($groups as $group): ?>
                <?php
                    $is_active = !empty($group['cron_enabled']);
                    $has_schedule = $is_active && !empty($group['last_scheduled_at_utc']) && $group['last_scheduled_at_utc'] !== '0000-00-00 00:00:00';
                    $scheduler = new LISUN_AI_Writer_Group_Scheduler();
                    $next_run = $is_active ? $scheduler->get_next_run_display($group) : null;
                    $status_class = $is_active ? 'lisun-group-active' : 'lisun-group-inactive';
                    $cycle_no = max(1, (int) ($group['cycle_no'] ?? 1));
                    $cycle_completed = !empty($group['cycle_completed_at_utc']);
                ?>
                <div class="lisun-card lisun-group-card <?php echo $status_class; ?>" id="group-card-<?php echo esc_attr($group['id']); ?>">
                    <!-- 分组头部 -->
                    <div class="lisun-group-header">
                        <div class="lisun-group-header-left">
                            <span class="lisun-group-status-dot <?php echo $is_active ? 'active' : ''; ?>" title="<?php echo $is_active ? esc_attr__('调度已启用', 'lisun-ai-writer') : esc_attr__('调度已暂停', 'lisun-ai-writer'); ?>"></span>
                            <div class="lisun-group-title-area">
                                <strong class="lisun-group-name"><?php echo esc_html($group['name']); ?></strong>
                                <?php if ($group['description']): ?>
                                    <span class="lisun-group-desc"><?php echo esc_html($group['description']); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="lisun-group-header-right">
                            <span class="lisun-group-badge lisun-group-count-badge" id="group-count-<?php echo esc_attr($group['id']); ?>">
                                📦 <?php echo (int) $group['product_count']; ?>
                            </span>
                            <span class="lisun-group-badge lisun-group-cycle-badge">
                                <?php echo esc_html(sprintf(__('第 %d 轮', 'lisun-ai-writer'), $cycle_no)); ?>
                                <?php echo $cycle_completed ? esc_html__('· 已完成', 'lisun-ai-writer') : esc_html__('· 进行中', 'lisun-ai-writer'); ?>
                            </span>
                            <?php if ($is_active && !$cycle_completed): ?>
                                <span class="lisun-group-badge lisun-group-schedule-badge" title="<?php echo $has_schedule ? esc_attr('下次: ' . $next_run) : esc_attr__('等待首次执行', 'lisun-ai-writer'); ?>">
                                    ⏱️ <?php echo $has_schedule ? esc_html($next_run) : esc_html__('即将执行', 'lisun-ai-writer'); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($cycle_completed): ?>
                                <button type="button" class="button button-small lisun-restart-cycle" data-group-id="<?php echo esc_attr($group['id']); ?>" title="<?php esc_attr_e('开始下一轮（不会自动重复已完成轮次）', 'lisun-ai-writer'); ?>">
                                    🔁 <?php esc_html_e('开始下一轮', 'lisun-ai-writer'); ?>
                                </button>
                            <?php endif; ?>
                            <button class="button button-small lisun-delete-group"
                                    data-group-id="<?php echo esc_attr($group['id']); ?>"
                                    title="<?php esc_attr_e('删除分组', 'lisun-ai-writer'); ?>">
                                🗑️
                            </button>
                        </div>
                    </div>

                    <!-- 可展开配置区 -->
                    <div class="lisun-group-body">
                        <!-- 关键词 + 调度 双栏 -->
                        <div class="lisun-group-config">
                            <div class="lisun-group-config-left">
                                <label class="lisun-config-label">🔑 <?php esc_html_e('SEO 关键词', 'lisun-ai-writer'); ?></label>
                                <div class="lisun-kw-row">
                                    <input type="text" class="lisun-kw-input large-text"
                                           value="<?php echo esc_attr($group['keywords'] ?? ''); ?>"
                                           data-group-id="<?php echo esc_attr($group['id']); ?>"
                                           placeholder="<?php esc_attr_e('逗号分隔，如：EMC tester, EMI receiver', 'lisun-ai-writer'); ?>">
                                    <button class="button button-small lisun-save-kw" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                        💾 <?php esc_html_e('保存', 'lisun-ai-writer'); ?>
                                    </button>
                                    <span class="lisun-kw-result" id="kw-result-<?php echo esc_attr($group['id']); ?>"></span>
                                </div>
                            </div>
                            <div class="lisun-group-config-right">
                                <label class="lisun-config-label">⏰ <?php esc_html_e('定时调度', 'lisun-ai-writer'); ?></label>
                                <div class="lisun-schedule-section" id="schedule-section-<?php echo esc_attr($group['id']); ?>">
                                    <div class="lisun-schedule-header">
                                        <label class="lisun-toggle">
                                            <input type="checkbox" class="lisun-cron-toggle" data-group-id="<?php echo esc_attr($group['id']); ?>" <?php checked($is_active); ?>>
                                            <span class="lisun-toggle-slider"></span>
                                        </label>
                                        <span class="lisun-schedule-status" id="schedule-status-<?php echo esc_attr($group['id']); ?>">
                                            <?php echo $is_active ? esc_html__('已启用', 'lisun-ai-writer') : esc_html__('已暂停', 'lisun-ai-writer'); ?>
                                        </span>
                                    </div>
                                    <div class="lisun-schedule-options" style="display:<?php echo $is_active ? 'flex' : 'none'; ?>">
                                        <div class="lisun-schedule-field">
                                            <label><?php esc_html_e('间隔', 'lisun-ai-writer'); ?></label>
                                            <select class="lisun-cron-interval" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                                <?php
                                                $intervals = array(
                                                    'every10minutes' => __('每10分钟', 'lisun-ai-writer'),
                                                    'every30minutes' => __('每30分钟', 'lisun-ai-writer'),
                                                    'hourly'         => __('每小时', 'lisun-ai-writer'),
                                                    'twicedaily'     => __('每12小时', 'lisun-ai-writer'),
                                                    'daily'          => __('每天', 'lisun-ai-writer'),
                                                    'every3days'     => __('每3天', 'lisun-ai-writer'),
                                                    'weekly'         => __('每周', 'lisun-ai-writer'),
                                                );
                                                $current = $group['cron_interval'] ?? 'daily';
                                                foreach ($intervals as $k => $label) {
                                                    printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($k, $current, false), esc_html($label));
                                                }
                                                ?>
                                            </select>
                                        </div>
                                        <div class="lisun-schedule-field">
                                            <label><?php esc_html_e('上限', 'lisun-ai-writer'); ?></label>
                                            <input type="number" class="lisun-cron-max-posts small-text"
                                                   data-group-id="<?php echo esc_attr($group['id']); ?>"
                                                   value="<?php echo (int) ($group['cron_max_posts'] ?? 0); ?>"
                                                   min="0" step="1" placeholder="0">
                                            <span class="lisun-field-hint">0=不限</span>
                                        </div>
                                        <div class="lisun-schedule-field">
                                            <a href="<?php echo esc_url(add_query_arg(array('page' => 'lisun-ai-writer-topics', 'workflow_group' => (int) $group['id']), admin_url('admin.php'))); ?>"><?php esc_html_e('选题与自动发布模式', 'lisun-ai-writer'); ?></a>
                                        </div>
                                        <div class="lisun-schedule-field lisun-schedule-ai">
                                            <label>AI</label>
                                            <span class="lisun-ai-params">
                                                <input type="number" class="lisun-ai-temp small-text" data-group-id="<?php echo esc_attr($group['id']); ?>"
                                                       value="<?php echo esc_attr($group['ai_temperature'] ?? ''); ?>" min="0" max="2" step="0.1" placeholder="0.8">
                                                <input type="number" class="lisun-ai-topp small-text" data-group-id="<?php echo esc_attr($group['id']); ?>"
                                                       value="<?php echo esc_attr($group['ai_top_p'] ?? ''); ?>" min="0" max="1" step="0.1" placeholder="1.0">
                                                <input type="number" class="lisun-ai-maxtk small-text" data-group-id="<?php echo esc_attr($group['id']); ?>"
                                                       value="<?php echo esc_attr($group['ai_max_tokens'] ?? ''); ?>" min="512" step="512" placeholder="4096">
                                            </span>
                                        </div>
                                        <div class="lisun-schedule-field">
                                            <label><?php esc_html_e('Provider', 'lisun-ai-writer'); ?></label>
                                            <select class="lisun-ai-provider" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                                <option value=""><?php esc_html_e('跟随全局', 'lisun-ai-writer'); ?></option>
                                                <?php
                                                $all_providers = LISUN_AI_Writer_AI_Provider::get_available_providers();
                                                foreach ($all_providers as $pkey => $plabel) {
                                                    printf(
                                                        '<option value="%s" %s>%s</option>',
                                                        esc_attr($pkey),
                                                        selected(($group['ai_provider'] ?? ''), $pkey, false),
                                                        esc_html($plabel)
                                                    );
                                                }
                                                ?>
                                            </select>
                                        </div>
                                        <div class="lisun-schedule-field">
                                            <label>Model</label>
                                            <select class="lisun-ai-model" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                                <option value=""><?php esc_html_e('跟随全局', 'lisun-ai-writer'); ?></option>
                                                <?php
                                                // Every option carries its provider so JS can keep the pair consistent.
                                                foreach ($all_providers as $pkey => $plabel) {
                                                    $api = LISUN_AI_Writer_AI_Provider::factory($pkey, array());
                                                    if ($api) {
                                                        echo '<optgroup label="' . esc_attr($plabel) . '">';
                                                        foreach ($api->get_models() as $mkey => $mlabel) {
                                                            printf(
                                                                '<option value="%s" data-provider="%s" %s>%s</option>',
                                                                esc_attr($mkey),
                                                                esc_attr($pkey),
                                                                selected(($group['ai_model'] ?? ''), $mkey, false),
                                                                esc_html($mlabel)
                                                            );
                                                        }
                                                        echo '</optgroup>';
                                                    }
                                                }
                                                ?>
                                            </select>
                                        </div>
                                        <button class="button button-small lisun-save-schedule" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                            💾
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 产品列表 -->
                        <div class="lisun-group-products-section">
                            <div class="lisun-products-header">
                                <h4>📋 <?php esc_html_e('组内产品', 'lisun-ai-writer'); ?>
                                    <span id="product-count-label-<?php echo esc_attr($group['id']); ?>"></span>
                                </h4>
                            </div>
                            <div class="lisun-product-table-wrap" id="product-list-<?php echo esc_attr($group['id']); ?>">
                                <div class="lisun-loading">⏳ <?php esc_html_e('加载中...', 'lisun-ai-writer'); ?></div>
                            </div>
                            <div class="lisun-add-product-row">
                                <div class="lisun-search-wrap">
                                    <input type="text" id="lisun_search_<?php echo esc_attr($group['id']); ?>"
                                           class="lisun-product-search" data-group-id="<?php echo esc_attr($group['id']); ?>"
                                           placeholder="<?php esc_attr_e('🔍 搜产品名称 / 型号 / ID 加入...', 'lisun-ai-writer'); ?>" autocomplete="off">
                                    <div id="lisun_results_<?php echo esc_attr($group['id']); ?>" class="lisun-search-results" style="display:none"></div>
                                </div>
                                <input type="hidden" id="lisun_selected_<?php echo esc_attr($group['id']); ?>">
                                <button class="button button-primary lisun-add-btn" id="lisun_add_btn_<?php echo esc_attr($group['id']); ?>"
                                        data-group-id="<?php echo esc_attr($group['id']); ?>" disabled>
                                    ➕ <?php esc_html_e('加入', 'lisun-ai-writer'); ?>
                                </button>
                            </div>
                        </div>

                        <!-- 已生成文章列表 -->
                        <div class="lisun-group-articles-section" style="border-top:1px solid var(--lisun-gray-200);padding-top:14px;margin-top:6px">
                            <div class="lisun-products-header">
                                <h4>📄 <?php esc_html_e('已生成文章', 'lisun-ai-writer'); ?>
                                    <span id="article-count-label-<?php echo esc_attr($group['id']); ?>"></span>
                                </h4>
                                <span style="display:flex;gap:6px">
                                    <button class="button button-small lisun-export-group" data-group-id="<?php echo esc_attr($group['id']); ?>" title="<?php esc_attr_e('导出分组', 'lisun-ai-writer'); ?>">📤</button>
                                    <button class="button button-small lisun-load-articles" data-group-id="<?php echo esc_attr($group['id']); ?>" title="<?php esc_attr_e('刷新文章列表', 'lisun-ai-writer'); ?>">🔄</button>
                                </span>
                            </div>
                            <div class="lisun-articles-table-wrap" id="article-list-<?php echo esc_attr($group['id']); ?>" style="min-height:20px">
                                <div style="text-align:center;color:#868e96;padding:8px;font-size:12px"><?php esc_html_e('点击刷新按钮加载', 'lisun-ai-writer'); ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <script>
        window.LISUN_GROUP_IDS = <?php echo $group_ids_json; ?>;
        // 创建面板切换
        jQuery(document).ready(function($){
            $('#lisun-toggle-create-btn').on('click', function(){ $('#lisun-create-card').slideToggle(200); });
            $('#lisun-create-close').on('click', function(){ $('#lisun-create-card').slideUp(200); });
        });
        </script>
        <?php
    }

    // ==================== 日志查看页面 ====================

    public function render_logs_page() {
        $level_filter = sanitize_key($_GET['level'] ?? '');
        $per_page = 50;
        $page = max(1, (int) ($_GET['paged'] ?? 1));

        $filters = array();
        if ($level_filter) $filters['level'] = $level_filter;

        $log_data = LISUN_AI_Writer_Logger::get_logs($filters, $page, $per_page);
        $stats    = LISUN_AI_Writer_Logger::get_stats();
        $levels   = LISUN_AI_Writer_Logger::get_levels();

        ?>
        <div class="wrap lisun-ai-writer-wrap">
            <h1><?php esc_html_e('生成日志', 'lisun-ai-writer'); ?></h1>

            <div class="lisun-stats-row">
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo (int) $stats['total']; ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('总记录', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card lisun-stat-success">
                    <span class="lisun-stat-num"><?php echo (int) $stats['success']; ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('成功任务', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card lisun-stat-error">
                    <span class="lisun-stat-num"><?php echo (int) $stats['errors']; ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('失败任务', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo number_format((int) $stats['total_tokens']); ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('API Token 总用量', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo esc_html($stats['error_rate'] ?? 0); ?>%</span>
                    <span class="lisun-stat-label"><?php esc_html_e('API 错误率', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num">¥<?php echo number_format($stats['estimated_cost'] ?? 0, 2); ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('预估成本', 'lisun-ai-writer'); ?></span>
                </div>
            </div>

            <div class="lisun-toolbar">
                <div class="lisun-filter-form">
                    <?php foreach ($levels as $lvl => $label): ?>
                        <a href="?page=lisun-ai-writer-logs&level=<?php echo esc_attr($lvl); ?>"
                           class="button button-small <?php echo $level_filter === $lvl ? 'active' : ''; ?>">
                            <?php echo LISUN_AI_Writer_Logger::get_level_icon($lvl) . ' ' . esc_html($label); ?>
                        </a>
                    <?php endforeach; ?>
                    <a href="?page=lisun-ai-writer-logs" class="button button-small">
                        <?php esc_html_e('全部', 'lisun-ai-writer'); ?>
                    </a>
                </div>
                <button class="button button-small lisun-clear-debug" style="color:#d63638">
                    <?php esc_html_e('清理 Debug 日志', 'lisun-ai-writer'); ?>
                </button>
            </div>

            <table class="wp-list-table widefat fixed striped lisun-log-table">
                <thead>
                    <tr>
                        <th style="width:60px"><?php esc_html_e('级别', 'lisun-ai-writer'); ?></th>
                        <th style="width:140px"><?php esc_html_e('时间', 'lisun-ai-writer'); ?></th>
                        <th><?php esc_html_e('消息', 'lisun-ai-writer'); ?></th>
                        <th style="width:100px"><?php esc_html_e('关联', 'lisun-ai-writer'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($log_data['logs'] as $log): ?>
                        <tr class="<?php echo esc_attr(LISUN_AI_Writer_Logger::get_level_class($log['level'])); ?>">
                            <td>
                                <span class="lisun-log-level">
                                    <?php echo LISUN_AI_Writer_Logger::get_level_icon($log['level']); ?>
                                    <?php echo esc_html(strtoupper($log['level'])); ?>
                                </span>
                            </td>
                            <td><?php echo esc_html(wp_date('Y-m-d H:i:s', strtotime($log['created_at']))); ?></td>
                            <td>
                                <?php echo esc_html($log['message']); ?>
                                <?php if (!empty($log['context'])): ?>
                                    <?php $ctx = json_decode($log['context'], true); ?>
                                    <?php if ($ctx): ?>
                                        <button class="button button-small lisun-toggle-context" style="margin-left:6px;font-size:11px">
                                            <?php esc_html_e('详情', 'lisun-ai-writer'); ?>
                                        </button>
                                        <pre class="lisun-log-context" style="display:none;max-height:200px;overflow:auto;background:#f6f7f7;padding:8px;margin-top:4px;font-size:11px"><?php
                                            echo esc_html(json_encode($ctx, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                                        ?></pre>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($log['product_id']): ?>
                                    <a href="<?php echo esc_url(get_edit_post_link($log['product_id'])); ?>" target="_blank">
                                        <?php esc_html_e('产品', 'lisun-ai-writer'); ?> #<?php echo (int) $log['product_id']; ?>
                                    </a>
                                <?php endif; ?>
                                <?php if ($log['post_id']): ?>
                                    <br>
                                    <a href="<?php echo esc_url(get_edit_post_link($log['post_id'])); ?>" target="_blank">
                                        <?php esc_html_e('文章', 'lisun-ai-writer'); ?> #<?php echo (int) $log['post_id']; ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($log_data['logs'])): ?>
                        <tr><td colspan="4" style="text-align:center;padding:30px;color:#999">
                            <?php esc_html_e('暂无日志记录。', 'lisun-ai-writer'); ?>
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if ($log_data['pages'] > 1): ?>
                <div class="tablenav"><div class="tablenav-pages">
                    <?php
                    $base = add_query_arg(array('page'=>'lisun-ai-writer-logs','level'=>$level_filter), admin_url('admin.php'));
                    for ($i = 1; $i <= $log_data['pages']; $i++) {
                        $cls = ($i === $page) ? 'current button' : 'button';
                        printf('<a href="%s&paged=%d" class="%s">%d</a> ', esc_url($base), $i, esc_attr($cls), $i);
                    }
                    ?>
                </div></div>
            <?php endif; ?>
        </div>
        <?php
    }

    // ==================== 设置页面 ====================

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('没有权限。', 'lisun-ai-writer'));
        }
        $settings = new LISUN_AI_Writer_Settings();

        if (isset($_POST['lisun_save_settings']) && check_admin_referer('lisun_save_settings_action')) {
            $settings->save_from_post($_POST);
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('设置已保存。', 'lisun-ai-writer') . '</p></div>';
            $scheduler = new LISUN_AI_Writer_Group_Scheduler();
            $cron = new LISUN_AI_Writer_Cron($this->generator, $scheduler);
            $cron->reschedule();
            if ($settings->get('worker_enabled', true)) {
                LISUN_AI_Writer_Job_Service::wake_existing_jobs();
            }
        }

        $options   = $settings->get_all();
        $next_cron = wp_next_scheduled('lisun_ai_writer_cron');
        ?>
        <div class="wrap lisun-ai-writer-settings">
            <h1><?php esc_html_e('设置', 'lisun-ai-writer'); ?></h1>
            <form method="post">
                <?php wp_nonce_field('lisun_save_settings_action'); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="target_post_type"><?php esc_html_e('文章类型', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select name="target_post_type" id="target_post_type">
                                <option value="post" <?php selected($options['target_post_type'] ?? 'post', 'post'); ?>><?php esc_html_e('博客 (post)', 'lisun-ai-writer'); ?></option>
                                <option value="news" <?php selected($options['target_post_type'] ?? 'post', 'news'); ?>><?php esc_html_e('新闻 (news)', 'lisun-ai-writer'); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e('选择 AI 生成文章的目标类型。post 使用标准博客格式（内容存入编辑器、分类用 category）；news 使用 ACF 字段（news-text / news-image）。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="product_source_mode"><?php esc_html_e('产品数据源', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select name="product_source_mode" id="product_source_mode">
                                <option value="cpt" <?php selected($options['product_source_mode'] ?? 'cpt', 'cpt'); ?>><?php esc_html_e('自定义文章类型 (products)', 'lisun-ai-writer'); ?></option>
                                <option value="category" <?php selected($options['product_source_mode'] ?? 'cpt', 'category'); ?>><?php esc_html_e('分类模式 (category)', 'lisun-ai-writer'); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e('CPT 模式：产品存储在 "products" 自定义文章类型中。分类模式：产品是普通 post，通过指定分类来区分。', 'lisun-ai-writer'); ?></p>
                            <div id="lisun-product-category-row" style="margin-top:8px; display:<?php echo ($options['product_source_mode'] ?? 'cpt') === 'category' ? 'block' : 'none'; ?>">
                                <label for="product_source_category_id"><?php esc_html_e('产品分类', 'lisun-ai-writer'); ?></label>
                                <?php
                                $cat_id = (int) ($options['product_source_category_id'] ?? 0);
                                wp_dropdown_categories(array(
                                    'show_option_none' => __('— 选择分类 —', 'lisun-ai-writer'),
                                    'option_none_value' => '0',
                                    'name'             => 'product_source_category_id',
                                    'id'               => 'product_source_category_id',
                                    'selected'         => $cat_id,
                                    'hide_empty'       => false,
                                    'hierarchical'     => true,
                                    'orderby'          => 'name',
                                ));
                                ?>
                                <p class="description"><?php esc_html_e('选择用于区分产品的分类（如 "products"）。该分类下的文章将被视为产品。', 'lisun-ai-writer'); ?></p>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="product_model_source"><?php esc_html_e('型号来源', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select name="product_model_source" id="product_model_source">
                                <option value="meta" <?php selected($options['product_model_source'] ?? 'meta', 'meta'); ?>><?php esc_html_e('自定义字段 (product-no)', 'lisun-ai-writer'); ?></option>
                                <option value="tag" <?php selected($options['product_model_source'] ?? 'meta', 'tag'); ?>><?php esc_html_e('标签 (post_tag)', 'lisun-ai-writer'); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e('meta：从 ACF product-no 字段读取型号。tag：从文章标签中读取第一个 tag 作为型号。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="internal_link_mode"><?php esc_html_e('内链模式', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select name="internal_link_mode" id="internal_link_mode">
                                <option value="local" <?php selected($options['internal_link_mode'] ?? 'local', 'local'); ?>><?php esc_html_e('本站链接', 'lisun-ai-writer'); ?></option>
                                <option value="external" <?php selected($options['internal_link_mode'] ?? 'local', 'external'); ?>><?php esc_html_e('外站链接', 'lisun-ai-writer'); ?></option>
                            </select>
                            <p class="description">
                                <?php esc_html_e('本站链接：使用产品自身 URL 作为文章内链。', 'lisun-ai-writer'); ?><br>
                                <?php esc_html_e('外站链接：使用每个产品单独配置的外部 URL（如其他站点的对应产品页）。在生成文章页面的产品列表中可设置每个产品的外链。', 'lisun-ai-writer'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="default_provider"><?php esc_html_e('默认 AI 提供商', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select name="default_provider">
                                <?php
                                $providers = LISUN_AI_Writer_AI_Provider::get_available_providers();
                                $current_provider = $options['default_provider'] ?? 'deepseek';
                                foreach ($providers as $k => $label):
                                ?>
                                    <option value="<?php echo esc_attr($k); ?>" <?php selected($current_provider, $k); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="deepseek_api_key"><?php esc_html_e('DeepSeek API Key', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <?php $this->render_secret_input('deepseek_api_key', $options['deepseek_api_key'] ?? $options['api_key'] ?? '', 'sk-...'); ?>
                            <button type="button" class="button button-small lisun-test-provider" data-provider="deepseek"><?php esc_html_e('测试连接', 'lisun-ai-writer'); ?></button>
                            <span class="lisun-test-result" id="test-result-deepseek"></span>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="openai_api_key"><?php esc_html_e('OpenAI API Key', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <?php $this->render_secret_input('openai_api_key', $options['openai_api_key'] ?? '', 'sk-proj-...'); ?>
                            <button type="button" class="button button-small lisun-test-provider" data-provider="openai"><?php esc_html_e('测试连接', 'lisun-ai-writer'); ?></button>
                            <span class="lisun-test-result" id="test-result-openai"></span>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="claude_api_key"><?php esc_html_e('Anthropic Claude API Key', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <?php $this->render_secret_input('claude_api_key', $options['claude_api_key'] ?? '', 'sk-ant-...'); ?>
                            <button type="button" class="button button-small lisun-test-provider" data-provider="claude"><?php esc_html_e('测试连接', 'lisun-ai-writer'); ?></button>
                            <span class="lisun-test-result" id="test-result-claude"></span>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="gemini_api_key"><?php esc_html_e('Google Gemini API Key', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <?php $this->render_secret_input('gemini_api_key', $options['gemini_api_key'] ?? '', 'AIza...'); ?>
                            <button type="button" class="button button-small lisun-test-provider" data-provider="gemini"><?php esc_html_e('测试连接', 'lisun-ai-writer'); ?></button>
                            <span class="lisun-test-result" id="test-result-gemini"></span>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="openrouter_api_key"><?php esc_html_e('OpenRouter API Key', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <?php $this->render_secret_input('openrouter_api_key', $options['openrouter_api_key'] ?? '', 'sk-or-...'); ?>
                            <button type="button" class="button button-small lisun-test-provider" data-provider="openrouter"><?php esc_html_e('测试连接', 'lisun-ai-writer'); ?></button>
                            <span class="lisun-test-result" id="test-result-openrouter"></span>
                            <p class="description"><?php esc_html_e('一个 Key 访问 300+ 模型。多个 Key 用逗号分隔，限流/认证失败时按顺序轮换。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="default_language"><?php esc_html_e('默认语言', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select name="default_language">
                                <option value="zh" <?php selected($options['default_language'], 'zh'); ?>><?php esc_html_e('中文', 'lisun-ai-writer'); ?></option>
                                <option value="en" <?php selected($options['default_language'], 'en'); ?>><?php esc_html_e('英文', 'lisun-ai-writer'); ?></option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('发布方式', 'lisun-ai-writer'); ?></th>
                        <td>
                            <input type="hidden" name="default_status" value="draft">
                            <strong><?php esc_html_e('仅生成待审草稿', 'lisun-ai-writer'); ?></strong>
                            <p class="description"><?php esc_html_e('v2.8 起自动发布已停用。草稿经人工审核后，由具备发布权限的编辑在 WordPress 中发布。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('定时调度', 'lisun-ai-writer'); ?></th>
                        <td>
                            <p class="description" style="margin-bottom:8px">
                                ⚙️ <?php esc_html_e('定时调度已改为分组独立模式。请前往', 'lisun-ai-writer'); ?>
                                <a href="admin.php?page=lisun-ai-writer-groups"><?php esc_html_e('产品分组', 'lisun-ai-writer'); ?></a>
                                <?php esc_html_e('页面，在每个分组卡片内配置独立的定时生成间隔。', 'lisun-ai-writer'); ?>
                            </p>
                            <p class="description" style="margin-bottom:4px">
                                <?php esc_html_e('全局检查间隔：每10分钟（用于检查哪些分组到期）', 'lisun-ai-writer'); ?>
                            </p>
                            <?php if ($next_cron): ?>
                                <p class="description">
                                    <?php printf(__('下次全局检查: %s', 'lisun-ai-writer'), wp_date(get_option('date_format') . ' H:i', $next_cron)); ?>
                                    <button type="button" class="button button-small" id="lisun-cron-trigger" style="margin-left:10px"><?php esc_html_e('立即处理到期分组', 'lisun-ai-writer'); ?></button>
                                    <span id="lisun-cron-result"></span>
                                </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('AI 参数（全局默认）', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label style="display:inline-block;margin-right:16px">
                                Temperature:
                                <input type="number" name="default_temperature"
                                       value="<?php echo esc_attr($options['default_temperature'] ?? 0.8); ?>"
                                       min="0" max="2" step="0.1" style="width:70px">
                            </label>
                            <label style="display:inline-block;margin-right:16px">
                                Top P:
                                <input type="number" name="default_top_p"
                                       value="<?php echo esc_attr($options['default_top_p'] ?? 1.0); ?>"
                                       min="0" max="1" step="0.1" style="width:70px">
                            </label>
                            <label style="display:inline-block">
                                Max Tokens:
                                <input type="number" name="default_max_tokens"
                                       value="<?php echo esc_attr($options['default_max_tokens'] ?? 4096); ?>"
                                       min="512" step="512" style="width:90px">
                            </label>
                            <p class="description"><?php esc_html_e('Temperature 越高越随机，Top P 控制采样范围。可在各分组内覆盖。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('外部 Cron', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><?php esc_html_e('设置新的 Cron Token（只保存哈希，保存后不再显示）', 'lisun-ai-writer'); ?></label>
                            <input type="text" name="external_cron_token" value="" autocomplete="off"
                                   class="regular-text" style="max-width:300px" placeholder="<?php esc_attr_e('留空保持不变；输入新值即轮换', 'lisun-ai-writer'); ?>">
                            <button type="button" class="button" id="lisun-generate-cron-token"><?php esc_html_e('生成随机 Token', 'lisun-ai-writer'); ?></button>
                            <label style="margin-left:10px"><input type="checkbox" name="external_cron_token_clear" value="1"> <?php esc_html_e('清除现有 Token', 'lisun-ai-writer'); ?></label>
                            <?php if (!empty($options['external_cron_token_hash'])): ?>
                                <p class="description" style="margin-top:4px">
                                    <?php esc_html_e('外部 Cron 已配置。端点（POST，Token 放 Header，不接受 URL 查询参数）：', 'lisun-ai-writer'); ?>
                                    <code><?php echo esc_html(rest_url('lisun-ai/v1/cron/run')); ?></code>
                                </p>
                                <p class="description"><code>curl -X POST -H "Authorization: Bearer &lt;YOUR_TOKEN&gt;" <?php echo esc_html(rest_url('lisun-ai/v1/cron/run')); ?></code></p>
                            <?php endif; ?>
                            <p class="description"><?php esc_html_e('外部 Cron 只负责把到期分组加入队列并立即返回；AI 调用由 worker 执行。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('生成 Worker', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="worker_enabled" value="1" <?php checked($options['worker_enabled'] ?? true); ?>> <?php esc_html_e('允许处理生成任务（关闭后所有新任务和 worker 暂停）', 'lisun-ai-writer'); ?></label>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('循环策略', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="auto_restart_after_complete" value="1" <?php checked($options['auto_restart_after_complete'] ?? false); ?>>
                                <?php esc_html_e('分组内全部产品生成完毕后，自动重新从头轮询（关闭则完成后停止）', 'lisun-ai-writer'); ?></label>
                            <p class="description"><?php esc_html_e('开启后，后续完成的轮次会自动进入下一轮；已经显示“已完成”的分组需要在分组卡片点击“开始下一轮”确认一次。仅在 cron_max_posts=0（不限上限）时有意义。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Token 成本定价', 'lisun-ai-writer'); ?></th>
                        <td>
                            <table class="lisun-pricing-table" style="width:auto">
                                <thead>
                                    <tr>
                                        <th style="padding:4px 12px"><?php esc_html_e('提供商', 'lisun-ai-writer'); ?></th>
                                        <th style="padding:4px 12px"><?php esc_html_e('¥ / 百万 Token', 'lisun-ai-writer'); ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $providers_pricing = array(
                                        'deepseek'   => 'DeepSeek',
                                        'openai'     => 'OpenAI (GPT-4o)',
                                        'claude'     => 'Anthropic Claude',
                                        'gemini'     => 'Google Gemini',
                                        'openrouter' => 'OpenRouter',
                                    );
                                    foreach ($providers_pricing as $pk => $plabel):
                                    ?>
                                    <tr>
                                        <td style="padding:4px 12px"><?php echo esc_html($plabel); ?></td>
                                        <td style="padding:4px 12px">
                                            <input type="number" name="pricing_<?php echo esc_attr($pk); ?>"
                                                   value="<?php echo esc_attr($options['pricing_' . $pk] ?? ''); ?>"
                                                   min="0" step="0.01" style="width:100px">
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <p class="description"><?php esc_html_e('旧版统一单价仅作兼容估算。精确成本可在 pricing_rules 选项中为 provider/model 配置 input/output 单价。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('预算与任务上限', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label>日预算 ¥ <input type="number" name="daily_budget_cny" value="<?php echo esc_attr($options['daily_budget_cny'] ?? 0); ?>" min="0" step="0.01" style="width:90px"></label>
                            <label style="margin-left:12px">月预算 ¥ <input type="number" name="monthly_budget_cny" value="<?php echo esc_attr($options['monthly_budget_cny'] ?? 0); ?>" min="0" step="0.01" style="width:90px"></label>
                            <label style="margin-left:12px">日任务数 <input type="number" name="daily_job_limit" value="<?php echo esc_attr($options['daily_job_limit'] ?? 0); ?>" min="0" step="1" style="width:80px"></label>
                            <label style="margin-left:12px">月任务数 <input type="number" name="monthly_job_limit" value="<?php echo esc_attr($options['monthly_job_limit'] ?? 0); ?>" min="0" step="1" style="width:80px"></label>
                            <p class="description"><?php esc_html_e('0=不设上限。超过任一限制时，调度停止入队、API 调用在发请求前被阻止。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="article_category_id"><?php esc_html_e('默认文章分类', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <?php
                            wp_dropdown_categories(array(
                                'show_option_none'  => __('— 使用 WordPress 默认分类 —', 'lisun-ai-writer'),
                                'option_none_value' => '0',
                                'name'              => 'article_category_id',
                                'id'                => 'article_category_id',
                                'selected'          => (int) ($options['article_category_id'] ?? 0),
                                'hide_empty'        => false,
                                'hierarchical'      => true,
                            ));
                            ?>
                            <p class="description"><?php esc_html_e('生成草稿统一归入该分类，不再盲取第一个分类；如搭配 news 类型请按需调整。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="reference_notes"><?php esc_html_e('已审核参考资料', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <textarea name="reference_notes" id="reference_notes" rows="4" class="large-text"><?php echo esc_textarea($options['reference_notes'] ?? ''); ?></textarea>
                            <p class="description"><?php esc_html_e('只填写你确认可引用的事实、标准摘录或测试说明。每行/每段作为一条证据发送给模型；留空时模型不会编造这些内容。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('字数范围', 'lisun-ai-writer'); ?></th>
                        <td>
                            <input type="number" name="article_min_words" value="<?php echo esc_attr($options['article_min_words']); ?>" min="100" step="100" style="width:100px">
                            <span> — </span>
                            <input type="number" name="article_max_words" value="<?php echo esc_attr($options['article_max_words']); ?>" min="200" step="100" style="width:100px">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="custom_prompt_template"><?php esc_html_e('自定义 Prompt', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <textarea name="custom_prompt_template" id="custom_prompt_template" rows="4" class="large-text"
                                placeholder="<?php esc_attr_e('留空使用默认。点击下方占位符按钮插入，避免手打时拼错大小写。', 'lisun-ai-writer'); ?>"
                            ><?php echo esc_textarea($options['custom_prompt_template']); ?></textarea>

                            <!-- 自定义 Prompt 指引 -->
                            <div class="lisun-custom-prompt-guide" style="margin-top:10px;background:#f0f4ff;border:1px solid #b8d0f0;border-radius:6px;padding:10px 14px;font-size:12px;color:#3b5bdb;line-height:1.6">
                                <strong>📌 <?php esc_html_e('填写说明', 'lisun-ai-writer'); ?></strong>
                                <ul style="margin:6px 0 0 16px;padding:0;list-style:disc">
                                    <li><?php esc_html_e('系统提示词已自动处理：写作风格、学术论文格式、SEO 关键词部署（含正文不加粗关键词）、配图/视频/表格要求', 'lisun-ai-writer'); ?></li>
                                    <li><?php esc_html_e('自定义 Prompt 用于补充特殊要求，如：指定某个产品线的写作角度、补充行业术语、调整语气风格', 'lisun-ai-writer'); ?></li>
                                    <li><?php esc_html_e('自定义内容会放在产品数据之前，基础要求仍然会追加在末尾（以 --- 分隔），不会丢失', 'lisun-ai-writer'); ?></li>
                                    <li><?php esc_html_e('下方的占位符会被替换为对应值后再发送给 AI', 'lisun-ai-writer'); ?></li>
                                </ul>
                            </div>

                            <!-- 占位符助手 -->
                            <div class="lisun-placeholder-helper" style="margin-top:12px;border:1px solid var(--lisun-gray-200);border-radius:8px;overflow:hidden">
                                <div class="lisun-ph-header" style="background:var(--lisun-gray-50);padding:10px 14px;display:flex;align-items:center;justify-content:space-between;cursor:pointer" id="lisun-ph-toggle">
                                    <span style="font-weight:600;font-size:13px">📋 <?php esc_html_e('可用占位符（点击插入，区分大小写）', 'lisun-ai-writer'); ?></span>
                                    <span style="font-size:12px;color:var(--lisun-gray-600)" id="lisun-ph-arrow">▼</span>
                                </div>
                                <div id="lisun-ph-body" style="display:none;padding:6px 0">
                                    <table class="lisun-ph-table" style="width:100%;border-collapse:collapse;font-size:12px">
                                        <thead>
                                            <tr style="background:#fafafa">
                                                <th style="padding:7px 14px;text-align:left;width:170px"><?php esc_html_e('占位符', 'lisun-ai-writer'); ?></th>
                                                <th style="padding:7px 14px;text-align:left"><?php esc_html_e('说明', 'lisun-ai-writer'); ?></th>
                                                <th style="padding:7px 14px;text-align:center;width:60px"></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $placeholders = array(
                                                '{{title}}'       => __('产品名称（如：EMI Test Receiver）', 'lisun-ai-writer'),
                                                '{{model}}'       => __('产品型号（如：EMI-3000）', 'lisun-ai-writer'),
                                                '{{category}}'    => __('产品大类（如：EMC Test Systems）', 'lisun-ai-writer'),
                                                '{{subcategory}}' => __('产品子类（如：EMI Receivers）', 'lisun-ai-writer'),
                                                '{{description}}' => __('产品详细描述 / 技术规格', 'lisun-ai-writer'),
                                                '{{keywords}}'    => __('SEO 关键词（从产品/分组中读取）', 'lisun-ai-writer'),
                                                '{{image_url}}'   => __('产品首图 URL（正文中自动替换为图片）', 'lisun-ai-writer'),
                                                '{{video_url}}'   => __('产品视频嵌入 URL', 'lisun-ai-writer'),
                                                '{{video_thumb}}' => __('产品视频缩略图 URL', 'lisun-ai-writer'),
                                                '{{url}}'         => __('产品页面链接', 'lisun-ai-writer'),
                                                '{{meta.xxx}}'    => __('产品附加属性（将 xxx 替换为实际字段名）', 'lisun-ai-writer'),
                                            );
                                            $row = 0;
                                            foreach ($placeholders as $ph => $desc):
                                                $row++;
                                            ?>
                                            <tr style="border-top:1px solid #f0f0f0;<?php echo $row > 5 ? 'border-top:2px solid #e0e0e0' : ''; ?>">
                                                <td style="padding:7px 14px"><code style="font-size:12px;background:#f0f4ff;padding:2px 6px;border-radius:3px"><?php echo esc_html($ph); ?></code></td>
                                                <td style="padding:7px 14px;color:#555"><?php echo esc_html($desc); ?></td>
                                                <td style="padding:7px 14px;text-align:center">
                                                    <button type="button" class="button button-small lisun-insert-ph"
                                                            data-placeholder="<?php echo esc_attr($ph); ?>"
                                                            title="<?php esc_attr_e('插入到光标位置', 'lisun-ai-writer'); ?>">➕</button>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                    <p style="padding:8px 14px;margin:0;font-size:11px;color:#999">
                                        ⚠️ <?php esc_html_e('占位符区分大小写。{{PRODUCT_IMAGE}} 或 {PhotoUrl} 无法识别。', 'lisun-ai-writer'); ?>
                                    </p>
                                </div>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('SEO 元数据', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="seo_metadata_enabled" value="1" <?php checked($options['seo_metadata_enabled'] ?? true); ?>>
                                <?php esc_html_e('文章生成后自动生成 SEO 元数据（Meta Title / Description / Focus Keyword），写入 Yoast SEO / Rank Math / AIOSEO 字段', 'lisun-ai-writer'); ?></label>
                            <p class="description"><?php esc_html_e('每次约消耗 200-400 tokens，成本极低。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('日志', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="enable_logging" value="1" <?php checked($options['enable_logging']); ?>>
                                <?php esc_html_e('启用日志（即使关闭，ERROR/WARNING 仍会写入 error_log）', 'lisun-ai-writer'); ?></label>
                        </td>
                    </tr>
                </table>
                <p class="submit"><button type="submit" name="lisun_save_settings" class="button button-primary"><?php esc_html_e('保存设置', 'lisun-ai-writer'); ?></button></p>
            </form>
        </div>
        <script>
        jQuery(document).ready(function($){
            $('#product_source_mode').on('change', function(){
                if ($(this).val() === 'category') {
                    $('#lisun-product-category-row').slideDown(200);
                } else {
                    $('#lisun-product-category-row').slideUp(200);
                }
            });
        });
        </script>
        <?php
    }

    /**
     * Never echo a stored secret back into HTML. Show only a suffix hint.
     */
    private function render_secret_input($name, $saved, $placeholder) {
        $saved = trim((string) $saved);
        $hint = $placeholder;
        if ($saved !== '') {
            $parts = preg_split('/[\s,]+/', $saved);
            $last = end($parts);
            $hint = sprintf(__('已保存（尾号 %s）；留空保持不变', 'lisun-ai-writer'), substr((string) $last, -4));
        }
        printf(
            '<input type="password" autocomplete="new-password" name="%1$s" id="%1$s" value="" class="regular-text" style="max-width:400px" placeholder="%2$s">',
            esc_attr($name),
            esc_attr($hint)
        );
    }
}
