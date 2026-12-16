<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Keep topic review separate from the writing and scheduling pages. */
final class LISUN_AI_Writer_Topic_Admin {
    private const PAGE = 'lisun-ai-writer-topics';

    public static function render() {
        if (!LISUN_AI_Writer_Capabilities::can_manage()) {
            wp_die(esc_html__('没有选题研究权限。', 'lisun-ai-writer'), '', array('response' => 403));
        }
        $fetcher = new LISUN_AI_Writer_Product_Fetcher();
        $base = add_query_arg('page', self::PAGE, admin_url('admin.php'));
        $product_id = isset($_GET['product_id']) && is_scalar($_GET['product_id']) ? absint($_GET['product_id']) : 0;
        $product = $product_id && current_user_can('edit_post', $product_id) ? $fetcher->get_product($product_id) : null;
        $language = 'en';
        $result = null;

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            check_admin_referer('lisun_aiw_topics_' . $product_id);
            $language = ($_POST['topic_language'] ?? '') === 'zh' ? 'zh' : 'en';
            if (!$product) {
                wp_die(esc_html__('该产品不可用或没有访问权限。', 'lisun-ai-writer'), '', array('response' => 403));
            }
            $result = LISUN_AI_Writer_Topic_Research::discover($product, $language);
        }

        echo '<div class="wrap"><h1>' . esc_html__('自主选题与关键词', 'lisun-ai-writer') . '</h1>';
        echo '<p>' . esc_html__('从已发布产品出发搜索网页，每次最多推荐 3 个选题。不会写稿、修改关键词或发布。搜索量未核验。', 'lisun-ai-writer') . '</p>';
        if (!$product) {
            self::catalog($fetcher, $base);
            echo '</div>';
            return;
        }
        $product_url = add_query_arg('product_id', $product_id, $base);
        echo '<p><a href="' . esc_url($base) . '">' . esc_html__('选择其他产品', 'lisun-ai-writer') . '</a></p>';
        echo '<h2>' . esc_html(($product['title'] ?? '') . (!empty($product['model']) ? ' · ' . $product['model'] : '')) . '</h2>';
        echo '<form method="post" action="' . esc_url($product_url) . '">';
        wp_nonce_field('lisun_aiw_topics_' . $product_id);
        echo '<label for="lisun-topic-language">' . esc_html__('选题语言', 'lisun-ai-writer') . '</label> ';
        echo '<select id="lisun-topic-language" name="topic_language"><option value="en"' . selected($language, 'en', false) . '>English</option>';
        echo '<option value="zh"' . selected($language, 'zh', false) . '>简体中文</option></select> ';
        submit_button(__('搜索并推荐选题', 'lisun-ai-writer'), 'primary', 'submit', false);
        echo '<p class="description">' . esc_html__('使用现有 OpenAI Key，可能产生模型及搜索费用。相同输入 24 小时内复用；每站每天最多 10 次。', 'lisun-ai-writer') . '</p></form>';
        if (is_wp_error($result)) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($result->get_error_message()) . '</p></div>';
        } elseif (is_array($result)) {
            self::results($result);
        }
        echo '</div>';
    }

    private static function catalog($fetcher, $base) {
        $query = isset($_GET['product_search']) && is_string($_GET['product_search'])
            ? mb_substr(sanitize_text_field(wp_unslash($_GET['product_search'])), 0, 100) : '';
        $page = isset($_GET['catalog_page']) && is_scalar($_GET['catalog_page']) ? max(1, absint($_GET['catalog_page'])) : 1;
        $list = $fetcher->get_products($page, 20, array('search' => $query));
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">';
        echo '<label for="lisun-topic-product">' . esc_html__('搜索产品', 'lisun-ai-writer') . '</label> ';
        echo '<input class="regular-text" type="search" id="lisun-topic-product" name="product_search" value="' . esc_attr($query) . '"> ';
        submit_button(__('查找', 'lisun-ai-writer'), 'secondary', 'submit', false);
        echo '</form><ul>';
        $shown = 0;
        foreach ($list['products'] as $product) {
            if (!current_user_can('edit_post', $product['id'])) {
                continue;
            }
            $shown++;
            $label = $product['title'] . ($product['model'] ? ' (' . $product['model'] . ')' : '');
            echo '<li><a href="' . esc_url(add_query_arg('product_id', $product['id'], $base)) . '">' . esc_html($label) . '</a></li>';
        }
        echo '</ul>';
        if (!$shown) {
            echo '<p>' . esc_html__('此页没有可选产品。', 'lisun-ai-writer') . '</p>';
        }
        if ($page > 1) {
            echo '<a class="button" href="' . esc_url(add_query_arg(array('catalog_page' => $page - 1, 'product_search' => $query), $base)) . '">' . esc_html__('上一页', 'lisun-ai-writer') . '</a> ';
        }
        if ($page < $list['pages']) {
            echo '<a class="button" href="' . esc_url(add_query_arg(array('catalog_page' => $page + 1, 'product_search' => $query), $base)) . '">' . esc_html__('下一页', 'lisun-ai-writer') . '</a>';
        }
    }

    private static function results(array $result) {
        $labels = array('new' => __('拟新建', 'lisun-ai-writer'), 'update' => __('优先更新旧文', 'lisun-ai-writer'), 'review' => __('先核对站内重叠', 'lisun-ai-writer'));
        echo '<h2>' . esc_html__('候选选题', 'lisun-ai-writer') . '</h2><ol>';
        foreach ($result as $row) {
            echo '<li><h3>' . esc_html($row['title']) . '</h3><p><strong>' . esc_html__('主关键词：', 'lisun-ai-writer') . '</strong>' . esc_html($row['keyword']) . '</p>';
            echo '<p><strong>' . esc_html($labels[$row['recommendation']]) . '</strong> · ' . esc_html($row['intent']) . '</p>';
            echo '<p>' . esc_html($row['reason']) . '</p><p>' . esc_html__('检索来源：', 'lisun-ai-writer') . ' ';
            foreach ($row['sources'] as $url => $label) {
                echo '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($label) . '</a> ';
            }
            echo '</p></li>';
        }
        echo '</ol>';
    }
}
