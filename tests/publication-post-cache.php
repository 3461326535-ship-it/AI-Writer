<?php
/**
 * Final publication must not trust post/meta objects cached before an editor's
 * concurrent change while SEO was being generated.
 */
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/class-scheduled-topics.php';
require dirname(__DIR__) . '/includes/class-post-type.php';

class WP_Error {
    private $code;
    public function __construct($code, $message = '', $data = array()) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function __($text, $domain = null) { return $text; }
function get_option($key, $default = false) { return $GLOBALS['db_options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['db_options'][$key] = $value; return true; }
function wp_cache_delete($key, $group = '') {
    if ($group === 'posts') unset($GLOBALS['post_cache'][(int) $key]);
    if ($group === 'post_meta') unset($GLOBALS['meta_cache'][(int) $key]);
    return true;
}
function clean_post_cache($post_id) {
    wp_cache_delete((int) $post_id, 'posts');
    wp_cache_delete((int) $post_id, 'post_meta');
}
function get_post($id) {
    $id = (int) $id;
    if (!isset($GLOBALS['db_posts'][$id])) return null;
    if (!isset($GLOBALS['post_cache'][$id])) $GLOBALS['post_cache'][$id] = clone $GLOBALS['db_posts'][$id];
    return clone $GLOBALS['post_cache'][$id];
}
function get_post_status($id) { return isset($GLOBALS['db_posts'][(int) $id]) ? $GLOBALS['db_posts'][(int) $id]->post_status : false; }
function get_post_meta($id, $key = '', $single = false) {
    $id = (int) $id;
    if (!isset($GLOBALS['meta_cache'][$id])) $GLOBALS['meta_cache'][$id] = isset($GLOBALS['db_meta'][$id]) ? $GLOBALS['db_meta'][$id] : array();
    if (!array_key_exists($key, $GLOBALS['meta_cache'][$id])) return $single ? '' : array();
    $value = $GLOBALS['meta_cache'][$id][$key];
    return $single ? $value : array($value);
}
function metadata_exists($type, $id, $key) {
    $id = (int) $id;
    if (!isset($GLOBALS['meta_cache'][$id])) get_post_meta($id, '__probe', true);
    return array_key_exists($key, $GLOBALS['meta_cache'][$id]);
}
function update_post_meta($id, $key, $value) {
    $id = (int) $id;
    $GLOBALS['db_meta'][$id][$key] = $value;
    if (isset($GLOBALS['meta_cache'][$id])) $GLOBALS['meta_cache'][$id][$key] = $value;
    return true;
}
function wp_update_post($args, $error = false) {
    $id = (int) $args['ID'];
    if (empty($GLOBALS['wp_publish_ok'])) return new WP_Error('wp_fail');
    $GLOBALS['publication_calls']++;
    $GLOBALS['db_posts'][$id]->post_status = $args['post_status'];
    clean_post_cache($id);
    return $id;
}
function get_posts($query) { return array(); }
function get_post_type_object($type) { return (object) array('cap' => (object) array('publish_posts' => 'publish_posts')); }
function user_can($uid, $cap, $id = 0) { return true; }
function current_time($type, $utc = false) { return '2026-12-17 12:00:00'; }
function get_gmt_from_date($date) { return $date; }
class LISUN_AI_Writer_Capabilities {
    const MANAGE = 'manage_lisun_ai_writer';
    public static function can_manage() { return true; }
}
class LISUN_AI_Writer_Settings {
    public static function fresh_runtime() { return isset($GLOBALS['fresh_runtime']) ? $GLOBALS['fresh_runtime'] : array('worker_enabled' => true, 'target_post_type' => 'post'); }
    public function get($key, $default = null) { return $key === 'seo_metadata_enabled' ? true : $default; }
    public static function flush_cache() {}
    public static function get_active_post_type() { return 'post'; }
}
class LISUN_AI_Writer_Admission_Lock {
    public static function acquire($seconds) { return isset($GLOBALS['admission_ok']) ? $GLOBALS['admission_ok'] : true; }
    public static function release() {}
}
class LISUN_AI_Writer_Job_Repository {
    public static function owns_lease($id, $owner) { return isset($GLOBALS['owns_lease']) ? $GLOBALS['owns_lease'] : true; }
}
class LISUN_AI_Writer_Product_Group {
    public static function get($id) { return (object) array('cron_enabled' => true); }
}
class LISUN_AI_Writer_Logger {
    public static function warning($message, $context = array()) {}
}

$checks = $failed = 0;
function chk($condition, $name) {
    global $checks, $failed;
    $checks++;
    if (!$condition) $failed++;
    echo ($condition ? 'ok ' : 'not ok ') . $checks . ' - ' . $name . PHP_EOL;
}
function prime_worker_cache($job, $config) {
    $title = 'Generated title';
    $core = '<p>Generated original core body that is long enough.</p>';
    $theme = '<div class="lisun-ai-article"><p>Generated original visible body that is long enough.</p></div>';
    $profile = $config['topic_workflow'];
    $GLOBALS['db_options'] = array(LISUN_AI_Writer_Scheduled_Topics::OPTION => array(2 => $profile));
    $GLOBALS['wp_publish_ok'] = true;
    $GLOBALS['owns_lease'] = true;
    $GLOBALS['admission_ok'] = true;
    $GLOBALS['fresh_runtime'] = array('worker_enabled' => true, 'target_post_type' => 'post');
    $GLOBALS['publication_calls'] = 0;
    $GLOBALS['db_posts'] = array(
        1 => (object) array('ID' => 1, 'post_type' => 'products', 'post_status' => 'publish', 'post_password' => ''),
        3 => (object) array('ID' => 3, 'post_type' => 'post', 'post_status' => 'draft', 'post_password' => '', 'post_author' => 42,
            'post_title' => $title, 'post_content' => $core),
    );
    $GLOBALS['db_meta'] = array(1 => array(), 3 => array(
        '_lisun_job_id' => 7,
        '_lisun_review_status' => 'pending_review',
        '_lisun_seo_status' => 'ai',
        '_lisun_generated_title_hash' => hash('sha256', $title),
        '_lisun_generated_content_hash' => hash('sha256', $theme),
        '_lisun_generated_core_content_hash' => hash('sha256', $core),
        '_lisun_generated_theme_content_hash' => hash('sha256', $theme),
        'articles-text' => $theme,
    ));
    $GLOBALS['post_cache'] = array();
    $GLOBALS['meta_cache'] = array();
    // mimic create_article()/fingerprint/SEO reads priming this request's cache
    get_post(1);
    get_post(3);
    foreach (array_keys($GLOBALS['db_meta'][3]) as $key) get_post_meta(3, $key, true);
    metadata_exists('post', 3, 'articles-text');
    return $job;
}
function make_job() {
    $profile = array('mode' => 'web_publish', 'publisher' => 42, 'post_type' => 'post', 'revision' => 'stable');
    $config = array(
        'topic_workflow' => $profile,
        'researched_topic' => array('title' => 'Angle', 'recommendation' => 'new', 'sources' => array('src' => 'one')),
    );
    $job = (object) array('id' => 7, 'lease_owner' => 'worker', 'product_id' => 1, 'group_id' => 2,
        'post_id' => 3, 'trigger_type' => 'schedule', 'config_snapshot' => json_encode($config));
    return array($job, $config);
}

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$result = LISUN_AI_Writer_Scheduled_Topics::finish($job, 'worker', $config, 3);
chk($result === 'publish' && $GLOBALS['publication_calls'] === 1, 'baseline: untouched generated draft still publishes');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['db_posts'][3]->post_title = 'Title edited by a human during SEO generation';
$result = LISUN_AI_Writer_Scheduled_Topics::finish($job, 'worker', $config, 3);
chk($result === 'draft' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft'
    && get_post(3)->post_title === 'Title edited by a human during SEO generation', 'cached original title no longer hides a concurrent title edit from the real fingerprint checker');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['db_meta'][3]['articles-text'] = '<div class="lisun-ai-article"><p>Human-edited visible body during SEO generation.</p></div>';
$result = LISUN_AI_Writer_Scheduled_Topics::finish($job, 'worker', $config, 3);
chk($result === 'draft' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft'
    && strpos(get_post_meta(3, 'articles-text', true), 'Human-edited visible body') !== false, 'cached original post metadata no longer hides a concurrent body edit from the real fingerprint checker');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['db_posts'][3]->post_title = 'Human edited title and body';
$GLOBALS['db_posts'][3]->post_content = '<p>Human edited core body.</p>';
$GLOBALS['db_meta'][3]['articles-text'] = '<div class="lisun-ai-article"><p>Human edited visible body.</p></div>';
$result = LISUN_AI_Writer_Scheduled_Topics::finish($job, 'worker', $config, 3);
chk($result === 'draft' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft', 'draft with both title and body edited while SEO was in flight remains unpublished');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['db_posts'][3]->post_title = 'Title edited by a human during SEO generation';
$result = LISUN_AI_Writer_Post_Type::publish_generated_article(3, $job, 'worker');
chk(is_wp_error($result) && $result->get_error_code() === 'manual_edit_detected' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft', 'direct publish refreshes the post cache and refuses a concurrent title edit');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['db_meta'][3]['articles-text'] = '<div class="lisun-ai-article"><p>Human-edited visible body during SEO generation.</p></div>';
$result = LISUN_AI_Writer_Post_Type::publish_generated_article(3, $job, 'worker');
chk(is_wp_error($result) && $result->get_error_code() === 'manual_edit_detected' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft', 'direct publish refreshes metadata caches and refuses a concurrent body edit');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$result = LISUN_AI_Writer_Post_Type::publish_generated_article(3, $job, 'worker');
chk($result === 'publish' && $GLOBALS['publication_calls'] === 1 && get_post_status(3) === 'publish' && get_post_meta(3, '_lisun_review_status', true) === 'published', 'direct publish still publishes an untouched generated draft after refreshing caches');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['owns_lease'] = false;
$result = LISUN_AI_Writer_Post_Type::publish_generated_article(3, $job, 'expired-worker');
chk(is_wp_error($result) && $result->get_error_code() === 'lease_lost' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft', 'direct publish refuses publication after the worker lease has been lost');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['fresh_runtime'] = array('worker_enabled' => false, 'target_post_type' => 'post');
$result = LISUN_AI_Writer_Post_Type::publish_generated_article(3, $job, 'worker');
chk($result === 'draft' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft' && get_post_meta(3, '_lisun_review_status', true) === 'pending_review', 'direct publish rereads worker_enabled and retains the pending draft when paused');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['fresh_runtime'] = array('worker_enabled' => true, 'target_post_type' => 'news');
$result = LISUN_AI_Writer_Post_Type::publish_generated_article(3, $job, 'worker');
chk($result === 'draft' && $GLOBALS['publication_calls'] === 0 && get_post_status(3) === 'draft', 'direct publish retains the draft if target post type changed while generating');

list($job, $config) = make_job();
prime_worker_cache($job, $config);
$GLOBALS['admission_ok'] = false;
$result = LISUN_AI_Writer_Post_Type::publish_generated_article(3, $job, 'worker');
chk(is_wp_error($result) && $result->get_error_code() === 'publish_busy' && $GLOBALS['publication_calls'] === 0, 'direct publication waits for the admission lock instead of publishing concurrently');

// Direct-publish crash recovery: publication succeeded, but mark_succeeded was not written.
$direct_config = array('post_status' => 'publish', 'inventory_item_id' => 55);
$direct_job = (object) array('id' => 7, 'product_id' => 1, 'language' => 'en', 'post_id' => 3,
    'trigger_type' => 'schedule', 'config_snapshot' => json_encode($direct_config));
list($topic_job, $topic_config) = make_job();
prime_worker_cache($topic_job, $topic_config);
$GLOBALS['db_posts'][3]->post_status = 'publish';
$GLOBALS['db_meta'][3]['_lisun_product_id'] = 1;
$GLOBALS['db_meta'][3]['_lisun_language'] = 'en';
chk(LISUN_AI_Writer_Post_Type::published_generated_checkpoint($direct_job) === 3, 'recovered direct-publish job recognizes its intact published article even while the review checkpoint is still pending');
$GLOBALS['db_meta'][3]['_lisun_review_status'] = 'published';
$GLOBALS['post_cache'][3]->post_status = 'draft';
chk(LISUN_AI_Writer_Post_Type::published_generated_checkpoint($direct_job) === 3, 'verified published checkpoint is recognized after cache refresh even if the stale cache still says draft');
$GLOBALS['db_meta'][3]['_lisun_job_id'] = 99;
chk(LISUN_AI_Writer_Post_Type::published_generated_checkpoint($direct_job) === 0, 'published article linked to another job is not accepted as this job checkpoint');
$GLOBALS['db_meta'][3]['_lisun_job_id'] = 7;
$GLOBALS['db_posts'][3]->post_title = 'Human title changed after publication';
chk(LISUN_AI_Writer_Post_Type::published_generated_checkpoint($direct_job) === 0, 'published checkpoint is rejected when title fingerprints show a later human edit');
echo "$checks checks, $failed failed" . PHP_EOL;
exit($failed ? 1 : 0);
