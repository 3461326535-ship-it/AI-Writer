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

// Group cap includes queued/running/retrying reservations, not just finished posts.
$cap_group_id = LISUN_AI_Writer_Product_Group::create(array('name' => 'Cap Group ' . wp_rand(), 'keywords' => 'Widget Testing'));
$cap_product_one = wp_insert_post(array('post_type' => 'products', 'post_status' => 'publish', 'post_title' => 'Cap Product One'));
$cap_product_two = wp_insert_post(array('post_type' => 'products', 'post_status' => 'publish', 'post_title' => 'Cap Product Two'));
foreach (array($cap_product_one => 'CAP-1', $cap_product_two => 'CAP-2') as $cpid => $model) {
    update_post_meta($cpid, 'product-no', $model);
    update_post_meta($cpid, 'product-description', 'A capped product for the reservation test.');
}
LISUN_AI_Writer_Product_Group::add_product($cap_group_id, $cap_product_one);
LISUN_AI_Writer_Product_Group::update($cap_group_id, array(
    'cron_enabled' => 1, 'cron_interval' => 'every10minutes', 'cron_max_posts' => 1,
    'ai_provider' => 'openai', 'ai_model' => 'gpt-4o-mini', 'ai_temperature' => 0.2, 'ai_top_p' => 0.9, 'ai_max_tokens' => 4096,
));
$cap_tick = $cron->execute();
smoke_check(count($cap_tick) === 1 && $cap_tick[0]['status'] === 'queued' && (int) $cap_tick[0]['product_id'] === (int) $cap_product_one, 'cap group admits its first product');
$cap_job = (int) $cap_tick[0]['job_id'];
$cap_claim = LISUN_AI_Writer_Job_Repository::claim_next(300);
smoke_check($cap_claim && (int) $cap_claim->id === $cap_job, 'cap job is claimed');
LISUN_AI_Writer_Job_Repository::mark_retry($cap_job, $cap_claim->lease_owner, 'rate_limited', 'smoke retry', 0);
LISUN_AI_Writer_Product_Group::add_product($cap_group_id, $cap_product_two);
LISUN_AI_Writer_Product_Group::update($cap_group_id, array('last_scheduled_at_utc' => '2000-01-01 00:00:00'));
$due_while_waiting = $scheduler->get_due_groups();
$cap_due = false;
foreach ($due_while_waiting as $dg) {
    if ((int) $dg['id'] === (int) $cap_group_id) $cap_due = true;
}
smoke_check(!$cap_due, 'group cap counts a retry-waiting job and does not admit another product');
$jobs_before_cap_tick = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_ai_writer_jobs");
$ticks_while_waiting = $cron->execute();
smoke_check(empty($ticks_while_waiting), 'capped group tick admits nothing while its slot is reserved');
$jobs_after_cap_tick = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_ai_writer_jobs");
smoke_check($jobs_before_cap_tick === $jobs_after_cap_tick, 'no second queued job while retry reservation holds the slot');
$cap_run = LISUN_AI_Writer_Job_Service::run_next($generator);
smoke_check(isset($cap_run['status']) && $cap_run['status'] === 'succeeded', 'waiting job succeeds after retry');
LISUN_AI_Writer_Product_Group::update($cap_group_id, array('last_scheduled_at_utc' => '2000-01-01 00:00:00'));
$due_after_cap_success = $scheduler->get_due_groups();
$cap_due_after = false;
foreach ($due_after_cap_success as $dg) {
    if ((int) $dg['id'] === (int) $cap_group_id) $cap_due_after = true;
}
smoke_check(!$cap_due_after, 'group cap still holds after the one generated article is counted');
$cron->execute();
$second_product_jobs = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_ai_writer_jobs WHERE product_id=%d AND language='en'", $cap_product_two));
smoke_check($second_product_jobs === 0, 'over-limit second product never gets a job');

