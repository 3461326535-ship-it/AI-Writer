<?php
require __DIR__ . '/bootstrap.php';
require LISUN_AI_WRITER_DIR . 'includes/class-settings.php';
require LISUN_AI_WRITER_DIR . 'includes/class-post-type.php';
require LISUN_AI_WRITER_DIR . 'includes/class-topic-research.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-topic-admin.php';

define('DAY_IN_SECONDS', 86400);
function add_action($tag, $callback) {}
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function get_permalink($id) { return 'https://catalog.example/item/' . $id; }
function home_url($path) { return !empty($GLOBALS['topic_home_url']) ? rtrim($GLOBALS['topic_home_url'], '/') . $path : 'https://catalog.example' . $path; }
function wp_date($format) { return '2026-12-17'; }
function add_query_arg($args, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($args); }
function test_reset_get($queue = array()) { $GLOBALS['test_http_get_queue'] = $queue; $GLOBALS['test_http_get_requests'] = array(); }
function wp_remote_get($url, $args = array()) {
    $GLOBALS['test_http_get_requests'][] = array('url' => $url, 'args' => $args);
    if (empty($GLOBALS['test_http_get_queue'])) return new WP_Error('http_request_failed', 'No queued GET test response');
    return array_shift($GLOBALS['test_http_get_queue']);
}
$GLOBALS['topic_posts'] = array();
$GLOBALS['topic_existing_keywords'] = array();
function get_posts($args) {
    $GLOBALS['topic_posts_args'] = $args;
    if (!empty($args['meta_query'])) {
        $kw = $args['meta_query'][1]['value'] ?? '';
        return !empty($GLOBALS['topic_existing_keywords'][$kw]) ? array(1) : array();
    }
    if (!empty($args['title'])) {
        return !empty($GLOBALS['topic_existing_titles'][$args['title']]) ? array(1) : array();
    }
    return array((object) array('post_title' => 'Existing published guide'));
}
function get_post($id) { return (object) array('post_status' => 'publish', 'post_password' => $id === 9 ? 'secret' : ''); }
update_option(LISUN_AI_Writer_Settings::OPTION_NAME, array('deepseek_api_key' => 'test-key'));
class LISUN_AI_Writer_Budget_Guard {
    public static $ok = true;
    public static $calls = 0;
    public static $fail_from = 0;
    public static function check_budget() {
        self::$calls++;
        return (self::$ok && (!self::$fail_from || self::$calls < self::$fail_from)) ? true : new WP_Error('budget_exceeded');
    }
    public static function periods() { return array('next_day_ts' => 1797552000); }
}
class LISUN_AI_Writer_Admission_Lock {
    public static $held = false; public static $deny = false;
    public static function acquire($seconds) { if (self::$deny) return false; self::$held = true; return true; }
    public static function release() { self::$held = false; }
}
class LISUN_AI_Writer_Api_Ledger {
    public static $last; public static $rows = array();
    public static function record($row) { self::$last = $row; self::$rows[] = $row; }
}
class LISUN_AI_Writer_Job_Repository {
    public static $reserved = array();
    public static $reservation_args = null;
    public static function reserved_topics($language, $post_type = 'post', $exclude_job_id = 0) {
        self::$reservation_args = array($language, $post_type, (int) $exclude_job_id);
        $out = array();
        foreach (self::$reserved as $row) {
            if ((int) ($row['job_id'] ?? 0) === (int) $exclude_job_id) continue;
            if (($row['language'] ?? '') !== $language || ($row['post_type'] ?? '') !== $post_type) continue;
            $out[] = $row;
        }
        return $out;
    }
}
if (!class_exists('LISUN_AI_Writer_Product_Group')) {
    class LISUN_AI_Writer_Product_Group {
        public static $groups = array();
        public static function get($id) { return self::$groups[(int) $id] ?? null; }
        public static function get_groups_for_product($product_id) {
            $out = array();
            foreach (self::$groups as $group) {
                if (in_array((int) $product_id, (array) ($group->products ?? array()), true)) $out[] = $group;
            }
            return $out;
        }
    }
}

$checks = $failed = 0;
function t($condition, $name) { global $checks, $failed; $checks++; if (!$condition) $failed++; echo ($condition ? 'ok ' : 'not ok ') . $checks . ' - ' . $name . PHP_EOL; }

