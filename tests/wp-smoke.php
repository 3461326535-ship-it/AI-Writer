<?php
/**
 * Full WordPress smoke test. Run against a disposable WordPress install with
 * this plugin copied to wp-content/plugins/lisun-ai-writer. Never run against
 * production data.
 *
 * Usage: AIW_WP_ROOT=/path/to/wp php tests/wp-smoke.php
 */

$wp_root = getenv('AIW_WP_ROOT');
if (!$wp_root || !is_file($wp_root . '/wp-load.php')) {
    fwrite(STDERR, "Set AIW_WP_ROOT to a disposable WordPress root.\n");
    exit(2);
}
require $wp_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$tests = 0;
$failed = 0;
function smoke_check($cond, $name) {
    global $tests, $failed;
    $tests++;
    echo ($cond ? 'ok: ' : 'FAIL: ') . $name . "\n";
    if (!$cond) $failed++;
}

$plugin = 'lisun-ai-writer/lisun-ai-writer.php';
if (!is_plugin_active($plugin)) {
    $activated = activate_plugin($plugin);
    smoke_check(!is_wp_error($activated), 'plugin activates cleanly');
    if (is_wp_error($activated)) { exit(1); }
}
if (wp_get_theme()->get_stylesheet() === '' || !wp_get_theme()->exists()) {
    switch_theme('twentytwentyfive');
}
wp_set_current_user(1);

smoke_check(get_role('administrator')->has_cap('manage_lisun_ai_writer'), 'administrator receives management capability');
smoke_check(get_role('administrator')->has_cap('generate_lisun_ai_articles'), 'administrator receives generation capability');
$contributor_id = wp_create_user('aiw_contrib_' . wp_rand(), 'TestPass!23456', 'contrib_' . wp_rand() . '@example.test');
$contributor = get_userdata($contributor_id);
if ($contributor) {
    $contributor->set_role('contributor');
    smoke_check(user_can($contributor_id, 'edit_posts'), 'contributor has ordinary edit_posts');
    smoke_check(!user_can($contributor_id, 'manage_lisun_ai_writer'), 'contributor cannot manage plugin');
    smoke_check(!user_can($contributor_id, 'generate_lisun_ai_articles'), 'contributor cannot enqueue generation');
}
wp_set_current_user(1);

smoke_check(LISUN_AI_Writer_DB::verify_schema(), 'plugin schema exists and verifies after activation');

register_post_type('products', array('label' => 'Products', 'public' => true, 'supports' => array('title', 'editor')));
$product_id = wp_insert_post(array(
    'post_type' => 'products',
    'post_status' => 'publish',
    'post_title' => 'Widget Testing Instrument',
    'post_content' => '',
), true);
if (is_wp_error($product_id)) { fwrite(STDERR, $product_id->get_error_message()); exit(1); }
update_post_meta($product_id, 'product-no', 'WT-100');
update_post_meta($product_id, 'product-description', 'The WT-100 Widget Testing Instrument measures response time from 1 ms to 500 ms with a rated accuracy of 1 percent. It is intended for laboratory bench testing.');

$settings = new LISUN_AI_Writer_Settings();
$settings->set_all(array(
    'default_provider' => 'openai',
    'openai_api_key' => 'sk-smoke-test-key',
    'deepseek_api_key' => '',
    'default_language' => 'en',
    'default_status' => 'draft',
    'article_min_words' => 100,
    'article_max_words' => 400,
    'default_temperature' => 0.2,
    'default_top_p' => 0.9,
    'default_max_tokens' => 4096,
    'seo_metadata_enabled' => true,
    'enable_logging' => true,
    'auto_restart_after_complete' => false,
    'worker_enabled' => true,
    'article_category_id' => (int) get_option('default_category'),
    'pricing_rules' => array('openai' => array('gpt-4o-mini' => array('input' => 1, 'output' => 2))),
    'daily_budget_cny' => 0,
    'monthly_budget_cny' => 0,
    // Exactly one admitted job must still be allowed to make its paid calls.
    'daily_job_limit' => 1,
    'monthly_job_limit' => 1,
));

$group_id = LISUN_AI_Writer_Product_Group::create(array('name' => 'Smoke Group ' . wp_rand(), 'keywords' => 'Widget Testing', 'description' => ''));
smoke_check(is_int($group_id) && $group_id > 0, 'group can be created');
smoke_check(LISUN_AI_Writer_Product_Group::add_product($group_id, $product_id), 'product is added to group');
LISUN_AI_Writer_Product_Group::update($group_id, array(
    'cron_enabled' => 1,
    'cron_interval' => 'every10minutes',
    'cron_max_posts' => 0,
    'ai_provider' => 'openai',
    'ai_model' => 'gpt-4o-mini',
    'ai_temperature' => 0.2,
    'ai_top_p' => 0.9,
    'ai_max_tokens' => 4096,
));
$group = LISUN_AI_Writer_Product_Group::get($group_id);
smoke_check(is_object($group) && (int) $group->id === $group_id, 'Product_Group::get returns the stored group');
smoke_check(is_wp_error(LISUN_AI_Writer_Job_Service::resolve_provider_model(array('ai_provider' => 'openai', 'ai_model' => 'deepseek-chat'))), 'cross-provider model pair is rejected');

