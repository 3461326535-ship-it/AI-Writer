<?php
/**
 * Seed a disposable WordPress with the v2.7 plugin/schema before swapping in
 * the new plugin build and running tests/wp-upgrade-smoke.php.
 */

$root = getenv('AIW_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php') || !getenv('AIW_TEST_DB_NAME')) {
    fwrite(STDERR, "Set AIW_WP_ROOT and disposable AIW_TEST_DB_* first.\n");
    exit(2);
}
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$plugin = 'lisun-ai-writer/lisun-ai-writer.php';
$result = activate_plugin($plugin);
if (is_wp_error($result)) { fwrite(STDERR, $result->get_error_message()); exit(1); }
wp_set_current_user(1);
update_option('timezone_string', 'Asia/Shanghai');

register_post_type('products', array('label' => 'Products', 'public' => true));
$pid = wp_insert_post(array('post_type' => 'products', 'post_status' => 'publish', 'post_title' => 'Upgrade Smoke Product'));
update_post_meta($pid, 'product-no', 'UP-1');
update_post_meta($pid, 'product-description', 'An upgrade smoke-test product.');

$gid = LISUN_AI_Writer_Product_Group::create(array('name' => 'Legacy Group', 'keywords' => 'legacy keyword'));
LISUN_AI_Writer_Product_Group::add_product($gid, $pid);
LISUN_AI_Writer_Product_Group::update($gid, array(
    'cron_enabled' => 1,
    'ai_provider' => '',
    'ai_model' => 'gpt-4o-mini',
    'cron_interval' => 'daily',
));
global $wpdb;
$wpdb->update($wpdb->prefix . 'lisun_ai_writer_groups', array('cron_last_run' => '2026-12-16 12:00:00'), array('id' => $gid));

$post = wp_insert_post(array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Legacy Article'));
update_post_meta($post, '_lisun_product_id', $pid);
update_post_meta($post, '_lisun_language', 'en');

$settings = get_option('lisun_ai_writer_settings', array());
$settings['external_cron_token'] = 'legacy-token-123456';
$settings['default_status'] = 'publish';
update_option('lisun_ai_writer_settings', $settings);

echo "seeded product={$pid} group={$gid} article={$post} version=" . get_option('lisun_ai_writer_db_version') . "\n";