// Duplicate manual click is idempotent while active; completed target requires explicit force.
$manual = LISUN_AI_Writer_Job_Service::enqueue_manual($product_id, 'en');
smoke_check(is_wp_error($manual) && $manual->get_error_code() === 'already_generated', 'ordinary manual generation refuses silent duplicate');
$original_keywords = get_post_meta($product_id, '_lisun_ai_keywords', true);
$manual_force = LISUN_AI_Writer_Job_Service::enqueue_manual($product_id, 'en', array('force' => true, 'keyword' => 'One-time test'));
smoke_check(is_array($manual_force) && !empty($manual_force['job_id']), 'explicit forced regeneration enqueues a new draft');
$manual_job = LISUN_AI_Writer_Job_Repository::get($manual_force['job_id']);
smoke_check(json_decode($manual_job->config_snapshot, true)['target_keyword'] === 'One-time test'
    && get_post_meta($product_id, '_lisun_ai_keywords', true) === $original_keywords, 'one-time keyword only changes the manual job');
$again = LISUN_AI_Writer_Job_Service::enqueue_manual($product_id, 'en', array('force' => true));
smoke_check(is_array($again) && !empty($again['existing']) && (int) $again['job_id'] === (int) $manual_force['job_id'], 'double click returns same active job instead of duplicating');
LISUN_AI_Writer_Job_Service::cancel_job($manual_force['job_id']);

// ---------- Retry resumes a linked draft without overwriting human edits ----------
$resume_config = array(
    'language' => 'zh', 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'temperature' => 0.2, 'top_p' => 0.9, 'max_tokens' => 4096, 'target_keyword' => 'Widget Testing',
);
$resume_job = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'group_id' => null, 'product_id' => $product_id, 'language' => 'zh', 'cycle_no' => null,
    'trigger_type' => 'manual', 'requested_by' => 1, 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'config' => $resume_config, 'max_attempts' => 3,
));
$resume_claim = LISUN_AI_Writer_Job_Repository::claim_next(300);
smoke_check($resume_claim && (int) $resume_claim->id === (int) $resume_job, 'resume test job is claimed by first worker');
$old_resume_owner = $resume_claim->lease_owner;
$wrong_owner_attempt = LISUN_AI_Writer_Post_Type::create_article(
    'Stale Worker Unauthorized Draft', '<p>This must never be stored.</p>', $product_id, 'zh',
    'draft', 'manual', array(), null, null, 'Widget Testing', (int) $resume_job, 0, 0, 1, array(), 'not-the-lease-owner'
);
smoke_check(is_wp_error($wrong_owner_attempt) && $wrong_owner_attempt->get_error_code() === 'lease_lost', 'worker without the live lease cannot create a job draft');
smoke_check(LISUN_AI_Writer_Post_Type::find_by_job_id((int) $resume_job) === 0, 'rejected stale worker leaves no article behind');
$resume_draft = LISUN_AI_Writer_Post_Type::create_article(
    'Widget Testing Resume Draft', '<p>Original generated body for resume.</p>', $product_id, 'zh',
    'draft', 'manual', array('model' => 'gpt-4o-mini'), null, null, 'Widget Testing', (int) $resume_job, 0, 0, 1, array(), $old_resume_owner
);
smoke_check(is_int($resume_draft) && $resume_draft > 0, 'live lease owner can create the linked draft checkpoint');
$before_resume_post = get_post($resume_draft);
$overwrite_attempt = LISUN_AI_Writer_Post_Type::create_article(
    'Widget Testing Overwrite Attempt', '<p>Second create must not replace the saved draft.</p>', $product_id, 'zh',
    'draft', 'manual', array(), null, null, 'Widget Testing', (int) $resume_job, 0, 0, 1, array(), $old_resume_owner
);
smoke_check(is_wp_error($overwrite_attempt) && $overwrite_attempt->get_error_code() === 'article_checkpoint_exists', 'second create_article for the same job refuses to overwrite the saved draft');
$after_overwrite_attempt = get_post($resume_draft);
smoke_check($after_overwrite_attempt->post_title === $before_resume_post->post_title && $after_overwrite_attempt->post_content === $before_resume_post->post_content, 'saved draft title and body survive a duplicate create_article call');
smoke_check(LISUN_AI_Writer_Job_Repository::mark_retry((int) $resume_job, $old_resume_owner, 'lease_expired', 'simulate timeout', 0) === 'retry_wait', 'first worker stops owning job after simulated timeout');
$new_resume_claim = LISUN_AI_Writer_Job_Repository::claim_next(300);
smoke_check($new_resume_claim && (int) $new_resume_claim->id === (int) $resume_job && $new_resume_claim->lease_owner !== $old_resume_owner, 'new worker takes over the same job with a new lease token');
$requests_before_resume = count($GLOBALS['aiw_smoke_http']);
$old_resume_options = array_merge($resume_config, array(
    'job_id' => (int) $resume_job, 'attempt' => 1, 'product_id' => $product_id,
    'requested_by' => 1, 'group_id' => 0, 'cycle_no' => 0, 'lease_owner' => $old_resume_owner,
));
$stale_result = $generator->generate($product_id, 'zh', 'draft', 'manual', $old_resume_options);
smoke_check(is_wp_error($stale_result) && $stale_result->get_error_code() === 'lease_lost', 'old worker returning after takeover is rejected with lease_lost');
smoke_check(count($GLOBALS['aiw_smoke_http']) === $requests_before_resume, 'stale worker makes no API request after losing its lease');
$after_stale_post = get_post($resume_draft);
smoke_check($after_stale_post->post_title === $before_resume_post->post_title && $after_stale_post->post_content === $before_resume_post->post_content, 'stale worker cannot alter the draft title or body');
$resume_options = array_merge($resume_config, array(
    'job_id' => (int) $resume_job, 'attempt' => 2, 'product_id' => $product_id,
    'requested_by' => 1, 'group_id' => 0, 'cycle_no' => 0, 'lease_owner' => $new_resume_claim->lease_owner,
));
$resumed = $generator->generate($product_id, 'zh', 'draft', 'manual', $resume_options);
smoke_check(is_array($resumed) && !empty($resumed['resumed']), 'retry with linked draft resumes from checkpoint');
smoke_check(count($GLOBALS['aiw_smoke_http']) === $requests_before_resume + 1, 'resume skips main article API and only performs missing SEO step');
$all_resume_reqs = $GLOBALS['aiw_smoke_http'];
$last_resume_req = end($all_resume_reqs);
$last_resume_system = $last_resume_req['body']['messages'][0]['content'] ?? '';
if (!(strpos($last_resume_system, 'meta_title') !== false && strpos($last_resume_system, 'used_evidence_ids') === false)) {
    echo '  resume last system prefix: ' . substr(str_replace("\n", ' ', $last_resume_system), 0, 240) . "\n";
}
smoke_check(strpos($last_resume_system, 'meta_title') !== false && strpos($last_resume_system, 'used_evidence_ids') === false, 'resume call is the SEO step, not article regeneration');
$after_resume_post = get_post($resume_draft);
smoke_check($after_resume_post->post_title === $before_resume_post->post_title && $after_resume_post->post_content === $before_resume_post->post_content, 'resume leaves linked draft title and body unchanged');
smoke_check(get_post_meta($resume_draft, '_lisun_seo_status', true) !== '', 'resume completes the unfinished SEO metadata');
smoke_check(LISUN_AI_Writer_Job_Repository::mark_succeeded((int) $resume_job, $new_resume_claim->lease_owner, (int) $resume_draft) === true, 'new owner marks succeeded using existing checkpoint');

