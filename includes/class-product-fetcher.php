<?php
/**
 * 产品数据读取
 *
 * 数据来源（按优先级）：
 *   wp_posts (post_type=products, post_status=publish)
 *   wp_postmeta (ACF 字段: product-no, product-description, product-image)
 *   wp_lisun_product_* (导航缓存，仅用于分类层级链，覆盖 ~24%)
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Product_Fetcher {

    // ACF 字段名
    const ACF_MODEL       = 'product-no';
    const ACF_DESCRIPTION = 'product-description';
    const ACF_IMAGE       = 'product-image';            // Repeater
    const ACF_IMAGE_ITEM  = 'product-image-item';       // Repeater 子字段

    /**
     * 获取产品数据源的 post_type（动态，兼容 CPT 和 category 两种模式）
     *
     * @return string
     */
    public static function get_product_post_type() {
        return LISUN_AI_Writer_Settings::get_product_source_type_static();
    }

    /**
     * 判断当前是否为 category 产品源模式
     *
     * @return bool
     */
    public static function is_category_mode() {
        return LISUN_AI_Writer_Settings::is_category_product_source_static();
    }

    /**
     * 获取 category 模式下的分类 ID
     *
     * @return int
     */
    public static function get_category_id() {
        return LISUN_AI_Writer_Settings::get_product_source_category_id_static();
    }

    /**
     * 从 post_tag 读取产品型号（静态方法）
     *
     * @param int $post_id
     * @return string 第一个 tag 名称，无 tag 时返回空字符串
     */
    public static function get_model_from_tag_static($post_id) {
        $tags = wp_get_post_terms($post_id, 'post_tag', array('fields' => 'names', 'orderby' => 'term_id', 'order' => 'ASC'));
        if (is_wp_error($tags) || empty($tags)) return '';
        return $tags[0];
    }

    /**
     * 获取单个产品的完整数据
     */
    public function get_product($product_id) {
        $post = get_post($product_id);
        if (!$post || 'publish' !== $post->post_status) {
            return null;
        }

        $pt = self::get_product_post_type();
        if ($post->post_type !== $pt) {
            return null;
        }

        // category 模式：额外检查是否属于产品分类
        if (self::is_category_mode()) {
            $cat_id = self::get_category_id();
            if ($cat_id && !has_term($cat_id, 'category', $post->ID)) {
                return null;
            }
        }

        return $this->build_product_data($post);
    }

    /**
     * 获取所有已发布产品列表（分页，批量查 postmeta 避免 N+1）
     */
    public function get_products($page = 1, $per_page = 20, $filters = array()) {
        global $wpdb;

        $pt     = self::get_product_post_type();
        $is_cat = self::is_category_mode();

        $args = array(
            'post_type'      => $pt,
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'orderby'        => 'title',
            'order'          => 'ASC',
        );

        // category 模式：按分类过滤
        if ($is_cat) {
            $cat_id = self::get_category_id();
            if ($cat_id) {
                $args['cat'] = $cat_id;
            }
        }

        // Filter before pagination. An empty post__in would match every product.
        if (isset($filters['product_ids'])) {
            $args['post__in'] = $filters['product_ids'] ?: array(0);
        }
        if (!empty($filters['public_only'])) {
            $args['has_password'] = false;
        }
        if (!empty($filters['search'])) {
            $search = sanitize_text_field((string) $filters['search']);
            // Existing list search used WP's title/content search only. Keep that
            // and add the product's real model field (and an exact product ID).
            $matched = get_posts(array(
                's' => $search, 'post_type' => $pt, 'post_status' => 'publish',
                'fields' => 'ids', 'posts_per_page' => -1, 'no_found_rows' => true,
            ));
            $matched = array_map('intval', $matched);
            $like = '%' . $wpdb->esc_like($search) . '%';
            if (LISUN_AI_Writer_Settings::get_model_source_static() === 'tag') {
                $model_ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr
                     JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id=tt.term_taxonomy_id AND tt.taxonomy='post_tag'
                     JOIN {$wpdb->terms} t ON tt.term_id=t.term_id WHERE t.name LIKE %s", $like
                ));
            } else {
                $model_ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='product-no' AND meta_value LIKE %s", $like
                ));
                $compact = preg_replace('/[\s\-_]+/u', '', $search);
                if ($compact !== '') {
                    $compact_like = '%' . $wpdb->esc_like($compact) . '%';
                    $model_ids = array_merge($model_ids, $wpdb->get_col($wpdb->prepare(
                        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='product-no' AND REPLACE(REPLACE(REPLACE(meta_value,'-',''),' ',''),'_','') LIKE %s", $compact_like
                    )));
                }
            }
            $matched = array_values(array_unique(array_merge($matched, array_map('intval', (array) $model_ids))));
            if (ctype_digit($search) && get_post_type((int) $search) === $pt && get_post_status((int) $search) === 'publish') $matched[] = (int) $search;
            $matched = array_values(array_unique($matched));
            if (isset($args['post__in'])) $matched = array_values(array_intersect($matched, array_map('intval', $args['post__in'])));
            $args['post__in'] = $matched ?: array(0);
        }

        $query = new WP_Query($args);
        $post_ids = wp_list_pluck($query->posts, 'ID');

        // 批量查型号（根据 source 从 postmeta 或 post_tag 读取）
        $models = array();
        $model_source = LISUN_AI_Writer_Settings::get_model_source_static();
        if (!empty($post_ids)) {
            if ($model_source === 'tag') {
                // 从 post_tag 读取型号（取第一个 tag 名）
                $tt_rows = $wpdb->get_results(
                    "SELECT tr.object_id AS post_id, t.name
                     FROM {$wpdb->term_relationships} tr
                     JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                     JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                     WHERE tt.taxonomy = 'post_tag'
                     ORDER BY tr.object_id ASC, t.term_id ASC",
                    ARRAY_A
                );
                foreach ($tt_rows as $row) {
                    $pid = (int) $row['post_id'];
                    if (!isset($models[$pid])) {
                        $models[$pid] = $row['name'];
                    }
                }
            } else {
                $ids_placeholder = implode(',', array_fill(0, count($post_ids), '%d'));
                $results = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                         WHERE post_id IN ({$ids_placeholder}) AND meta_key = %s",
                        array_merge($post_ids, array(self::ACF_MODEL))
                    ),
                    ARRAY_A
                );
                foreach ($results as $row) {
                    $models[(int) $row['post_id']] = $row['meta_value'];
                }
            }
        }

        $products = array();
        foreach ($query->posts as $post) {
            $products[] = array(
                'id'         => $post->ID,
                'title'      => $post->post_title,
                'model'      => $models[$post->ID] ?? '',
                'url'        => get_permalink($post),
            );
        }

        return array(
            'products' => $products,
            'total'    => (int) $query->found_posts,
            'pages'    => (int) $query->max_num_pages,
        );
    }

    /**
     * 获取产品分类
     *
     * CPT 模式：返回 taxonomy=product 的 terms
     * category 模式：返回产品分类的子分类（taxonomy=category, child_of=产品分类ID）
     */
    public function get_product_categories() {
        if (self::is_category_mode()) {
            $cat_id = self::get_category_id();
            if ($cat_id) {
                $terms = get_terms(array(
                    'taxonomy'   => 'category',
                    'hide_empty' => true,
                    'child_of'   => $cat_id,
                ));
            } else {
                $terms = get_terms(array(
                    'taxonomy'   => 'category',
                    'hide_empty' => true,
                ));
            }
        } else {
            $terms = get_terms(array(
                'taxonomy'   => 'product',
                'hide_empty' => true,
            ));
        }

        if (is_wp_error($terms)) return array();

        return array_map(function ($t) {
            return array('id' => $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'count' => $t->count);
        }, $terms);
    }

    /**
     * 检查产品是否已生成过文章
     */
    public function is_product_processed($product_id, $language = '') {
        $args = array(
            'post_type'   => lisun_ai_writer_get_post_type(),
            'post_status' => array('publish', 'draft', 'pending', 'private', 'future'),
            'meta_query'  => array(array('key' => '_lisun_product_id', 'value' => $product_id)),
            'fields'      => 'ids',
            'numberposts' => 1,
        );
        if ($language) {
            $args['meta_query'][] = array('key' => '_lisun_language', 'value' => $language);
        }
        return !empty(get_posts($args));
    }

    /**
     * 获取已生成文章的产品 ID 列表（批量，一次查询）
     */
    public function get_processed_product_ids($language = '') {
        global $wpdb;

        $sql = "
            SELECT DISTINCT CAST(pm.meta_value AS UNSIGNED) AS product_id
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
            WHERE pm.meta_key = '_lisun_product_id'
              AND pm.meta_value > 0
              AND p.post_type = %s
              AND p.post_status IN ('publish','draft','pending','private','future')
        ";
        $query_args = array(lisun_ai_writer_get_post_type());

        if ($language) {
            $sql .= " AND pm.post_id IN (
                SELECT pm2.post_id FROM {$wpdb->postmeta} pm2
                WHERE pm2.meta_key = '_lisun_language' AND pm2.meta_value = %s
            )";
            $query_args[] = $language;
        }

        return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $query_args)) ?: array());
    }

    public function get_last_processed_product_id() {
        return (int) get_option('lisun_ai_writer_last_processed_id', 0);
    }

    public function set_last_processed_product_id($product_id) {
        update_option('lisun_ai_writer_last_processed_id', (int) $product_id);
    }

    public function reset_processed_tracker() {
        delete_option('lisun_ai_writer_last_processed_id');
    }

    /**
     * 获取下一个待处理产品（Cron 用）
     *
     * 只在已加入分组的产品中轮询，跳过未分组产品
     *
     * @param string $language 语言过滤（zh/en），为空则不过滤
     */
    public function get_next_unprocessed_product($language = '') {
        global $wpdb;
        $gp_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);
        $processed = $this->get_processed_product_ids($language);
        $pt        = self::get_product_post_type();
        $is_cat    = self::is_category_mode();

        // 基础：已发布产品
        $where   = array("p.post_type = %s", "p.post_status = 'publish'");
        $values  = array($pt);

        // category 模式：限制在产品分类内
        if ($is_cat) {
            $cat_id = self::get_category_id();
            if ($cat_id) {
                $where[] = "p.ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d)";
                $values[] = $cat_id;
            }
        }

        // 只选在分组内的产品
        $where[] = "p.ID IN (SELECT DISTINCT product_id FROM {$gp_table})";

        // 跳过已处理的
        if ($processed) {
            $placeholders = implode(',', array_fill(0, count($processed), '%d'));
            $where[] = "p.ID NOT IN ({$placeholders})";
            $values  = array_merge($values, $processed);
        }

        $where_sql = implode(' AND ', $where);
        $sql = "SELECT p.ID FROM {$wpdb->posts} p WHERE {$where_sql} ORDER BY p.ID ASC LIMIT 1";

        $id = $wpdb->get_var($wpdb->prepare($sql, $values));

        // 全处理完了，重置重新轮询
        if (!$id) {
            $this->reset_processed_tracker();
            // 不加 NOT IN 限制，重新开始
            $where2   = array("p.post_type = %s", "p.post_status = 'publish'");
            $values2  = array($pt);
            if ($is_cat) {
                $cat_id = self::get_category_id();
                if ($cat_id) {
                    $where2[] = "p.ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d)";
                    $values2[] = $cat_id;
                }
            }
            $where2[] = "p.ID IN (SELECT DISTINCT product_id FROM {$gp_table})";
            $where2_sql = implode(' AND ', $where2);
            $sql2 = "SELECT p.ID FROM {$wpdb->posts} p WHERE {$where2_sql} ORDER BY p.ID ASC LIMIT 1";
            $id = $wpdb->get_var($wpdb->prepare($sql2, $values2));
        }

        if ($id) {
            $this->set_last_processed_product_id($id);
            return $this->get_product($id);
        }

        return null;
    }

    /**
     * 获取指定分组内下一个待处理产品（分组独立调度用）
     *
     * @param int    $group_id 分组 ID
     * @param string $language 语言过滤（zh/en），为空则不过滤
     * @return array|null 产品数据数组，无待处理产品时返回 null
     */
    public function get_next_unprocessed_product_in_group($group_id, $language = '', $cycle_no = null) {
        global $wpdb;
        $group_id = (int) $group_id;
        if ($cycle_no === null) {
            $group = LISUN_AI_Writer_Product_Group::get($group_id);
            $cycle_no = $group ? max(1, (int) $group->cycle_no) : 1;
        }
        $cycle_no = max(1, (int) $cycle_no);
        $language = sanitize_key($language ?: 'zh');
        $gp_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);
        $jobs_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_JOBS);
        $pt = self::get_product_post_type();
        $is_cat = self::is_category_mode();

        $where = array("p.post_type = %s", "p.post_status = 'publish'");
        $values = array($pt);
        if ($is_cat) {
            $cat_id = self::get_category_id();
            if ($cat_id) {
                $where[] = "p.ID IN (SELECT tr.object_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'category' AND tt.term_id = %d)";
                $values[] = $cat_id;
            }
        }

        $where[] = $wpdb->prepare("p.ID IN (SELECT product_id FROM {$gp_table} WHERE group_id = %d)", $group_id);
        $where[] = $wpdb->prepare(
            "NOT EXISTS (SELECT 1 FROM {$jobs_table} j WHERE j.product_id = p.ID AND j.language = %s AND j.active_key IS NOT NULL)",
            $language
        );
        $where[] = $wpdb->prepare(
            "NOT EXISTS (SELECT 1 FROM {$jobs_table} j WHERE j.product_id = p.ID AND j.language = %s AND j.group_id = %d AND j.cycle_no = %d AND j.status = 'succeeded')",
            $language,
            $group_id,
            $cycle_no
        );
        if ($cycle_no === 1) {
            $article_type = lisun_ai_writer_get_post_type();
            $where[] = $wpdb->prepare(
                "NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} pm
                    INNER JOIN {$wpdb->posts} a ON a.ID = pm.post_id
                    WHERE pm.meta_key = '_lisun_product_id'
                      AND CAST(pm.meta_value AS UNSIGNED) = p.ID
                      AND a.post_type = %s
                      AND a.post_status IN ('publish','draft','pending','private','future')
                      AND EXISTS (
                          SELECT 1 FROM {$wpdb->postmeta} pl
                          WHERE pl.post_id = a.ID AND pl.meta_key = '_lisun_language' AND pl.meta_value = %s
                      )
                )",
                $article_type,
                $language
            );
        }

        $sql = "SELECT p.ID FROM {$wpdb->posts} p WHERE " . implode(' AND ', $where) . " ORDER BY p.ID ASC LIMIT 1";
        $id = $wpdb->get_var($wpdb->prepare($sql, $values));

        if (!$id) {
            return null;
        }

        $this->set_last_processed_product_id((int) $id);
        return $this->get_product((int) $id);
    }
    // ==================== 私有方法 ====================

    /**
     * 构建单个产品的结构化数据
     *
     * 数据来源优先级：
     *   wp_postmeta ACF 字段 > wp_lisun_product_meta 导航缓存
     */
    private function build_product_data($post) {
        global $wpdb;
        $pid = $post->ID;

        // ---- 从 wp_postmeta 读 ACF 字段（主数据源） ----
        $model_source = LISUN_AI_Writer_Settings::get_model_source_static();
        if ($model_source === 'tag') {
            $model = self::get_model_from_tag_static($pid);
        } else {
            $model = get_post_meta($pid, self::ACF_MODEL, true) ?: '';
        }
        $description = get_post_meta($pid, self::ACF_DESCRIPTION, true) ?: '';
        $image_url   = $this->get_product_image($pid);
        $video_data  = $this->get_product_video($pid);
        $video_url   = $video_data['url'] ?? '';
        $video_thumb = $video_data['thumbnail'] ?? '';
        $video_platform = $video_data['platform'] ?? '';
        $video_id    = $video_data['id'] ?? '';

        // ---- 从 taxonomy 读分类 ----
        // CPT 模式：taxonomy=product；category 模式：taxonomy=category
        if (self::is_category_mode()) {
            $terms = wp_get_post_terms($pid, 'category', array('fields' => 'names'));
            // 过滤掉产品源分类本身，仅保留子分类
            $cat_id = self::get_category_id();
            if ($cat_id) {
                $cat_term = get_term($cat_id, 'category');
                if ($cat_term && !is_wp_error($cat_term)) {
                    $terms = array_filter($terms, function($t) use ($cat_term) {
                        return $t !== $cat_term->name;
                    });
                    $terms = array_values($terms);
                }
            }
        } else {
            $terms = wp_get_post_terms($pid, 'product', array('fields' => 'names'));
        }
        $categories = is_wp_error($terms) ? array() : $terms;

        // ---- 从 wp_lisun_product_* 读分类层级链（可选，覆盖率 ~24%） ----
        $lisun_cats = $this->get_lisun_category_chain($pid);

        // 如果 ACF 无数据，回退到 lisun 缓存
        if (empty($model) && !empty($lisun_cats['model'] ?? '')) {
            $model = $lisun_cats['model'];
        }
        if (empty($description) && !empty($lisun_cats['description'] ?? '')) {
            $description = $lisun_cats['description'];
        }
        if (empty($image_url) && !empty($lisun_cats['image_url'] ?? '')) {
            $image_url = $lisun_cats['image_url'];
        }

        // ---- 摘要：从 description 生成 ----
        $excerpt = '';
        if (!empty($description)) {
            $excerpt = wp_trim_words(wp_strip_all_tags($description), 55);
        }

        return array(
            'id'          => $pid,
            'title'       => $post->post_title,
            'slug'        => $post->post_name,
            'url'         => get_permalink($post),
            'model'       => $model,
            'description' => $description,
            'excerpt'     => $excerpt,
            'image_url'     => $image_url,
            'video_url'     => $video_url,
            'video_thumb'   => $video_thumb,
            'video_platform'=> $video_platform,
            'video_id'      => $video_id,
            'thumbnail'     => $image_url, // 兼容旧代码（products 不支持 post-thumbnail）
            'categories'  => $categories,
            'lisun_cats'  => $lisun_cats,
            'meta'        => $this->get_public_postmeta($pid),
        );
    }

    /**
     * 获取产品图片 attachment ID（不走 URL 转换，直接返回原始 ID）
     *
     * 用于设置 ACF Image 字段（要求 attachment ID）。正文用 get_product_image()
     * 取 URL 嵌入 <img>，封面用此方法取 ID 设置 ACF。
     *
     * @param int $product_id
     * @return int attachment ID，无图片或图片是外部 URL 时返回 0
     */
    public function get_product_image_id($product_id) {
        // 方式 1：ACF get_field
        if (function_exists('get_field')) {
            $rows = get_field(self::ACF_IMAGE, $product_id);
            if (!empty($rows) && is_array($rows)) {
                $first = $rows[0];
                if (is_array($first) && !empty($first[self::ACF_IMAGE_ITEM])) {
                    $img = $first[self::ACF_IMAGE_ITEM];
                    if (is_numeric($img)) {
                        return (int) $img;
                    }
                }
            }
        }

        // 方式 2：直接查 postmeta
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta}
             WHERE post_id = %d AND meta_key LIKE %s
             LIMIT 1",
            $product_id,
            'product-image_%_product-image-item'
        ), ARRAY_A);

        if ($row && !empty($row['meta_value'])) {
            $val = maybe_unserialize($row['meta_value']);
            if (is_numeric($val)) {
                return (int) $val;
            }
        }

        // 方式 3：category 模式回退 - 使用 WordPress 特色图片
        if (self::is_category_mode()) {
            $thumb_id = get_post_thumbnail_id($product_id);
            if ($thumb_id) {
                return (int) $thumb_id;
            }
        }

        return 0;
    }

    /**
     * 获取产品图片 URL
     *
     * product-image 是 ACF Repeater，结构：
     *   product-image_0_product-image-item → attachment ID 或 URL
     * 取第一张图
     */
    private function get_product_image($product_id) {
        // 方式 1：ACF get_field（最优，自动处理 repeater）
        if (function_exists('get_field')) {
            $rows = get_field(self::ACF_IMAGE, $product_id);
            if (!empty($rows) && is_array($rows)) {
                $first = $rows[0];
                if (is_array($first) && !empty($first[self::ACF_IMAGE_ITEM])) {
                    $img = $first[self::ACF_IMAGE_ITEM];
                    if (is_numeric($img)) {
                        $url = wp_get_attachment_image_url((int) $img, 'medium');
                        if ($url) return $url;
                    }
                    if (is_string($img) && filter_var($img, FILTER_VALIDATE_URL)) {
                        return $img;
                    }
                }
            }
        }

        // 方式 2：直接查 postmeta（回退）
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta}
             WHERE post_id = %d AND meta_key LIKE %s
             LIMIT 1",
            $product_id,
            'product-image_%_product-image-item'
        ), ARRAY_A);

        if ($row && !empty($row['meta_value'])) {
            $val = maybe_unserialize($row['meta_value']);
            // maybe_unserialize 可能返回原始字符串或反序列化后的数组
            if (is_array($val) && !empty($val)) {
                // 序列化数组：取第一个可用的 attachment ID 或 URL
                foreach ($val as $v) {
                    if (is_array($v) && !empty($v['product-image-item'])) {
                        $v = $v['product-image-item'];
                    }
                    if (is_numeric($v)) {
                        $url = wp_get_attachment_image_url((int) $v, 'medium');
                        if ($url) return $url;
                    }
                    if (is_string($v) && filter_var($v, FILTER_VALIDATE_URL)) {
                        return $v;
                    }
                }
            }
            if (is_numeric($val)) {
                $url = wp_get_attachment_image_url((int) $val, 'medium');
                if ($url) return $url;
            }
            if (is_string($val) && filter_var($val, FILTER_VALIDATE_URL)) {
                return $val;
            }
        }

        // 方式 3：category 模式回退 - 使用 WordPress 特色图片
        if (self::is_category_mode()) {
            $thumb_id = get_post_thumbnail_id($product_id);
            if ($thumb_id) {
                $url = wp_get_attachment_image_url($thumb_id, 'medium');
                if ($url) return $url;
            }
        }

        return '';
    }

    /**
     * 获取产品视频数据（URL、缩略图、平台）
     *
     * ACF product-video 是 Repeater，子字段：
     *   - product-video-item：视频 ID（非完整 URL）
     *     - 英文站：YouTube ID，如 K8XAxQhe6bg
     *     - 中文站：Bilibili aid，如 859415988
     *   - product-video-text：视频描述文字
     *
     * @return array { url, thumbnail, platform } — 无视频时均为空字符串
     */
    private function get_product_video($product_id) {
        $video_id = '';

        // 方式 1：ACF get_field
        if (function_exists('get_field')) {
            $video = get_field('product-video', $product_id);
            if (!empty($video) && is_array($video)) {
                $first = $video[0] ?? reset($video);
                if (is_array($first) && !empty($first['product-video-item'])) {
                    $video_id = $first['product-video-item'];
                }
            }
        }

        // 方式 2：直接查 postmeta
        if (empty($video_id)) {
            global $wpdb;
            $video_id = $wpdb->get_var($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta}
                 WHERE post_id = %d AND meta_key = 'product-video_0_product-video-item'
                 LIMIT 1",
                $product_id
            ));
        }

        // 方式 3：saswp schema 回退
        if (empty($video_id)) {
            global $wpdb;
            $saswp = $wpdb->get_var($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta}
                 WHERE post_id = %d
                   AND meta_key LIKE 'saswp_video_object_embed_url_%'
                   AND meta_value LIKE 'https://www.youtube.com/embed/%'
                 LIMIT 1",
                $product_id
            ));
            if ($saswp && preg_match('|/embed/([a-zA-Z0-9_-]{10,12})|', $saswp, $m)) {
                $video_id = $m[1];
            }
        }

        // 方式 4：产品自身的备用视频（meta: _lisun_fallback_video）
        if (empty($video_id)) {
            $fallback = get_post_meta($product_id, '_lisun_fallback_video', true);
            if (!empty($fallback)) {
                $video_id = $fallback;
            }
        }

        if (empty($video_id)) {
            return array('url' => '', 'thumbnail' => '', 'platform' => '', 'id' => '');
        }

        return $this->build_video_data(trim((string) $video_id));
    }

    /**
     * 根据视频 ID 构建完整视频数据
     *
     * @return array { url, thumbnail, platform }
     */
    private function build_video_data($video_id) {
        if (empty($video_id)) {
            return array('url' => '', 'thumbnail' => '', 'platform' => '', 'id' => '');
        }

        // YouTube ID：10-12 位字母数字 + - _
        if (preg_match('/^[a-zA-Z0-9_-]{10,12}$/', $video_id)) {
            return array(
                'url'       => 'https://www.youtube.com/embed/' . $video_id . '?autoplay=0',
                'thumbnail' => 'https://i.ytimg.com/vi/' . $video_id . '/sddefault.jpg',
                'platform'  => 'youtube',
                'id'        => $video_id,
            );
        }

        // Bilibili aid：纯数字
        if (is_numeric($video_id)) {
            return array(
                'url'       => '//player.bilibili.com/player.html?aid=' . $video_id . '&page=1&autoplay=0',
                'thumbnail' => '',
                'platform'  => 'bilibili',
                'id'        => $video_id,
            );
        }

        return array('url' => '', 'thumbnail' => '', 'platform' => '', 'id' => '');
    }

    /**
     * 获取产品公开 postmeta（排除私有字段和序列化数据）
     */
    private function get_public_postmeta($post_id) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d",
            $post_id
        ), ARRAY_A);

        $meta = array();
        $skip_keys = array('product-image', 'product-video', 'product-download', 'related-standards',
                           'related-applications', 'related-cases', 'related-articles', 'product-related');

        foreach ($rows as $row) {
            // 跳过以下划线开头的私有字段
            if (strpos($row['meta_key'], '_') === 0) continue;
            // 跳过 ACF repeater 子字段（含 _%_）
            if (preg_match('/_\d+_/', $row['meta_key'])) continue;
            // 跳过无法反序列化的损坏数据
            $val = maybe_unserialize($row['meta_value']);
            if ($row['meta_value'] !== $val && $val === false) continue;
            // 跳过已知的复杂字段
            if (in_array($row['meta_key'], $skip_keys)) continue;

            if (is_string($val) && strlen($val) < 500) {
                $meta[$row['meta_key']] = $val;
            }
        }

        return $meta;
    }

    /**
     * 获取 LISUN 分类层级链（仅用于补充信息，覆盖 ~24%）
     */
    private function get_lisun_category_chain($product_id) {
        global $wpdb;

        $items_table   = $wpdb->prefix . 'lisun_product_items';
        $subcats_table = $wpdb->prefix . 'lisun_product_subcats';
        $cats_table    = $wpdb->prefix . 'lisun_product_cats';
        $meta_table    = $wpdb->prefix . 'lisun_product_meta';

        if ($wpdb->get_var("SHOW TABLES LIKE '{$items_table}'") !== $items_table) {
            return array();
        }

        // 同时读取分类链和 meta 缓存
        $chain = $wpdb->get_row($wpdb->prepare("
            SELECT
                c.name AS category_name,
                sc.name AS subcategory_name,
                i.product_url,
                m.model,
                m.description,
                m.image_url
            FROM {$items_table} i
            LEFT JOIN {$subcats_table} sc ON i.subcat_id = sc.id
            LEFT JOIN {$cats_table} c ON sc.cat_id = c.id
            LEFT JOIN {$meta_table} m ON i.product_id = m.product_id
            WHERE i.product_id = %d
            LIMIT 1
        ", $product_id), ARRAY_A);

        return $chain ?: array();
    }
}
