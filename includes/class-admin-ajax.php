<?php
/**
 * 后台 AJAX 处理器
 *
 * 从 class-admin-ui.php 拆分出来的 AJAX 处理逻辑
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Admin_Ajax {

    private $generator;
    private $product_fetcher;

    public function __construct($generator, $product_fetcher) {
        $this->generator       = $generator;
        $this->product_fetcher = $product_fetcher;
    }

    private function require_manage() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!LISUN_AI_Writer_Capabilities::can_manage()) {
            wp_send_json_error(array('message' => __('没有管理 AI Writer 的权限。', 'lisun-ai-writer')), 403);
        }
    }

    private function require_generate() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!LISUN_AI_Writer_Capabilities::can_generate()) {
            wp_send_json_error(array('message' => __('没有生成文章的权限。', 'lisun-ai-writer')), 403);
        }
    }

    private function require_product_access($pid) {
        $pid = (int) $pid;
        if (!$pid || !get_post($pid) || get_post_type($pid) !== LISUN_AI_Writer_Product_Fetcher::get_product_post_type()) {
            wp_send_json_error(array('message' => __('产品不存在。', 'lisun-ai-writer')), 400);
        }
        if (!current_user_can('edit_post', $pid)) {
            wp_send_json_error(array('message' => __('没有编辑该产品的权限。', 'lisun-ai-writer')), 403);
        }
    }

    private function post_text($key, $default = '') {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : $default;
    }

    private function post_textarea($key, $default = '') {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? sanitize_textarea_field(wp_unslash($_POST[$key])) : $default;
    }

    /**
     * 确保表就绪（AJAX handler 开头调用）
     */
    public function require_tables() {
        if (!LISUN_AI_Writer_DB::maybe_create_tables()) {
            wp_send_json_error(array('message' => __('数据库表创建失败，请检查 MySQL 权限。', 'lisun-ai-writer')));
        }
    }

    // ==================== 生成文章 ====================

    public function ajax_generate_article() {
        $this->require_generate();
        $this->require_tables();

        $pid = (int) ($_POST['product_id'] ?? 0);
        $lang = sanitize_key($this->post_text('language', ''));
        $force = !empty($_POST['force']);

        if (!$pid) wp_send_json_error(array('message' => __('请指定产品。', 'lisun-ai-writer')));
        if (!in_array($lang, array('zh', 'en'), true)) {
            wp_send_json_error(array('message' => __('语言参数无效。', 'lisun-ai-writer')), 400);
        }

        if (isset($_POST['expected_status']) && $_POST['expected_status'] !== (new LISUN_AI_Writer_Settings())->get_default_status()) {
            wp_send_json_error(array('message' => '发布设置已改变，请刷新后重新确认。'));
        }
        $result = LISUN_AI_Writer_Job_Service::enqueue_manual($pid, $lang, array(
            'force' => $force,
            'keyword' => mb_substr($this->post_textarea('keyword'), 0, 4000),
        ));
        if (is_wp_error($result)) {
            wp_send_json_error(array(
                'message' => $result->get_error_message(),
                'code'    => $result->get_error_code(),
                'data'    => $result->get_error_data(),
            ), $result->get_error_code() === 'already_generated' ? 409 : 400);
        }
        $publish_mode = (new LISUN_AI_Writer_Settings())->get_default_status() === 'publish';
        wp_send_json_success(array(
            'job_id'   => (int) $result['job_id'],
            'status'   => $result['status'],
            'existing' => !empty($result['existing']),
            'message'  => !empty($result['existing'])
                ? __('任务已在进行中。', 'lisun-ai-writer')
                : ($publish_mode ? __('已加入任务队列，完成后会直接发布。', 'lisun-ai-writer') : __('已加入任务队列，完成后会生成待审草稿。', 'lisun-ai-writer')),
        ), 202);
    }

    // ==================== 测试 API ====================

    public function ajax_test_api() {
        $this->require_manage();

        $provider = sanitize_key($this->post_text('provider', 'deepseek'));
        $api_key  = trim($this->post_text('api_key', ''));
        $settings = new LISUN_AI_Writer_Settings();

        if (empty($api_key)) {
            $api_key = $settings->get_api_key_for_provider($provider);
        }

        if (empty($api_key)) {
            wp_send_json_error(array('message' => __('请先填写 API Key。', 'lisun-ai-writer')));
        }

        $test_settings = $settings->get_all();
        $test_settings[$provider . '_api_key'] = $api_key;

        $api = LISUN_AI_Writer_AI_Provider::factory($provider, $test_settings);
        if (!$api) {
            wp_send_json_error(array('message' => sprintf(__('不支持的提供商：%s', 'lisun-ai-writer'), $provider)));
        }

        $ok = $api->test_connection();
        if ($ok) {
            wp_send_json_success(array('message' => __('连接成功 ✓', 'lisun-ai-writer')));
        } else {
            wp_send_json_error(array('message' => __('连接失败，请检查 API Key。', 'lisun-ai-writer')));
        }
    }

    // ==================== 手动触发 Cron ====================

    public function ajax_cron_trigger() {
        $this->require_manage();
        $scheduler = new LISUN_AI_Writer_Group_Scheduler();
        $cron = new LISUN_AI_Writer_Cron($this->generator, $scheduler);
        $result = $cron->trigger_now();
        $queued = 0;
        foreach ((array) $result as $item) {
            if (in_array($item['status'] ?? '', array('queued', 'retry_queued'), true)) {
                $queued++;
            }
        }
        wp_send_json_success(array(
            'completed' => $queued === 0,
            'queued'    => $queued,
            'results'   => $result,
            'message'   => $queued > 0
                ? sprintf(__('已入队 %d 个生成任务。', 'lisun-ai-writer'), $queued)
        : __('当前没有到期任务或可入队产品。', 'lisun-ai-writer'),
        ));
    }

    // ==================== 分组管理 ====================

    public function ajax_create_group() {
        $this->require_manage();
        $this->require_tables();
        $id = LISUN_AI_Writer_Product_Group::create(array('name' => $this->post_text('name', '')));
        if (!$id) wp_send_json_error(array('message' => __('创建失败，请检查数据库表是否存在。', 'lisun-ai-writer')));
        wp_send_json_success(array('group_id' => $id));
    }

    public function ajax_delete_group() {
        $this->require_manage();
        $this->require_tables();
        LISUN_AI_Writer_Product_Group::delete((int) ($_POST['group_id'] ?? 0));
        wp_send_json_success();
    }

    public function ajax_add_to_group() {
        $this->require_manage();
        $this->require_tables();
        $gid = (int) ($_POST['group_id'] ?? 0);
        $pids = array_map('intval', (array) ($_POST['product_ids'] ?? array()));
        $count = LISUN_AI_Writer_Product_Group::add_products($gid, $pids);
        wp_send_json_success(array('count' => $count));
    }

    public function ajax_remove_from_group() {
        $this->require_manage();
        $this->require_tables();
        LISUN_AI_Writer_Product_Group::remove_product(
            (int) ($_POST['group_id'] ?? 0),
            (int) ($_POST['product_id'] ?? 0)
        );
        wp_send_json_success();
    }

    public function ajax_get_group_products() {
        $this->require_manage();
        $this->require_tables();
        $gid = (int) ($_POST['group_id'] ?? 0);
        if (!$gid) wp_send_json_error(array('message' => 'Missing group_id'));

        $product_ids = LISUN_AI_Writer_Product_Group::get_product_ids($gid);
        $products = array();
        $pt = LISUN_AI_Writer_Product_Fetcher::get_product_post_type();
        foreach ($product_ids as $pid) {
            $post = get_post($pid);
            if (!$post || $pt !== $post->post_type) continue;
            $model = (LISUN_AI_Writer_Settings::get_model_source_static() === 'tag')
                ? LISUN_AI_Writer_Product_Fetcher::get_model_from_tag_static($pid)
                : (get_post_meta($pid, 'product-no', true) ?: '');
            $products[] = array(
                'id'        => $pid,
                'title'     => $post->post_title,
                'model'     => $model,
                'edit_url'  => get_edit_post_link($pid),
                'view_url'  => get_permalink($pid),
            );
        }
        wp_send_json_success(array('products' => $products));
    }

    public function ajax_save_keywords() {
        $this->require_manage();
        $this->require_tables();
        $gid = (int) ($_POST['group_id'] ?? 0);
        $kw  = $this->post_textarea('keywords', '');
        $ok  = LISUN_AI_Writer_Product_Group::update($gid, array('keywords' => $kw));
        if (!$ok) wp_send_json_error(array('message' => __('保存失败，请检查数据库表。', 'lisun-ai-writer')));
        wp_send_json_success();
    }

    public function ajax_save_group_schedule() {
        $this->require_manage();
        $this->require_tables();

        $gid     = (int) ($_POST['group_id'] ?? 0);
        $group = LISUN_AI_Writer_Product_Group::get($gid);
        if (!$group) wp_send_json_error(array('message' => __('分组不存在。', 'lisun-ai-writer')), 404);
        $enabled = !empty($_POST['cron_enabled']) ? 1 : 0;
        $interval = $this->post_text('cron_interval', 'daily');

        $valid_intervals = array_keys(LISUN_AI_Writer_Settings::get_cron_intervals());
        if (!in_array($interval, $valid_intervals, true)) {
            wp_send_json_error(array('message' => __('无效的调度间隔。', 'lisun-ai-writer')), 400);
        }

        $max_posts = (int) ($_POST['cron_max_posts'] ?? 0);
        if ($max_posts < 0) wp_send_json_error(array('message' => __('上限不能为负数。', 'lisun-ai-writer')), 400);
        $schedule_time = array_key_exists('schedule_time', $_POST)
            ? $this->post_text('schedule_time', '09:00')
            : (string) ($group->schedule_time ?? '09:00');
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $schedule_time)) {
            wp_send_json_error(array('message' => __('执行时间格式必须为 HH:MM。', 'lisun-ai-writer')), 400);
        }
        $schedule_weekday = array_key_exists('schedule_weekday', $_POST)
            ? (int) $_POST['schedule_weekday']
            : (int) ($group->schedule_weekday ?? 1);
        if ($schedule_weekday < 1 || $schedule_weekday > 7) {
            wp_send_json_error(array('message' => __('星期必须为周一到周日。', 'lisun-ai-writer')), 400);
        }

        $youtube_playlist = array_key_exists('youtube_playlist', $_POST) && is_scalar($_POST['youtube_playlist'])
            ? trim(sanitize_text_field(wp_unslash((string) $_POST['youtube_playlist'])))
            : (string) ($group->youtube_playlist ?? '');
        if (strlen($youtube_playlist) > 500) {
            wp_send_json_error(array('message' => __('YouTube playlist URL 或 ID 过长。', 'lisun-ai-writer')), 400);
        }
        if ($youtube_playlist !== '' && !preg_match('/^[A-Za-z0-9_-]{10,200}$/', $youtube_playlist)
            && !filter_var($youtube_playlist, FILTER_VALIDATE_URL)) {
            wp_send_json_error(array('message' => __('YouTube playlist 必须是有效 URL 或播放列表 ID。', 'lisun-ai-writer')), 400);
        }

        $image_mode = array_key_exists('image_source_mode', $_POST)
            ? $this->post_text('image_source_mode', 'product')
            : (string) ($group->image_source_mode ?? 'product');
        if (!in_array($image_mode, array('product', 'wpmf_model'), true)) {
            wp_send_json_error(array('message' => __('无效的图片取图方式。', 'lisun-ai-writer')), 400);
        }
        $image_fallback = array_key_exists('image_folder_fallback', $_POST)
            ? (!empty($_POST['image_folder_fallback']) ? 1 : 0)
            : (int) ($group->image_folder_fallback ?? 1);

        $ai_temp  = isset($_POST['ai_temperature']) && is_scalar($_POST['ai_temperature']) ? trim(wp_unslash($_POST['ai_temperature'])) : '';
        $ai_topp  = isset($_POST['ai_top_p']) && is_scalar($_POST['ai_top_p']) ? trim(wp_unslash($_POST['ai_top_p'])) : '';
        $ai_temp  = $ai_temp === '' ? null : (float) $ai_temp;
        $ai_topp  = $ai_topp === '' ? null : (float) $ai_topp;

        if ($ai_temp !== null && ($ai_temp < 0 || $ai_temp > 2)) wp_send_json_error(array('message' => __('temperature 必须在 0–2 之间。', 'lisun-ai-writer')), 400);
        if ($ai_topp !== null && ($ai_topp < 0 || $ai_topp > 1)) wp_send_json_error(array('message' => __('top_p 必须在 0–1 之间。', 'lisun-ai-writer')), 400);

        // Missing fields mean "leave unchanged" so an older UI cannot accidentally wipe provider/model.
        $ai_prov = array_key_exists('ai_provider', $_POST)
            ? sanitize_key($this->post_text('ai_provider', ''))
            : sanitize_key($group->ai_provider ?? '');
        $ai_model = array_key_exists('ai_model', $_POST)
            ? $this->post_text('ai_model', '')
            : (string) ($group->ai_model ?? '');

        if ($ai_prov !== '' || $ai_model !== '') {
            $settings = new LISUN_AI_Writer_Settings();
            $api = LISUN_AI_Writer_AI_Provider::factory($ai_prov, $settings->get_all());
            if (!$api) wp_send_json_error(array('message' => __('请选择有效的 AI 提供商。', 'lisun-ai-writer')), 400);
            if ($ai_model !== '' && !isset($api->get_models()[$ai_model])) {
                wp_send_json_error(array('message' => __('所选模型不属于当前 AI 提供商。', 'lisun-ai-writer')), 400);
            }
        }

        $ok = LISUN_AI_Writer_Product_Group::update($gid, array(
            'cron_enabled'   => $enabled,
            'cron_interval'  => $interval,
            'cron_max_posts' => $max_posts,
            'schedule_time' => $schedule_time,
            'schedule_weekday' => $schedule_weekday,
            'ai_temperature' => $ai_temp === null ? null : round($ai_temp, 2),
            'ai_top_p'        => $ai_topp === null ? null : round($ai_topp, 2),
            'ai_provider'     => $ai_prov,
            'ai_model'        => $ai_model,
            'youtube_playlist' => $youtube_playlist,
            'image_source_mode' => $image_mode,
            'image_folder_fallback' => $image_fallback,
        ));

        if (!$ok) {
            wp_send_json_error(array('message' => __('保存失败，请检查数据库表。', 'lisun-ai-writer')));
        }

        $next_display = '';
        if ($enabled) {
            $fresh_group = LISUN_AI_Writer_Product_Group::get($gid);
            if ($fresh_group) {
                $next_display = (string) (new LISUN_AI_Writer_Group_Scheduler())->get_next_run_display((array) $fresh_group);
            }
        }
        $message = $enabled
            ? ($next_display !== '' ? sprintf(__('下次自动生成：%s', 'lisun-ai-writer'), $next_display) : __('自动运行已开启', 'lisun-ai-writer'))
            : __('自动运行已暂停', 'lisun-ai-writer');
        wp_send_json_success(array('msg' => $message, 'next_run' => $next_display));
    }

    public function ajax_save_product_keywords() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        $kw  = $this->post_textarea('keywords', '');
        update_post_meta($pid, '_lisun_ai_keywords', $kw);
        wp_send_json_success();
    }

    public function ajax_get_product_keywords() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        $kw = get_post_meta($pid, '_lisun_ai_keywords', true) ?: '';
        wp_send_json_success(array('keywords' => $kw));
    }

    public function ajax_search_products() {
        $this->require_generate();

        $search = $this->post_text('search', '');
        $exclude_ids = array_map('intval', (array) ($_POST['exclude_ids'] ?? array()));
        $limit = 20;

        if (empty(trim($search))) {
            wp_send_json_success(array('products' => array()));
        }

        global $wpdb;
        $pt = LISUN_AI_Writer_Product_Fetcher::get_product_post_type();
        $is_cat = LISUN_AI_Writer_Product_Fetcher::is_category_mode();
        $values = array($pt, 'publish');

        if (is_numeric($search)) {
            $where = "p.post_type = %s AND p.post_status = %s AND p.ID = %d";
            $values[] = (int) $search;
        } else {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $model_source = LISUN_AI_Writer_Settings::get_model_source_static();
            if ($model_source === 'tag') {
                $where = "p.post_type = %s AND p.post_status = %s
                    AND (p.post_title LIKE %s
                         OR p.ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN
                             (SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'post_tag' AND term_id IN
                                 (SELECT term_id FROM {$wpdb->terms} WHERE name LIKE %s))))";
                $values[] = $like;
                $values[] = $like;
            } else {
                $where = "p.post_type = %s AND p.post_status = %s
                    AND (p.post_title LIKE %s
                         OR p.ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'product-no' AND meta_value LIKE %s))";
                $values[] = $like;
                $values[] = $like;
            }
        }

        // category 模式：限制在产品分类内
        if ($is_cat) {
            $cat_id = LISUN_AI_Writer_Product_Fetcher::get_category_id();
            if ($cat_id) {
                $where .= " AND p.ID IN (SELECT tr.object_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'category' AND tt.term_id = %d)";
                $values[] = $cat_id;
            }
        }

        if (!empty($exclude_ids)) {
            $placeholders = implode(',', array_fill(0, count($exclude_ids), '%d'));
            $where .= " AND p.ID NOT IN ({$placeholders})";
            $values = array_merge($values, $exclude_ids);
        }

        $sql = "SELECT p.ID, p.post_title FROM {$wpdb->posts} p WHERE {$where} ORDER BY p.post_title ASC LIMIT %d";
        $values[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare($sql, $values), ARRAY_A);

        if (empty($rows)) {
            wp_send_json_success(array('products' => array()));
        }

        $ids = wp_list_pluck($rows, 'ID');
        $ids_placeholder = implode(',', array_fill(0, count($ids), '%d'));
        $model_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE post_id IN ({$ids_placeholder}) AND meta_key = %s",
                array_merge($ids, array('product-no'))
            ),
            ARRAY_A
        );
        $models = array();
        foreach ($model_rows as $mr) {
            $models[(int) $mr['post_id']] = $mr['meta_value'];
        }

        $products = array();
        foreach ($rows as $row) {
            $pid = (int) $row['ID'];
            $products[] = array(
                'id'    => $pid,
                'title' => $row['post_title'],
                'model' => $models[$pid] ?? '',
            );
        }

        wp_send_json_success(array('products' => $products));
    }

    // ==================== 日志 ====================

    public function ajax_get_logs() {
        $this->require_manage();
        $this->require_tables();
        $filters = array();
        if (!empty($_POST['level'])) $filters['level'] = sanitize_text_field($_POST['level']);
        $page = max(1, (int) ($_POST['page'] ?? 1));
        $data = LISUN_AI_Writer_Logger::get_logs($filters, $page, 50);
        wp_send_json_success($data);
    }

    public function ajax_log_stats() {
        $this->require_manage();
        $this->require_tables();
        wp_send_json_success(LISUN_AI_Writer_Logger::get_stats());
    }

    public function ajax_clear_debug_logs() {
        $this->require_manage();
        $this->require_tables();
        $count = LISUN_AI_Writer_Logger::cleanup(0);
        LISUN_AI_Writer_Logger::info("Debug logs cleared: {$count} entries");
        wp_send_json_success(array('count' => $count));
    }

    // ==================== 分组已生成文章列表 ====================

    public function ajax_get_group_articles() {
        $this->require_manage();
        $this->require_tables();

        $gid = (int) ($_POST['group_id'] ?? 0);
        if (!$gid) wp_send_json_error(array('message' => 'Missing group_id'));

        $product_ids = LISUN_AI_Writer_Product_Group::get_product_ids($gid);
        if (empty($product_ids)) {
            wp_send_json_success(array('articles' => array()));
        }

        global $wpdb;
        $ids_placeholder = implode(',', array_fill(0, count($product_ids), '%d'));
        $meta_query_args = array_merge(array(lisun_ai_writer_get_post_type()), $product_ids);

        $articles = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_status, pm2.meta_value as language
                 FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_lisun_product_id'
                 LEFT JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_lisun_language'
                 WHERE p.post_type = %s
                   AND p.post_status <> 'trash'
                   AND pm.meta_value IN ({$ids_placeholder})
                 ORDER BY p.post_date DESC
                 LIMIT 50",
                $meta_query_args
            ),
            ARRAY_A
        );

        $result = array();
        foreach ($articles ?: array() as $a) {
            $result[] = array(
                'id'        => (int) $a['ID'],
                'title'     => $a['post_title'],
                'status'    => $a['post_status'],
                'language'  => $a['language'] ?? 'zh',
                'edit_url'  => get_edit_post_link($a['ID']),
                'view_url'  => get_permalink($a['ID']),
            );
        }

        wp_send_json_success(array('articles' => $result));
    }

    // ==================== 外站链接（产品级） ====================

    public function ajax_save_external_link() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        $url = esc_url_raw(wp_unslash($_POST['external_link'] ?? ''));
        if ($url) {
            update_post_meta($pid, '_lisun_external_link', $url);
        } else {
            delete_post_meta($pid, '_lisun_external_link');
        }
        wp_send_json_success(array('external_link' => $url));
    }

    public function ajax_get_external_link() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        $url = get_post_meta($pid, '_lisun_external_link', true) ?: '';
        wp_send_json_success(array('external_link' => $url));
    }

    // ==================== 备用视频（产品级） ====================

    public function ajax_save_fallback_video() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        $vid = $this->post_text('fallback_video', '');
        if ($vid) {
            update_post_meta($pid, '_lisun_fallback_video', $vid);
        } else {
            delete_post_meta($pid, '_lisun_fallback_video');
        }
        wp_send_json_success(array('fallback_video' => $vid));
    }

    public function ajax_get_fallback_video() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        $vid = get_post_meta($pid, '_lisun_fallback_video', true) ?: '';
        wp_send_json_success(array('fallback_video' => $vid));
    }

    public function ajax_save_product_youtube_playlist() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        $playlist = trim(sanitize_text_field(wp_unslash((string) ($_POST['youtube_playlist'] ?? ''))));
        if (strlen($playlist) > 500) wp_send_json_error(array('message' => __('播放列表地址过长。', 'lisun-ai-writer')), 400);
        if ($playlist !== '' && !preg_match('/^[A-Za-z0-9_-]{10,200}$/', $playlist) && !filter_var($playlist, FILTER_VALIDATE_URL)) {
            wp_send_json_error(array('message' => __('请输入有效的 YouTube 播放列表 URL 或 ID。', 'lisun-ai-writer')), 400);
        }
        if ($playlist !== '') update_post_meta($pid, '_lisun_ai_youtube_playlist', $playlist);
        else delete_post_meta($pid, '_lisun_ai_youtube_playlist');
        wp_send_json_success(array('youtube_playlist' => $playlist));
    }

    public function ajax_get_product_youtube_playlist() {
        $this->require_generate();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $this->require_product_access($pid);
        wp_send_json_success(array('youtube_playlist' => (string) get_post_meta($pid, '_lisun_ai_youtube_playlist', true)));
    }

    // ==================== 分组导入/导出 ====================

    public function ajax_export_group() {
        $this->require_manage();
        $this->require_tables();

        $gid = (int) ($_POST['group_id'] ?? 0);
        $group = LISUN_AI_Writer_Product_Group::get($gid);
        if (!$group) wp_send_json_error(array('message' => __('分组不存在。', 'lisun-ai-writer')));

        $product_ids = LISUN_AI_Writer_Product_Group::get_product_ids($gid);
        $products = array();
        $pt = LISUN_AI_Writer_Product_Fetcher::get_product_post_type();
        foreach ($product_ids as $pid) {
            $p = get_post($pid);
            if ($p && $pt === $p->post_type) {
                $products[] = array('id' => $pid, 'title' => $p->post_title);
            }
        }

        $export = array(
            'generator'    => 'LISUN AI Writer v' . LISUN_AI_WRITER_VERSION,
            'date_created' => current_time('Y-m-d H:i'),
            'group'        => array(
                'name'           => $group->name,
                'slug'           => $group->slug,
                'description'    => $group->description,
                'keywords'       => $group->keywords,
                'cron_enabled'   => (int) $group->cron_enabled,
                'cron_interval'  => $group->cron_interval,
                'cron_max_posts' => (int) $group->cron_max_posts,
                'ai_provider'    => $group->ai_provider ?? '',
                'ai_model'       => $group->ai_model ?? '',
                'ai_temperature' => $group->ai_temperature,
                'ai_top_p'       => $group->ai_top_p,
                'youtube_playlist' => $group->youtube_playlist ?? '',
                'image_source_mode' => $group->image_source_mode ?? 'product',
                'image_folder_fallback' => isset($group->image_folder_fallback) ? (int) $group->image_folder_fallback : 1,
            ),
            'products' => $products,
        );

        wp_send_json_success($export);
    }

    public function ajax_import_group() {
        $this->require_manage();
        $this->require_tables();

        $json = isset($_POST['json']) && is_string($_POST['json']) ? wp_unslash($_POST['json']) : '';
        if ($json === '') wp_send_json_error(array('message' => __('请提供 JSON 数据。', 'lisun-ai-writer')));

        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || empty($data['group']) || !is_array($data['group'])) {
            wp_send_json_error(array('message' => __('JSON 格式无效。', 'lisun-ai-writer')));
        }

        $group_data = $data['group'];
        $products = isset($data['products']) && is_array($data['products']) ? $data['products'] : array();
        $name = isset($group_data['name']) && is_scalar($group_data['name']) ? sanitize_text_field($group_data['name']) : '';
        if ($name === '') wp_send_json_error(array('message' => __('分组名称无效。', 'lisun-ai-writer')));

        $update_data = array(
            'cron_enabled'   => empty($group_data['cron_enabled']) ? 0 : 1,
            'cron_interval'  => 'daily',
            'cron_max_posts' => max(0, (int) ($group_data['cron_max_posts'] ?? 0)),
        );
        if (!empty($group_data['cron_interval'])) {
            $interval = sanitize_text_field($group_data['cron_interval']);
            if (!array_key_exists($interval, LISUN_AI_Writer_Settings::get_cron_intervals())) {
                wp_send_json_error(array('message' => __('JSON 中的调度间隔无效。', 'lisun-ai-writer')), 400);
            }
            $update_data['cron_interval'] = $interval;
        }

        $provider = !empty($group_data['ai_provider']) ? sanitize_key($group_data['ai_provider']) : '';
        $model = !empty($group_data['ai_model']) ? sanitize_text_field($group_data['ai_model']) : '';
        if ($provider !== '' || $model !== '') {
            $pm = LISUN_AI_Writer_Job_Service::resolve_provider_model(array('ai_provider' => $provider, 'ai_model' => $model));
            if (is_wp_error($pm)) wp_send_json_error(array('message' => $pm->get_error_message()), 400);
            $update_data['ai_provider'] = $pm['provider'];
            $update_data['ai_model'] = $pm['model'];
        }

        foreach (array('ai_temperature' => 2, 'ai_top_p' => 1) as $field => $max) {
            if (isset($group_data[$field]) && $group_data[$field] !== null && $group_data[$field] !== '') {
                $value = (float) $group_data[$field];
                if ($value < 0 || $value > $max) wp_send_json_error(array('message' => __('JSON 中的 AI 参数超出允许范围。', 'lisun-ai-writer')), 400);
                $update_data[$field] = $value;
            }
        }

        if (isset($group_data['youtube_playlist']) && is_scalar($group_data['youtube_playlist'])) {
            $playlist = trim(sanitize_text_field((string) $group_data['youtube_playlist']));
            if (strlen($playlist) > 500) {
                wp_send_json_error(array('message' => __('JSON 中的 YouTube playlist URL 或 ID 过长。', 'lisun-ai-writer')), 400);
            }
            $update_data['youtube_playlist'] = $playlist;
        }
        if (isset($group_data['image_source_mode'])) {
            $mode = sanitize_key((string) $group_data['image_source_mode']);
            if (!in_array($mode, array('product', 'wpmf_model'), true)) {
                wp_send_json_error(array('message' => __('JSON 中的图片取图方式无效。', 'lisun-ai-writer')), 400);
            }
            $update_data['image_source_mode'] = $mode;
        }
        if (array_key_exists('image_folder_fallback', $group_data)) {
            $update_data['image_folder_fallback'] = empty($group_data['image_folder_fallback']) ? 0 : 1;
        }

        // 创建分组
        $gid = LISUN_AI_Writer_Product_Group::create(array(
            'name'        => $name,
            'slug'        => !empty($group_data['slug']) ? sanitize_title($group_data['slug']) : '',
            'description' => isset($group_data['description']) && is_scalar($group_data['description']) ? sanitize_textarea_field($group_data['description']) : '',
            'keywords'    => isset($group_data['keywords']) && is_scalar($group_data['keywords']) ? sanitize_textarea_field($group_data['keywords']) : '',
        ));

        if (!$gid) {
            wp_send_json_error(array('message' => __('创建分组失败。', 'lisun-ai-writer')));
        }

        LISUN_AI_Writer_Product_Group::update($gid, $update_data);

        // 添加产品
        $added = 0;
        $pt = LISUN_AI_Writer_Product_Fetcher::get_product_post_type();
        foreach ($products as $prod) {
            $pid = (int) ($prod['id'] ?? 0);
            if ($pid && get_post($pid) && $pt === get_post_type($pid)) {
                if (LISUN_AI_Writer_Product_Group::add_product($gid, $pid)) {
                    $added++;
                }
            }
        }

        wp_send_json_success(array(
            'group_id' => $gid,
            'products_added' => $added,
            'total_products' => count($products),
            'message' => sprintf(__('已导入分组 "%s"，添加 %d 个产品。', 'lisun-ai-writer'),
                $name, $added),
        ));
    }

    // ==================== 任务队列 ====================

    public function ajax_get_jobs() {
        $this->require_manage();
        $this->require_tables();
        $result = LISUN_AI_Writer_Job_Repository::query(array(
            'page'     => max(1, (int) ($_POST['page'] ?? 1)),
            'per_page' => 20,
            'status'   => $this->post_text('status', ''),
            'search'   => $this->post_text('search', ''),
        ));
        $jobs = $result['jobs'];
        $out = array();
        foreach ((array) $jobs as $job) {
            $product_title = isset($job->product_title) && $job->product_title !== ''
                ? $job->product_title : get_the_title((int) $job->product_id);
            $out[] = array(
                'id'              => (int) $job->id,
                'product_id'      => (int) $job->product_id,
                'product_title'   => $product_title,
                'group_id'        => (int) $job->group_id,
                'language'        => $job->language,
                'status'          => $job->status,
                'attempt'         => (int) $job->attempt,
                'max_attempts'    => (int) $job->max_attempts,
                'provider'        => $job->provider,
                'model'           => $job->model,
                'post_id'         => (int) $job->post_id,
                'edit_url'        => $job->post_id ? get_edit_post_link((int) $job->post_id, 'raw') : '',
                'last_error_code' => $job->last_error_code,
                'last_error'      => $job->last_error_message,
                'available_at'    => $job->available_at_utc,
                'created_at'      => $job->created_at_utc,
                'can_retry'       => $job->status === 'failed',
                'can_cancel'      => in_array($job->status, array('queued', 'retry_wait', 'failed'), true),
            );
        }
        wp_send_json_success(array(
            'jobs' => $out, 'counts' => LISUN_AI_Writer_Job_Repository::status_counts(),
            'total' => $result['total'], 'pages' => $result['pages'], 'page' => $result['page'],
        ));
    }

    public function ajax_restart_group_cycle() {
        $this->require_manage();
        $this->require_tables();
        $gid = (int) ($_POST['group_id'] ?? 0);
        $result = LISUN_AI_Writer_Job_Service::restart_group_cycle($gid, get_current_user_id());
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            $cycle_no = is_array($data) ? (int) ($data['cycle_no'] ?? 0) : 0;
            wp_send_json_error(array('message' => $result->get_error_message(), 'code' => $result->get_error_code(), 'cycle_no' => $cycle_no), 400);
        }
        wp_send_json_success($result);
    }

    public function ajax_run_group_now() {
        $this->require_manage();
        $this->require_tables();
        $gid = (int) ($_POST['group_id'] ?? 0);
        $result = LISUN_AI_Writer_Job_Service::run_group_once($gid, get_current_user_id());
        if (is_wp_error($result)) {
            if ($result->get_error_code() === 'group_job_active') {
                $data = $result->get_error_data();
                wp_send_json_success(array('message' => $result->get_error_message(), 'existing' => true, 'jobs' => is_array($data) ? ($data['jobs'] ?? array()) : array()));
            }
            wp_send_json_error(array('message' => $result->get_error_message(), 'code' => $result->get_error_code()), 400);
        }
        wp_send_json_success($result);
    }

    public function ajax_retry_job() {
        $this->require_manage();
        $this->require_tables();
        $job_id = (int) ($_POST['job_id'] ?? 0);
        $result = LISUN_AI_Writer_Job_Service::retry_job($job_id);
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()), 400);
        }
        wp_send_json_success(array('message' => __('任务已重新入队。', 'lisun-ai-writer'), 'job_id' => $job_id));
    }

    public function ajax_cancel_job() {
        $this->require_manage();
        $this->require_tables();
        $job_id = (int) ($_POST['job_id'] ?? 0);
        if (!LISUN_AI_Writer_Job_Service::cancel_job($job_id)) {
            wp_send_json_error(array('message' => __('当前状态不能取消该任务。', 'lisun-ai-writer')), 400);
        }
        wp_send_json_success(array('message' => __('任务已取消。', 'lisun-ai-writer'), 'job_id' => $job_id));
    }

    public function ajax_job_status() {
        $this->require_generate();
        $this->require_tables();
        $job = LISUN_AI_Writer_Job_Repository::get((int) ($_POST['job_id'] ?? 0));
        if (!$job) wp_send_json_error(array('message' => __('任务不存在。', 'lisun-ai-writer')), 404);
        wp_send_json_success(array(
            'job_id'    => (int) $job->id,
            'status'    => $job->status,
            'post_id'   => (int) $job->post_id,
            'edit_url'  => $job->post_id ? get_edit_post_link((int) $job->post_id, 'raw') : '',
            'view_url'  => $job->post_id ? get_permalink((int) $job->post_id) : '',
            'last_error' => in_array($job->status, array('failed', 'retry_wait'), true) ? $job->last_error_message : '',
        ));
    }
}
