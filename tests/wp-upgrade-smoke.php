<?php
/**
 * Verify a v2.7 -> v2.8 upgrade on a disposable WordPress database.
 * Run after tests/wp-upgrade-seed.php and copying the new plugin files in.
 */

$root = getenv('AIW_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php') || !getenv('AIW_TEST_DB_NAME')) {
    fwrite(STDERR, "Set AIW_WP_ROOT and disposable AIW_TEST_DB_* first.\n");
    exit(2);
}
require $root . '/wp-load.php';

$tests = 0; $failed = 0;
function up_check($cond, $name) { global $tests,$failed; $tests++; echo ($cond?'ok: ':'FAIL: ').$name."\n"; if(!$cond)$failed++; }

up_check(get_option('lisun_ai_writer_db_version') === LISUN_AI_Writer_DB::DB_VERSION, 'DB version advances only after verified migration');
up_check(LISUN_AI_Writer_DB::verify_schema(), 'new tables/columns/indexes exist after upgrade');
up_check(get_role('administrator')->has_cap('manage_lisun_ai_writer'), 'upgrade grants capability to administrators');

global $wpdb;
$groups_table = $wpdb->prefix . 'lisun_ai_writer_groups';
$group = $wpdb->get_row("SELECT * FROM {$groups_table} ORDER BY id ASC LIMIT 1");
up_check($group && $group->name === 'Legacy Group', 'existing group data is preserved');
up_check($group && $group->ai_provider === 'openai' && $group->ai_model === 'gpt-4o-mini', 'legacy model-only group is resolved to provider+model');
up_check($group && (int) $group->cycle_no === 1, 'new cycle counter starts at one');
up_check($group && $group->last_scheduled_at_utc === '2026-12-16 04:00:00', 'legacy local cron time is converted to UTC');

$settings = get_option('lisun_ai_writer_settings', array());
up_check(empty($settings['external_cron_token']), 'raw legacy cron token is removed from options');
up_check(($settings['external_cron_token_hash'] ?? '') === hash('sha256', 'legacy-token-123456'), 'legacy cron token is retained as a SHA-256 hash');
up_check(($settings['default_status'] ?? '') === 'publish', 'configured publish setting is preserved during upgrades');

$product = $wpdb->get_row("SELECT ID FROM {$wpdb->posts} WHERE post_type='products' ORDER BY ID ASC LIMIT 1");
$pid = $product ? (int) $product->ID : 0;
$articles = get_posts(array('post_type' => 'post', 'post_status' => 'draft', 'numberposts' => 5, 'meta_key' => '_lisun_product_id', 'meta_value' => $pid));
$article = $articles ? $articles[0] : null;
$gid = $group ? (int) $group->id : 0;
up_check($article && (int) get_post_meta($article->ID, '_lisun_group_id', true) === $gid, 'legacy article is attributed to its unique group');

$resolved = LISUN_AI_Writer_Job_Service::resolve_provider_model(array('ai_provider' => $group->ai_provider, 'ai_model' => $group->ai_model));
up_check(!is_wp_error($resolved) && $resolved['provider'] === 'openai', 'migrated group resolves to a valid provider');
$scheduler = new LISUN_AI_Writer_Group_Scheduler();
$due = $scheduler->get_due_groups();
up_check(count($due) === 0, 'recently run migrated group is not immediately due again');

echo "\n{$tests} upgrade checks, {$failed} failed\n";
exit($failed ? 1 : 0);