$edit_job = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'group_id' => null, 'product_id' => $product_id, 'language' => 'zh', 'cycle_no' => null,
    'trigger_type' => 'manual', 'requested_by' => 1, 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'config' => $resume_config, 'max_attempts' => 3,
));
$edit_claim = LISUN_AI_Writer_Job_Repository::claim_next(300);
smoke_check($edit_claim && (int) $edit_claim->id === (int) $edit_job, 'edit-protection test job is claimed');
$edit_draft = LISUN_AI_Writer_Post_Type::create_article(
    'Widget Testing Original Draft', '<p>Original generated body before human edit.</p>', $product_id, 'zh',
    'draft', 'manual', array(), null, null, 'Widget Testing', (int) $edit_job, 0, 0, 1, array(), $edit_claim->lease_owner
);
$human_title = 'Widget Testing Human Edited Title';
$human_content = '<p>Human edited body that must never be overwritten.</p>';
wp_update_post(array('ID' => $edit_draft, 'post_title' => $human_title, 'post_content' => $human_content, 'post_status' => 'draft'));
LISUN_AI_Writer_Job_Repository::mark_retry((int) $edit_job, $edit_claim->lease_owner, 'lease_expired', 'simulate timeout', 0);
$requests_before_edit_retry = count($GLOBALS['aiw_smoke_http']);
$edit_run = LISUN_AI_Writer_Job_Service::run_next($generator);
smoke_check(isset($edit_run['status']) && $edit_run['status'] === 'failed' && ($edit_run['error_code'] ?? '') === 'manual_edit_detected', 'retry halts with manual_edit_detected when the linked draft was edited');
$edit_post_after = get_post($edit_draft);
smoke_check($edit_post_after->post_title === $human_title && $edit_post_after->post_content === $human_content, 'human-edited title and body are preserved');
smoke_check($edit_post_after->post_status === 'draft', 'draft remains a draft after interrupted retry');
smoke_check(count($GLOBALS['aiw_smoke_http']) === $requests_before_edit_retry, 'manual edit detection stops before any new AI request');
$edit_job_row = LISUN_AI_Writer_Job_Repository::get($edit_job);
smoke_check($edit_job_row && $edit_job_row->last_error_code === 'manual_edit_detected', 'failed job records a clear manual-edit reason');
LISUN_AI_Writer_Job_Service::cancel_job($edit_job);

