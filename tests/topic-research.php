<?php
require __DIR__ . '/bootstrap.php';
require LISUN_AI_WRITER_DIR . 'includes/class-settings.php';
require LISUN_AI_WRITER_DIR . 'includes/class-post-type.php';
require LISUN_AI_WRITER_DIR . 'includes/class-topic-research.php';

define('DAY_IN_SECONDS', 86400);
function add_action($tag, $callback) {}
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function get_permalink($id) { return 'https://catalog.example/item/' . $id; }
function home_url($path) { return 'https://catalog.example' . $path; }
function wp_date($format) { return '2026-12-16'; }
function get_posts($args) {
    $GLOBALS['topic_posts_args'] = $args;
    return array((object) array('post_title' => 'Existing published guide'));
}
function get_post($id) {
    return (object) array('post_status' => 'publish', 'post_password' => $id === 9 ? 'secret' : '');
}
update_option(LISUN_AI_Writer_Settings::OPTION_NAME, array('openai_api_key' => 'test-key'));
class LISUN_AI_Writer_Budget_Guard {
    public static $ok = true;
    public static function check_budget() { return self::$ok ? true : new WP_Error('budget_exceeded'); }
    public static function periods() { return array('next_day_ts' => 1797465600); }
}
class LISUN_AI_Writer_Admission_Lock {
    public static $held = false;
    public static $deny = false;
    public static function acquire($seconds) { if (self::$deny) return false; self::$held = true; return true; }
    public static function release() { self::$held = false; }
}
class LISUN_AI_Writer_Api_Ledger {
    public static $last;
    public static function record($row) { self::$last = $row; }
}

$checks = $failed = 0;
function t($condition, $name) {
    global $checks, $failed;
    $checks++;
    if (!$condition) $failed++;
    echo ($condition ? 'ok ' : 'not ok ') . $checks . ' - ' . $name . PHP_EOL;
}
function fixture($topics) {
    return array('status' => 'completed', 'model' => 'gpt-5-mini', 'usage' => array('input_tokens' => 33, 'output_tokens' => 44),
        'output' => array(
            array('type' => 'web_search_call', 'status' => 'completed', 'action' => array(
                'type' => 'search', 'sources' => array(array('url' => 'https://standards.example/guide')))),
            array('type' => 'message', 'role' => 'assistant', 'content' => array(array(
                'type' => 'output_text', 'text' => json_encode(array('topics' => $topics)),
                'annotations' => array(array('type' => 'url_citation', 'url' => 'https://standards.example/guide', 'title' => 'Official test guide')),
            ))),
        ),
    );
}
$idea = array('title' => 'Test method selection', 'keyword' => 'test method selection', 'intent' => 'Compare before purchase',
    'reason' => 'The guide discusses two approaches.', 'recommendation' => 'update', 'source_urls' => array('https://standards.example/guide'));
