<?php
/**
 * 文章类型扩展
 *
 * 为 post / news 文章类型注册 AI 相关的 meta 字段，
 * 提供创建 AI 生成文章的便捷方法（适配 ACF 字段结构）。
 *
 * v2.3.0: 新增 post 类型支持（默认），保留 news 兼容。
 *   - post: 内容存入 post_content，封面用 _thumbnail_id，分类用 category
 *   - news: 内容存入 ACF news-text，封面用 ACF news-image，分类用 new
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Post_Type {

    /**
     * ACF 字段 key 映射（news 类型专用）
     * 根据 LISUN 站点的实际 ACF 字段定义
     */
    const ACF_NEWS_IMAGE = 'news-image';       // 封面图片（必填）
    const ACF_NEWS_TEXT  = 'news-text';        // 文章内容 WYSIWYG（必填）
    const ACF_RELATED_NEWS = 'related-news';   // 产品关联新闻（在 products 上）

    /**
     * 构造函数
     */
    public function __construct() {
        add_action('init', array($this, 'register_meta_fields'));
        // 动态注册管理列表列（同时支持 post 和 news）
        add_action('init', array($this, 'register_admin_columns'));
    }

    /**
     * 获取当前生效的文章类型
     */
    private static function get_active_post_type() {
        return LISUN_AI_Writer_Settings::get_active_post_type();
    }

    /**
     * 是否是 news 类型
     */
    private static function is_news_type() {
        return self::get_active_post_type() === 'news';
    }

    /**
     * 注册管理列表列
     */
    public function register_admin_columns() {
        $pt = self::get_active_post_type();
        add_filter("manage_{$pt}_posts_columns", array($this, 'add_admin_columns'));
        add_action("manage_{$pt}_posts_custom_column", array($this, 'render_admin_columns'), 10, 2);
    }

    /**
     * 注册 meta 字段（用于追踪 AI 生成信息）
     *
     * 同时为 post 和 news 两种类型注册，确保切换类型后旧文章的 meta 仍可通过 REST API 访问。
     */
    public function register_meta_fields() {
        $meta_fields = array(
            '_lisun_product_id'   => array(
                'type'        => 'integer',
                'description' => '关联的产品 ID',
                'default'     => 0,
            ),
            '_lisun_language'     => array(
                'type'        => 'string',
                'description' => '文章语言 (zh/en)',
                'default'     => 'zh',
            ),
            '_lisun_generated_at' => array(
                'type'        => 'string',
                'description' => 'AI 生成时间',
                'default'     => '',
            ),
            '_lisun_api_usage'    => array(
                'type'        => 'string',
                'description' => 'API 用量信息 (JSON)',
                'default'     => '',
            ),
            '_lisun_generated_by' => array(
                'type'        => 'string',
                'description' => '生成方式 (manual/cron)',
                'default'     => 'manual',
            ),
        );

        // 同时为 post 和 news 注册 meta，避免切换类型后旧数据不可访问
        foreach (array('post', 'news') as $post_type) {
            foreach ($meta_fields as $meta_key => $args) {
                register_post_meta($post_type, $meta_key, array(
                    'show_in_rest'  => true,
                    'single'        => true,
                    'type'          => $args['type'],
                    'description'   => $args['description'],
                    'default'       => $args['default'],
                    'auth_callback' => function () {
                        return current_user_can('edit_posts');
                    },
                ));
            }
        }
    }

    /**
     * 添加管理列表列
     */
    public function add_admin_columns($columns) {
        $new_columns = array();
        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            if ('title' === $key) {
                $new_columns['ai_product']  = __('关联产品', 'lisun-ai-writer');
                $new_columns['ai_language'] = __('AI语言', 'lisun-ai-writer');
                $new_columns['ai_source']   = __('来源', 'lisun-ai-writer');
            }
        }
        return $new_columns;
    }

    /**
     * 渲染管理列表列
     */
    public function render_admin_columns($column, $post_id) {
        $product_id = get_post_meta($post_id, '_lisun_product_id', true);

        switch ($column) {
            case 'ai_product':
                if ($product_id) {
                    $product_title = get_the_title($product_id);
                    $edit_link = get_edit_post_link($product_id);
                    if ($edit_link) {
                        printf(
                            '<a href="%s" target="_blank" title="%s">%s</a>',
                            esc_url($edit_link),
                            esc_attr__('编辑产品', 'lisun-ai-writer'),
                            esc_html($product_title ?: '#' . $product_id)
                        );
                    } else {
                        echo esc_html($product_title ?: '#' . $product_id);
                    }
                } else {
                    echo '<span style="color:#999">—</span>';
                }
                break;

            case 'ai_language':
                $lang = get_post_meta($post_id, '_lisun_language', true);
                if ($lang) {
                    $labels = array(
                        'zh' => '🇨🇳 ' . __('中文', 'lisun-ai-writer'),
                        'en' => '🇺🇸 ' . __('英文', 'lisun-ai-writer'),
                    );
                    echo esc_html($labels[$lang] ?? $lang);
                } else {
                    echo '<span style="color:#999">—</span>';
                }
                break;

            case 'ai_source':
                $generated_by = get_post_meta($post_id, '_lisun_generated_by', true);
                if ($generated_by === 'cron') {
                    echo '<span class="dashicons dashicons-clock" style="color:#2271b1" title="' . esc_attr__('定时自动生成', 'lisun-ai-writer') . '"></span> ';
                    echo esc_html__('自动', 'lisun-ai-writer');
                } elseif ($generated_by === 'manual') {
                    echo '<span class="dashicons dashicons-admin-users" style="color:#2271b1" title="' . esc_attr__('手动生成', 'lisun-ai-writer') . '"></span> ';
                    echo esc_html__('手动', 'lisun-ai-writer');
                } else {
                    echo '<span style="color:#999">—</span>';
                }
                break;
        }
    }

    /**
     * 创建 AI 生成的文章
     *
     * 支持 post 和 news 两种文章类型：
     * - post: 内容存入 post_content，封面用 _thumbnail_id，分类用 category
     * - news: 内容存入 ACF news-text，封面用 ACF news-image，分类用 new
     *
     * @param string $title       文章标题
     * @param string $content     文章正文（HTML）
     * @param int    $product_id  关联产品 ID
     * @param string $language    语言 (zh/en)
     * @param string $status      发布状态 (draft/publish)
     * @param string $generated_by 生成方式 (manual/cron)
     * @param array  $api_usage   API 用量数据
     * @param int    $category_id 分类 term_id（可选；post 用 category，news 用 new）
     * @param int    $cover_image_id 封面图片 attachment ID（可选，默认用产品图）
     * @param string $focus_keyword 内链关键词
     * @return int|WP_Error       文章 ID 或错误
     */
    public static function create_article(
        $title,
        $content,
        $product_id,
        $language,
        $status = 'draft',
        $generated_by = 'manual',
        $api_usage = array(),
        $category_id = null,
        $cover_image_id = null,
        $focus_keyword = '',
        $job_id = 0,
        $group_id = 0,
        $cycle_no = 0,
        $author_id = null,
        $extra_meta = array(),
        $lease_owner = ''
    ) {
        $post_type = self::get_active_post_type();
        $is_news   = self::is_news_type();
        $job_id = (int) $job_id;
        $lease_owner = is_string($lease_owner) ? $lease_owner : '';

        // Generated content always enters as a draft. Publishing is a separate
        // capability-checked editorial action in WordPress.
        $status = 'draft';

        if ($is_news && !function_exists('update_field')) {
            return new WP_Error('acf_missing', __('news 类型需要 ACF 的 update_field() 才能安全写入正文。', 'lisun-ai-writer'));
        }

        // Fenced write: job-based generation must present the live lease token.
        // The same DB lock is taken by claim_next(), so a new owner cannot be
        // assigned while this worker validates and creates the draft.
        if ($job_id) {
            if ($lease_owner === '') {
                return new WP_Error('lease_lost', __('任务租约已失效，未写入文章。', 'lisun-ai-writer'));
            }
            if (!LISUN_AI_Writer_Admission_Lock::acquire(10)) {
                return new WP_Error('admission_busy', __('其他任务正在写入，请稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
            }
            if (!LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)) {
                LISUN_AI_Writer_Admission_Lock::release();
                return new WP_Error('lease_lost', __('任务租约已失效，未写入文章。', 'lisun-ai-writer'));
            }
            $checkpoint_post = self::find_by_job_id($job_id);
            if ($checkpoint_post) {
                LISUN_AI_Writer_Admission_Lock::release();
                return new WP_Error(
                    'article_checkpoint_exists',
                    __('任务已有保存的草稿，不能再次创建或覆盖。', 'lisun-ai-writer'),
                    array('post_id' => (int) $checkpoint_post)
                );
            }
        }

        try {
        // 0. news 类型：临时移除网站自带的 news 验证钩子，避免 ACF 字段写入前被误判为空
        if ($is_news) {
            remove_action('save_post', 'news_validate_required', 10);
        }

        // 1. 内链预处理：在创建文章前完成（避免 post 类型 INSERT 后再 UPDATE）
        // 根据内链模式选择链接来源：本站链接 或 外站产品映射链接
        $settings_obj = new LISUN_AI_Writer_Settings();
        $product_url = self::resolve_product_url($product_id);
        if (class_exists('LISUN_AI_Writer_RankMath_Aligner')) {
            $content = LISUN_AI_Writer_RankMath_Aligner::enhance_body($content, $focus_keyword, $language);
        }
        if ($focus_keyword && $product_url) {
            $content = self::add_internal_links($content, $focus_keyword, $product_url);
        }
        $content = self::add_generated_heading_classes($content);
        if (strpos($content, 'class="lisun-ai-article"') === false) {
            $content = '<div class="lisun-ai-article">' . $content . '</div>';
        }

        // 2. 先写草稿并立即带任务追踪 meta；重试时复用同一篇草稿，避免崩溃窗口重复建稿。
        $post_data = array(
            'post_type'    => $post_type,
            'post_title'   => wp_strip_all_tags($title),
            'post_status'  => $status,
            'post_author'  => $author_id !== null ? (int) $author_id : get_current_user_id(),
        );
        if (!$is_news) {
            $post_data['post_content'] = $content;
        }
        $tracking = array(
            '_lisun_product_id' => (int) $product_id,
            '_lisun_language' => $language,
            '_lisun_generated_at' => current_time('mysql'),
            '_lisun_generated_by' => $generated_by,
            '_lisun_review_status' => 'pending_review',
            '_lisun_target_keyword' => sanitize_text_field($focus_keyword),
        );
        if ($job_id) {
            $tracking['_lisun_job_id'] = (int) $job_id;
        }
        if ($group_id) {
            $tracking['_lisun_group_id'] = (int) $group_id;
        }
        if ($cycle_no) {
            $tracking['_lisun_cycle_no'] = (int) $cycle_no;
        }
        if (!empty($api_usage)) {
            $tracking['_lisun_api_usage'] = wp_slash(wp_json_encode($api_usage));
        }
        // Provisional fingerprints, corrected below from the actual stored fields.
        // If the request dies before correction, a mismatch on retry stops
        // automatic overwrite (safe failure rather than editing a human draft).
        $tracking['_lisun_generated_title_hash'] = hash('sha256', wp_strip_all_tags((string) $title));
        $tracking['_lisun_generated_content_hash'] = hash('sha256', (string) $content);
        if (is_array($extra_meta)) {
            foreach ($extra_meta as $meta_key => $meta_value) {
                $tracking[$meta_key] = $meta_value;
            }
        }

        if ($job_id && !LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)) {
            if ($is_news) {
                add_action('save_post', 'news_validate_required', 10, 3);
            }
            return new WP_Error('lease_lost', __('任务租约已失效，未写入文章。', 'lisun-ai-writer'));
        }
        $post_data['meta_input'] = $tracking;
        $post_id = wp_insert_post($post_data, true);

        if (is_wp_error($post_id)) {
            if ($is_news) {
                add_action('save_post', 'news_validate_required', 10, 3);
            }
            return $post_id;
        }
        if (!$post_id) {
            if ($is_news) {
                add_action('save_post', 'news_validate_required', 10, 3);
            }
            return new WP_Error('post_create_failed', __('写入文章草稿失败。', 'lisun-ai-writer'));
        }

        // 3. 设置分类（显式配置/默认分类；分类产品模式下绝不能把文章归入产品源分类）
        if ($is_news) {
            if (!$category_id) {
                $category_id = (int) $settings_obj->get('article_category_id', 0);
            }
            if (!$category_id) {
                // Prefer the site's technical editorial section over whichever
                // news term happens to come first in term-ID order.
                $category_id = self::preferred_news_term_id();
            }
            // news 分类 (taxonomy: new)
            if ($category_id) {
                wp_set_post_terms($post_id, array((int) $category_id), 'new');
            } else {
                $terms = get_terms(array('taxonomy' => 'new', 'hide_empty' => false, 'number' => 1));
                if (!empty($terms) && !is_wp_error($terms)) {
                    wp_set_post_terms($post_id, array($terms[0]->term_id), 'new');
                }
            }
        } else {
            $category_id = $category_id ? (int) $category_id : (int) $settings_obj->get('article_category_id', 0);
            $blocked = array();
            if (LISUN_AI_Writer_Settings::is_category_product_source_static()) {
                $source_cat_id = (int) LISUN_AI_Writer_Settings::get_product_source_category_id_static();
                if ($source_cat_id) {
                    $blocked[] = $source_cat_id;
                    $children = get_term_children($source_cat_id, 'category');
                    if (!is_wp_error($children)) {
                        $blocked = array_merge($blocked, array_map('intval', (array) $children));
                    }
                }
            }

            if ($category_id && in_array((int) $category_id, $blocked, true)) {
                $category_id = 0;
            }
            if (!$category_id) {
                $default_category = (int) get_option('default_category', 0);
                if ($default_category && !in_array($default_category, $blocked, true)) {
                    $category_id = $default_category;
                } else {
                    $terms = get_terms(array(
                        'taxonomy'   => 'category',
                        'hide_empty' => false,
                        'number'     => 1,
                        'exclude'    => $blocked,
                    ));
                    $category_id = (!empty($terms) && !is_wp_error($terms)) ? (int) $terms[0]->term_id : -1;
                }
            }

            if ($category_id > 0) {
                wp_set_post_categories($post_id, array((int) $category_id));
            } elseif ($category_id === -1) {
                // An explicit removal is required: wp_insert_post assigned the
                // default category, which in this mode is the product source.
                wp_set_post_terms($post_id, array(), 'category', false);
                LISUN_AI_Writer_Logger::warning(
                    '分类产品模式下没有可用文章分类，草稿已清空分类；请在设置中选择非产品源的文章分类。',
                    array('post_id' => $post_id)
                );
            }
        }

        // 4. 保存正文（news 类型：写入 ACF news-text，已含内链）
        if ($is_news && function_exists('update_field')) {
            update_field(self::ACF_NEWS_TEXT, $content, $post_id);
        } elseif (!$is_news) {
            // Themes such as the LISUN demo theme render standard posts from
            // their own ACF fields. Fill those fields when present, while
            // keeping core post_content as the portable fallback.
            self::update_theme_acf_field('articles-text', $content, $post_id);
        }

        // 5. 封面图
        // Null means "use the product's original image" (legacy/manual path).
        // Zero is an explicit "no cover" chosen when pool fallback is disabled.
        $has_explicit_cover = $cover_image_id !== null;
        $image_id = $has_explicit_cover ? max(0, (int) $cover_image_id) : 0;
        if (!$has_explicit_cover) {
            $fetcher = new LISUN_AI_Writer_Product_Fetcher();
            $image_id = $fetcher->get_product_image_id($product_id);
        }

        if ($image_id) {
            if ($is_news && function_exists('update_field')) {
                // news: 写入 ACF news-image
                update_field(self::ACF_NEWS_IMAGE, $image_id, $post_id);
            }
            // 统一设置 WordPress 特色图片
            set_post_thumbnail($post_id, $image_id);
            if (!$is_news) {
                self::update_theme_acf_field('articles-image', (int) $image_id, $post_id);
            }
        } elseif (!$has_explicit_cover) {
            LISUN_AI_Writer_Logger::warning(
                "封面图未找到: post_id={$post_id}, product_id={$product_id}，请检查产品 ACF product-image 字段",
                array('post_id' => $post_id, 'product_id' => $product_id)
            );
        }

        // 6. 保存 AI 追踪 meta
        update_post_meta($post_id, '_lisun_product_id', $product_id);
        update_post_meta($post_id, '_lisun_language', $language);
        update_post_meta($post_id, '_lisun_generated_at', current_time('mysql'));
        update_post_meta($post_id, '_lisun_generated_by', $generated_by);
        if (!empty($api_usage)) {
            update_post_meta($post_id, '_lisun_api_usage', wp_slash(wp_json_encode($api_usage)));
        }

        // 6b. Tag the generated article with its product model (e.g. EDX-3).
        if ($product_id && is_object_in_taxonomy(get_post_type($post_id), 'post_tag')) {
            $model_tag = self::get_product_model_name($product_id);
            if ($model_tag !== '') {
                $tagged = wp_set_post_terms($post_id, array($model_tag), 'post_tag', true);
                if (is_wp_error($tagged)) {
                    LISUN_AI_Writer_Logger::warning('产品型号标签写入失败: ' . $tagged->get_error_message(), array('post_id' => $post_id, 'product_id' => $product_id));
                }
            }
        }

        // 7. 在产品上关联这篇文章
        //    news 类型：使用已知 ACF 字段 related-news
        //    post 类型：仅当 ACF 字段 related-posts 存在时才关联（避免意外创建字段）
        if ($product_id && function_exists('update_field')) {
            if ($is_news) {
                $acf_field = self::ACF_RELATED_NEWS;
            } else {
                // 检查 related-posts 字段是否已在产品类型上定义
                $acf_field = 'related-posts';
                $field_obj = get_field_object($acf_field, $product_id);
                if (!$field_obj) {
                    $acf_field = null; // 字段不存在，跳过关联
                }
            }
            if ($acf_field) {
                $related = get_field($acf_field, $product_id);
                if (empty($related)) {
                    $related = array();
                } elseif (!is_array($related)) {
                    $related = array($related);
                }
                $related = array_values(array_filter(array_map('intval', $related)));
                if (!in_array((int) $post_id, $related, true)) {
                    $related[] = (int) $post_id;
                    update_field($acf_field, array_unique($related), $product_id);
                }
            }
        }

        // 8. news: restore the site's validation hook. The post stays a draft.
        if ($is_news) {
            add_action('save_post', 'news_validate_required', 10, 3);
        }

        self::store_generated_fingerprint($post_id);

        return $post_id;
        } finally {
            if ($job_id) {
                LISUN_AI_Writer_Admission_Lock::release();
            }
        }
    }

    /**
     * Publish one completed, validated generated draft according to the job's
     * frozen post_status. Failures keep the draft and are retryable.
     *
     * @return string|WP_Error 'publish' when WordPress confirms the status.
     */
    public static function publish_generated_article($post_id, $job, $lease_owner) {
        $post_id = (int) $post_id;
        $job_id = is_object($job) ? (int) ($job->id ?? 0) : 0;
        if ($job_id <= 0 || !is_string($lease_owner) || $lease_owner === '') {
            return new WP_Error('lease_lost', __('任务租约信息缺失，未发布文章。', 'lisun-ai-writer'));
        }
        if (!LISUN_AI_Writer_Admission_Lock::acquire(5)) {
            return new WP_Error('publish_busy', __('发布检查正忙，请稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
        }
        try {
            if (!LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)) {
                return new WP_Error('lease_lost', __('任务租约已失效，未发布文章。', 'lisun-ai-writer'));
            }
            // SEO generation may have taken minutes. Discard post/meta objects
            // cached earlier in this worker so a concurrent editorial change is
            // checked against the current database state, not a stale snapshot.
            clean_post_cache($post_id);
            wp_cache_delete($post_id, 'posts');
            wp_cache_delete($post_id, 'post_meta');
            $post = get_post($post_id);
            if (!$post || !in_array($post->post_type, array('post', 'news'), true)) {
                return new WP_Error('publish_post_missing', __('待发布文章不存在。', 'lisun-ai-writer'));
            }
            if ($post->post_status === 'publish') return 'publish';
            if ($post->post_status !== 'draft' || $post->post_password !== ''
                || get_post_meta($post_id, '_lisun_review_status', true) !== 'pending_review') {
                return new WP_Error('publish_not_draft', __('文章已不是待审草稿，已停止直接发布。', 'lisun-ai-writer'));
            }
            if (self::is_article_manually_modified($post_id)) {
                return new WP_Error('manual_edit_detected', __('生成的草稿已被人工修改，已保留为草稿。', 'lisun-ai-writer'));
            }
            $runtime = LISUN_AI_Writer_Settings::fresh_runtime();
            if (empty($runtime['worker_enabled']) || ($runtime['target_post_type'] ?? '') !== $post->post_type) {
                LISUN_AI_Writer_Logger::warning('Worker 已暂停或文章类型已变更，保留生成的草稿为待审状态。', array('job_id' => $job_id, 'post_id' => $post_id));
                return 'draft';
            }
            $author_id = (int) $post->post_author;
            if ($author_id <= 0) {
                $admins = get_users(array('role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID'));
                $author_id = !empty($admins) ? (int) $admins[0] : 0;
            }
            if ($author_id <= 0) {
                return new WP_Error('publish_missing_author', __('没有可用的文章发布作者，已保留为草稿。', 'lisun-ai-writer'));
            }
            // Final ownership check immediately before the irreversible publish.
            if (!LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)) {
                return new WP_Error('lease_lost', __('任务租约已失效，未发布文章。', 'lisun-ai-writer'));
            }
            $now = current_time('mysql');
            $updated = wp_update_post(array(
                'ID' => $post_id, 'post_status' => 'publish', 'post_author' => $author_id,
                'post_date' => $now, 'post_date_gmt' => get_gmt_from_date($now),
            ), true);
            clean_post_cache($post_id);
            if (is_wp_error($updated)) {
                return new WP_Error('publish_failed', __('未能确认文章已发布，已保留为草稿。', 'lisun-ai-writer'), array('retryable' => true));
            }
            if (get_post_status($post_id) !== 'publish') {
                return new WP_Error('publish_failed', __('未能确认文章已发布，已保留为草稿。', 'lisun-ai-writer'), array('retryable' => true));
            }
            update_post_meta($post_id, '_lisun_review_status', 'published');
            return 'publish';
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    /**
     * A recovered direct-publish job may have already published successfully
     * before its success checkpoint was written. Recognize only that exact
     * generated article, with its original title/body fingerprints intact.
     * Topic-workflow jobs keep their own separate publication checkpoint.
     */
    public static function published_generated_checkpoint($job) {
        if (!is_object($job) || empty($job->id)) return 0;
        $config = json_decode((string) ($job->config_snapshot ?? ''), true);
        if (!is_array($config) || ($config['post_status'] ?? '') !== 'publish' || !empty($config['topic_workflow'])) return 0;
        $post_id = (int) ($job->post_id ?? 0);
        if ($post_id <= 0) return 0;
        clean_post_cache($post_id);
        wp_cache_delete($post_id, 'posts');
        wp_cache_delete($post_id, 'post_meta');
        $post = get_post($post_id);
        if (!$post || $post->post_status !== 'publish' || !in_array($post->post_type, array('post', 'news'), true)) return 0;
        if ((int) get_post_meta($post_id, '_lisun_job_id', true) !== (int) $job->id) return 0;
        if ((int) get_post_meta($post_id, '_lisun_product_id', true) !== (int) ($job->product_id ?? 0)
            || (string) get_post_meta($post_id, '_lisun_language', true) !== (string) ($job->language ?? '')) return 0;
        $review = (string) get_post_meta($post_id, '_lisun_review_status', true);
        if (!in_array($review, array('pending_review', 'published'), true)) return 0;
        if ((string) get_post_meta($post_id, '_lisun_generated_title_hash', true) === ''
            || (string) get_post_meta($post_id, '_lisun_generated_content_hash', true) === '') return 0;
        return self::generated_fingerprints_modified($post) ? 0 : $post_id;
    }

    /**
     * Find any article already linked to a job, regardless of status.
     */
    public static function find_by_job_id($job_id) {
        global $wpdb;
        $job_id = (int) $job_id;
        if (!$job_id) {
            return 0;
        }
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE pm.meta_key = '_lisun_job_id' AND pm.meta_value = %s
             ORDER BY p.ID ASC LIMIT 1",
            (string) $job_id
        ));
    }

    public static function get_article_content($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return '';
        }
        if ($post->post_type === 'news') {
            $value = get_post_meta($post->ID, self::ACF_NEWS_TEXT, true);
            return is_string($value) ? $value : '';
        }
        // The LISUN theme displays and edits standard posts through its
        // articles-text ACF body. When that field exists, it is the canonical
        // visible body for manual-edit fingerprinting and safe resume.
        $theme_body = get_post_meta($post->ID, 'articles-text', true);
        if (is_string($theme_body) && trim($theme_body) !== '') {
            return $theme_body;
        }
        return (string) $post->post_content;
    }

    /**
     * The single destination rule for inline and image product links.
     */
    public static function resolve_product_url($product_id) {
        $product_id = (int) $product_id;
        if ($product_id <= 0) {
            return '';
        }
        $settings_obj = new LISUN_AI_Writer_Settings();
        if ($settings_obj->get_internal_link_mode() === 'external') {
            $ext_link = get_post_meta($product_id, '_lisun_external_link', true);
            if (!empty($ext_link)) {
                return (string) $ext_link;
            }
        }
        return (string) get_permalink($product_id);
    }

    /**
     * Mirror generated SEO metadata into the ACF fields used by the active
     * theme when those fields are attached to this post.
     */
    public static function sync_theme_acf_seo_fields($post_id, $metadata) {
        $fields = self::get_theme_acf_fields($post_id);
        if (empty($fields)) {
            return;
        }
        $map = array(
            'title'       => 'meta_title',
            'keywords'    => 'focus_keyword',
            'description' => 'meta_description',
        );
        foreach ($map as $acf_name => $meta_key) {
            if (empty($fields[$acf_name]['key']) || !isset($metadata[$meta_key]) || $metadata[$meta_key] === '') {
                continue;
            }
            update_field($fields[$acf_name]['key'], (string) $metadata[$meta_key], (int) $post_id);
        }
    }

    private static function update_theme_acf_field($field_name, $value, $post_id) {
        if (!function_exists('update_field')) {
            return false;
        }
        $fields = self::get_theme_acf_fields($post_id);
        if (empty($fields[$field_name]['key'])) {
            return false;
        }
        update_field($fields[$field_name]['key'], $value, (int) $post_id);
        return true;
    }

    private static function get_theme_acf_fields($post_id) {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return array();
        }
        $map = array();
        $groups = acf_get_field_groups(array('post_id' => (int) $post_id));
        foreach ((array) $groups as $group) {
            if (empty($group['key'])) {
                continue;
            }
            foreach ((array) acf_get_fields($group['key']) as $field) {
                if (!empty($field['name']) && !empty($field['key'])) {
                    $map[$field['name']] = $field;
                }
            }
        }
        return $map;
    }

    private static function get_product_model_name($product_id) {
        $fetcher = new LISUN_AI_Writer_Product_Fetcher();
        $product = $fetcher->get_product((int) $product_id);
        $model = is_array($product) ? trim((string) ($product['model'] ?? '')) : '';
        return $model !== '' ? sanitize_text_field(wp_strip_all_tags($model)) : '';
    }

    private static function preferred_news_term_id() {
        foreach (array('technology-news') as $slug) {
            $term = get_term_by('slug', $slug, 'new');
            if ($term && !is_wp_error($term)) {
                return (int) $term->term_id;
            }
        }
        $term = get_term_by('name', 'Technology News', 'new');
        return ($term && !is_wp_error($term)) ? (int) $term->term_id : 0;
    }

    /**
     * Detect human edits (title/body/status) since the AI generated the draft.
     * Missing legacy hashes return false only because the resume path is
     * non-destructive: it never rewrites the existing title or body.
     */
    public static function is_article_manually_modified($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return true;
        }
        if ($post->post_status !== 'draft') {
            return true;
        }
        return self::generated_fingerprints_modified($post);
    }

    /** Compare stored generation fingerprints with the current title/body. */
    private static function generated_fingerprints_modified($post) {
        $title_hash = (string) get_post_meta($post->ID, '_lisun_generated_title_hash', true);
        $content_hash = (string) get_post_meta($post->ID, '_lisun_generated_content_hash', true);
        if ($title_hash === '' || $content_hash === '') {
            return false;
        }
        if (!hash_equals($title_hash, hash('sha256', (string) $post->post_title))) {
            return true;
        }
        // Dual-body fingerprints: track core post_content and the theme ACF
        // body independently. The theme value is either a SHA-256 or the
        // explicit "absent" sentinel, so a generated field later cleared to
        // an empty string (or deleted) cannot masquerade as never existing.
        $core_hash = (string) get_post_meta($post->ID, '_lisun_generated_core_content_hash', true);
        $theme_hash = (string) get_post_meta($post->ID, '_lisun_generated_theme_content_hash', true);
        if ($core_hash !== '' && $theme_hash !== '') {
            if (!hash_equals($core_hash, hash('sha256', (string) $post->post_content))) {
                return true;
            }
            return !hash_equals($theme_hash, self::get_theme_body_fingerprint($post->ID));
        }
        // Legacy drafts only recorded the canonical body hash.
        return !hash_equals($content_hash, hash('sha256', self::get_article_content($post->ID)));
    }

    private static function get_theme_body_fingerprint($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return '__aiw_absent__';
        }
        $meta_key = $post->post_type === 'news' ? self::ACF_NEWS_TEXT : 'articles-text';
        if (!metadata_exists('post', $post->ID, $meta_key)) {
            return '__aiw_absent__';
        }
        $value = get_post_meta($post->ID, $meta_key, true);
        if (!is_string($value)) {
            $value = is_scalar($value) ? (string) $value : wp_json_encode($value);
        }
        return hash('sha256', (string) $value);
    }

    private static function store_generated_fingerprint($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return;
        }
        update_post_meta($post->ID, '_lisun_generated_title_hash', hash('sha256', (string) $post->post_title));
        update_post_meta($post->ID, '_lisun_generated_content_hash', hash('sha256', self::get_article_content($post->ID)));
        update_post_meta($post->ID, '_lisun_generated_core_content_hash', hash('sha256', (string) $post->post_content));
        update_post_meta($post->ID, '_lisun_generated_theme_content_hash', self::get_theme_body_fingerprint($post->ID));
    }

    /** Ensure generated headings are explicitly scoped, never bare h tags. */
    public static function add_generated_heading_classes($html) {
        return preg_replace_callback('/<(h[1-6])(\s[^>]*)?>/i', function ($match) {
            $tag = strtolower($match[1]);
            $attrs = isset($match[2]) ? $match[2] : '';
            if (preg_match('/\bclass\s*=\s*(["\'])(.*?)\1/is', $attrs, $class_match)) {
                $classes = preg_split('/\s+/', trim($class_match[2]));
                if (!in_array('lisun-ai-heading', $classes, true)) {
                    $classes[] = 'lisun-ai-heading';
                    $attrs = str_replace($class_match[0], 'class="' . esc_attr(implode(' ', array_filter($classes))) . '"', $attrs);
                }
            } else {
                $attrs .= ' class="lisun-ai-heading"';
            }
            return '<' . $tag . $attrs . '>';
        }, (string) $html);
    }

    /**
     * Add one contextual product link using DOM traversal. Text inside an
     * existing link, headings, code, captions and non-content elements is
     * skipped so nested/invalid anchors are impossible.
     */
    public static function add_internal_links($html, $keyword, $url, $max_links = 2) {
        $keyword = trim(wp_strip_all_tags((string) $keyword));
        $url = esc_url_raw($url);
        if ($keyword === '' || $url === '' || !class_exists('DOMDocument')) {
            return $html;
        }
        $existing = substr_count((string) $html, 'lisun-ai-product-link');
        $remaining = max(0, (int) $max_links - $existing);
        if ($remaining === 0) {
            return $html;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        if (!$loaded) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            return $html;
        }

        $xpath = new DOMXPath($doc);
        $paragraphs = $xpath->query('//body//p[not(ancestor::table) and not(ancestor::figcaption) and not(ancestor::*[contains(concat(" ", normalize-space(@class), " "), " wp-caption-text ")]) and not(contains(concat(" ", normalize-space(@class), " "), " wp-caption-text "))]');
        // Only substantive paragraphs are targets. The first link must come
        // from the first body paragraph and the second from the last one.
        $matches = array();
        $paragraph_count = 0;
        if ($paragraphs) {
            foreach ($paragraphs as $paragraph) {
                if (trim((string) preg_replace('/\s+/u', ' ', $paragraph->textContent)) === '') continue;
                $paragraph_index = $paragraph_count++;
                $nodes = $xpath->query('.//text()[not(ancestor::a) and not(ancestor::code) and not(ancestor::pre) and not(ancestor::script) and not(ancestor::style)]', $paragraph);
                if (!$nodes) continue;
                foreach ($nodes as $node) {
                    $original = $node->nodeValue;
                    $offset = 0;
                    $rest = $original;
                    while ($rest !== '') {
                        $span = self::find_keyword_span($rest, $keyword);
                        if ($span === null) {
                            break;
                        }
                        $matches[] = array('node' => $node, 'text' => $original, 'start' => $offset + $span[0], 'length' => $span[1], 'paragraph' => $paragraph_index);
                        $advance = $span[0] + $span[1];
                        $offset += $advance;
                        $rest = substr($rest, $advance);
                    }
                }
            }
        }
        if (empty($matches)) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            return $html;
        }

        $selected = array();
        if ((int) $max_links === 2 && $remaining > 0) {
            $front = null; $back = null;
            foreach ($matches as $match) {
                if ($match['paragraph'] === 0 && $front === null) $front = $match;
                if ($match['paragraph'] === $paragraph_count - 1) $back = $match;
            }
            if ($remaining === 2) {
                if ($front !== null && $back !== null && $front['paragraph'] !== $back['paragraph']) $selected = array($front, $back);
            } elseif ($back !== null) {
                $selected[] = $back;
            } elseif ($front !== null) {
                $selected[] = $front;
            }
        } elseif ($remaining >= count($matches)) {
            $selected = $matches;
        } elseif ($remaining > 0) {
            if ($remaining === 1) {
                // One slot left (normally the opening link already exists):
                // place it at the last eligible occurrence.
                $selected[] = $matches[count($matches) - 1];
            } elseif ($remaining === 2) {
                $selected[] = $matches[0];
                if (count($matches) > 1) {
                    $selected[] = $matches[count($matches) - 1];
                }
            } else {
                for ($i = 0; $i < $remaining; $i++) {
                    $index = (int) round($i * (count($matches) - 1) / ($remaining - 1));
                    $selected[] = $matches[$index];
                }
            }
        }

        $by_node = array();
        foreach ($selected as $match) {
            $id = spl_object_hash($match['node']);
            $by_node[$id]['node'] = $match['node'];
            $by_node[$id]['matches'][] = $match;
        }
        $linked = 0;
        foreach ($by_node as $group) {
            $node = $group['node'];
            usort($group['matches'], function ($a, $b) { return $a['start'] <=> $b['start']; });
            $fragment = $doc->createDocumentFragment();
            $cursor = 0;
            foreach ($group['matches'] as $match) {
                if ($match['start'] > $cursor) {
                    $fragment->appendChild($doc->createTextNode(substr($match['text'], $cursor, $match['start'] - $cursor)));
                }
                $link = $doc->createElement('a');
                $link->setAttribute('href', $url);
                $link->setAttribute('class', 'lisun-ai-product-link');
                $link->appendChild($doc->createTextNode(substr($match['text'], $match['start'], $match['length'])));
                $fragment->appendChild($link);
                $cursor = $match['start'] + $match['length'];
                $linked++;
            }
            if ($cursor < strlen($group['matches'][0]['text'])) {
                $fragment->appendChild($doc->createTextNode(substr($group['matches'][0]['text'], $cursor)));
            }
            $node->parentNode->replaceChild($fragment, $node);
        }
        if (!$linked) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            return $html;
        }

        $body = $doc->getElementsByTagName('body')->item(0);
        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $output;
    }

    /**
     * Exact case-insensitive match first; then tolerate optional whitespace
     * between keyword characters (for example "便携式X射线光谱仪" in prose
     * written as "便携式 X 射线光谱仪").
     *
     * @return array{0:int,1:int}|null Byte offset and byte length.
     */
    private static function find_keyword_span($text, $keyword) {
        $pos = stripos($text, $keyword);
        if ($pos !== false) {
            return array($pos, strlen($keyword));
        }
        $chars = preg_split('//u', $keyword, -1, PREG_SPLIT_NO_EMPTY);
        if (!$chars) {
            return null;
        }
        $pattern = '/' . implode('\s*', array_map(function ($char) {
            return preg_quote($char, '/');
        }, $chars)) . '/iu';
        if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
            return array($match[0][1], strlen($match[0][0]));
        }
        return null;
    }
}