// A theme-editor draft has two generated bodies: core post_content and ACF
// articles-text. Fingerprints must cover both independently.
$fingerprint_ref = new ReflectionMethod('LISUN_AI_Writer_Post_Type', 'store_generated_fingerprint');
$fingerprint_ref->setAccessible(true);
$clear_job = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'group_id' => null, 'product_id' => $product_id, 'language' => 'zh', 'cycle_no' => null,
    'trigger_type' => 'manual', 'requested_by' => 1, 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'config' => $resume_config, 'max_attempts' => 3,
));
$clear_claim = LISUN_AI_Writer_Job_Repository::claim_next(300);
$clear_draft = LISUN_AI_Writer_Post_Type::create_article(
    'Widget Testing Theme Body Draft', '<p>Generated body mirrored into the theme ACF field.</p>', $product_id, 'zh',
    'draft', 'manual', array(), null, null, 'Widget Testing', (int) $clear_job, 0, 0, 1, array(), $clear_claim->lease_owner
);
$generated_theme_body = (string) get_post_field('post_content', $clear_draft, 'raw');
update_post_meta($clear_draft, 'articles-text', wp_slash($generated_theme_body));
$fingerprint_ref->invoke(null, $clear_draft);
smoke_check(get_post_meta($clear_draft, '_lisun_generated_theme_content_hash', true) !== '__aiw_absent__', 'generated theme body records a present-field fingerprint distinct from an absent field');
// Human clears only the theme body. WordPress keeps an empty meta row.
update_post_meta($clear_draft, 'articles-text', '');
smoke_check(metadata_exists('post', $clear_draft, 'articles-text'), 'cleared theme body still physically exists as an empty ACF meta row');
LISUN_AI_Writer_Job_Repository::mark_retry((int) $clear_job, $clear_claim->lease_owner, 'lease_expired', 'simulate timeout', 0);
$requests_before_clear_retry = count($GLOBALS['aiw_smoke_http']);
$clear_run = LISUN_AI_Writer_Job_Service::run_next($generator);
smoke_check(isset($clear_run['status']) && $clear_run['status'] === 'failed' && ($clear_run['error_code'] ?? '') === 'manual_edit_detected', 'clearing the theme articles-text body is detected as a manual edit on retry');
smoke_check(count($GLOBALS['aiw_smoke_http']) === $requests_before_clear_retry, 'cleared theme-body detection stops before any new AI request');
smoke_check(get_post_meta($clear_draft, 'articles-text', true) === '' && get_post_field('post_content', $clear_draft, 'raw') === $generated_theme_body, 'cleared theme body and unchanged core body are preserved');
LISUN_AI_Writer_Job_Service::cancel_job($clear_job);

