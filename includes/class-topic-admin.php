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
        $product = $product_id && current_user_can('edit_post', $product_id)
            && LISUN_AI_Writer_Topic_Research::is_public_product($product_id) ? $fetcher->get_product($product_id) : null;
        $language = (new LISUN_AI_Writer_Settings())->get_default_language();
        $result = null;
        // Old bookmarked workflow URLs still open the corresponding group.
        if (isset($_GET['workflow_group'])) {
            $id = is_scalar($_GET['workflow_group']) ? absint($_GET['workflow_group']) : 0;
            self::save_workflow($id);
            echo '<div class="wrap lisun-ai-writer-wrap"><h1>' . esc_html__('分组与定时', 'lisun-ai-writer') . '</h1>';
            echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=lisun-ai-writer-groups#group-card-' . $id)) . '">'
                . esc_html__('进入分组设置', 'lisun-ai-writer') . '</a></div>';
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            check_admin_referer('lisun_aiw_topics_' . $product_id);
            $language = ($_POST['topic_language'] ?? '') === 'zh' ? 'zh' : 'en';
            if (!$product) {
                wp_die(esc_html__('该产品不可用或没有访问权限。', 'lisun-ai-writer'), '', array('response' => 403));
            }
            $result = LISUN_AI_Writer_Topic_Research::research($product, $language);
        }

        echo '<div class="wrap lisun-ai-writer-wrap aiw-topics"><h1>' . esc_html__('产品与创作', 'lisun-ai-writer') . '</h1>';
        LISUN_AI_Writer_Admin_Pages::creation_tabs('topics');
        echo '<p class="aiw-hint">' . esc_html__('从已发布产品出发搜索网页，每次最多推荐 3 个选题。搜索本身不会写稿、修改关键词或发布。搜索量未核验。', 'lisun-ai-writer') . '</p>';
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
        echo '<p class="description">' . esc_html__('使用现有 DeepSeek Key 联网搜索，可能产生模型用量及 DeepSeek 搜索请求费用。相同输入 24 小时内复用；每站每天最多 10 次选题。', 'lisun-ai-writer') . '</p></form>';
        if (is_wp_error($result)) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($result->get_error_message()) . '</p></div>';
        } elseif (is_array($result)) {
            self::results($result, $product_id, $language);
        }
        echo '</div>';
    }

    public static function save_workflow($group_id) {
        if (($_POST['topic_action'] ?? '') !== 'save_workflow') {
            return;
        }
        $field = isset($_POST['workflow_group']) ? 'aiw_flow_' . $group_id : '_wpnonce';
        check_admin_referer('lisun_aiw_save_topic_workflow_' . $group_id, $field);
        $mode = isset($_POST['topic_mode']) && is_string($_POST['topic_mode']) ? sanitize_key(wp_unslash($_POST['topic_mode'])) : '';
        $confirmed = ($_POST['confirm_publish'] ?? '') === '1';
        // The confirmation checkbox is intentionally hidden once this group
        // already has a valid full-auto authorization for the active type.
        // Saving that unchanged mode again must not demand a hidden checkbox.
        if (!$confirmed && $mode === 'web_publish' && LISUN_AI_Writer_Scheduled_Topics::has_saved_authorization($group_id)) {
            $confirmed = true;
        }
        $saved = LISUN_AI_Writer_Scheduled_Topics::save($group_id, $mode, $confirmed);
        if (is_wp_error($saved)) {
            echo '<div class="notice notice-error"><p>' . esc_html($saved->get_error_message()) . '</p></div>';
        } else {
            echo '<div class="notice notice-success"><p>' . esc_html__('定时流程已保存。', 'lisun-ai-writer') . '</p></div>';
        }
    }

    public static function workflow_form($group_id) {
        $profile = LISUN_AI_Writer_Scheduled_Topics::get($group_id);
        $mode = $profile['mode'] ?? 'configured';
        $authorized_publish = LISUN_AI_Writer_Scheduled_Topics::has_saved_authorization($group_id);
        ?>
        <form class="aiw-workflow" method="post" action="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-groups#group-card-' . $group_id)); ?>">
            <?php wp_nonce_field('lisun_aiw_save_topic_workflow_' . $group_id, 'aiw_flow_' . $group_id, false); ?>
            <input type="hidden" name="topic_action" value="save_workflow">
            <input type="hidden" name="workflow_group" value="<?php echo (int) $group_id; ?>">
            <label><?php esc_html_e('选题与发布', 'lisun-ai-writer'); ?>
                <select name="topic_mode">
                    <?php foreach (LISUN_AI_Writer_Scheduled_Topics::modes() as $value => $label): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($mode, $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="button" type="submit"><?php esc_html_e('保存流程', 'lisun-ai-writer'); ?></button>
            <?php if ($authorized_publish): ?>
                <p class="aiw-publish-authorized" style="color:#1a7d2c;font-weight:600"><?php esc_html_e('已授权自动发布；切换为其他流程可撤销。', 'lisun-ai-writer'); ?></p>
            <?php else: ?>
                <label class="aiw-confirm"><input type="checkbox" name="confirm_publish" value="1">
                    <?php esc_html_e('我确认允许此分组的定时任务在通过校验后直接公开发布，不再逐篇确认。', 'lisun-ai-writer'); ?>
                </label>
            <?php endif; ?>
        </form>
        <?php
    }

    private static function catalog($fetcher, $base) {
        $query = isset($_GET['product_search']) && is_string($_GET['product_search'])
            ? mb_substr(sanitize_text_field(wp_unslash($_GET['product_search'])), 0, 100) : '';
        $page = isset($_GET['catalog_page']) && is_scalar($_GET['catalog_page']) ? max(1, absint($_GET['catalog_page'])) : 1;
        $list = $fetcher->get_products($page, 20, array('search' => $query, 'public_only' => true));
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">';
        echo '<label for="lisun-topic-product">' . esc_html__('搜索产品', 'lisun-ai-writer') . '</label> ';
        echo '<input class="regular-text" type="search" id="lisun-topic-product" name="product_search" value="' . esc_attr($query) . '"> ';
        submit_button(__('查找', 'lisun-ai-writer'), 'secondary', 'submit', false);
        echo '</form><ul class="aiw-catalog">';
        $shown = 0;
        foreach ($list['products'] as $product) {
            if (!current_user_can('edit_post', $product['id'])) {
                continue;
            }
            $shown++;
            $label = $product['title'] . ($product['model'] ? ' (' . $product['model'] . ')' : '');
            echo '<li><a href="' . esc_url(add_query_arg('product_id', $product['id'], $base)) . '">' . esc_html($label) . '<span aria-hidden="true"> →</span></a></li>';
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

    public static function inline_topics() {
        check_ajax_referer('lisun_ai_writer_nonce', 'nonce');
        $id = absint($_POST['product_id'] ?? 0);
        if (!LISUN_AI_Writer_Capabilities::can_manage() || !current_user_can('edit_post', $id)
            || !LISUN_AI_Writer_Topic_Research::is_public_product($id)) {
            wp_send_json_error(array('message' => '该产品不可用或没有选题权限。'), 403);
        }
        $product = (new LISUN_AI_Writer_Product_Fetcher())->get_product($id);
        if (!$product) wp_send_json_error(array('message' => '找不到产品。'), 404);
        $language = ($_POST['language'] ?? '') === 'zh' ? 'zh' : 'en';
        $result = LISUN_AI_Writer_Topic_Research::research($product, $language);
        if (is_wp_error($result)) wp_send_json_error(array('message' => $result->get_error_message()));
        ob_start();
        $recent = get_posts(array(
            'post_type' => array('post', 'news'),
            'post_status' => array('draft', 'pending', 'publish', 'future', 'private'),
            'meta_key' => '_lisun_product_id',
            'meta_value' => $id,
            'numberposts' => 5,
        ));
        foreach ($recent as $article) {
            if (current_user_can('edit_post', $article->ID)) {
                echo '<p>已有文章 · <a target="_blank" rel="noopener" href="' . esc_url(get_edit_post_link($article->ID))
                    . '">' . esc_html(get_the_title($article->ID)) . '</a></p>';
            }
        }
        self::results($result, $id, $language, true);
        wp_send_json_success(array('html' => ob_get_clean()));
    }

    private static function results(array $result, $product_id = 0, $language = 'en', $inline = false) {
        $topics = isset($result['topics']) && is_array($result['topics']) ? $result['topics'] : $result;
        $sources = isset($result['sources']) && is_array($result['sources']) ? $result['sources'] : array();
        $selected = $result['selected'] ?? null;
        if ($sources) {
            $citations = count(array_filter($sources, function ($source) { return ($source['type'] ?? '') === 'third_party_citation'; }));
            echo '<div class="notice notice-info inline"><p><strong>' . esc_html__('搜索层资料池：', 'lisun-ai-writer') . '</strong>'
                . esc_html(sprintf(__('共 %1$d 条；第三方论文引用 %2$d 条，其他网页资料 %3$d 条。', 'lisun-ai-writer'), count($sources), $citations, count($sources) - $citations))
                . '</p><p>' . ($selected
                    ? esc_html(sprintf(__('默认自动选择：%1$s（价值评分 %2$d）', 'lisun-ai-writer'), $selected['title'], (int) ($selected['value_score'] ?? 0)))
                    : esc_html__('本次没有可自动选用的 NEW 选题；下方候选仅供查看，不会自动写稿。', 'lisun-ai-writer'))
                . '</p></div>';
        }
        $labels = array('new' => __('拟新建', 'lisun-ai-writer'), 'update' => __('优先更新旧文', 'lisun-ai-writer'), 'review' => __('先核对站内重叠', 'lisun-ai-writer'));
        $type_labels = array(
            'third_party_application' => __('第三方实际使用／引用', 'lisun-ai-writer'),
            'application_scenario' => __('应用场景', 'lisun-ai-writer'),
            'standards_method' => __('标准与测试方法', 'lisun-ai-writer'),
            'selection_guide' => __('选型对比', 'lisun-ai-writer'),
            'maintenance_troubleshooting' => __('维护／故障排查', 'lisun-ai-writer'),
            'other' => __('其他', 'lisun-ai-writer'),
        );
        usort($topics, function ($a, $b) {
            if (!empty($a['selected']) !== !empty($b['selected'])) return !empty($a['selected']) ? -1 : 1;
            return (int) ($b['value_score'] ?? 0) <=> (int) ($a['value_score'] ?? 0);
        });
        echo '<h2>' . esc_html__('候选选题', 'lisun-ai-writer') . '</h2><ol>';
        foreach ($topics as $row) {
            echo '<li><h3>' . esc_html($row['title']) . (!empty($row['selected']) ? ' <span class="lisun-ai-selected-topic">[' . esc_html__('自动选中', 'lisun-ai-writer') . ']</span>' : '') . '</h3>'
                . '<p><strong>' . esc_html__('价值评分：', 'lisun-ai-writer') . '</strong>' . (int) ($row['value_score'] ?? 0)
                . ' · ' . esc_html($type_labels[$row['topic_type'] ?? ''] ?? __('未分类', 'lisun-ai-writer')) . '</p>'
                . '<p><strong>' . esc_html__('主关键词：', 'lisun-ai-writer') . '</strong>' . esc_html($row['keyword']) . '</p>';
            echo '<p><strong>' . esc_html($labels[$row['recommendation']]) . '</strong> · ' . esc_html($row['intent']) . '</p>';
            echo '<p>' . esc_html($row['reason'] ?? '') . '</p>';
            if (!empty($row['value_reason'])) {
                echo '<p><strong>' . esc_html__('为什么有价值：', 'lisun-ai-writer') . '</strong>' . esc_html($row['value_reason']) . '</p>';
            }
            echo '<p>' . esc_html__('检索来源：', 'lisun-ai-writer') . ' ';
            foreach ((array) ($row['sources'] ?? array()) as $url => $label) {
                echo '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($label) . '</a> ';
            }
            echo '</p>';
            if ($product_id && $row['recommendation'] === 'new' && LISUN_AI_Writer_Capabilities::can_generate()) {
                if ($inline) {
                    echo '<button type="button" class="button aiw-adopt" data-keyword="' . esc_attr($row['keyword']) . '">填入本次关键词</button>';
                } else {
                    echo '<button class="button lisun-generate-btn" data-product-id="' . (int) $product_id
                        . '" data-language="' . esc_attr($language) . '" data-keyword="' . esc_attr($row['keyword']) . '">'
                        . esc_html((new LISUN_AI_Writer_Settings())->get_default_status() === 'publish' ? '采用主关键词生成并发布' : '采用主关键词生成待审草稿') . '</button><span class="lisun-result" aria-live="polite"></span>';
                }
            }
            echo '</li>';
        }
        echo '</ol>';
    }
}
