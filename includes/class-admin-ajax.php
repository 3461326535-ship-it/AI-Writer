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
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();

        $pid = (int) ($_POST['product_id'] ?? 0);
        $lang   = sanitize_text_field($_POST['language'] ?? '');
        $status = sanitize_text_field($_POST['status'] ?? '');

        if (!$pid) wp_send_json_error(array('message' => __('请指定产品。', 'lisun-ai-writer')));

        // 并发锁：防止快速点击重复发起 API 调用
        $lock_key = 'lisun_generating_' . $pid;
        if (get_transient($lock_key)) {
            wp_send_json_error(array('message' => __('该产品正在生成中，请稍候再试。', 'lisun-ai-writer')));
        }
        set_transient($lock_key, 1, 180); // 3 分钟 TTL，覆盖 API 超时

        $result = $this->generator->generate($pid, $lang, $status, 'manual');

        // 生成完成（无论成败）释放锁
        delete_transient($lock_key);

        if (is_wp_error($result)) wp_send_json_error(array('message' => $result->get_error_message()));
        wp_send_json_success($result);
    }

    // ==================== 测试 API ====================

    public function ajax_test_api() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error();

        $provider = sanitize_text_field($_POST['provider'] ?? 'deepseek');
        $api_key  = sanitize_text_field($_POST['api_key'] ?? '');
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
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error();
        $scheduler = new LISUN_AI_Writer_Group_Scheduler();
        $cron = new LISUN_AI_Writer_Cron($this->generator, $scheduler);
        $result = $cron->trigger_now();
        if (is_null($result)) wp_send_json_success(array('completed' => true, 'message' => __('无待处理产品。', 'lisun-ai-writer')));
        if (is_wp_error($result)) wp_send_json_error(array('message' => $result->get_error_message()));
        wp_send_json_success(array_merge($result, array('completed' => false)));
    }

    // ==================== 分组管理 ====================

    public function ajax_create_group() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();
        $id = LISUN_AI_Writer_Product_Group::create(array('name' => sanitize_text_field($_POST['name'] ?? '')));
        if (!$id) wp_send_json_error(array('message' => __('创建失败，请检查数据库表是否存在。', 'lisun-ai-writer')));
        wp_send_json_success(array('group_id' => $id));
    }

    public function ajax_delete_group() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();
        LISUN_AI_Writer_Product_Group::delete((int) ($_POST['group_id'] ?? 0));
        wp_send_json_success();
    }

    public function ajax_add_to_group() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();
        $gid = (int) ($_POST['group_id'] ?? 0);
        $pids = array_map('intval', (array) ($_POST['product_ids'] ?? array()));
        $count = LISUN_AI_Writer_Product_Group::add_products($gid, $pids);
        wp_send_json_success(array('count' => $count));
    }

    public function ajax_remove_from_group() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();
        LISUN_AI_Writer_Product_Group::remove_product(
            (int) ($_POST['group_id'] ?? 0),
            (int) ($_POST['product_id'] ?? 0)
        );
        wp_send_json_success();
    }

    public function ajax_get_group_products() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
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
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();
        $gid = (int) ($_POST['group_id'] ?? 0);
        $kw  = sanitize_textarea_field($_POST['keywords'] ?? '');
        $ok  = LISUN_AI_Writer_Product_Group::update($gid, array('keywords' => $kw));
        if (!$ok) wp_send_json_error(array('message' => __('保存失败，请检查数据库表。', 'lisun-ai-writer')));
        wp_send_json_success();
    }

    public function ajax_save_group_schedule() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();

        $gid     = (int) ($_POST['group_id'] ?? 0);
        $enabled = (int) ($_POST['cron_enabled'] ?? 0);
        $interval = sanitize_text_field($_POST['cron_interval'] ?? 'daily');

        $valid_intervals = array_keys(LISUN_AI_Writer_Settings::get_cron_intervals());
        if (!in_array($interval, $valid_intervals, true)) {
            $interval = 'daily';
        }

        $max_posts = (int) ($_POST['cron_max_posts'] ?? 0);

        $ai_temp  = $_POST['ai_temperature'] ?? null;
        $ai_topp  = $_POST['ai_top_p'] ?? null;
        $ai_maxtk = $_POST['ai_max_tokens'] ?? null;
        $ai_prov  = sanitize_text_field($_POST['ai_provider'] ?? '');
        $ai_model = sanitize_text_field($_POST['ai_model'] ?? '');

        $ok = LISUN_AI_Writer_Product_Group::update($gid, array(
            'cron_enabled'   => $enabled,
            'cron_interval'  => $interval,
            'cron_max_posts' => $max_posts,
            'ai_temperature' => ($ai_temp === '' || $ai_temp === null) ? null : round((float) $ai_temp, 2),
            'ai_top_p'        => ($ai_topp === '' || $ai_topp === null) ? null : round((float) $ai_topp, 2),
            'ai_max_tokens'   => ($ai_maxtk === '' || $ai_maxtk === null) ? null : (int) $ai_maxtk,
            'ai_provider'     => $ai_prov,
            'ai_model'        => $ai_model,
        ));

        if (!$ok) {
            wp_send_json_error(array('message' => __('保存失败，请检查数据库表。', 'lisun-ai-writer')));
        }

        wp_send_json_success(array('msg' => $enabled ? __('调度已启用', 'lisun-ai-writer') : __('调度已暂停', 'lisun-ai-writer')));
    }

    public function ajax_save_product_keywords() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $kw  = sanitize_textarea_field($_POST['keywords'] ?? '');
        if (!$pid) wp_send_json_error();
        update_post_meta($pid, '_lisun_ai_keywords', $kw);
        wp_send_json_success();
    }

    public function ajax_get_product_keywords() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $pid = (int) ($_POST['product_id'] ?? 0);
        if (!$pid) wp_send_json_error();
        $kw = get_post_meta($pid, '_lisun_ai_keywords', true) ?: '';
        wp_send_json_success(array('keywords' => $kw));
    }

    public function ajax_search_products() {
        if (!current_user_can('edit_posts')) wp_send_json_error();

        $search = sanitize_text_field($_POST['search'] ?? '');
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
                $where .= " AND p.ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d)";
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
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();
        $filters = array();
        if (!empty($_POST['level'])) $filters['level'] = sanitize_text_field($_POST['level']);
        $page = max(1, (int) ($_POST['page'] ?? 1));
        $data = LISUN_AI_Writer_Logger::get_logs($filters, $page, 50);
        wp_send_json_success($data);
    }

    public function ajax_log_stats() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();
        wp_send_json_success(LISUN_AI_Writer_Logger::get_stats());
    }

    public function ajax_clear_debug_logs() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error();
        $this->require_tables();
        $count = LISUN_AI_Writer_Logger::cleanup(0);
        LISUN_AI_Writer_Logger::info("Debug logs cleared: {$count} entries");
        wp_send_json_success(array('count' => $count));
    }

    // ==================== 分组已生成文章列表 ====================

    public function ajax_get_group_articles() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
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
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $url = esc_url_raw($_POST['external_link'] ?? '');
        if (!$pid) wp_send_json_error(array('message' => __('Missing product_id', 'lisun-ai-writer')));
        if ($url) {
            update_post_meta($pid, '_lisun_external_link', $url);
        } else {
            delete_post_meta($pid, '_lisun_external_link');
        }
        wp_send_json_success(array('external_link' => $url));
    }

    public function ajax_get_external_link() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $pid = (int) ($_POST['product_id'] ?? 0);
        if (!$pid) wp_send_json_error(array('message' => __('Missing product_id', 'lisun-ai-writer')));
        $url = get_post_meta($pid, '_lisun_external_link', true) ?: '';
        wp_send_json_success(array('external_link' => $url));
    }

    // ==================== 备用视频（产品级） ====================

    public function ajax_save_fallback_video() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $pid = (int) ($_POST['product_id'] ?? 0);
        $vid = sanitize_text_field($_POST['fallback_video'] ?? '');
        if (!$pid) wp_send_json_error(array('message' => __('Missing product_id', 'lisun-ai-writer')));
        if ($vid) {
            update_post_meta($pid, '_lisun_fallback_video', $vid);
        } else {
            delete_post_meta($pid, '_lisun_fallback_video');
        }
        wp_send_json_success(array('fallback_video' => $vid));
    }

    public function ajax_get_fallback_video() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $pid = (int) ($_POST['product_id'] ?? 0);
        if (!$pid) wp_send_json_error(array('message' => __('Missing product_id', 'lisun-ai-writer')));
        $vid = get_post_meta($pid, '_lisun_fallback_video', true) ?: '';
        wp_send_json_success(array('fallback_video' => $vid));
    }

    // ==================== 分组导入/导出 ====================

    public function ajax_export_group() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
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
                'ai_max_tokens'  => $group->ai_max_tokens,
            ),
            'products' => $products,
        );

        wp_send_json_success($export);
    }

    public function ajax_import_group() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        if (!current_user_can('edit_posts')) wp_send_json_error();
        $this->require_tables();

        $json = $_POST['json'] ?? '';
        if (empty($json)) wp_send_json_error(array('message' => __('请提供 JSON 数据。', 'lisun-ai-writer')));

        $data = json_decode(stripslashes($json), true);
        if (json_last_error() !== JSON_ERROR_NONE || empty($data['group'])) {
            wp_send_json_error(array('message' => __('JSON 格式无效。', 'lisun-ai-writer')));
        }

        $group_data = $data['group'];
        $products = $data['products'] ?? array();

        // 创建分组
        $gid = LISUN_AI_Writer_Product_Group::create(array(
            'name'        => sanitize_text_field($group_data['name']),
            'slug'        => !empty($group_data['slug']) ? sanitize_title($group_data['slug']) : '',
            'description' => sanitize_textarea_field($group_data['description'] ?? ''),
            'keywords'    => sanitize_textarea_field($group_data['keywords'] ?? ''),
        ));

        if (!$gid) {
            wp_send_json_error(array('message' => __('创建分组失败。', 'lisun-ai-writer')));
        }

        // 恢复分组配置
        $update_data = array();
        if (!empty($group_data['cron_enabled'])) $update_data['cron_enabled'] = (int) $group_data['cron_enabled'];
        if (!empty($group_data['cron_interval'])) $update_data['cron_interval'] = sanitize_text_field($group_data['cron_interval']);
        if (!empty($group_data['cron_max_posts'])) $update_data['cron_max_posts'] = (int) $group_data['cron_max_posts'];
        if (!empty($group_data['ai_provider'])) $update_data['ai_provider'] = sanitize_text_field($group_data['ai_provider']);
        if (!empty($group_data['ai_model'])) $update_data['ai_model'] = sanitize_text_field($group_data['ai_model']);
        if (isset($group_data['ai_temperature']) && $group_data['ai_temperature'] !== null) $update_data['ai_temperature'] = (float) $group_data['ai_temperature'];
        if (isset($group_data['ai_top_p']) && $group_data['ai_top_p'] !== null) $update_data['ai_top_p'] = (float) $group_data['ai_top_p'];
        if (isset($group_data['ai_max_tokens']) && $group_data['ai_max_tokens'] !== null) $update_data['ai_max_tokens'] = (int) $group_data['ai_max_tokens'];

        if (!empty($update_data)) {
            LISUN_AI_Writer_Product_Group::update($gid, $update_data);
        }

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
                $group_data['name'], $added),
        ));
    }
}
