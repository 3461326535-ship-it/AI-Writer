<?php
/** Admin screen and form handler for the product-inventory content plan. */
if (!defined('ABSPATH')) exit;

class LISUN_AI_Writer_Inventory_Admin {
    public static function init() {
        add_action('admin_post_lisun_aiw_inventory_action', array(__CLASS__, 'handle_post'));
    }

    private static function url($args = array()) {
        return add_query_arg(array_merge(array('page' => 'lisun-ai-writer-plan'), $args), admin_url('admin.php'));
    }

    private static function redirect($args) {
        wp_safe_redirect(self::url($args));
        exit;
    }

    public static function handle_post() {
        if (!current_user_can('manage_options')) wp_die(__('权限不足。', 'lisun-ai-writer'));
        check_admin_referer('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
        $action = sanitize_key($_POST['aiw_action'] ?? '');
        if ($action === 'save_plan') {
            $result = LISUN_AI_Writer_Inventory_Planner::save_plan(wp_unslash($_POST['plan'] ?? array()));
            self::redirect(is_wp_error($result) ? array('plan_error' => $result->get_error_message()) : array('updated' => '1'));
        }
        if ($action === 'run_now') {
            $result = LISUN_AI_Writer_Inventory_Planner::enqueue_now();
            self::redirect(is_wp_error($result) ? array('run_error' => $result->get_error_message()) : array('run' => (int) $result['job_id']));
        }
        if ($action === 'save_products') {
            $plan = LISUN_AI_Writer_Inventory_Planner::plan();
            $ids = array_map('intval', (array) ($_POST['plan_products'] ?? array()));
            LISUN_AI_Writer_Inventory_Planner::set_memberships($plan['language'], $ids);
            self::redirect(array('products_saved' => '1'));
        }
        if ($action === 'add_product') {
            $plan = LISUN_AI_Writer_Inventory_Planner::plan();
            $result = LISUN_AI_Writer_Inventory_Planner::add_product_to_plan($plan['language'], (int) ($_POST['catalog_product_id'] ?? 0));
            self::redirect(is_wp_error($result) ? array('product_error' => $result->get_error_message()) : array('product_added' => (int) $_POST['catalog_product_id']));
        }
        if ($action === 'preview_import' || $action === 'commit_import') {
            if ($action === 'commit_import') {
                $token = sanitize_key($_POST['preview_token'] ?? '');
                $key = 'lisun_aiw_preview_' . get_current_user_id() . '_' . $token;
                $preview = get_transient($key);
                if (!is_array($preview)) self::redirect(array('import_error' => '预览已过期，请重新预览'));
                $added = LISUN_AI_Writer_Inventory_Planner::commit_import($preview);
                delete_transient($key);
                self::redirect(array('imported' => (int) $added));
            }
            $text = isset($_POST['inventory_csv']) ? wp_unslash((string) $_POST['inventory_csv']) : '';
            if (isset($_FILES['inventory_file']) && is_array($_FILES['inventory_file']) && ($_FILES['inventory_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                if ((int) $_FILES['inventory_file']['size'] > 1048576) self::redirect(array('import_error' => '文件不能超过1MB'));
                $read = file_get_contents($_FILES['inventory_file']['tmp_name']);
                if ($read !== false && trim($read) !== '') $text = $read;
            }
            if (trim($text) === '') self::redirect(array('import_error' => '请粘贴或上传CSV'));
            $plan = LISUN_AI_Writer_Inventory_Planner::plan();
            $preview = LISUN_AI_Writer_Inventory_Planner::preview_import($text, $plan['language']);
            $token = strtolower(wp_generate_password(24, false));
            set_transient('lisun_aiw_preview_' . get_current_user_id() . '_' . $token, $preview, 15 * MINUTE_IN_SECONDS);
            self::redirect(array('preview' => $token));
        }
        if ($action === 'preview_models' || $action === 'commit_models') {
            if ($action === 'commit_models') {
                $token = sanitize_key($_POST['models_token'] ?? '');
                $key = 'lisun_aiw_models_' . get_current_user_id() . '_' . $token;
                $preview = get_transient($key);
                if (!is_array($preview)) self::redirect(array('models_error' => '预览已过期，请重新匹配'));
                $added = LISUN_AI_Writer_Inventory_Planner::commit_model_import($preview);
                delete_transient($key);
                self::redirect(array('models_imported' => (int) $added));
            }
            $text = isset($_POST['models_csv']) ? wp_unslash((string) $_POST['models_csv']) : '';
            if (isset($_FILES['models_file']) && is_array($_FILES['models_file']) && ($_FILES['models_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                if ((int) $_FILES['models_file']['size'] > 1048576) self::redirect(array('models_error' => '文件不能超过1MB'));
                $read = file_get_contents($_FILES['models_file']['tmp_name']);
                if ($read !== false && trim($read) !== '') $text = $read;
            }
            if (trim($text) === '') self::redirect(array('models_error' => '请粘贴型号或上传CSV'));
            $plan = LISUN_AI_Writer_Inventory_Planner::plan();
            $preview = LISUN_AI_Writer_Inventory_Planner::preview_model_import($text, $plan['language']);
            $token = strtolower(wp_generate_password(24, false));
            set_transient('lisun_aiw_models_' . get_current_user_id() . '_' . $token, $preview, 15 * MINUTE_IN_SECONDS);
            self::redirect(array('models_preview' => $token, 'models_open' => '1'));
        }
        self::redirect(array());
    }

    private static function status_label($status) {
        $map = array('queued' => '待生成', 'planning' => '准备中', 'produced' => '已生成', 'shortage' => '库存不足', 'blocked' => '暂缓', 'missed' => '已错过', 'failed' => '失败', 'running' => '生成中', 'retry_wait' => '重试中', 'succeeded' => '已生成');
        return $map[$status] ?? $status;
    }

    private static function status_tone($status) {
        if (in_array($status, array('produced', 'succeeded'), true)) return 'is-done';
        if (in_array($status, array('running', 'retry_wait', 'queued', 'planning'), true)) return 'is-active';
        if (in_array($status, array('shortage', 'failed', 'missed'), true)) return 'is-warn';
        return 'is-idle';
    }

    public static function render() {
        global $wpdb;
        $planner = 'LISUN_AI_Writer_Inventory_Planner';
        $plan = $planner::plan(); $summary = $planner::summary($plan); $today = $planner::today_slots(); $upcoming = $planner::upcoming(3);
        $preview = null; $preview_token = sanitize_key($_GET['preview'] ?? '');
        if ($preview_token !== '') {
            $candidate = get_transient('lisun_aiw_preview_' . get_current_user_id() . '_' . $preview_token);
            if (is_array($candidate)) { $preview = $candidate; $preview_token = $preview_token; } else $preview_token = '';
        }
        $model_preview = null; $model_token = sanitize_key($_GET['models_preview'] ?? '');
        if ($model_token !== '') {
            $candidate = get_transient('lisun_aiw_models_' . get_current_user_id() . '_' . $model_token);
            if (is_array($candidate)) $model_preview = $candidate; else $model_token = '';
        }
        echo '<div class="wrap lisun-ai-writer-wrap aiw-plan">';
        echo '<h1>' . esc_html__('内容计划', 'lisun-ai-writer') . '</h1>';
        if (!empty($_GET['updated'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('已保存', 'lisun-ai-writer') . '</p></div>';
        if (!empty($_GET['plan_error'])) echo '<div class="notice notice-error"><p>' . esc_html((string) wp_unslash($_GET['plan_error'])) . '</p></div>';
        if (!empty($_GET['import_error'])) echo '<div class="notice notice-error"><p>' . esc_html((string) wp_unslash($_GET['import_error'])) . '</p></div>';
        if (isset($_GET['imported'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(__('已导入 %d 条关键词', 'lisun-ai-writer'), (int) $_GET['imported'])) . '</p></div>';
        if (!empty($_GET['run_error'])) echo '<div class="notice notice-warning"><p>' . esc_html((string) wp_unslash($_GET['run_error'])) . '</p></div>';
        if (isset($_GET['products_saved'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('计划产品已更新', 'lisun-ai-writer') . '</p></div>';
        if (!empty($_GET['product_error'])) echo '<div class="notice notice-error"><p>' . esc_html((string) wp_unslash($_GET['product_error'])) . '</p></div>';
        if (!empty($_GET['product_added'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(__('已加入计划：%s'), get_the_title((int) $_GET['product_added']))) . '</p></div>';
        if (!empty($_GET['models_error'])) echo '<div class="notice notice-error"><p>' . esc_html((string) wp_unslash($_GET['models_error'])) . '</p></div>';
        if (isset($_GET['models_imported'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(__('已加入计划 %d 个产品'), (int) $_GET['models_imported'])) . '</p></div>';
        if (!empty($_GET['run'])) {
            $job = LISUN_AI_Writer_Job_Repository::get((int) $_GET['run']);
            if ($job) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(__('已入队：%s · %s'), get_the_title((int) $job->product_id), (string) ($job->id ?? ''))) . '</p></div>';
        }
        if ($summary['rows'] && $summary['available'] < $summary['daily']) echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('已纳入可用关键词 %1$d 条，不足每日 %2$d 篇。'), $summary['available'], $summary['daily'])) . '</p></div>';
        if ($summary['low']) {
            $names = array(); foreach (array_slice($summary['low'], 0, 6) as $r) $names[] = ($r['model'] ?: $r['title']) . '（' . $r['available'] . '/' . $r['total'] . '）';
            echo '<div class="notice notice-warning"><p>' . esc_html__('库存偏低：', 'lisun-ai-writer') . esc_html(implode('、', $names)) . '</p></div>';
        }
        if ($summary['empty']) {
            $empty_names = array(); foreach (array_slice($summary['empty'], 0, 6) as $r) $empty_names[] = ($r['model'] ?: $r['title']);
            echo '<div class="notice notice-warning"><p>' . esc_html__('已纳入但无可用关键词：', 'lisun-ai-writer') . esc_html(implode('、', $empty_names)) . '</p></div>';
        }
        foreach ($today['rows'] as $today_row) {
            if (($today_row['job_status'] ?? '') === 'failed') {
                $msg = trim((string) ($today_row['job_error'] ?? '')) ?: __('生成失败', 'lisun-ai-writer');
                echo '<div class="notice notice-error"><p><strong>' . esc_html((string) $today_row['slot_time']) . '</strong> ' . esc_html($msg) . '</p></div>';
            }
        }
        echo '<div class="aiw-plan-cards">';
        echo '<section class="aiw-panel"><span>' . esc_html__('可排天数', 'lisun-ai-writer') . '</span><strong>' . (int) $summary['days'] . ' <small>' . esc_html__('天', 'lisun-ai-writer') . '</small></strong></section>';
        echo '<section class="aiw-panel"><span>' . esc_html__('可用关键词', 'lisun-ai-writer') . '</span><strong>' . (int) $summary['available'] . ' <small>' . esc_html__('条', 'lisun-ai-writer') . '</small></strong></section>';
        echo '<section class="aiw-panel"><span>' . esc_html__('每日篇数', 'lisun-ai-writer') . '</span><strong>' . (int) $summary['daily'] . ' <small>' . esc_html__('篇', 'lisun-ai-writer') . '</small></strong></section>';
        echo '<section class="aiw-panel"><span>' . esc_html__('下次运行', 'lisun-ai-writer') . '</span><strong>' . ($upcoming ? esc_html($upcoming[0]['label']) : '—') . '</strong></section>';
        echo '</div>';
        echo '<div class="aiw-plan-actions">';
        if ($plan['enabled']) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
            echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="run_now"><button type="submit" class="button">' . esc_html__('立即生成一篇', 'lisun-ai-writer') . '</button></form>';
        }
        echo '</div>';
        echo '<div class="aiw-plan-grid"><div>';
        echo '<section class="aiw-panel"><h2>' . esc_html__('自动计划', 'lisun-ai-writer') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
        echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="save_plan">';
        echo '<input type="hidden" name="plan[enabled]" value="0"><label class="aiw-plan-check"><input type="checkbox" name="plan[enabled]" value="1" ' . checked($plan['enabled'], true, false) . '> ' . esc_html__('自动运行', 'lisun-ai-writer') . '</label>';
        echo '<div class="aiw-plan-fields">';
        echo '<label>' . esc_html__('语言', 'lisun-ai-writer') . '<select name="plan[language]"><option value="zh" ' . selected($plan['language'], 'zh', false) . '>中文</option><option value="en" ' . selected($plan['language'], 'en', false) . '>English</option></select></label>';
        echo '<label>' . esc_html__('执行时间', 'lisun-ai-writer') . '<input type="text" name="plan[slots]" value="' . esc_attr(implode(', ', $plan['slots'])) . '" placeholder="09:00, 13:00, 17:00"></label>';
        echo '<label>' . esc_html__('同型号冷却天数', 'lisun-ai-writer') . '<input type="number" name="plan[cooldown_days]" min="0" max="365" value="' . (int) $plan['cooldown_days'] . '"></label>';
        echo '<label>' . esc_html__('低库存阈值', 'lisun-ai-writer') . '<input type="number" name="plan[low_stock_threshold]" min="0" max="100" value="' . (int) $plan['low_stock_threshold'] . '"></label>';
        echo '</div><p><button type="submit" class="button button-primary">' . esc_html__('保存', 'lisun-ai-writer') . '</button></p></form></section>';
        echo '<section class="aiw-panel"><h2>' . esc_html__('今日生成进度', 'lisun-ai-writer') . '</h2>';
        $today_by_time = array(); foreach ($today['rows'] as $today_row) $today_by_time[(string) $today_row['slot_time']] = $today_row;
        $today_rows = array(); $today_date = new DateTimeImmutable('now', wp_timezone()); $now_ts = time();
        foreach ($plan['slots'] as $slot_time) {
            if (isset($today_by_time[$slot_time])) {
                $row = $today_by_time[$slot_time]; $state = (string) ($row['job_status'] ?: $row['status']);
                if ($row['status'] === 'shortage') $state = 'shortage';
            } else {
                $row = array('slot_time' => $slot_time, 'status' => 'idle', 'reason' => '', 'product_id' => 0, 'inventory_id' => 0, 'job_id' => 0);
                $slot_ts = (new DateTimeImmutable($today['date'] . ' ' . $slot_time . ':00', wp_timezone()))->getTimestamp();
                $state = !$plan['enabled'] ? 'paused' : ($slot_ts > $now_ts ? 'upcoming' : 'idle');
            }
            $today_rows[] = array('row' => $row, 'state' => $state);
        }
        echo '<table class="widefat striped lisun-product-mini-table aiw-today-table"><thead><tr><th>时间</th><th>状态</th><th>产品</th><th>关键词</th><th>任务</th></tr></thead><tbody>';
        foreach ($today_rows as $item) {
            $row = $item['row']; $state = $item['state'];
            $labels = array('paused' => __('已暂停', 'lisun-ai-writer'), 'upcoming' => __('待运行', 'lisun-ai-writer'), 'idle' => __('等待调度', 'lisun-ai-writer'));
            $label = $labels[$state] ?? self::status_label($state);
            $detail = in_array($state, array('shortage', 'blocked', 'missed'), true) ? (string) $row['reason'] : (($state === 'failed' && !empty($row['job_error'])) ? (string) $row['job_error'] : '');
            $kw = $row['inventory_id'] ? (string) $wpdb->get_var($wpdb->prepare('SELECT keyword FROM ' . $planner::inventory_table() . ' WHERE id=%d', (int) $row['inventory_id'])) : '';
            echo '<tr><td><strong>' . esc_html((string) $row['slot_time']) . '</strong></td><td><span class="aiw-slot-status ' . esc_attr(self::status_tone($state)) . '">' . esc_html($label) . '</span>' . ($detail ? '<br><small>' . esc_html($detail) . '</small>' : '') . '</td><td>' . ($row['product_id'] ? esc_html(get_the_title((int) $row['product_id'])) : '—') . '</td><td>' . ($kw !== '' ? esc_html($kw) : '—') . '</td><td>' . ($row['job_id'] ? '#' . (int) $row['job_id'] : '—') . '</td></tr>';
        }
        echo '</tbody></table></section>';
        echo '<section class="aiw-panel"><h2>' . esc_html__('计划产品', 'lisun-ai-writer') . '</h2>';
        $excluded_ids = implode(',', array_map('intval', array_column($summary['rows'], 'product_id')));
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="aiw-plan-picker">';
        wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
        echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="add_product">';
        echo '<div class="lisun-search-wrap lisun-plan-lookup"><input type="text" class="lisun-plan-product-search large-text" data-exclude="' . esc_attr($excluded_ids) . '" placeholder="' . esc_attr__('输入型号或名称搜索…', 'lisun-ai-writer') . '" autocomplete="off" aria-label="' . esc_attr__('搜索产品', 'lisun-ai-writer') . '" aria-controls="lisun-plan-search-results"><div id="lisun-plan-search-results" class="lisun-search-results"></div></div>';
        echo '<input type="hidden" name="catalog_product_id" id="lisun-plan-selected-product"><button type="submit" class="button" id="lisun-plan-add-product" disabled>' . esc_html__('加入计划', 'lisun-ai-writer') . '</button></form>';
        echo '<details class="aiw-model-import"' . ($model_preview ? ' open' : '') . '><summary>' . esc_html__('批量导入型号', 'lisun-ai-writer') . '</summary>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
        wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
        echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="preview_models">';
        echo '<textarea name="models_csv" rows="4" class="large-text code" placeholder="LMS-9000C&#10;LMS-8000A&#10;GDJS-015B"></textarea>';
        echo '<div class="aiw-model-import-foot"><label class="aiw-file-drop aiw-file-drop-compact" for="aiw-models-file"><input type="file" id="aiw-models-file" class="aiw-file-input" name="models_file" accept=".csv,.tsv,.txt"><span class="aiw-file-drop-icon" aria-hidden="true">' . LISUN_AI_Writer_Admin_Pages::icon('upload') . '</span><span class="aiw-file-drop-text"><strong>' . esc_html__('选择型号清单文件', 'lisun-ai-writer') . '</strong><small>CSV / TSV / TXT</small></span><span class="aiw-file-filename">' . esc_html__('未选择文件', 'lisun-ai-writer') . '</span></label><button type="submit" class="button">' . esc_html__('匹配预览', 'lisun-ai-writer') . '</button></div></form>';
        if ($model_preview) {
            $mc = $model_preview['counts'];
            echo '<div class="aiw-model-preview"><p><strong>' . esc_html(sprintf(__('新增 %1$d · 已在计划 %2$d · 未匹配或无效 %3$d'), (int) $mc['new'], (int) $mc['included'], (int) $mc['invalid'])) . '</strong></p>';
            echo '<table class="widefat striped lisun-product-mini-table"><thead><tr><th>行</th><th>输入型号</th><th>匹配型号</th><th>产品</th><th>结果</th></tr></thead><tbody>';
            foreach (array_slice($model_preview['rows'], 0, 100) as $mr) {
                $outcome_label = array('new' => '新增', 'included' => '已在计划', 'invalid' => '无效')[$mr['outcome']] ?? $mr['outcome'];
                echo '<tr><td>' . (int) $mr['line'] . '</td><td><code>' . esc_html($mr['input']) . '</code></td><td>' . ($mr['model'] !== '' ? '<code>' . esc_html($mr['model']) . '</code>' : '—') . '</td><td>' . ($mr['title'] !== '' ? esc_html($mr['title']) : '—') . '</td><td>' . esc_html($outcome_label) . ($mr['message'] !== '' ? ' · ' . esc_html($mr['message']) : '') . '</td></tr>';
            }
            echo '</tbody></table>';
            if ((int) $mc['new'] > 0) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'; wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
                echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="commit_models"><input type="hidden" name="models_token" value="' . esc_attr($model_token) . '"><button type="submit" class="button button-primary">' . esc_html(sprintf(__('确认加入 %d 个产品'), (int) $mc['new'])) . '</button></form>';
            }
            echo '</div>';
        }
        echo '</details>';
        if (!$summary['rows']) echo '<p class="description">' . esc_html__('暂无纳入产品', 'lisun-ai-writer') . '</p>';
        else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
            echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="save_products">';
            echo '<table class="widefat striped lisun-product-mini-table aiw-plan-members"><thead><tr><th class="aiw-check-col">纳入</th><th>产品</th><th>型号</th><th>可用 / 总量</th><th>已预留</th><th>已用</th></tr></thead><tbody>';
            foreach ($summary['rows'] as $r) {
                $class = $r['included'] ? ($r['available'] === 0 ? 'aiw-stock-empty' : ($r['available'] <= $plan['low_stock_threshold'] ? 'aiw-stock-low' : '')) : 'aiw-stock-excluded';
                echo '<tr class="' . esc_attr($class) . '"><td class="aiw-check-col"><input type="checkbox" class="lisun-plan-membership-toggle" name="plan_products[]" value="' . (int) $r['product_id'] . '" ' . checked($r['included'], true, false) . ' aria-label="' . esc_attr__('纳入计划', 'lisun-ai-writer') . '"></td><td>' . esc_html($r['title']) . (!$r['sample'] ? '' : ' <span class="aiw-sample-tag">' . esc_html__('示例', 'lisun-ai-writer') . '</span>') . '</td><td><code>' . esc_html($r['model'] ?: '—') . '</code></td><td><strong>' . (int) $r['available'] . '</strong> / ' . (int) $r['total'] . '</td><td>' . (int) $r['reserved'] . '</td><td>' . (int) $r['used'] . '</td></tr>';
            }
            echo '</tbody></table>';
            echo '</form>';
        }
        echo '</section></div><div>';
        echo '<section class="aiw-panel"><h2>' . esc_html__('批量导入关键词', 'lisun-ai-writer') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
        wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
        echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="preview_import">';
        echo '<textarea name="inventory_csv" rows="7" class="large-text code" placeholder="GDJS-015B,温湿度箱校准&#10;GDJS-015B,温湿度箱露点&#10;750,温湿度箱计量"></textarea>';
        echo '<label class="aiw-file-drop" for="aiw-inventory-file">';
        echo '<input type="file" id="aiw-inventory-file" class="aiw-file-input" name="inventory_file" accept=".csv,.tsv,.txt">';
        echo '<span class="aiw-file-drop-icon" aria-hidden="true">' . LISUN_AI_Writer_Admin_Pages::icon('upload') . '</span>';
        echo '<span class="aiw-file-drop-text"><strong>' . esc_html__('选择CSV文件', 'lisun-ai-writer') . '</strong><small>' . esc_html__('或拖放到这里 · CSV / TSV / TXT', 'lisun-ai-writer') . '</small></span>';
        echo '<span class="aiw-file-filename">' . esc_html__('未选择文件', 'lisun-ai-writer') . '</span></label>';
        echo '<p><button type="submit" class="button button-primary">' . esc_html__('预览导入', 'lisun-ai-writer') . '</button></p></form></section>';
        if ($preview) {
            $counts = $preview['counts'];
            echo '<section class="aiw-panel"><h2>' . esc_html(sprintf(__('导入预览 · %s'), $preview['language'] === 'en' ? 'English' : '中文')) . '</h2>';
            echo '<p><strong>' . esc_html(sprintf(__('新增 %1$d · 重复 %2$d · 无效 %3$d'), $counts['new'], $counts['duplicate'], $counts['invalid'])) . '</strong></p>';
            echo '<table class="widefat striped lisun-product-mini-table"><thead><tr><th>行</th><th>输入产品</th><th>匹配</th><th>关键词</th><th>结果</th></tr></thead><tbody>';
            foreach (array_slice($preview['rows'], 0, 80) as $r) echo '<tr><td>' . (int) $r['line'] . '</td><td>' . esc_html($r['product']) . '</td><td>' . esc_html($r['title'] ?: '—') . '</td><td>' . esc_html($r['keyword']) . '</td><td>' . esc_html(self::status_label($r['outcome']) === $r['outcome'] ? (array('new' => '新增', 'duplicate' => '重复', 'invalid' => '无效')[$r['outcome']] ?? $r['outcome']) : self::status_label($r['outcome'])) . ($r['message'] ? ' · ' . esc_html($r['message']) : '') . '</td></tr>';
            echo '</tbody></table>';
            if ($counts['new'] > 0) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce');
                echo '<input type="hidden" name="action" value="lisun_aiw_inventory_action"><input type="hidden" name="aiw_action" value="commit_import"><input type="hidden" name="preview_token" value="' . esc_attr($preview_token) . '"><button type="submit" class="button button-primary">' . esc_html(sprintf(__('确认导入 %d 条'), (int) $counts['new'])) . '</button> <a class="button" href="' . esc_url(self::url()) . '">' . esc_html__('取消', 'lisun-ai-writer') . '</a></form>';
            }
            echo '</section>';
        }
        echo '</div></div></div>';
    }
}