$core_edit_job = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'group_id' => null, 'product_id' => $product_id, 'language' => 'zh', 'cycle_no' => null,
    'trigger_type' => 'manual', 'requested_by' => 1, 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'config' => $resume_config, 'max_attempts' => 3,
));
$core_edit_claim = LISUN_AI_Writer_Job_Repository::claim_next(300);
$core_edit_draft = LISUN_AI_Writer_Post_Type::create_article(
    'Widget Testing Core Edit Draft', '<p>Generated body mirrored into the theme ACF field.</p>', $product_id, 'zh',
    'draft', 'manual', array(), null, null, 'Widget Testing', (int) $core_edit_job, 0, 0, 1, array(), $core_edit_claim->lease_owner
);
$unchanged_theme_body = (string) get_post_field('post_content', $core_edit_draft, 'raw');
update_post_meta($core_edit_draft, 'articles-text', wp_slash($unchanged_theme_body));
$fingerprint_ref->invoke(null, $core_edit_draft);
$human_core_content = $unchanged_theme_body . '<p>Human edit only in native post_content.</p>';
wp_update_post(array('ID' => $core_edit_draft, 'post_content' => $human_core_content, 'post_status' => 'draft'));
LISUN_AI_Writer_Job_Repository::mark_retry((int) $core_edit_job, $core_edit_claim->lease_owner, 'lease_expired', 'simulate timeout', 0);
$requests_before_core_edit_retry = count($GLOBALS['aiw_smoke_http']);
$core_edit_run = LISUN_AI_Writer_Job_Service::run_next($generator);
smoke_check(isset($core_edit_run['status']) && $core_edit_run['status'] === 'failed' && ($core_edit_run['error_code'] ?? '') === 'manual_edit_detected', 'editing only native post_content while theme body is unchanged is detected as a manual edit');
smoke_check(count($GLOBALS['aiw_smoke_http']) === $requests_before_core_edit_retry, 'core-only edit detection stops before any new AI request');
smoke_check(get_post_field('post_content', $core_edit_draft, 'raw') === $human_core_content && get_post_meta($core_edit_draft, 'articles-text', true) === $unchanged_theme_body, 'core-only edit is preserved and the unchanged theme body is not overwritten');
LISUN_AI_Writer_Job_Service::cancel_job($core_edit_job);

// Status-only human action (submit for review) is also protected.
$pending_job = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'group_id' => null, 'product_id' => $product_id, 'language' => 'zh', 'cycle_no' => null,
    'trigger_type' => 'manual', 'requested_by' => 1, 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'config' => $resume_config, 'max_attempts' => 3,
));
$pending_claim = LISUN_AI_Writer_Job_Repository::claim_next(300);
smoke_check($pending_claim && (int) $pending_claim->id === (int) $pending_job, 'pending-protection test job is claimed');
$pending_draft = LISUN_AI_Writer_Post_Type::create_article(
    'Widget Testing Pending Draft', '<p>Unchanged generated body submitted for review.</p>', $product_id, 'zh',
    'draft', 'manual', array(), null, null, 'Widget Testing', (int) $pending_job, 0, 0, 1, array(), $pending_claim->lease_owner
);
LISUN_AI_Writer_Job_Repository::mark_retry((int) $pending_job, $pending_claim->lease_owner, 'lease_expired', 'simulate timeout', 0);
wp_update_post(array('ID' => $pending_draft, 'post_status' => 'pending'));
$requests_before_pending_retry = count($GLOBALS['aiw_smoke_http']);
$pending_run = LISUN_AI_Writer_Job_Service::run_next($generator);
smoke_check(isset($pending_run['status']) && $pending_run['status'] === 'failed' && ($pending_run['error_code'] ?? '') === 'manual_edit_detected', 'pending review article is not regenerated on retry');
$pending_post_after = get_post($pending_draft);
smoke_check($pending_post_after->post_status === 'pending', 'pending review status is not reset to draft on retry');
smoke_check(count($GLOBALS['aiw_smoke_http']) === $requests_before_pending_retry, 'pending-status detection stops before any new AI request');
LISUN_AI_Writer_Job_Service::cancel_job($pending_job);