$good = fixture(array($idea, array_merge($idea, array('keyword' => 'Test-method selection'))));
$output = LISUN_AI_Writer_Topic_Research::parse_response($good);
t(is_array($output) && count($output) === 1, 'normalized duplicate keywords are skipped');
t(($output[0]['sources']['https://standards.example/guide'] ?? '') === 'Official test guide', 'only provider-sourced links are shown with the provider title');
t(($output[0]['recommendation'] ?? '') === 'update', 'review recommendation is kept');
$bad = fixture(array(array_merge($idea, array('source_urls' => array('https://made-up.example/guide', 'javascript:alert(1)')))));
t(is_wp_error(LISUN_AI_Writer_Topic_Research::parse_response($bad)), 'fabricated or invalid URLs do not count as evidence');
$bad = $good; array_shift($bad['output']);
t(is_wp_error(LISUN_AI_Writer_Topic_Research::parse_response($bad)), 'citations without a completed web search do not pass');
$bad = $good; $bad['status'] = 'incomplete';
t(is_wp_error(LISUN_AI_Writer_Topic_Research::parse_response($bad)), 'incomplete provider output fails closed');
$bad = fixture(array());
t(is_wp_error(LISUN_AI_Writer_Topic_Research::parse_response($bad)), 'empty evidence-backed topic set gets a clear failure');
$product = array('id' => 8, 'title' => 'Torque meter', 'model' => 'T-01', 'description' => 'Public description', 'private_notes' => 'NEVER-SEND-THIS');
test_reset_http(array(test_http_response(200, json_encode($good))));
$result = LISUN_AI_Writer_Topic_Research::discover($product, 'zh');
t(is_array($result) && count($result) === 1, 'public product is researched successfully through the HTTP boundary');
$request = $GLOBALS['test_http_requests'][0] ?? array();
$args = $request['args'] ?? array();
$payload = json_decode($args['body'] ?? '', true);
t(($request['url'] ?? '') === 'https://api.openai.com/v1/responses' && ($args['redirection'] ?? null) === 0, 'provider endpoint is fixed and redirects are disabled');
t(($payload['max_tool_calls'] ?? 0) === 2 && ($payload['tool_choice'] ?? '') === 'required' && ($payload['store'] ?? null) === false, 'request requires search with a bounded tool count and no response storage');
t(strpos($payload['input'] ?? '', 'NEVER-SEND-THIS') === false, 'private product properties are not transmitted');
t((json_decode($payload['input'] ?? '', true)['language'] ?? '') === 'zh' && ($GLOBALS['topic_posts_args']['has_password'] ?? true) === false, 'language is passed and only unprotected published posts are requested');
t((LISUN_AI_Writer_Api_Ledger::$last['operation'] ?? '') === 'topic_research' && (LISUN_AI_Writer_Api_Ledger::$last['usage']['prompt_tokens'] ?? null) === 33, 'usage is recorded in the existing ledger');
t(!LISUN_AI_Writer_Admission_Lock::$held, 'reservation lock is released');
test_reset_http(array(test_http_response(429, '{"error":"private upstream detail"}')));
$error = LISUN_AI_Writer_Topic_Research::discover($product, 'en');
t(is_wp_error($error) && strpos($error->get_error_message(), 'private upstream detail') === false, 'raw provider error is not exposed');
test_reset_http();
LISUN_AI_Writer_Budget_Guard::$ok = false;
$error = LISUN_AI_Writer_Topic_Research::discover($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'budget_exceeded' && !$GLOBALS['test_http_requests'], 'existing budget guard blocks outbound cost');
LISUN_AI_Writer_Budget_Guard::$ok = true;
update_option('lisun_aiw_topic_quota', array('day' => '2026-12-16', 'count' => 10));
$error = LISUN_AI_Writer_Topic_Research::discover($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'topic_limit' && !$GLOBALS['test_http_requests'], 'site quota prevents outbound search at the cap');
update_option(LISUN_AI_Writer_Settings::OPTION_NAME, array('openai_api_key' => ''));
LISUN_AI_Writer_Settings::flush_cache();
$error = LISUN_AI_Writer_Topic_Research::discover($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'topic_missing_key' && !$GLOBALS['test_http_requests'], 'missing key never triggers HTTP');
$protected = $product; $protected['id'] = 9;
$error = LISUN_AI_Writer_Topic_Research::discover($protected, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'topic_private_product' && !$GLOBALS['test_http_requests'], 'protected published product is rejected before any HTTP (including scheduled selections)');
t(($GLOBALS['topic_posts_args']['post_type'] ?? '') === 'post', 'public settings accessor works with the real production post type class');
// A short admission-lock collision must be retryable for the scheduled worker.
update_option('lisun_aiw_topic_quota', array('day' => '2026-12-16', 'count' => 0));
update_option(LISUN_AI_Writer_Settings::OPTION_NAME, array('openai_api_key' => 'test-key'));
LISUN_AI_Writer_Settings::flush_cache();
test_reset_http(array(test_http_response(200, json_encode($good))));
$GLOBALS['test_http_requests'] = array();
LISUN_AI_Writer_Admission_Lock::$deny = true;
$error = LISUN_AI_Writer_Topic_Research::discover($product, 'en');
LISUN_AI_Writer_Admission_Lock::$deny = false;
t(is_wp_error($error) && $error->get_error_code() === 'topic_busy' && !empty($error->get_error_data()['retryable']), 'admission lock collision is marked retryable for scheduled jobs');
t(!$GLOBALS['test_http_requests'] && !empty(get_option('lisun_aiw_topic_quota')['day']) && (get_option('lisun_aiw_topic_quota')['count'] ?? -1) === 0, 'busy research neither calls out nor consumes the daily search quota');
echo "$checks checks, $failed failed" . PHP_EOL;
exit($failed ? 1 : 0);