function openalex_fixture() {
    return array('results' => array(array(
        'id' => 'https://openalex.org/W4400000001', 'doi' => 'https://doi.org/10.3390/en19020440',
        'display_name' => 'Evaluation of Photometric and Electrical Parameters of LED Public Lighting for Energy Efficiency Compliance',
        'publication_year' => 2026, 'authorships' => array(array('author' => array('display_name' => 'A. Researcher'))),
        'primary_location' => array('landing_page_url' => 'https://www.mdpi.com/1996-1073/19/2/440', 'source' => array('display_name' => 'Energies')),
        'open_access' => array('oa_url' => 'https://www.mdpi.com/1996-1073/19/2/440/pdf'),
    )));
}
function fetched_paper() {
    return array('title' => 'Evaluation of Photometric and Electrical Parameters of LED Public Lighting', 'content' => "# Evaluation\n\nMeasurements were performed using a goniophotometer powered by a LISUN 15 KVA power supply unit in Quito, Ecuador.\n\n## References\n\nOther references.");
}
function search_fixture() {
    return array('results' => array(
        array('rerank_score' => 0.2, 'authority' => 1, 'title' => 'Our own LISUN page', 'url' => 'https://catalog.example/own#1', 'summary' => 'Own site result should be excluded.'),
        array('rerank_score' => 2.4, 'authority' => 3, 'title' => 'Official guide to LED measurement', 'url' => 'https://standards.example/guide#1', 'summary' => 'A practical guide to power quality in photometric testing.', 'site_name' => 'Standards Body'),
        array('rerank_score' => 1.8, 'authority' => 3, 'title' => 'Stable supply for lighting labs', 'url' => 'https://research.example/supply#2', 'summary' => 'How regulators stabilize lamps during light measurements.', 'site_name' => 'Research Lab'),
    ));
}
function proposal_fixture($topics) {
    return array('status' => 'completed', 'model' => 'deepseek-flash', 'usage' => array('input_tokens' => 333, 'output_tokens' => 144, 'total_tokens' => 477),
        'output' => array(array('type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => array(array('type' => 'output_text', 'text' => json_encode(array('topics' => $topics)), 'annotations' => array())))));
}
$sources_for_parse = array(
    array('id' => 'S1', 'type' => 'third_party_citation', 'title' => 'MDPI LED lighting study', 'url' => 'https://www.mdpi.com/1996-1073/19/2/440'),
    array('id' => 'S2', 'type' => 'web_reference', 'title' => 'Power quality guide', 'url' => 'https://standards.example/guide'),
);
$topic_citation = array('title' => 'How Stable Power Supplies Support Accurate LED Lighting Measurements', 'keyword' => 'stable power supplies', 'intent' => 'Understand measurement reliability', 'reason' => 'A peer-reviewed LED lighting study used a LISUN 15 KVA supply.', 'recommendation' => 'new', 'topic_type' => 'third_party_application', 'source_ids' => array('S1'), 'value_score' => 96, 'value_reason' => 'Direct third-party research use of LISUN, strongly relevant and original.');
$topic_scenario = array('title' => 'Stable Power Supplies for Photometric Laboratory Testing', 'keyword' => 'photometric laboratory testing', 'intent' => 'Plan a reliable test setup', 'reason' => 'Useful practical scenario for lighting laboratories.', 'recommendation' => 'new', 'topic_type' => 'application_scenario', 'source_ids' => array('S2'), 'value_score' => 74, 'value_reason' => 'Practical buyer application but less original than verified citation.');
$topic_weak = array('title' => 'General Power Supply Theory for Engineers', 'keyword' => 'power supply theory', 'intent' => 'Learn theory', 'reason' => 'General background.', 'recommendation' => 'review', 'topic_type' => 'other', 'source_ids' => array('S2'), 'value_score' => 35, 'value_reason' => 'Generic theory with weak product connection.');
$good = proposal_fixture(array($topic_scenario, $topic_weak, $topic_citation));

$parsed = LISUN_AI_Writer_Topic_Research::parse_topics($good, $sources_for_parse);
t(is_array($parsed) && count($parsed) === 3, 'topic layer returns scored candidates with known source IDs');
t(($parsed[2]['value_score'] ?? 0) === 96 && ($parsed[2]['topic_type'] ?? '') === 'third_party_application' && ($parsed[2]['source_ids'] ?? array()) === array('S1'), 'third-party citation candidate and value judgment are preserved');
$bad = $topic_citation; $bad['source_ids'] = array('S999');
t(is_wp_error(LISUN_AI_Writer_Topic_Research::parse_topics(proposal_fixture(array($bad)), $sources_for_parse)), 'unknown or fabricated source IDs do not count as evidence');
$natural = $topic_citation; $natural['keyword'] = 'luminaire THD test AC source'; $natural['title'] = 'Lessons from a Public-Lighting Study on AC Supply Distortion';
t(is_array(LISUN_AI_Writer_Topic_Research::parse_topics(proposal_fixture(array($natural)), $sources_for_parse)), 'natural working headline and primary keyword are kept even when not an exact substring');
$bad = $good; $bad['status'] = 'incomplete';
t(is_wp_error(LISUN_AI_Writer_Topic_Research::parse_topics($bad, $sources_for_parse)), 'incomplete provider output fails closed');
$fenced = proposal_fixture(array($topic_citation));
$fenced['output'][0]['content'][0]['text'] = "```json\n" . $fenced['output'][0]['content'][0]['text'] . "\n```";
t(is_array(LISUN_AI_Writer_Topic_Research::parse_topics($fenced, $sources_for_parse)), 'fenced JSON from DeepSeek is accepted');

// Full layered run: OpenAlex discovery -> real-text fetch verification -> DeepSeek web supplement -> scored topic generation -> automatic selection.
$product = array('id' => 8, 'title' => 'PWM Type AC Power Supply', 'model' => 'LSP-15K', 'description' => 'Programmable AC power supply for LED lighting and photometric laboratory testing.', 'private_notes' => 'NEVER-SEND-THIS');
$pdf = array('title' => 'Evaluation of Photometric and Electrical Parameters of LED Public Lighting', 'content' => "Measurements were performed using a goniophotometer powered by a LISUN 15 KVA power supply unit in Quito, Ecuador.\n\nOther text.");
test_reset_http(array(test_http_response(200, json_encode($pdf)), test_http_response(200, json_encode(search_fixture())), test_http_response(200, json_encode(search_fixture())), test_http_response(200, json_encode($good))));
$GLOBALS['test_http_get_queue'] = array(test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture())));
$GLOBALS['test_http_get_requests'] = array(); $GLOBALS['topic_existing_keywords'] = array(); $GLOBALS['topic_existing_titles'] = array();
LISUN_AI_Writer_Api_Ledger::$rows = array();
$run = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_array($run) && isset($run['sources'], $run['topics'], $run['selected']), 'layered research returns source pool, generated candidates and selected brief separately');
$gets = $GLOBALS['test_http_get_requests'];
t(count($gets) >= 1 && strpos($gets[0]['url'], 'api.openalex.org/works') !== false && strpos(urldecode($gets[0]['url']), 'fulltext.search:LISUN') !== false, 'search layer uses publisher-neutral OpenAlex full-text filter for brand mentions');
t(strpos(urldecode($gets[0]['url']), 'title_and_abstract.search:lighting') !== false, 'power-supply product searches the relevant lighting research category without naming any publisher');
$citation = null; foreach ((array) ($run['sources'] ?? array()) as $source) { if (($source['type'] ?? '') === 'third_party_citation') $citation = $source; }
t($citation && $citation['doi'] === '10.3390/en19020440' && strpos($citation['excerpt'], 'powered by a LISUN 15 KVA power supply unit') !== false, 'citation is retained only after fetched full text explicitly mentions LISUN');
t($citation && $citation['authors'] === array('A. Researcher') && $citation['venue'] === 'Energies' && $citation['year'] === 2026, 'verified citation carries DOI, author, venue and year for attribution');
$posts = $GLOBALS['test_http_requests'];
t(($posts[0]['url'] ?? '') === 'https://api.deepseek.com/v1/tools/fetch' && (json_decode($posts[0]['args']['body'] ?? '', true)['url'] ?? '') === 'https://www.mdpi.com/1996-1073/19/2/440', 'search layer fetches the actual candidate paper text before accepting the citation');
t(count($posts) === 4 && ($posts[1]['url'] ?? '') === 'https://api.deepseek.com/v1/tools/search' && ($posts[2]['url'] ?? '') === 'https://api.deepseek.com/v1/tools/search' && ($posts[3]['url'] ?? '') === 'https://api.deepseek.com/responses', 'after search collection, a separate model call generates topics');
$model_payload = json_decode($posts[3]['args']['body'] ?? '', true);
$model_input = json_decode($model_payload['input'] ?? '', true);
t(strpos($model_payload['instructions'] ?? '', 'third_party_citation') !== false && strpos($model_payload['instructions'] ?? '', 'value_score') !== false, 'topic prompt explicitly values verified third-party citations and asks for a value score');
t(($model_input['brand_context']['brand'] ?? '') === 'LISUN' && !empty($model_input['brand_context']['value_hierarchy']['highest']) && strpos($model_input['brand_context']['value_hierarchy']['highest'], 'verified third-party') !== false, 'LISUN background and value hierarchy are supplied to the model for judging candidates');
t(($model_input['public_catalog']['language'] ?? '') === 'en' && strpos($model_payload['input'] ?? '', 'NEVER-SEND-THIS') === false, 'language is passed and private product fields are never sent');
$source_ids = array_column((array) ($model_input['research_sources'] ?? array()), 'id');
t($source_ids === array('S1', 'S2', 'S3') && ($model_input['research_sources'][0]['type'] ?? '') === 'third_party_citation' && ($model_input['research_sources'][1]['type'] ?? '') === 'web_reference', 'topic layer receives only normalized sources with stable IDs and source types');
t(strpos($model_payload['input'] ?? '', 'catalog.example/own') === false, 'own-domain search results are removed before generation');
$own_host_ref = new ReflectionMethod('LISUN_AI_Writer_Topic_Research', 'is_own_site_url');
@$own_host_ref->setAccessible(true);
$GLOBALS['topic_home_url'] = 'https://www.lisun.co.uk';
t($own_host_ref->invoke(null, 'https://www.lisun.co.uk/catalog') === true
    && $own_host_ref->invoke(null, 'https://lisun.co.uk/products') === true
    && $own_host_ref->invoke(null, 'https://support.lisun.co.uk/paper') === true,
    'own-site detection accepts the exact home host and its subdomains on a multi-label public suffix');