$good_html = '<h2>Abstract</h2><p>Widget Testing is essential for reliable laboratory measurements and consistent product verification in electronics development.</p>'
    . '<h2>1. Introduction</h2><p>The WT-100 Widget Testing Instrument measures response time from 1 ms to 500 ms with a rated accuracy of 1 percent. A documented bench procedure helps engineers compare measurements consistently.</p>'
    . '<h2>2. Technical Principles</h2><p>Operators should warm up the instrument, verify the test leads and confirm the expected range before recording results. Keep ambient conditions stable and repeat each reading three times to check repeatability in the laboratory.</p>'
    . '<h2>3. Practical Application</h2><p>During incoming inspection, technicians can record response time for each sample and review results against the approved test plan. Clear notes about fixtures, settings and calibration reduce uncertainty when another engineer repeats the work later.</p>'
    . '<h2>4. Conclusion</h2><p>Widget Testing becomes more consistent when the team follows a written procedure, records every setting and reviews outliers carefully before releasing a report. The WT-100 provides a practical bench measurement reference for this workflow.</p>';
$article_payload = array(
    'title' => 'Widget Testing: A Practical Laboratory Guide',
    'html' => $good_html,
    'claims' => array(
        array('text' => 'The "WT-100" measures response time from 1 ms to 500 ms', 'evidence_ids' => array('E3')),
        array('text' => 'The product model is WT-100', 'evidence_ids' => array('E2')),
    ),
    'used_evidence_ids' => array('E2', 'E3'),
);
$GLOBALS['aiw_smoke_http'] = array();
add_filter('pre_http_request', function ($preempt, $args, $url) use ($article_payload) {
    if (strpos($url, 'api.openai.com') === false) {
        return $preempt;
    }
    $body = json_decode($args['body'], true);
    $system = isset($body['messages'][0]['content']) ? $body['messages'][0]['content'] : '';
    $GLOBALS['aiw_smoke_http'][] = array('url' => $url, 'args' => $args, 'body' => $body);
    if (stripos($system, 'SEO specialist') !== false) {
        $content = wp_json_encode(array('meta_title' => 'Widget Testing Guide', 'meta_description' => 'A practical guide to Widget Testing with the WT-100.', 'focus_keyword' => 'Widget Testing'));
        $usage = array('prompt_tokens' => 30, 'completion_tokens' => 20, 'total_tokens' => 50);
    } else {
        $content = wp_json_encode($article_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $usage = array('prompt_tokens' => 100, 'completion_tokens' => 300, 'total_tokens' => 400);
    }
    return array(
        'headers' => array(), 'body' => wp_json_encode(array(
            'id' => 'chatcmpl-smoke', 'object' => 'chat.completion', 'created' => time(), 'model' => 'gpt-4o-mini',
            'choices' => array(array('index' => 0, 'message' => array('role' => 'assistant', 'content' => $content), 'finish_reason' => 'stop')),
            'usage' => $usage,
        )), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null,
    );
}, 10, 3);

$scheduler = new LISUN_AI_Writer_Group_Scheduler();
$due = $scheduler->get_due_groups();
smoke_check(count($due) === 1 && (int) $due[0]['id'] === $group_id, 'due group is now selected as an array');

$plugin_obj = LISUN_AI_Writer::get_instance();
$generator = $plugin_obj->get_article_generator();
$cron = new LISUN_AI_Writer_Cron($generator, $scheduler);
$results = $cron->execute();
smoke_check(count($results) === 1 && $results[0]['status'] === 'queued', 'due-group tick enqueues exactly one job');
smoke_check(count($GLOBALS['aiw_smoke_http']) === 0, 'scheduler tick makes no API call itself');

$run = LISUN_AI_Writer_Job_Service::run_next($generator);
smoke_check(isset($run['status']) && $run['status'] === 'succeeded', 'worker runs one job with mocked OpenAI response');
smoke_check(count($GLOBALS['aiw_smoke_http']) === 2, 'article + SEO calls both use the configured provider');
$call1 = $GLOBALS['aiw_smoke_http'][0];
smoke_check($call1['url'] === 'https://api.openai.com/v1/chat/completions', 'provider endpoint is the OpenAI endpoint');
smoke_check(($call1['args']['headers']['Authorization'] ?? '') === 'Bearer sk-smoke-test-key', 'first request uses one clean key');
smoke_check(isset($call1['body']['top_p']) && $call1['body']['top_p'] > 0, 'top_p is forwarded to provider');
$user_prompt = $call1['body']['messages'][1]['content'] ?? '';
smoke_check(strpos($user_prompt, '[E1]') !== false, 'prompt includes evidence IDs');
smoke_check(strpos($call1['body']['messages'][0]['content'], 'used_evidence_ids') !== false, 'prompt requests structured JSON');

$job_row = LISUN_AI_Writer_Job_Repository::get($run['job_id']);
smoke_check($job_row && $job_row->status === 'succeeded' && (int) $job_row->post_id > 0, 'job is marked succeeded with post id');
$post_id = (int) $job_row->post_id;
$post = get_post($post_id);
smoke_check($post && $post->post_type === 'post', 'generated post exists with configured post type');
smoke_check($post->post_status === 'draft', 'job creates only a draft, never publishes');
smoke_check((int) get_post_meta($post_id, '_lisun_job_id', true) === (int) $run['job_id'], 'post is linked to job for idempotent retries');
smoke_check((int) get_post_meta($post_id, '_lisun_group_id', true) === (int) $group_id, 'post records producing group');
smoke_check(get_post_meta($post_id, '_lisun_review_status', true) === 'pending_review', 'draft is marked pending review');
smoke_check(strpos($post->post_content, '<script') === false, 'stored post content has no script');
smoke_check(get_post_meta($post_id, '_lisun_seo_status', true) === 'ai', 'SEO metadata generated through same job');
smoke_check(get_post_meta($post_id, '_lisun_focus_keyword', true) === 'Widget Testing', 'focus keyword remains the deterministic target');
smoke_check((int) get_post_meta($post_id, '_lisun_word_count', true) > 0, 'word count quality check was recorded');
smoke_check(get_post_meta($post_id, '_lisun_provider', true) === 'openai', 'actual provider recorded on draft');
$claims_meta = get_post_meta($post_id, '_lisun_claims', true);
$decoded_claims = json_decode($claims_meta, true);
smoke_check(is_array($decoded_claims) && isset($decoded_claims[0]['text']) && strpos($decoded_claims[0]['text'], '"WT-100"') !== false, 'claim JSON with escaped quotes round-trips through postmeta');

// A newly admitted job already counts toward the quota; it must still finish.
$second_product = wp_insert_post(array('post_type' => 'products', 'post_status' => 'publish', 'post_title' => 'Quota Product'));
update_post_meta($second_product, 'product-no', 'QP-2');
update_post_meta($second_product, 'product-description', 'A second product used by the quota regression test.');
$quota_block = LISUN_AI_Writer_Job_Service::enqueue_manual($second_product, 'en');
smoke_check(is_wp_error($quota_block) && $quota_block->get_error_code() === 'job_limit_exceeded', 'admission quota blocks the next new job');
$settings->set_all(array('daily_job_limit' => 0, 'monthly_job_limit' => 0, 'article_min_words' => 100));

global $wpdb;
$calls_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_API_CALLS);
$calls = $wpdb->get_results("SELECT * FROM {$calls_table} ORDER BY id ASC");
smoke_check(count($calls) === 2, 'API ledger has exactly two rows for article and SEO');
smoke_check((int) $calls[0]->total_tokens === 400 && (int) $calls[1]->total_tokens === 50, 'ledger stores separate article and SEO tokens without duplication');
smoke_check($calls[0]->operation === 'article' && $calls[1]->operation === 'seo', 'ledger records operation types');
smoke_check((float) $calls[0]->estimated_cost_cny > 0, 'ledger estimates cost from configured input/output pricing');
$stats = LISUN_AI_Writer_Logger::get_stats();
smoke_check($stats['total_calls'] === 2 && $stats['total_tokens'] === 450, 'dashboard stats use ledger calls/tokens');
smoke_check($stats['success'] === 1 && $stats['error_rate'] == 0, 'dashboard job success and API error rate are distinct');

