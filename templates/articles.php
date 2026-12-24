<?php
if (!defined('ABSPATH')) exit;

$statuses = array(
    '' => __('全部状态', 'lisun-ai-writer'),
    'review' => __('待审核（草稿及待审）', 'lisun-ai-writer'),
    'publish' => __('已发布', 'lisun-ai-writer'),
    'future' => __('定时发布', 'lisun-ai-writer'),
    'private' => __('私密', 'lisun-ai-writer'),
);
$state = sanitize_key($_GET['state'] ?? '');
if (!isset($statuses[$state])) $state = '';
$language = sanitize_key($_GET['lang'] ?? '');
$product = absint($_GET['product_id'] ?? 0);
$source = sanitize_key($_GET['source'] ?? '');
$search = sanitize_text_field(wp_unslash($_GET['q'] ?? ''));
$month = sanitize_text_field(wp_unslash($_GET['month'] ?? ''));
$number = max(1, (int) ($_GET['paged'] ?? 1));
$args = self::article_args($state);
$args['paged'] = $number;
$args['s'] = $search;
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $args['m'] = str_replace('-', '', $month);
}
if ($product) {
    $args['meta_query'][0] = array('key' => '_lisun_product_id', 'value' => $product);
}
if (in_array($source, array('manual', 'cron'), true)) $args['meta_query'][] = array('key' => '_lisun_generated_by', 'value' => $source);
if (in_array($language, array('zh', 'en'), true)) {
    $args['meta_query'][] = array('key' => '_lisun_language', 'value' => $language);
}
$query = new WP_Query($args);
$sources = array('manual' => '手动创作', 'cron' => '自动计划');
?>
<div class="wrap lisun-ai-writer-wrap">
    <h1><?php esc_html_e('文章管理', 'lisun-ai-writer'); ?></h1>
    <form method="get" class="lisun-filter-form">
        <input type="hidden" name="page" value="lisun-ai-writer-articles">
        <label>搜索 <input type="search" name="q" value="<?php echo esc_attr($search); ?>"></label>
        <label>产品 ID <input class="small-text" type="number" min="1" name="product_id" value="<?php echo $product ?: ''; ?>"></label>
        <?php foreach (array('state' => array($statuses, $state), 'source' => array(array('' => '全部来源') + $sources, $source), 'lang' => array(array('' => '全部语言', 'zh' => '中文', 'en' => '英文'), $language)) as $key => list($options, $current)): ?>
            <select name="<?php echo esc_attr($key); ?>" aria-label="<?php echo esc_attr(reset($options)); ?>">
                <?php foreach ($options as $value => $label): ?>
                    <option value="<?php echo esc_attr($value); ?>" <?php selected($current, $value); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
        <?php endforeach; ?>
        <label>月份 <input type="month" name="month" value="<?php echo esc_attr($month); ?>"></label>
        <button class="button button-primary">筛选</button>
        <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-articles')); ?>">清除筛选</a>
    </form>
    <p>共 <?php echo (int) $query->found_posts; ?> 篇 · 在 WordPress 编辑器中审核和发布</p>
    <div class="lisun-product-table-wrap">
    <table class="widefat striped">
        <thead><tr><th>文章</th><th>关联产品</th><th>主关键词</th><th>来源</th><th>语言</th><th>日期</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
        <?php if (!$query->posts): ?><tr><td colspan="8">没有匹配的文章。</td></tr><?php endif; ?>
        <?php foreach ($query->posts as $article):
            $id = $article->ID;
            if (!current_user_can('edit_post', $id)) continue;
            $pid = (int) get_post_meta($id, '_lisun_product_id', true);
            $origin = get_post_meta($id, '_lisun_generated_by', true);
            $review = in_array($article->post_status, array('draft', 'pending'), true);
            ?>
            <tr>
                <td><strong><?php echo esc_html(get_the_title($id) ?: '#' . $id); ?></strong></td>
                <td><?php echo esc_html(current_user_can('read_post', $pid) ? get_the_title($pid) : '#' . $pid); ?></td>
                <td><?php echo esc_html(get_post_meta($id, '_lisun_target_keyword', true)); ?></td>
                <td><?php echo esc_html($sources[$origin] ?? '—'); ?></td>
                <td><?php echo esc_html(strtoupper(get_post_meta($id, '_lisun_language', true))); ?></td>
                <td><?php echo esc_html(get_the_date('Y-m-d', $id)); ?></td>
                <td><?php echo esc_html(get_post_status_object($article->post_status)->label); ?></td>
                <td><a class="button button-small" href="<?php echo esc_url(get_edit_post_link($id)); ?>"><?php echo $review ? '审核' : '编辑'; ?></a>
                    <a href="<?php echo esc_url(get_preview_post_link($id)); ?>" target="_blank" rel="noopener">预览</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php echo wp_kses_post(paginate_links(array('base' => add_query_arg('paged', '%#%'), 'current' => $number, 'total' => $query->max_num_pages))); ?>
</div>