t($own_host_ref->invoke(null, 'https://standards.co.uk/guide') === false
    && $own_host_ref->invoke(null, 'https://unrelated.co.uk/paper') === false
    && $own_host_ref->invoke(null, 'https://notlisun.co.uk/foo') === false
    && $own_host_ref->invoke(null, 'https://lisun.co.uk.evil.example/path') === false,
    'multi-label public suffix never classifies unrelated co.uk hosts as own content');
unset($GLOBALS['topic_home_url']);
$admin_php = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-topic-admin.php');
t(strpos($admin_php, 'Topic_Research::research($product, $language)') !== false && strpos($admin_php, 'Topic_Research::discover(') === false, 'topic research form receives the full sources/topics/selected envelope');
$admin_results = new ReflectionMethod('LISUN_AI_Writer_Topic_Admin', 'results');
@$admin_results->setAccessible(true);
ob_start();
$admin_results->invoke(null, $run);
$admin_html = ob_get_clean();
t(strpos($admin_html, 'lisun-ai-selected-topic') !== false && strpos($admin_html, 'notice-info') !== false, 'topic review page renders the automatic-selection banner and selected badge from a research envelope');
t(!empty($run['selected']) && $run['selected']['id'] === 'T3' && $run['selected']['value_score'] === 96 && $run['selected']['topic_type'] === 'third_party_application', 'selection layer automatically picks the highest-value eligible NEW candidate');
t(!empty($run['selected']['evidence_sources'][0]['excerpt']) && $run['selected']['evidence_sources'][0]['type'] === 'third_party_citation', 'selected brief carries the exact verified citation excerpt for the writing layer');
t(count($run['topics']) === 3 && $run['topics'][2]['selected'] === true && $run['topics'][0]['selected'] === false, 'default selection is recorded on the chosen topic while alternatives stay visible');
t(count(LISUN_AI_Writer_Api_Ledger::$rows) >= 4 && (LISUN_AI_Writer_Api_Ledger::$last['operation'] ?? '') === 'topic_research' && (LISUN_AI_Writer_Api_Ledger::$last['provider'] ?? '') === 'deepseek' && (LISUN_AI_Writer_Api_Ledger::$last['usage']['prompt_tokens'] ?? null) === 333, 'search, fetch and model calls are recorded separately in the ledger');
t(!LISUN_AI_Writer_Admission_Lock::$held, 'reservation lock is released');

