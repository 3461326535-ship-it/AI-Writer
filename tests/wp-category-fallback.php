<?php
/**
 * Regression test for category product-source mode: generated drafts must not
 * fall back into the product-source category (which would make them products).
 * Run on the disposable WordPress used by wp-smoke.php.
 */

$root = getenv('AIW_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php') || !getenv('AIW_TEST_DB_NAME')) {
    fwrite(STDERR, "Set AIW_WP_ROOT and disposable AIW_TEST_DB_* first.\n");
    exit(2);
}
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if (!is_plugin_active('lisun-ai-writer/lisun-ai-writer.php')) {
    $activation = activate_plugin('lisun-ai-writer/lisun-ai-writer.php');
    if (is_wp_error($activation)) { fwrite(STDERR, $activation->get_error_message()); exit(1); }
}
if (!class_exists('LISUN_AI_Writer_Settings')) {
    require_once WP_PLUGIN_DIR . '/lisun-ai-writer/lisun-ai-writer.php';
}
$tests = 0; $failed = 0;
function cat_check($cond, $name) { global $tests,$failed; $tests++; echo ($cond?'ok: ':'FAIL: ').$name."\n"; if(!$cond)$failed++; }

wp_set_current_user(1);
if (!post_type_exists('products')) {
    register_post_type('products', array('label' => 'Products', 'public' => true));
}
$source = (int) get_option('default_category');
$settings = new LISUN_AI_Writer_Settings();
$settings->set('product_source_mode', 'category');
$settings->set('product_source_category_id', $source);
$settings->set('article_category_id', 0);

$product_id = wp_insert_post(array(
    'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Category Source Product',
    'post_content' => 'A product in the source category.', 'post_category' => array($source),
));
update_post_meta($product_id, 'product-no', 'CAT-1');
update_post_meta($product_id, 'product-description', 'Category source test product.');

$draft = LISUN_AI_Writer_Post_Type::create_article('Category Fallback One', '<p>Body</p>', $product_id, 'en');
cat_check(is_int($draft) && $draft > 0, 'article created with source category fallback case');
$ids = wp_get_post_terms($draft, 'category', array('fields' => 'ids'));
cat_check(!in_array($source, array_map('intval', (array) $ids), true), 'default-category fallback does not assign the product-source category');

$safe_term = wp_insert_term('AI Articles', 'category');
$safe = is_wp_error($safe_term) ? 0 : (int) $safe_term['term_id'];
$draft2 = LISUN_AI_Writer_Post_Type::create_article('Category Fallback Two', '<p>Body</p>', $product_id, 'en');
$ids2 = wp_get_post_terms($draft2, 'category', array('fields' => 'ids'));
cat_check(in_array((int) $safe, array_map('intval', (array) $ids2), true), 'fallback chooses an existing non-source category');
cat_check(!in_array($source, array_map('intval', (array) $ids2), true), 'safe fallback still excludes product-source category');

echo "\n{$tests} category fallback checks, {$failed} failed\n";
exit($failed ? 1 : 0);