// Completion with auto-restart disabled must stop permanently.
LISUN_AI_Writer_Product_Group::update($group_id, array('last_scheduled_at_utc' => '2000-01-01 00:00:00'));
$results2 = $cron->execute();
$group_after = LISUN_AI_Writer_Product_Group::get($group_id);
smoke_check(!empty($group_after->cycle_completed_at_utc), 'finished cycle is marked complete and stops');
$results3 = $cron->execute();
smoke_check(empty($results3), 'completed group is not scheduled again');
smoke_check(count($GLOBALS['aiw_smoke_http']) === 2, 'stopped cycle makes no additional API calls');

// Duplicate manual click is idempotent while active; completed target requires explicit force.
$manual = LISUN_AI_Writer_Job_Service::enqueue_manual($product_id, 'en');
smoke_check(is_wp_error($manual) && $manual->get_error_code() === 'already_generated', 'ordinary manual generation refuses silent duplicate');
$manual_force = LISUN_AI_Writer_Job_Service::enqueue_manual($product_id, 'en', array('force' => true));
smoke_check(is_array($manual_force) && !empty($manual_force['job_id']), 'explicit forced regeneration enqueues a new draft');
$again = LISUN_AI_Writer_Job_Service::enqueue_manual($product_id, 'en', array('force' => true));
smoke_check(is_array($again) && !empty($again['existing']) && (int) $again['job_id'] === (int) $manual_force['job_id'], 'double click returns same active job instead of duplicating');
LISUN_AI_Writer_Job_Service::cancel_job($manual_force['job_id']);