// A cached source/candidate pool must not freeze the previously selected brief.
// Simulate a web_draft job whose draft now occupies the winning keyword while the
// cache key (built before the draft existed) is still valid for 24 hours.
test_reset_http(); test_reset_get();
$GLOBALS['topic_existing_keywords'] = array('stable power supplies' => true);
$cached_second = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_array($cached_second) && ($cached_second['selected']['value_score'] ?? 0) === 74 && ($cached_second['selected']['topic_type'] ?? '') === 'application_scenario', 'cache hit recomputes eligibility and advances to the next NEW topic when a draft now owns the former winner keyword');
t(!empty($cached_second['topics'][0]['selected']) && empty($cached_second['topics'][2]['selected']) && !empty($cached_second['selection_checked_at']), 'cache-hit selection flags are refreshed on current candidates');
t(count($GLOBALS['test_http_requests']) === 0 && count($GLOBALS['test_http_get_requests']) === 0, 'eligibility recomputation on a cache hit makes no search, fetch or model request');
$GLOBALS['topic_existing_keywords'] = array('stable power supplies' => true, 'photometric laboratory testing' => true);
$cached_none = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_array($cached_none) && $cached_none['selected'] === null && count($cached_none['topics']) === 3, 'cache hit returns no selected brief when every cache-candidate is now ineligible');
t(empty(array_filter($cached_none['topics'], function ($row) { return !empty($row['selected']); })) && count($GLOBALS['test_http_requests']) === 0, 'stale selected flags are cleared without repeating paid research');
$GLOBALS['topic_existing_keywords'] = array();

