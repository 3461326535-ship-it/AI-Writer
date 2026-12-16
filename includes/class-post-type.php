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
        $status,
        $generated_by = 'manual',
        $api_usage = array(),
        $category_id = null,
        $cover_image_id = null,
        $focus_keyword = ''
    ) {
        $post_type = self::get_active_post_type();
        $is_news   = self::is_news_type();

        // 0. news 类型：临时移除网站自带的 news 验证钩子，避免 ACF 字段写入前被误判为空
        if ($is_news) {
            remove_action('save_post', 'news_validate_required', 10);
        }

        // 1. 内链预处理：在创建文章前完成（避免 post 类型 INSERT 后再 UPDATE）
        // 根据内链模式选择链接来源：本站链接 或 外站产品映射链接
        $settings_obj = new LISUN_AI_Writer_Settings();
        $link_mode = $settings_obj->get_internal_link_mode();
        if ($link_mode === 'external') {
            $ext_link = get_post_meta($product_id, '_lisun_external_link', true);
            $product_url = !empty($ext_link) ? $ext_link : get_permalink($product_id);
        } else {
            $product_url = get_permalink($product_id);
        }
        if ($focus_keyword && $product_url) {
            $content = self::add_internal_links($content, $focus_keyword, $product_url);
        }

        // 2. 创建文章
        $post_data = array(
            'post_type'    => $post_type,
            'post_title'   => wp_strip_all_tags($title),
            'post_status'  => $status,
            'post_author'  => get_current_user_id(),
        );

        // post 类型：正文直接写入 post_content（已含内链）
        if (!$is_news) {
            $post_data['post_content'] = $content;
        }

        $post_id = wp_insert_post($post_data, true);

        if (is_wp_error($post_id)) {
            if ($is_news) {
                add_action('save_post', 'news_validate_required', 10, 3);
            }
            return $post_id;
        }

        // 3. 设置分类
        if ($is_news) {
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
            // post 分类 (taxonomy: category)
            if ($category_id) {
                wp_set_post_categories($post_id, array((int) $category_id));
            } else {
                // 尝试设置为第一个可用的分类
                // category 产品源模式：排除产品源分类，避免文章被误标为产品
                $exclude_ids = array();
                if (LISUN_AI_Writer_Settings::is_category_product_source_static()) {
                    $src_cat_id = LISUN_AI_Writer_Settings::get_product_source_category_id_static();
                    if ($src_cat_id) {
                        $exclude_ids[] = $src_cat_id;
                    }
                }
                $terms = get_terms(array(
                    'taxonomy'   => 'category',
                    'hide_empty' => false,
                    'number'     => 1,
                    'exclude'    => $exclude_ids,
                ));
                if (!empty($terms) && !is_wp_error($terms)) {
                    wp_set_post_categories($post_id, array($terms[0]->term_id));
                }
            }
        }

        // 4. 保存正文（news 类型：写入 ACF news-text，已含内链）
        if ($is_news && function_exists('update_field')) {
            update_field(self::ACF_NEWS_TEXT, $content, $post_id);
        }

        // 5. 封面图
        $image_id = $cover_image_id;
        if (!$image_id) {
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
        } else {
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
            update_post_meta($post_id, '_lisun_api_usage', wp_json_encode($api_usage));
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
                $related[] = $post_id;
                update_field($acf_field, array_unique($related), $product_id);
            }
        }

        // 8. news: 恢复验证钩子；若原状态为 publish 但被其他钩子改为 draft，修正回来
        if ($is_news) {
            add_action('save_post', 'news_validate_required', 10, 3);

            if ($status === 'publish') {
                $current = get_post_status($post_id);
                if ($current !== 'publish') {
                    wp_update_post(array('ID' => $post_id, 'post_status' => 'publish'));
                }
            }
        }

        return $post_id;
    }

    /**
     * 文章内链：第一个和最后一个关键词出现处加产品链接
     *
     * 只在 HTML 文本节点中匹配（> 和 < 之间的内容），
     * 避免破坏 HTML 标签或属性。
     *
     * @param string $html     文章 HTML 内容
     * @param string $keyword  要链接的关键词
     * @param string $url      产品页面 URL
     * @return string          加了内链的 HTML
     */
    private static function add_internal_links($html, $keyword, $url) {
        $keyword = trim($keyword);
        if (empty($keyword) || empty($url)) {
            return $html;
        }

        $escaped_kw = preg_quote($keyword, '/');
        $pattern = '/(?<=>|^)((?:(?!<).)*?)(' . $escaped_kw . ')((?:(?!<).)*?)(?=<|$)/iu';

        $matches = array();
        if (!preg_match_all($pattern, $html, $matches_all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return $html;
        }

        $first_offset = null;
        $last_offset  = null;
        $first_length = 0;

        foreach ($matches_all as $m) {
            $kw_offset = $m[2][1];
            $kw_length = strlen($m[2][0]);
            if ($first_offset === null) {
                $first_offset = $kw_offset;
                $first_length = $kw_length;
            }
            $last_offset  = $kw_offset;
            $last_length  = $kw_length;
        }

        if ($first_offset === $last_offset) {
            $last_offset = null;
        }

        $link = '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html($keyword) . '</a>';

        if ($last_offset !== null) {
            $html = substr_replace($html, $link, $last_offset, $last_length);
        }
        if ($first_offset !== null) {
            $html = substr_replace($html, $link, $first_offset, $first_length);
        }

        return $html;
    }
}