// Existing queue work must be recovered/woken even when no group is due.
wp_clear_scheduled_hook(LISUN_AI_Writer_Job_Service::WORKER_HOOK);
$orphan = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'product_id' => $second_product,
    'language' => 'zh',
    'trigger_type' => 'manual',
    'requested_by' => 1,
    'provider' => 'openai',
    'model' => 'gpt-4o-mini',
    'config' => array('language' => 'zh', 'provider' => 'openai', 'model' => 'gpt-4o-mini'),
    'max_attempts' => 3,
));
smoke_check(is_int($orphan), 'orphan queued job inserted for wake test');
smoke_check(wp_next_scheduled(LISUN_AI_Writer_Job_Service::WORKER_HOOK) === false, 'no worker event is scheduled before the periodic tick');
$cron->execute();
smoke_check(wp_next_scheduled(LISUN_AI_Writer_Job_Service::WORKER_HOOK) !== false, 'periodic tick re-arms worker for an existing queued job even without due groups');
$claimed_orphan = LISUN_AI_Writer_Job_Repository::claim_next(300);
smoke_check($claimed_orphan && (int) $claimed_orphan->id === (int) $orphan, 'orphan job can be claimed');
$jobs_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_JOBS);
$wpdb->update($jobs_table, array('lease_expires_at_utc' => '2000-01-01 00:00:00'), array('id' => (int) $orphan));
wp_clear_scheduled_hook(LISUN_AI_Writer_Job_Service::WORKER_HOOK);
$cron->execute();
$orphan_after = LISUN_AI_Writer_Job_Repository::get($orphan);
smoke_check($orphan_after && $orphan_after->status === 'retry_wait', 'periodic tick recovers an expired running lease');
smoke_check(wp_next_scheduled(LISUN_AI_Writer_Job_Service::WORKER_HOOK) !== false, 'periodic tick re-arms worker for a recovered job');
LISUN_AI_Writer_Job_Service::cancel_job($orphan);
wp_clear_scheduled_hook(LISUN_AI_Writer_Job_Service::WORKER_HOOK);

// Processed status set must match the server's duplicate predicate.
$private_id = wp_insert_post(array('post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Private product article'));
update_post_meta($private_id, '_lisun_product_id', $second_product);
update_post_meta($private_id, '_lisun_language', 'en');
$future_id = wp_insert_post(array('post_type' => 'post', 'post_status' => 'future', 'post_title' => 'Scheduled product article', 'post_date' => gmdate('Y-m-d H:i:s', time() + 86400)));
update_post_meta($future_id, '_lisun_product_id', $second_product);
update_post_meta($future_id, '_lisun_language', 'en');
$processed_ids = (new LISUN_AI_Writer_Product_Fetcher())->get_processed_product_ids('en');
smoke_check(in_array((int) $second_product, $processed_ids, true), 'processed-ID query includes private/future articles so JS offers regeneration');

// Sanitizer and media shortcode checks use the real WordPress implementations.
$dirty = '<h2>Heading</h2><p onclick="evil()">Body</p><script>alert(1)</script><a href="javascript:alert(1)">bad</a>';
$clean = LISUN_AI_Writer_Content_Validator::sanitize_html($dirty);
smoke_check(stripos($clean, '<script') === false && stripos($clean, 'onclick') === false && stripos($clean, 'javascript:') === false, 'real wp_kses strips executable HTML');
$video = do_shortcode('[lisun_ai_video platform="youtube" id="abcDEF12345"]');
smoke_check(strpos($video, '<iframe') !== false && strpos($video, 'youtube.com/embed/abcDEF12345') !== false, 'video shortcode renders an iframe');
smoke_check(strpos($video, '<script') === false && strpos($video, 'loading="lazy"') !== false, 'video shortcode has lazy iframe and no inline script');

echo "\n{$tests} WordPress smoke checks, {$failed} failed\n";
exit($failed ? 1 : 0);