// Selection respects site overlap and will not auto-pick UPDATE/REVIEW or used keywords.
$GLOBALS['topic_existing_keywords'] = array('stable power supplies' => true);
$selected = LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'en', 'post');
t($selected && $selected['value_score'] === 74 && $selected['topic_type'] === 'application_scenario', 'an already-targeted keyword is skipped and the next eligible topic wins');
$onlyWeak = array($topic_weak);
t(LISUN_AI_Writer_Topic_Research::select_best($onlyWeak, $run['sources'], 'en', 'post') === null, 'UPDATE/REVIEW candidates are never auto-selected for new writing');
$GLOBALS['topic_existing_keywords'] = array(); $GLOBALS['topic_existing_titles'] = array($topic_citation['title'] => true);
t(LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'en', 'post')['value_score'] === 74, 'duplicate title is also excluded from automatic selection');
$GLOBALS['topic_existing_titles'] = array();
LISUN_AI_Writer_Job_Repository::$reserved = array(
    array('job_id'=>55, 'language'=>'en', 'post_type'=>'post', 'keyword'=>'stable power supplies', 'title'=>'Another in-flight brief'),
);
$selected = LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'en', 'post');
t($selected && $selected['value_score'] === 74 && $selected['topic_type'] === 'application_scenario', 'keyword reserved by another in-flight job is skipped and the next eligible NEW topic wins');
t(LISUN_AI_Writer_Job_Repository::$reservation_args === array('en', 'post', 0), 'eligibility asks for reservations scoped to language and post type');
LISUN_AI_Writer_Job_Repository::$reserved = array(
    array('job_id'=>56, 'language'=>'en', 'post_type'=>'post', 'keyword'=>'unrelated keyword', 'title'=>$topic_citation['title']),
);
t(LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'en', 'post')['value_score'] === 74, 'working title reserved by another in-flight brief is also ineligible');
LISUN_AI_Writer_Job_Repository::$reserved = array(
    array('job_id'=>55, 'language'=>'en', 'post_type'=>'post', 'keyword'=>'stable power supplies', 'title'=>'Another in-flight brief'),
    array('job_id'=>56, 'language'=>'en', 'post_type'=>'post', 'keyword'=>'photometric laboratory testing', 'title'=>'Second in-flight brief'),
);
t(LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'en', 'post') === null, 'when all NEW candidate keywords are reserved, no selected brief is returned');
t(LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'en', 'news')['value_score'] === 96, 'reservation for post does not block a different target post type');
t(LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'zh', 'post')['value_score'] === 96, 'English reservation does not block another language');
$own = LISUN_AI_Writer_Topic_Research::select_best($run['topics'], $run['sources'], 'en', 'post', 55);
t($own && $own['value_score'] === 96 && LISUN_AI_Writer_Job_Repository::$reservation_args === array('en', 'post', 55), 'a retrying job ignores its own reservation while checking others');
LISUN_AI_Writer_Job_Repository::$reserved = array();

