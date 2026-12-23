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

    /**
     * Inline, fixed-viewBox UI icons. Never depend on a font glyph's baseline
     * or line-height to look centred inside a button.
     */
    public static function icon($name, $class = '') {
        static $shapes = array(
            'chevron' => '<polyline points="9 18 15 12 9 6"/>',
            'clock' => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/>',
            'play' => '<polygon points="8 5.5 19 12 8 18.5 8 5.5"/>',
            'rotate' => '<path d="M17.65 6.35A7.95 7.95 0 0 0 12 4a8 8 0 1 0 7.75 10h-2.1A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35Z" fill="currentColor" stroke="none"/>',
            'trash' => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/>',
            'download' => '<path d="M12 3v12"/><polyline points="7 10 12 15 17 10"/><path d="M4 21h16"/>',
            'refresh' => '<path d="M17.65 6.35A7.95 7.95 0 0 0 12 4a8 8 0 1 0 7.75 10h-2.1A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35Z" fill="currentColor" stroke="none"/>',
            'view' => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12Z"/><circle cx="12" cy="12" r="3"/>',
            'edit' => '<path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/>',
            'close' => '<line x1="6" y1="6" x2="18" y2="18"/><line x1="18" y1="6" x2="6" y2="18"/>',
            'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
            'video' => '<polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/>',
            'tag' => '<path d="M20.59 13.41 12 22 2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82Z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
            'search' => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'upload' => '<path d="M12 16V4"/><polyline points="7 9 12 4 17 9"/><path d="M4 21h16"/>',
            'check' => '<polyline points="20 6 9 17 4 12"/>',
            'save' => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>',
        );
        if (!isset($shapes[$name])) {
            return '';
        }
        $class_attr = 'lisun-ui-icon' . ($class !== '' ? ' ' . preg_replace('/[^a-z0-9_-]/i', '', $class) : '');
        return '<svg class="' . esc_attr($class_attr) . '" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $shapes[$name] . '</svg>';
    }

    // ==================== 工作台 ====================

    public function render_dashboard_page() {
        $settings  = new LISUN_AI_Writer_Settings();
        $jobs = LISUN_AI_Writer_Job_Repository::list_recent(5);
        $labels = self::job_labels();
        $stats     = LISUN_AI_Writer_Logger::get_stats();
        $groups    = LISUN_AI_Writer_Product_Group::get_all(false);
        // 产品总数
        if (LISUN_AI_Writer_Product_Fetcher::is_category_mode()) {
            $catalog = $this->product_fetcher->get_products(1, 1);
            $total_products = (int) $catalog['total'];
        } else {
            $counts = wp_count_posts(LISUN_AI_Writer_Product_Fetcher::get_product_post_type());
            $total_products = (int) ($counts->publish ?? 0);
        }

        // 已生成文章数
        global $wpdb;
        $generated_articles = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_lisun_product_id'"
        );

        // 分组状态
        $enabled_groups  = 0;
        foreach ($groups as $group) {
            if (!empty($group['cron_enabled'])) {
                $enabled_groups++;
            }
        }

        $provider = $settings->get_default_provider();
        $provider_label = LISUN_AI_Writer_AI_Provider::get_available_providers()[$provider] ?? $provider;
        $range = $settings->get_article_word_range();
        $insights = $this->dashboard_insights($settings);
        include LISUN_AI_WRITER_DIR . 'templates/dashboard.php';
    }

    /**
     * Operational dashboard: today / this week / this month plus a 14-day
     * daily-output series. All-time totals stay available separately as ledger
     * history rather than dominating the working screen.
     */
    private function dashboard_insights($settings) {
        global $wpdb;
        $tz = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);
        $today = $now->setTime(0, 0, 0);
        $week = $today->modify('-' . ((int) $now->format('N') - 1) . ' days');
        $month = $now->modify('first day of this month')->setTime(0, 0, 0);
        $starts = array('today' => $today, 'week' => $week, 'month' => $month);
        $periods = array();
        foreach ($starts as $key => $start) {
            $api = LISUN_AI_Writer_Api_Ledger::summary(gmdate('Y-m-d H:i:s', $start->getTimestamp()), null);
            $periods[$key] = array(
                'made' => 0, 'published' => 0, 'draft' => 0,
                'cost' => (float) $api['estimated_cost'], 'calls' => (int) $api['calls'],
                'failed' => max(0, (int) $api['calls'] - (int) $api['succeeded']),
                'tokens' => (int) $api['total_tokens'],
            );
        }

        $days = array();
        for ($i = 13; $i >= 0; $i--) {
            $d = $today->modify('-' . $i . ' days');
            $days[$d->format('Y-m-d')] = array('date' => $d->format('Y-m-d'), 'label' => $d->format('m/d'), 'total' => 0, 'published' => 0, 'draft' => 0, 'cost' => 0.0, 'calls' => 0);
        }
        $posts_table = $wpdb->posts;
        $meta_table = $wpdb->postmeta;
        $rows = $wpdb->get_results(
            "SELECT p.ID, p.post_status, COALESCE(NULLIF(gen.meta_value,''), p.post_date) AS made_at
             FROM {$posts_table} p
             INNER JOIN {$meta_table} pid ON pid.post_id = p.ID AND pid.meta_key = '_lisun_product_id'
             LEFT JOIN {$meta_table} gen ON gen.post_id = p.ID AND gen.meta_key = '_lisun_generated_at'
             WHERE p.post_status NOT IN ('trash','auto-draft','inherit')
             GROUP BY p.ID, p.post_status, made_at",
            ARRAY_A
        );
        foreach ((array) $rows as $row) {
            try {
                $when = new DateTimeImmutable((string) $row['made_at'], $tz);
            } catch (Exception $e) {
                continue;
            }
            $ts = $when->getTimestamp();
            foreach ($starts as $key => $start) {
                if ($ts >= $start->getTimestamp() && $ts <= $now->getTimestamp()) {
                    $periods[$key]['made']++;
                    if ($row['post_status'] === 'publish') {
                        $periods[$key]['published']++;
                    } else {
                        $periods[$key]['draft']++;
                    }
                }
            }
            $day = $when->format('Y-m-d');
            if (isset($days[$day]) && $ts <= $now->getTimestamp()) {
                $days[$day]['total']++;
                if ($row['post_status'] === 'publish') {
                    $days[$day]['published']++;
                } else {
                    $days[$day]['draft']++;
                }
            }
        }

        $ledger = LISUN_AI_Writer_Api_Ledger::table();
        $first_day = $today->modify('-13 days')->setTime(0, 0, 0);
        $api_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT created_at_utc, estimated_cost_cny, status FROM {$ledger} WHERE created_at_utc >= %s AND created_at_utc <= %s",
            gmdate('Y-m-d H:i:s', $first_day->getTimestamp()),
            gmdate('Y-m-d H:i:s', $now->getTimestamp())
        ), ARRAY_A);
        foreach ((array) $api_rows as $call) {
            try {
                $local = (new DateTimeImmutable((string) $call['created_at_utc'], new DateTimeZone('UTC')))->setTimezone($tz);
            } catch (Exception $e) {
                continue;
            }
            $day = $local->format('Y-m-d');
            if (isset($days[$day])) {
                $days[$day]['cost'] += (float) $call['estimated_cost_cny'];
                $days[$day]['calls']++;
            }
        }
        foreach ($periods as $key => $period) {
            $budget = $key === 'today' ? (float) $settings->get('daily_budget_cny', 0) : ($key === 'month' ? (float) $settings->get('monthly_budget_cny', 0) : 0.0);
            $periods[$key]['budget'] = $budget;
            $periods[$key]['budget_pct'] = $budget > 0 ? round($period['cost'] / $budget * 100, 1) : null;
        }
        $total14 = array_sum(array_column($days, 'total'));
        return array('periods' => $periods, 'days' => array_values($days), 'max' => max(array_merge(array(0), array_column($days, 'total'))), 'total14' => $total14, 'avg14' => round($total14 / 14, 1), 'first_day' => $first_day, 'now_ts' => $now->getTimestamp(), 'today_ts' => $today->getTimestamp(), 'week_ts' => $week->getTimestamp());
    }

    private static function job_labels() {
        return array(
            'queued'    => __('排队', 'lisun-ai-writer'),
            'running'   => __('运行中', 'lisun-ai-writer'),
            'retry_wait'=> __('等待重试', 'lisun-ai-writer'),
            'succeeded' => __('已成功', 'lisun-ai-writer'),
            'failed'    => __('失败', 'lisun-ai-writer'),
            'cancelled' => __('已取消', 'lisun-ai-writer'),
        );
    }

    public static function tabs($active, $links) {
        echo '<nav class="aiw-tabs">';
        foreach ($links as $key => $label) {
            $url = admin_url('admin.php?page=lisun-ai-writer-' . $key);
            echo '<a href="' . esc_url($url) . '"' . ($active === $key ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    public static function creation_tabs($active) {
        $links = array();
        if (current_user_can(LISUN_AI_Writer_Capabilities::GENERATE)) {
            $links['products'] = __('产品列表', 'lisun-ai-writer');
        }
        if (current_user_can(LISUN_AI_Writer_Capabilities::MANAGE)) {
            $links['topics'] = __('研究选题', 'lisun-ai-writer');
        }
        self::tabs($active, $links);
    }

    private static function task_tabs($active) {
        self::tabs($active, array(
            'jobs' => __('生成任务', 'lisun-ai-writer'),
            'logs' => __('运行日志', 'lisun-ai-writer'),
            'logs&view=usage' => __('用量与费用', 'lisun-ai-writer'),
        ));
    }

    public function render_jobs_page() {
        if (!LISUN_AI_Writer_Capabilities::can_manage()) {
            wp_die(esc_html__('没有权限。', 'lisun-ai-writer'));
        }
        $labels = self::job_labels();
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
            <h1><?php esc_html_e('任务与日志', 'lisun-ai-writer'); ?></h1>
            <?php self::task_tabs('jobs'); ?>
                    <p class="description"><?php esc_html_e('生成任务按设置中的发布方式处理。', 'lisun-ai-writer'); ?></p>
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
                        <td><?php if ($job->post_id): ?><a href="<?php echo esc_url(get_edit_post_link((int) $job->post_id)); ?>"><?php esc_html_e('编辑文章', 'lisun-ai-writer'); ?></a><?php else: ?>—<?php endif; ?></td>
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

    private static function article_args($state) {
        $statuses = array('draft', 'pending', 'publish', 'future', 'private');
        return array(
            'post_type' => array_values(array_filter(array('post', 'news'), 'post_type_exists')),
            'post_status' => $state === 'review' ? array('draft', 'pending') : ($state ?: $statuses),
            'meta_query' => array(array('key' => '_lisun_product_id', 'compare' => 'EXISTS')),
            'posts_per_page' => 20,
            // The page is capability-gated and each row is checked with
            // edit_post below. `perm=editable` additionally restricts the
            // query to posts authored by the current user, hiding successful
            // scheduled articles published under another administrator.
        );
    }

    public function render_articles_page() {
        if (!LISUN_AI_Writer_Capabilities::can_manage()) wp_die('没有权限。');
        include LISUN_AI_WRITER_DIR . 'templates/articles.php';
    }

    public function render_main_page() {
        $settings   = new LISUN_AI_Writer_Settings();
        $lang       = sanitize_key($_GET['lang'] ?? $settings->get_default_language());
        if (!in_array($lang, array('zh', 'en'), true)) {
            $lang = 'zh';
        }
        global $wpdb;
        $plan = LISUN_AI_Writer_Inventory_Planner::plan();
        $manage = current_user_can('manage_options');
        $status = $settings->get_default_status();
        $search = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $page = max(1, (int) ($_GET['paged'] ?? 1));
        $stock = sanitize_key($_GET['stock'] ?? '');
        $filters = array('search' => $search);
        $members = array();
        $counts = array();
        if ($manage) {
            $inventory = LISUN_AI_Writer_Inventory_Planner::inventory_table();
            $membership = LISUN_AI_Writer_Inventory_Planner::members_table();
            $members = array_flip($wpdb->get_col($wpdb->prepare(
                "SELECT product_id FROM {$membership} WHERE active=1 AND language=%s", $plan['language']
            )));
            $counts = $wpdb->get_results($wpdb->prepare(
                "SELECT product_id, COUNT(*) AS qty FROM {$inventory} WHERE language=%s AND status='available' GROUP BY product_id", $lang
            ), OBJECT_K);
            if ($stock === 'plan') $filters['product_ids'] = array_keys($members);
            if ($stock === 'low' && $plan['language'] === $lang) {
                $filters['product_ids'] = array_values(array_filter(array_keys($members), function ($id) use ($counts, $plan) {
                    return (int) ($counts[$id]->qty ?? 0) <= $plan['low_stock_threshold'];
                }));
            }
        }
        $result   = $this->product_fetcher->get_products($page, 20, $filters);
        $products = $result['products'];
        $total    = $result['total'];
        $pages    = $result['pages'];

        $processed_ids = $this->product_fetcher->get_processed_product_ids($lang);
        $product_keywords = class_exists('LISUN_AI_Writer_Inventory_Planner')
            ? LISUN_AI_Writer_Inventory_Planner::available_keywords_for_products(array_column($products, 'id'), $lang)
            : array();

        // One aggregate for the visible page, independent of language-specific deduplication.
        $history = array();
        $ids = array_map('absint', array_column($products, 'id'));
        if ($ids && current_user_can(LISUN_AI_Writer_Capabilities::MANAGE)) {
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $history = $wpdb->get_results($wpdb->prepare(
                "SELECT m.meta_value AS product_id, COUNT(DISTINCT p.ID) AS articles
                 FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
                 WHERE m.meta_key = '_lisun_product_id' AND m.meta_value IN ($placeholders)
                   AND p.post_type IN ('post','news') AND p.post_status IN ('draft','pending','publish','future','private')
                 GROUP BY m.meta_value", $ids
            ), OBJECT_K);
        }
        include LISUN_AI_WRITER_DIR . 'templates/admin-page.php';
    }

    // ==================== 分组管理页面 ====================

    public function render_groups_page() {
        if (!LISUN_AI_Writer_Capabilities::can_manage()) {
            wp_die(esc_html__('没有权限。', 'lisun-ai-writer'));
        }
        $groups = LISUN_AI_Writer_Product_Group::get_all();

        LISUN_AI_Writer_Topic_Admin::save_workflow((int) ($_POST['workflow_group'] ?? 0));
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

            if ($action === 'update' && !empty($_POST['group_id'])) {
                $gid = (int) $_POST['group_id'];
                $name = isset($_POST['group_name']) && is_scalar($_POST['group_name']) ? trim(sanitize_text_field(wp_unslash((string) $_POST['group_name']))) : '';
                if ($gid <= 0 || $name === '') {
                    echo '<div class="notice notice-error"><p>' . esc_html__('分组名称不能为空。', 'lisun-ai-writer') . '</p></div>';
                } else {
                    $updated = LISUN_AI_Writer_Product_Group::update($gid, array(
                        'name'        => $name,
                        'description' => isset($_POST['group_description']) && is_scalar($_POST['group_description']) ? sanitize_textarea_field(wp_unslash((string) $_POST['group_description'])) : '',
                        'keywords'    => isset($_POST['group_keywords']) && is_scalar($_POST['group_keywords']) ? sanitize_textarea_field(wp_unslash((string) $_POST['group_keywords'])) : '',
                    ));
                    echo $updated
                        ? '<div class="notice notice-success"><p>' . esc_html__('分组资料已更新，定时状态和运行周期保持不变。', 'lisun-ai-writer') . '</p></div>'
                        : '<div class="notice notice-error"><p>' . esc_html__('分组资料未更新，请检查后重试。', 'lisun-ai-writer') . '</p></div>';
                    $groups = LISUN_AI_Writer_Product_Group::get_all();
                }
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
                    <h1><?php esc_html_e('分组与定时', 'lisun-ai-writer'); ?></h1>
                    <p class="description"><?php esc_html_e('创建产品分组，配置独立调度策略，AI 按分组自动生成行业文章。', 'lisun-ai-writer'); ?></p>
                </div>
                <div class="lisun-page-header-right">
                    <button type="button" class="button button-primary lisun-toggle-create lisun-button-with-icon" id="lisun-toggle-create-btn">
                        <?php echo self::icon('plus'); ?><?php esc_html_e('新建分组', 'lisun-ai-writer'); ?>
                    </button>
                    <button type="button" class="button lisun-toggle-import lisun-button-with-icon" id="lisun-toggle-import-btn">
                        <?php echo self::icon('upload'); ?><?php esc_html_e('导入分组', 'lisun-ai-writer'); ?>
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
                        <button type="button" class="button button-primary lisun-button-with-icon" id="lisun-import-submit"><?php echo self::icon('check'); ?><?php esc_html_e('导入', 'lisun-ai-writer'); ?></button>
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
                        <button type="submit" class="button button-primary button-hero lisun-button-with-icon"><?php echo self::icon('check'); ?><?php esc_html_e('创建分组', 'lisun-ai-writer'); ?></button>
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
                    $scheduler = new LISUN_AI_Writer_Group_Scheduler();
                    $next_run = $is_active ? $scheduler->get_next_run_display($group) : null;
                    $has_schedule = $is_active && !empty($next_run);
                    $status_class = $is_active ? 'lisun-group-active' : 'lisun-group-inactive';
                    $cycle_no = max(1, (int) ($group['cycle_no'] ?? 1));
                    $cycle_completed = !empty($group['cycle_completed_at_utc']);
                ?>
                <div class="lisun-card lisun-group-card <?php echo $status_class; ?>" id="group-card-<?php echo esc_attr($group['id']); ?>">
                    <!-- 分组头部 -->
                    <div class="lisun-group-header">
                        <button type="button" class="lisun-group-toggle" data-group-id="<?php echo esc_attr($group['id']); ?>" aria-expanded="false" aria-controls="group-body-<?php echo esc_attr($group['id']); ?>">
                            <span class="lisun-group-chevron" aria-hidden="true"><?php echo self::icon('chevron'); ?></span>
                            <span class="lisun-group-status-dot <?php echo $is_active ? 'active' : ''; ?>" title="<?php echo $is_active ? esc_attr__('自动运行已开启', 'lisun-ai-writer') : esc_attr__('自动运行已暂停', 'lisun-ai-writer'); ?>"></span>
                            <span class="lisun-group-title-area">
                                <strong class="lisun-group-name"><?php echo esc_html($group['name']); ?></strong>
                                <?php if ($group['description']): ?>
                                    <span class="lisun-group-desc"><?php echo esc_html($group['description']); ?></span>
                                <?php endif; ?>
                            </span>
                            <span class="lisun-group-summary">
                            <span class="lisun-group-badge lisun-group-count-badge" id="group-count-<?php echo esc_attr($group['id']); ?>">
                                <?php echo esc_html(sprintf(__('%d 个产品', 'lisun-ai-writer'), (int) $group['product_count'])); ?>
                            </span>
                            <span class="lisun-group-badge lisun-group-cycle-badge">
                                <?php echo esc_html(sprintf(__('组内遍历：第 %d 遍', 'lisun-ai-writer'), $cycle_no)); ?>
                                <?php echo $cycle_completed ? esc_html__('· 已完成', 'lisun-ai-writer') : esc_html__('· 进行中', 'lisun-ai-writer'); ?>
                            </span>
                            <?php if ($is_active && !$cycle_completed): ?>
                                <span class="lisun-group-badge lisun-group-schedule-badge" title="<?php echo $has_schedule ? esc_attr__('下次自动生成', 'lisun-ai-writer') . '：' . esc_attr($next_run) : esc_attr__('等待首次执行', 'lisun-ai-writer'); ?>">
                                    <?php if ($has_schedule): ?><?php echo self::icon('clock'); ?><?php echo esc_html($next_run); ?><?php else: ?><?php esc_html_e('即将执行', 'lisun-ai-writer'); ?><?php endif; ?>
                                </span>
                            <?php endif; ?>
                            </span>
                        </button>
                        <div class="lisun-group-header-actions">
                            <?php if (!$cycle_completed): ?>
                                <button type="button" class="button button-small lisun-group-action lisun-run-group-now" data-group-id="<?php echo esc_attr($group['id']); ?>"
                                        title="<?php esc_attr_e('手动生成本遍下一个尚未完成的产品；不改变自动运行开关和间隔', 'lisun-ai-writer'); ?>">
                            <?php echo self::icon('play'); ?><?php esc_html_e('生成下一篇', 'lisun-ai-writer'); ?>
                                </button>
                            <?php endif; ?>
                            <?php if ($cycle_completed): ?>
                                <button type="button" class="button button-small lisun-group-action lisun-restart-cycle" data-group-id="<?php echo esc_attr($group['id']); ?>" title="<?php esc_attr_e('从组内第一个产品开始新一遍遍历', 'lisun-ai-writer'); ?>">
                                    <?php echo self::icon('rotate'); ?><?php esc_html_e('开始新一遍', 'lisun-ai-writer'); ?>
                                </button>
                            <?php endif; ?>
                            <button type="button" class="button button-small lisun-group-icon-btn lisun-delete-group"
                                    data-group-id="<?php echo esc_attr($group['id']); ?>"
                                    title="<?php esc_attr_e('删除分组', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('删除分组', 'lisun-ai-writer'); ?>">
                                <?php echo self::icon('trash'); ?>
                            </button>
                        </div>
                    </div>

                    <!-- 可展开配置区 -->
                    <div class="lisun-group-body" id="group-body-<?php echo esc_attr($group['id']); ?>" data-group-id="<?php echo esc_attr($group['id']); ?>" hidden>
                        <?php LISUN_AI_Writer_Topic_Admin::workflow_form((int) $group['id']); ?>
                        <details class="lisun-edit-group-details" id="lisun-edit-group-<?php echo esc_attr($group['id']); ?>" style="margin:10px 0 12px">
                            <summary style="cursor:pointer;font-weight:600;display:inline-flex;align-items:center;gap:6px"><?php echo self::icon('edit'); ?><?php esc_html_e('编辑分组资料', 'lisun-ai-writer'); ?></summary>
                            <form method="post" class="lisun-edit-group-form" style="margin-top:10px">
                                <?php wp_nonce_field('lisun_group_action'); ?>
                                <input type="hidden" name="lisun_group_action" value="update">
                                <input type="hidden" name="group_id" value="<?php echo esc_attr($group['id']); ?>">
                                <div class="lisun-create-grid">
                                    <div class="lisun-create-field">
                                        <label><?php esc_html_e('分组名称 *', 'lisun-ai-writer'); ?></label>
                                        <input type="text" name="group_name" value="<?php echo esc_attr($group['name']); ?>" required>
                                    </div>
                                    <div class="lisun-create-field">
                                        <label><?php esc_html_e('描述（可选）', 'lisun-ai-writer'); ?></label>
                                        <input type="text" name="group_description" value="<?php echo esc_attr($group['description'] ?? ''); ?>" placeholder="<?php esc_attr_e('简短说明此分组的用途', 'lisun-ai-writer'); ?>">
                                    </div>
                                    <div class="lisun-create-field lisun-create-field-full">
                                        <label><?php esc_html_e('组选题关键词', 'lisun-ai-writer'); ?></label>
                                        <input type="text" name="group_keywords" value="<?php echo esc_attr($group['keywords'] ?? ''); ?>" placeholder="<?php esc_attr_e('逗号分隔，如：EMC tester, EMI receiver', 'lisun-ai-writer'); ?>">
                                    </div>
                                </div>
                                <p><button type="submit" class="button button-primary lisun-button-with-icon"><?php echo self::icon('save'); ?><?php esc_html_e('保存分组资料', 'lisun-ai-writer'); ?></button></p>
                            </form>
                        </details>
                        <!-- 关键词 + 调度 双栏 -->
                        <div class="lisun-group-config">
                            <div class="lisun-group-config-left">
<label class="lisun-config-label"> <?php esc_html_e('选题关键词', 'lisun-ai-writer'); ?></label>
                                <div class="lisun-kw-row">
                                    <input type="text" class="lisun-kw-input large-text"
                                           value="<?php echo esc_attr($group['keywords'] ?? ''); ?>"
                                           data-group-id="<?php echo esc_attr($group['id']); ?>"
                                           placeholder="<?php esc_attr_e('逗号分隔，如：EMC tester, EMI receiver', 'lisun-ai-writer'); ?>">
                                    <button type="button" class="button button-small lisun-save-kw lisun-button-with-icon" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                        <?php echo self::icon('save'); ?><?php esc_html_e('保存', 'lisun-ai-writer'); ?>
                                    </button>
                                    <span class="lisun-kw-result" id="kw-result-<?php echo esc_attr($group['id']); ?>"></span>
</div>
<p class="description" style="margin-top:6px">
    <?php esc_html_e('自动选题围绕此关键词；产品自身关键词优先。', 'lisun-ai-writer'); ?>
</p>
                            </div>
                            <div class="lisun-group-config-right">
<label class="lisun-config-label"> <?php esc_html_e('自动运行', 'lisun-ai-writer'); ?></label>
                                <div class="lisun-schedule-section" id="schedule-section-<?php echo esc_attr($group['id']); ?>">
                                    <div class="lisun-schedule-header">
                                        <label class="lisun-toggle">
                                            <input type="checkbox" class="lisun-cron-toggle" data-group-id="<?php echo esc_attr($group['id']); ?>" <?php checked($is_active); ?>>
                                            <span class="lisun-toggle-slider"></span>
                                        </label>
                                        <span class="lisun-schedule-status" id="schedule-status-<?php echo esc_attr($group['id']); ?>">
<?php echo $is_active ? esc_html__('自动运行已开启', 'lisun-ai-writer') : esc_html__('自动运行已暂停', 'lisun-ai-writer'); ?>
                                        </span>
                                    </div>
                                    <div class="lisun-schedule-options" style="display:<?php echo $is_active ? 'flex' : 'none'; ?>">
                                        <div class="lisun-schedule-field">
<label><?php esc_html_e('每篇间隔', 'lisun-ai-writer'); ?></label>
                                            <select class="lisun-cron-interval" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                                <?php
                                                $intervals = array(
                                                    'daily'  => __('每天', 'lisun-ai-writer'),
                                                    'weekly' => __('每周', 'lisun-ai-writer'),
                                                );
                                                $current = $group['cron_interval'] ?? 'daily';
                                                foreach ($intervals as $k => $label) {
                                                    printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($k, $current, false), esc_html($label));
                                                }
                                                ?>
                                            </select>
                                        </div>
                                        <div class="lisun-schedule-field">
                                            <label><?php esc_html_e('执行时间（站点时区）', 'lisun-ai-writer'); ?></label>
                                            <input type="time" class="lisun-schedule-time small-text" data-group-id="<?php echo esc_attr($group['id']); ?>" value="<?php echo esc_attr($group['schedule_time'] ?? '09:00'); ?>" />
                                        </div>
                                        <div class="lisun-schedule-field lisun-schedule-weekday-field" data-group-id="<?php echo esc_attr($group['id']); ?>" style="display:<?php echo (($group['cron_interval'] ?? 'daily') === 'weekly') ? 'inline-flex' : 'none'; ?>">
                                            <label><?php esc_html_e('星期', 'lisun-ai-writer'); ?></label>
                                            <select class="lisun-schedule-weekday" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                                <?php
                                                $weekdays = array(1 => __('周一', 'lisun-ai-writer'), 2 => __('周二', 'lisun-ai-writer'), 3 => __('周三', 'lisun-ai-writer'), 4 => __('周四', 'lisun-ai-writer'), 5 => __('周五', 'lisun-ai-writer'), 6 => __('周六', 'lisun-ai-writer'), 7 => __('周日', 'lisun-ai-writer'));
                                                $current_weekday = max(1, min(7, (int) ($group['schedule_weekday'] ?? 1)));
                                                foreach ($weekdays as $day_value => $day_label) {
                                                    printf('<option value="%d" %s>%s</option>', $day_value, selected($day_value, $current_weekday, false), esc_html($day_label));
                                                }
                                                ?>
                                            </select>
                                        </div>
                                        <?php /* Hidden legacy compatibility cap; kept in the form so saving never wipes an inherited value. */ ?>
                                        <input type="hidden" class="lisun-cron-max-posts" data-group-id="<?php echo esc_attr($group['id']); ?>" value="<?php echo (int) ($group['cron_max_posts'] ?? 0); ?>">
                                        <div class="lisun-schedule-field lisun-schedule-ai">
                                            <label><?php esc_html_e('随机性 Temp / Top-P', 'lisun-ai-writer'); ?></label>
                                            <span class="lisun-ai-params">
                                                <input type="number" class="lisun-ai-temp small-text" data-group-id="<?php echo esc_attr($group['id']); ?>"
                                                       value="<?php echo esc_attr($group['ai_temperature'] ?? ''); ?>" min="0" max="2" step="0.1" placeholder="0.8">
                                                <input type="number" class="lisun-ai-topp small-text" data-group-id="<?php echo esc_attr($group['id']); ?>"
                                                       value="<?php echo esc_attr($group['ai_top_p'] ?? ''); ?>" min="0" max="1" step="0.1" placeholder="1.0">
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
                                            <?php esc_html_e('保存', 'lisun-ai-writer'); ?>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="lisun-group-youtube-config" style="margin:12px 0 4px">
                            <label class="lisun-config-label" for="group-image-source-<?php echo esc_attr($group['id']); ?>"><?php esc_html_e('图片取图方式（本组）', 'lisun-ai-writer'); ?></label>
                            <select class="lisun-group-image-mode" id="group-image-source-<?php echo esc_attr($group['id']); ?>" data-group-id="<?php echo esc_attr($group['id']); ?>">
                                <option value="product" <?php selected($group['image_source_mode'] ?? 'product', 'product'); ?>><?php esc_html_e('产品自身图片（现行）', 'lisun-ai-writer'); ?></option>
                                <option value="wpmf_model" <?php selected($group['image_source_mode'] ?? 'product', 'wpmf_model'); ?>><?php esc_html_e('WP Media Folder：按产品型号文件夹轮换', 'lisun-ai-writer'); ?></option>
                            </select>
                            <label style="display:inline-block;margin-left:16px"><input type="checkbox" class="lisun-group-image-fallback" data-group-id="<?php echo esc_attr($group['id']); ?>" <?php checked(!isset($group['image_folder_fallback']) || !empty($group['image_folder_fallback'])); ?>>
                                <?php esc_html_e('型号文件夹为空或读取失败时回退产品自身图片', 'lisun-ai-writer'); ?></label>
                            <p class="description" style="margin:4px 0 10px"><?php esc_html_e('按产品型号匹配同名文件夹；修改后自动保存。', 'lisun-ai-writer'); ?></p>
                            <label class="lisun-config-label" for="group-youtube-playlist-<?php echo esc_attr($group['id']); ?>"><?php esc_html_e('YouTube playlist（本组）', 'lisun-ai-writer'); ?></label>
                            <input type="text" class="large-text lisun-group-youtube-playlist" id="group-youtube-playlist-<?php echo esc_attr($group['id']); ?>"
                                   data-group-id="<?php echo esc_attr($group['id']); ?>"
                                   value="<?php echo esc_attr($group['youtube_playlist'] ?? ''); ?>"
                                   placeholder="https://www.youtube.com/playlist?list=...">
                            <p class="description" style="margin:4px 0 0"><?php esc_html_e('留空则使用产品自身视频；修改后自动保存。', 'lisun-ai-writer'); ?></p>
                            <span class="lisun-youtube-playlist-status" id="youtube-playlist-status-<?php echo esc_attr($group['id']); ?>" style="color:#2271b1"></span>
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
                                <button type="button" class="button button-primary lisun-add-btn lisun-button-with-icon" id="lisun_add_btn_<?php echo esc_attr($group['id']); ?>"
                                        data-group-id="<?php echo esc_attr($group['id']); ?>" disabled>
                                    <?php echo self::icon('plus'); ?><?php esc_html_e('加入', 'lisun-ai-writer'); ?>
                                </button>
                            </div>
                        </div>

                        <!-- 已生成文章列表 -->
                        <div class="lisun-group-articles-section" style="border-top:1px solid var(--lisun-gray-200);padding-top:14px;margin-top:6px">
                            <div class="lisun-products-header">
                                <h4>📄 <?php esc_html_e('已生成文章', 'lisun-ai-writer'); ?>
                                    <span id="article-count-label-<?php echo esc_attr($group['id']); ?>"></span>
                                </h4>
                                <span class="lisun-article-tools">
                                    <span class="lisun-article-updated" id="article-refresh-status-<?php echo esc_attr($group['id']); ?>" aria-live="polite"></span>
                                    <button type="button" class="button button-small lisun-icon-btn lisun-export-group" data-group-id="<?php echo esc_attr($group['id']); ?>" title="<?php esc_attr_e('导出分组', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('导出分组', 'lisun-ai-writer'); ?>"><?php echo self::icon('download'); ?></button>
                                    <button type="button" class="button button-small lisun-icon-btn lisun-load-articles" data-group-id="<?php echo esc_attr($group['id']); ?>" title="<?php esc_attr_e('立即刷新文章列表', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('立即刷新文章列表', 'lisun-ai-writer'); ?>"><?php echo self::icon('refresh'); ?></button>
                                </span>
                            </div>
                            <div class="lisun-articles-table-wrap" id="article-list-<?php echo esc_attr($group['id']); ?>" style="min-height:20px">
                                <div class="lisun-loading"><?php esc_html_e('正在加载已生成文章…', 'lisun-ai-writer'); ?></div>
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

        $usage = ($_GET['view'] ?? '') === 'usage';
        $log_data = $usage ? array() : LISUN_AI_Writer_Logger::get_logs($filters, $page, $per_page);
        $stats    = LISUN_AI_Writer_Logger::get_stats();
        $levels   = LISUN_AI_Writer_Logger::get_levels();

        ?>
        <div class="wrap lisun-ai-writer-wrap">
            <h1><?php esc_html_e('任务与日志', 'lisun-ai-writer'); ?></h1>
            <?php self::task_tabs($usage ? 'logs&view=usage' : 'logs'); ?>

            <?php if ($usage): ?>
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
                    <span class="lisun-stat-label"><?php esc_html_e('累计预估费用', 'lisun-ai-writer'); ?></span>
                </div>
                <div class="lisun-stat-card">
                    <span class="lisun-stat-num"><?php echo (int) $stats['total_calls']; ?></span>
                    <span class="lisun-stat-label"><?php esc_html_e('API 调用次数', 'lisun-ai-writer'); ?></span>
                </div>
            </div>
        </div>
        <?php return; endif; ?>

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

        $sections = array(
            'writing' => __('写作与发布', 'lisun-ai-writer'),
            'ai' => __('AI 服务', 'lisun-ai-writer'),
            'media' => __('媒体来源', 'lisun-ai-writer'),
            'products' => __('产品与内链', 'lisun-ai-writer'),
            'prompt' => __('提示词与资料', 'lisun-ai-writer'),
            'budget' => __('预算与任务', 'lisun-ai-writer'),
            'advanced' => __('高级设置', 'lisun-ai-writer'),
        );
        $section = isset($_GET['section']) && is_string($_GET['section']) ? sanitize_key($_GET['section']) : 'writing';
        if (!isset($sections[$section])) {
            $section = 'writing';
        }
        $nonce_action = 'lisun_save_settings_' . $section;
        if (isset($_POST['lisun_save_settings']) && check_admin_referer($nonce_action)) {
            if ($section === 'writing' && (int) ($_POST['article_min_words'] ?? 0) > (int) ($_POST['article_max_words'] ?? 0)) {
                echo '<div class="notice notice-error"><p>' . esc_html__('最少字数不能大于最多字数，设置未保存。', 'lisun-ai-writer') . '</p></div>';
            } else {
                $settings->save_from_post($_POST, $section);
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('本页设置已保存。', 'lisun-ai-writer') . '</p></div>';
                if ($section === 'advanced') {
                    $cron = new LISUN_AI_Writer_Cron($this->generator, new LISUN_AI_Writer_Group_Scheduler());
                    $cron->reschedule();
                }
                if ($settings->get('worker_enabled', true)) {
                    LISUN_AI_Writer_Job_Service::wake_existing_jobs();
                }
            }
        }

        $options   = $settings->get_all();
        $next_cron = wp_next_scheduled('lisun_ai_writer_cron');
        ?>
        <div class="wrap lisun-ai-writer-wrap lisun-ai-writer-settings">
            <h1><?php esc_html_e('设置', 'lisun-ai-writer'); ?></h1>
            <nav class="aiw-tabs">
                <?php foreach ($sections as $key => $label): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-settings&section=' . $key)); ?>"
                       <?php if ($key === $section) echo 'aria-current="page"'; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="aiw-columns">
            <form method="post" class="aiw-panel">
                <h2><?php echo esc_html($sections[$section]); ?></h2>
                <?php wp_nonce_field($nonce_action); ?>
                <table class="form-table">
                    <?php if ($section === 'writing'): ?>
                    <tr>
                        <th><label for="default_language"><?php esc_html_e('默认语言', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select id="default_language" name="default_language">
                                <option value="zh" <?php selected($options['default_language'], 'zh'); ?>><?php esc_html_e('中文', 'lisun-ai-writer'); ?></option>
                                <option value="en" <?php selected($options['default_language'], 'en'); ?>><?php esc_html_e('英文', 'lisun-ai-writer'); ?></option>
                            </select>
                        </td>
                    </tr>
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
                        <th><?php esc_html_e('字数范围', 'lisun-ai-writer'); ?></th>
                        <td>
                            <input type="number" name="article_min_words" value="<?php echo esc_attr($options['article_min_words']); ?>" min="100" step="100" style="width:100px">
                            <span> — </span>
                            <input type="number" name="article_max_words" value="<?php echo esc_attr($options['article_max_words']); ?>" min="200" step="100" style="width:100px">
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
                        <th><?php esc_html_e('发布方式', 'lisun-ai-writer'); ?></th>
                        <td>
                            <select name="default_status" id="default_status">
                                <option value="draft" <?php selected(($options['default_status'] ?? 'draft'), 'draft'); ?>><?php esc_html_e('草稿待审', 'lisun-ai-writer'); ?></option>
                                <option value="publish" <?php selected(($options['default_status'] ?? 'draft'), 'publish'); ?>><?php esc_html_e('直接发布', 'lisun-ai-writer'); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e('对之后发起的手动生成和内容计划生效；已入队任务沿用入队时的设置。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <?php elseif ($section === 'ai'): ?>
                    <tr>
                        <th><label for="default_provider"><?php esc_html_e('默认 AI 提供商', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <select id="default_provider" name="default_provider">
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
                            <p class="description"><?php esc_html_e('Temperature 越高越随机，Top P 控制采样范围。输出长度预算按文章字数范围自动计算，不需手动设置。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <?php elseif ($section === 'media'): ?>
                    <tr>
                        <th><?php esc_html_e('媒体池配置', 'lisun-ai-writer'); ?></th>
                        <td><p class="description"><?php esc_html_e('YouTube API Key、视频模式和回退策略全站共用；播放列表在文章创作中按单个产品设置。', 'lisun-ai-writer'); ?></p></td>
                    </tr>
                    <tr>
                        <th><label for="youtube_api_key"><?php esc_html_e('YouTube Data API Key', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <?php $this->render_secret_input('youtube_api_key', $options['youtube_api_key'] ?? '', 'AIza...'); ?>
                            <p class="description"><?php esc_html_e('用于读取 YouTube 播放列表的视频条目。保存后不在页面上回显完整 Key；留空保存表示保持已有 Key 不变。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('视频模式', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="youtube_rotation_enabled" value="1" <?php checked(!empty($options['youtube_rotation_enabled'])); ?>>
                                <?php esc_html_e('启用 YouTube 播放列表模式', 'lisun-ai-writer'); ?></label>
                            <p class="description"><?php esc_html_e('开启时，文章创作显示每个产品的播放列表；关闭时显示每个产品的备用视频 ID。同一篇文章创建时固定一个视频，一轮视频用完前不重复。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('视频池回退', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="youtube_video_fallback" value="1" <?php checked(!empty($options['youtube_video_fallback'])); ?>>
                                <?php esc_html_e('API 未配置、调用失败或播放列表为空时，回退使用产品自身视频', 'lisun-ai-writer'); ?></label>
                        </td>
                    </tr>
                    <?php elseif ($section === 'products'): ?>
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
                    <?php elseif ($section === 'prompt'): ?>
                    <tr>
                        <th><label for="reference_notes"><?php esc_html_e('已审核参考资料', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <textarea name="reference_notes" id="reference_notes" rows="4" class="large-text"><?php echo esc_textarea($options['reference_notes'] ?? ''); ?></textarea>
                            <p class="description"><?php esc_html_e('只填写你确认可引用的事实、标准摘录或测试说明。每行/每段作为一条证据发送给模型；留空时模型不会编造这些内容。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="custom_prompt_template"><?php esc_html_e('自定义 Prompt', 'lisun-ai-writer'); ?></label></th>
                        <td>
                            <textarea name="custom_prompt_template" id="custom_prompt_template" rows="4" class="large-text"
                                placeholder="<?php echo esc_attr(LISUN_AI_Writer_Prompt_Builder::built_in_system_prompt($settings->get_default_language())); ?>"
                            ><?php echo esc_textarea($options['custom_prompt_template']); ?></textarea>

                            <!-- 自定义 Prompt 指引 -->
                            <div class="lisun-custom-prompt-guide" style="margin-top:10px;background:#f0f4ff;border:1px solid #b8d0f0;border-radius:6px;padding:10px 14px;font-size:12px;color:#3b5bdb;line-height:1.6">
                                <strong>📌 <?php esc_html_e('填写说明', 'lisun-ai-writer'); ?></strong>
                                <ul style="margin:6px 0 0 16px;padding:0;list-style:disc">
                                    <li><?php esc_html_e('灰色提示是系统指令；此框留空时使用灰色提示内容，填写后替代内置系统指令。', 'lisun-ai-writer'); ?></li>
                                    <li><?php esc_html_e('占位符会先替换为对应值，再发送给 AI。', 'lisun-ai-writer'); ?></li>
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
                            '{{keywords}}'    => __('SEO 关键词（从已有关键词中读取）', 'lisun-ai-writer'),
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
                                                    <button type="button" class="button button-small lisun-insert-ph lisun-icon-btn"
                                                            data-placeholder="<?php echo esc_attr($ph); ?>"
                                                            title="<?php esc_attr_e('插入到光标位置', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('插入到光标位置', 'lisun-ai-writer'); ?>"><?php echo self::icon('plus'); ?></button>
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
                    <?php elseif ($section === 'budget'): ?>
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
                    <?php elseif ($section === 'advanced'): ?>
                    <tr>
                        <th><?php esc_html_e('生成 Worker', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="worker_enabled" value="1" <?php checked($options['worker_enabled'] ?? true); ?>> <?php esc_html_e('允许处理生成任务（关闭后所有新任务和 worker 暂停）', 'lisun-ai-writer'); ?></label>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('日志', 'lisun-ai-writer'); ?></th>
                        <td>
                            <label><input type="checkbox" name="enable_logging" value="1" <?php checked($options['enable_logging']); ?>>
                                <?php esc_html_e('启用日志（即使关闭，ERROR/WARNING 仍会写入 error_log）', 'lisun-ai-writer'); ?></label>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('定时调度', 'lisun-ai-writer'); ?></th>
                        <td>
                            <p class="description" style="margin-bottom:8px">
                        ⚙️ <?php esc_html_e('自动生成由', 'lisun-ai-writer'); ?>
                        <a href="admin.php?page=lisun-ai-writer-plan"><?php esc_html_e('内容计划', 'lisun-ai-writer'); ?></a>
                        <?php esc_html_e('统一调度：设置每日执行时间，并从已纳入产品的关键词库存中选题。', 'lisun-ai-writer'); ?>
                            </p>
                            <p class="description" style="margin-bottom:4px">
                            <?php esc_html_e('检查间隔：每10分钟（检查内容计划中的到期时点）', 'lisun-ai-writer'); ?>
                            </p>
                            <?php if ($next_cron): ?>
                                <p class="description">
                                    <?php printf(__('下次全局检查: %s', 'lisun-ai-writer'), wp_date(get_option('date_format') . ' H:i', $next_cron)); ?>
                            <button type="button" class="button button-small" id="lisun-cron-trigger" style="margin-left:10px"><?php esc_html_e('立即检查内容计划', 'lisun-ai-writer'); ?></button>
                                    <span id="lisun-cron-result"></span>
                                </p>
                            <?php endif; ?>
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
                        <p class="description"><?php esc_html_e('外部 Cron 只负责触发内容计划检查并立即返回；AI 调用由 worker 执行。', 'lisun-ai-writer'); ?></p>
                        </td>
                    </tr>
                    <?php endif; ?>
                </table>
                <p class="submit">
                    <button type="submit" name="lisun_save_settings" class="button button-primary"><?php esc_html_e('保存本页设置', 'lisun-ai-writer'); ?></button>
                    <button type="reset" class="button"><?php esc_html_e('撤销修改', 'lisun-ai-writer'); ?></button>
                </p>
            </form>
            <aside class="aiw-panel">
                <h2><?php esc_html_e('设置生效范围', 'lisun-ai-writer'); ?></h2>
                <p><?php esc_html_e('本页设置用于后续任务，模型和参数按这里的全局默认值执行。手动选择的语言和临时关键词只用于本次生成。', 'lisun-ai-writer'); ?></p>
                <p><?php esc_html_e('切换分类前请先保存当前修改。', 'lisun-ai-writer'); ?></p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-plan')); ?>"><?php esc_html_e('管理内容计划 →', 'lisun-ai-writer'); ?></a>
            </aside>
            </div>
        </div>
        <script>
        jQuery(document).ready(function($){
            $('.lisun-ai-writer-settings form').on('reset', function(){
                setTimeout(function(){ $('#product_source_mode').trigger('change'); }, 0);
            });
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