// Completed group can be explicitly restarted into a new cycle.
$other_due_group = LISUN_AI_Writer_Product_Group::create(array('name' => 'Other Due Group ' . wp_rand(), 'keywords' => 'Widget Testing'));
$other_due_product = wp_insert_post(array('post_type' => 'products', 'post_status' => 'publish', 'post_title' => 'Other Due Product'));
update_post_meta($other_due_product, 'product-no', 'OTHER-DUE-1');
update_post_meta($other_due_product, 'product-description', 'Another due group for targeted restart testing.');
LISUN_AI_Writer_Product_Group::add_product($other_due_group, $other_due_product);
LISUN_AI_Writer_Product_Group::update($other_due_group, array(
    'cron_enabled' => 1, 'cron_interval' => 'every10minutes', 'cron_max_posts' => 0,
    'ai_provider' => 'openai', 'ai_model' => 'gpt-4o-mini', 'ai_temperature' => 0.2, 'ai_top_p' => 0.9, 'ai_max_tokens' => 4096,
));
$restart_result = LISUN_AI_Writer_Job_Service::restart_group_cycle($group_id, 1);
smoke_check(is_array($restart_result) && (int) $restart_result['cycle_no'] === 2 && !empty($restart_result['queued']) && (int) $restart_result['job_id'] > 0, 'explicit restart advances to the next cycle and queues only its first product');
$restarted_group = LISUN_AI_Writer_Product_Group::get($group_id);
smoke_check($restarted_group && (int) $restarted_group->cycle_no === 2 && empty($restarted_group->cycle_completed_at_utc), 'restarted group is active for a new cycle');
$cycle2_job = is_array($restart_result) ? (int) ($restart_result['job_id'] ?? 0) : 0;
$cycle2_row = $cycle2_job ? LISUN_AI_Writer_Job_Repository::get($cycle2_job) : null;
smoke_check($cycle2_row && (int) $cycle2_row->cycle_no === 2 && (int) $cycle2_row->group_id === (int) $group_id && $cycle2_row->status === 'queued', 'targeted restart job belongs to the restarted group and cycle');
smoke_check(strpos((string) $restart_result['message'], 'Widget Testing Instrument') !== false && strpos((string) $restart_result['message'], '#' . $cycle2_job) !== false, 'restart feedback names the actual queued product and job');
$other_group_jobs = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_ai_writer_jobs WHERE group_id=%d", $other_due_group));
smoke_check($other_group_jobs === 0, 'restarting one group does not enqueue another due group');
if ($cycle2_job) {
    LISUN_AI_Writer_Job_Service::cancel_job($cycle2_job);
}
LISUN_AI_Writer_Product_Group::update($other_due_group, array('cron_enabled' => 0));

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

// Succeeded-cycle dedupe is group-scoped; an in-progress job still blocks the product across groups.
$shared_product = wp_insert_post(array(
    'post_type' => 'products', 'post_status' => 'publish', 'post_title' => 'Shared Product Across Two Groups',
), true);
update_post_meta($shared_product, 'product-no', 'SHARED-1');
update_post_meta($shared_product, 'product-description', 'A product belonging to two independently scheduled groups.');
$shared_group_a = LISUN_AI_Writer_Product_Group::create(array('name' => 'Shared A ' . wp_rand(), 'keywords' => 'Widget Testing'));
$shared_group_b = LISUN_AI_Writer_Product_Group::create(array('name' => 'Shared B ' . wp_rand(), 'keywords' => 'Widget Testing'));
LISUN_AI_Writer_Product_Group::add_product($shared_group_a, $shared_product);
LISUN_AI_Writer_Product_Group::add_product($shared_group_b, $shared_product);
$shared_config = array('language' => 'en', 'provider' => 'openai', 'model' => 'gpt-4o-mini', 'target_keyword' => 'Widget Testing');
$group_a_success = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'group_id' => $shared_group_a, 'product_id' => $shared_product, 'language' => 'en', 'cycle_no' => 2,
    'trigger_type' => 'schedule', 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'config' => $shared_config, 'max_attempts' => 3,
));
$wpdb->update($jobs_table, array('status' => 'succeeded', 'active_key' => null, 'attempt' => 1), array('id' => (int) $group_a_success));
$shared_fetcher = new LISUN_AI_Writer_Product_Fetcher();
$filtered = $shared_fetcher->get_products(1, 1, array('product_ids' => array($shared_product)));
smoke_check((int) $filtered['total'] === 1 && (int) $filtered['products'][0]['id'] === (int) $shared_product,
    'group filter is applied before pagination');