$GLOBALS['test_transients'] = array(); // following failure-path checks must miss cache
test_reset_http(array(test_http_response(429, '{"error":"private upstream detail"}'))); test_reset_get();
$error = LISUN_AI_Writer_Topic_Research::research($product, 'zh'); // fresh cache key (language zh)
t(is_wp_error($error) && $error->get_error_code() === 'topic_search_failed' && strpos($error->get_error_message(), 'private upstream detail') === false, 'raw DeepSeek search error is not exposed');
test_reset_http(); test_reset_get();
LISUN_AI_Writer_Budget_Guard::$ok = false;
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'budget_exceeded' && !$GLOBALS['test_http_requests'] && !$GLOBALS['test_http_get_requests'], 'existing budget guard blocks all outbound cost');
LISUN_AI_Writer_Budget_Guard::$ok = true;

// The initial guard is not enough: a parallel worker can exhaust the budget
// during the multi-step collection. Recheck immediately before every paid call.
$GLOBALS['test_transients'] = array();
update_option('lisun_aiw_topic_quota', array('day' => '2026-12-17', 'count' => 0));
test_reset_http(); $GLOBALS['test_http_get_queue'] = array(test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture()))); $GLOBALS['test_http_get_requests'] = array();
LISUN_AI_Writer_Budget_Guard::$calls = 0; LISUN_AI_Writer_Budget_Guard::$fail_from = 2;
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'budget_exceeded' && !$GLOBALS['test_http_requests'] && count($GLOBALS['test_http_get_requests']) > 0, 'budget is rechecked immediately before the first paid citation fetch and blocks that request');

$GLOBALS['test_transients'] = array();
update_option('lisun_aiw_topic_quota', array('day' => '2026-12-17', 'count' => 0));
test_reset_http(array(test_http_response(200, json_encode($pdf)))); $GLOBALS['test_http_get_queue'] = array(test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture()))); $GLOBALS['test_http_get_requests'] = array();
LISUN_AI_Writer_Budget_Guard::$calls = 0; LISUN_AI_Writer_Budget_Guard::$fail_from = 3;
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'budget_exceeded' && count($GLOBALS['test_http_requests']) === 1 && strpos($GLOBALS['test_http_requests'][0]['url'], '/v1/tools/fetch') !== false, 'budget is rechecked immediately before paid search and no search request is sent after exhaustion during fetch');

$GLOBALS['test_transients'] = array();
update_option('lisun_aiw_topic_quota', array('day' => '2026-12-17', 'count' => 0));
test_reset_http(array(test_http_response(200, json_encode($pdf)), test_http_response(200, json_encode(search_fixture())), test_http_response(200, json_encode(search_fixture())))); $GLOBALS['test_http_get_queue'] = array(test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture())), test_http_response(200, json_encode(openalex_fixture()))); $GLOBALS['test_http_get_requests'] = array();
LISUN_AI_Writer_Budget_Guard::$calls = 0; LISUN_AI_Writer_Budget_Guard::$fail_from = 5;
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
$paid = $GLOBALS['test_http_requests'];
t(is_wp_error($error) && $error->get_error_code() === 'budget_exceeded' && count($paid) === 3 && strpos($paid[2]['url'], '/v1/tools/search') !== false, 'budget is rechecked immediately before the topic-generation model call after paid fetch/search already ran');
t(count(array_filter($paid, function ($call) { return strpos($call['url'], 'api.deepseek.com/responses') !== false; })) === 0, 'no topic-generation request is dispatched once the budget is exhausted');
LISUN_AI_Writer_Budget_Guard::$fail_from = 0; LISUN_AI_Writer_Budget_Guard::$ok = true;
$GLOBALS['test_transients'] = array(); test_reset_http(); test_reset_get();