$empty_group = $shared_fetcher->get_products(1, 1, array('product_ids' => array()));
smoke_check(!$empty_group['products'] && !$empty_group['total'], 'an empty group does not show all products');
$next_for_a = $shared_fetcher->get_next_unprocessed_product_in_group($shared_group_a, 'en', 2);
smoke_check($next_for_a === null, 'group A cycle 2 does not pick its already succeeded shared product again');
$next_for_b = $shared_fetcher->get_next_unprocessed_product_in_group($shared_group_b, 'en', 2);
smoke_check(is_array($next_for_b) && (int) ($next_for_b['id'] ?? 0) === (int) $shared_product, 'group B cycle 2 still picks the shared product after only group A succeeded');
$shared_active = LISUN_AI_Writer_Job_Repository::enqueue(array(
    'group_id' => $shared_group_a, 'product_id' => $shared_product, 'language' => 'en', 'cycle_no' => 2,
    'trigger_type' => 'schedule', 'provider' => 'openai', 'model' => 'gpt-4o-mini',
    'config' => $shared_config, 'max_attempts' => 3,
));
smoke_check(is_int($shared_active), 'an active job can be queued for the shared product after group A succeeded');
$blocked_for_b = $shared_fetcher->get_next_unprocessed_product_in_group($shared_group_b, 'en', 2);
smoke_check($blocked_for_b === null, 'an active job for the shared product still deduplicates across groups');
LISUN_AI_Writer_Job_Service::cancel_job($shared_active);
$available_for_b = $shared_fetcher->get_next_unprocessed_product_in_group($shared_group_b, 'en', 2);
smoke_check(is_array($available_for_b) && (int) ($available_for_b['id'] ?? 0) === (int) $shared_product, 'group B can pick the shared product again once the cross-group active job is gone');

// Sanitizer and media shortcode checks use the real WordPress implementations.
$dirty = '<h2>Heading</h2><p onclick="evil()">Body</p><script>alert(1)</script><a href="javascript:alert(1)">bad</a>';
$clean = LISUN_AI_Writer_Content_Validator::sanitize_html($dirty);
smoke_check(stripos($clean, '<script') === false && stripos($clean, 'onclick') === false && stripos($clean, 'javascript:') === false, 'real wp_kses strips executable HTML');
$saved_global_post = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
unset($GLOBALS['post']);
$video = do_shortcode('[lisun_ai_video platform="youtube" id="abcDEF12345"]');
smoke_check(strpos($video, 'class="lisun-ai-video"') !== false && strpos($video, '<iframe') !== false && strpos($video, 'youtube.com/embed/abcDEF12345?autoplay=0') !== false, 'legacy unwrapped YouTube content keeps its direct iframe fallback on generic themes');
smoke_check(strpos($video, '<script') === false && strpos($video, 'loading="lazy"') !== false, 'legacy iframe remains lazy and contains no script');
// The shortcode reloads the article by ID, so the fixture must exist in WP.
if (!post_type_exists('news')) {
    register_post_type('news', array('public' => true));
}
$news_id = wp_insert_post(array(
    'post_type' => 'news',
    'post_title' => 'Wrapped video fixture',
    'post_content' => '<div class="lisun-ai-article"><p>Generated body</p></div>',
));
$GLOBALS['post'] = get_post($news_id);
$news_video = do_shortcode('[lisun_ai_video platform="youtube" id="abcDEF12345"]');
smoke_check(strpos($news_video, 'class="video"') !== false && strpos($news_video, 'data-url="https://www.youtube.com/embed/abcDEF12345?autoplay=1"') !== false, 'wrapped generated YouTube content renders click-to-play wrapper');
smoke_check(strpos($news_video, 'https://i.ytimg.com/vi/abcDEF12345/sddefault.jpg') !== false && strpos($news_video, 'width="640" height="480"') !== false, 'wrapped YouTube thumbnail uses legacy article dimensions');
smoke_check(strpos($news_video, '<iframe') === false && strpos($news_video, '<script') === false, 'wrapped video markup stores/renders no direct iframe or script');
if ($saved_global_post !== null) {
    $GLOBALS['post'] = $saved_global_post;
} else {
    unset($GLOBALS['post']);
}

echo "\n{$tests} WordPress smoke checks, {$failed} failed\n";
exit($failed ? 1 : 0);