update_option('lisun_aiw_topic_quota', array('day' => '2026-12-17', 'count' => 10));
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'topic_limit' && !$GLOBALS['test_http_requests'], 'site quota prevents outbound search at the cap');
update_option(LISUN_AI_Writer_Settings::OPTION_NAME, array('deepseek_api_key' => '', 'api_key' => ''));
LISUN_AI_Writer_Settings::flush_cache();
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'topic_missing_key' && !$GLOBALS['test_http_requests'], 'missing key never triggers HTTP');
$protected = $product; $protected['id'] = 9;
$error = LISUN_AI_Writer_Topic_Research::research($protected, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'topic_private_product' && !$GLOBALS['test_http_requests'], 'protected published product is rejected before any HTTP');
t(($GLOBALS['topic_posts_args']['has_password'] ?? null) === false || !empty($GLOBALS['test_http_get_requests']), 'published-title and citation paths only use public sources');

// A short admission-lock collision must be retryable and must not consume quota or call out.
update_option('lisun_aiw_topic_quota', array('day' => '2026-12-17', 'count' => 0));
update_option(LISUN_AI_Writer_Settings::OPTION_NAME, array('deepseek_api_key' => 'test-key'));
LISUN_AI_Writer_Settings::flush_cache(); test_reset_http(); test_reset_get();
LISUN_AI_Writer_Admission_Lock::$deny = true;
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
LISUN_AI_Writer_Admission_Lock::$deny = false;
t(is_wp_error($error) && $error->get_error_code() === 'topic_busy' && !empty($error->get_error_data()['retryable']), 'admission lock collision is marked retryable for scheduled jobs');
t(!$GLOBALS['test_http_requests'] && !$GLOBALS['test_http_get_requests'] && (get_option('lisun_aiw_topic_quota')['count'] ?? -1) === 0, 'busy research neither calls out nor consumes the daily search quota');

// No verified materials -> no model-generated topic.
update_option('lisun_aiw_topic_quota', array('day' => '2026-12-17', 'count' => 0)); test_reset_get(); test_reset_http(array(test_http_response(200, '{"results":[]}'), test_http_response(200, '{"results":[]}')));
$error = LISUN_AI_Writer_Topic_Research::research($product, 'en');
t(is_wp_error($error) && $error->get_error_code() === 'topic_no_evidence' && count($GLOBALS['test_http_requests']) === 2, 'empty source pool never reaches the topic-generation model');
// Operator keyword direction: product keyword wins over group, otherwise group, otherwise none.
$GLOBALS['test_post_meta'][8]['_lisun_ai_keywords'] = 'photometric testing, AC power supply testing';
$direction = LISUN_AI_Writer_Topic_Research::keyword_direction(8, 'en', array('group_id' => 6, 'cycle_no' => 1));
t($direction['source'] === 'product' && count($direction['keywords']) === 2 && in_array($direction['selected'], $direction['keywords'], true), 'product own keywords take priority over group keywords and deterministically select one direction');
$again = LISUN_AI_Writer_Topic_Research::keyword_direction(8, 'en', array('group_id' => 6, 'cycle_no' => 1));
t($again['selected'] === $direction['selected'], 'same product/language/cycle always selects the same keyword direction');
$GLOBALS['test_post_meta'][8]['_lisun_ai_keywords'] = '';
t(LISUN_AI_Writer_Topic_Research::keyword_direction(8, 'en')['source'] === 'none' && LISUN_AI_Writer_Topic_Research::keyword_direction(8, 'en')['selected'] === '', 'without any product or group keyword topic research remains free to choose a natural keyword');
LISUN_AI_Writer_Product_Group::$groups = array(6 => (object) array('id' => 6, 'keywords' => 'photometric testing, luminous flux measurement', 'products' => array(8)));
$group_direction = LISUN_AI_Writer_Topic_Research::keyword_direction(8, 'en', array('group_id' => 6, 'cycle_no' => 1));
t($group_direction['source'] === 'group' && count($group_direction['keywords']) === 2 && in_array($group_direction['selected'], array('photometric testing', 'luminous flux measurement'), true), 'when product has no own keywords the group keyword list directs research and selects one deterministic term');
$GLOBALS['test_post_meta'][8]['_lisun_ai_keywords'] = 'AC power supply testing';
$owned_again = LISUN_AI_Writer_Topic_Research::keyword_direction(8, 'en', array('group_id' => 6, 'cycle_no' => 1));
t($owned_again['source'] === 'product' && $owned_again['selected'] === 'AC power supply testing', 'a product-level keyword overrides the group keyword list');
LISUN_AI_Writer_Product_Group::$groups = array(); $GLOBALS['test_post_meta'][8]['_lisun_ai_keywords'] = '';
echo "$checks checks, $failed failed" . PHP_EOL;
exit($failed ? 1 : 0);
