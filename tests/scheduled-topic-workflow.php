<?php
/** Run the real job worker and scheduled workflow against isolated WordPress doubles. */
define('ABSPATH', __DIR__);
define('HOUR_IN_SECONDS', 3600);
require dirname(__DIR__) . '/includes/class-scheduled-topics.php';
require dirname(__DIR__) . '/includes/class-job-service.php';

class WP_Error {
    private $code, $message, $data;
    public function __construct($code, $message = '', $data = array()) { $this->code=$code; $this->message=$message; $this->data=$data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($x) { return $x instanceof WP_Error; }
function __($s, $domain = null) { return $s; }
$GLOBALS['option_cache'] = array();
function get_option($k, $default = false) {
    if (array_key_exists($k, $GLOBALS['option_cache'])) return $GLOBALS['option_cache'][$k];
    if (!array_key_exists($k, $GLOBALS['options'])) return $default;
    $GLOBALS['option_cache'][$k] = $GLOBALS['options'][$k];
    return $GLOBALS['options'][$k];
}
function update_option($k, $v, $autoload = null) { $GLOBALS['options'][$k]=$v; $GLOBALS['option_cache'][$k]=$v; return true; }
function wp_cache_delete($key, $group = '') {
    if ($group === 'options') {
        if ($key === 'alloptions' || $key === 'notoptions') $GLOBALS['option_cache'] = array();
        else unset($GLOBALS['option_cache'][$key]);
    }
    return true;
}
function get_current_user_id() { return 42; }
function wp_generate_uuid4() { return uniqid('revision-'); }
function get_post_type_object($type) { return (object) array('cap' => (object) array('publish_posts' => 'publish_posts')); }
function user_can($uid, $cap, $id = 0) { return $GLOBALS['permissions'] && $uid === 42; }
function get_posts($q) { if (!empty($q['post__not_in']) && !empty($GLOBALS['duplicate_title'])) return array(9); return isset($q['meta_query']) && $q['meta_query'][1]['value'] === 'already used' ? array(1) : array(); }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_status($id) { return get_post($id)->post_status ?? false; }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key]=$value; return true; }
function current_time($type, $utc = false) { return '2026-12-16 12:00:00'; }
function wp_update_post($args, $error = false) {
    $id = $args['ID'];
    if (!$GLOBALS['wp_publish_ok']) return new WP_Error('wp_fail');
    $GLOBALS['publication_calls']++;
    $GLOBALS['posts'][$id]->post_status = $args['post_status'];
    return $id;
}
class LISUN_AI_Writer_Capabilities {
    const MANAGE = 'manage_lisun_ai_writer';
    public static function can_manage() { return $GLOBALS['permissions']; }
}
class LISUN_AI_Writer_Settings {
    const OPTION_NAME = 'lisun_ai_writer_settings';
    public static $snapshot = null;
    public static $active_cache = null;
    private static function stored() {
        return get_option(self::OPTION_NAME, array('worker_enabled'=>true, 'target_post_type'=>'post', 'seo_metadata_enabled'=>true));
    }
    public function get($key, $default = null) {
        if (self::$snapshot === null) self::$snapshot = self::stored();
        return array_key_exists($key, self::$snapshot) ? self::$snapshot[$key] : $default;
    }
    // Like the old real class: this only clears its own static snapshot, not
    // WordPress's request-local option cache.
    public static function flush_cache() { self::$snapshot = null; }
    public static function fresh_runtime() {
        self::flush_cache();
        wp_cache_delete(self::OPTION_NAME, 'options');
        $stored = self::stored();
        self::$snapshot = $stored;
        $pt = $stored['target_post_type'] ?? 'post';
        return array('worker_enabled'=>!empty($stored['worker_enabled']),
            'target_post_type'=>in_array($pt, array('post','news'), true) ? $pt : 'post');
    }
    public static function get_active_post_type() {
        if (self::$active_cache === null) {
            $stored = self::stored();
            $pt = $stored['target_post_type'] ?? 'post';
            self::$active_cache = in_array($pt, array('post','news'), true) ? $pt : 'post';
        }
        return self::$active_cache;
    }
    public function get_api_keys_for_provider($provider) { return array('test-not-a-real-key'); }
}
class LISUN_AI_Writer_Admission_Lock {
    public static $depth = 0;
    public static $acquire_calls = 0;
    public static function acquire($s) { self::$acquire_calls++; self::$depth++; return true; }
    public static function release() { self::$depth = max(0, self::$depth - 1); }
}
class LISUN_AI_Writer_Product_Group {
    public static function get($id) {
        return $id === 2 ? (object) array(
            'cron_enabled'=>$GLOBALS['enabled'], 'cycle_no'=>1,
            'cycle_completed_at_utc'=>$GLOBALS['group_completed_at_utc'],
        ) : null;
    }
    public static function update($id, $data) {
        $GLOBALS['group_updates'][] = $data;
        if (array_key_exists('cycle_completed_at_utc', $data)) $GLOBALS['group_completed_at_utc'] = $data['cycle_completed_at_utc'];
        return true;
    }
}
class LISUN_AI_Writer_Product_Fetcher {
    public function get_product($id) { return array('id'=>$id); }
    public function get_next_unprocessed_product_in_group($group_id, $language, $cycle_no) { return $GLOBALS['next_unprocessed']; }
}
class LISUN_AI_Writer_Post_Type {
    public static function is_article_manually_modified($id) { return $GLOBALS['edited']; }
}
class LISUN_AI_Writer_Topic_Research {
    public static function discover($product, $language) { $GLOBALS['research_calls']++; return $GLOBALS['topics']; }
    public static function research($product, $language) {
        $GLOBALS['research_calls']++;
        return array('sources'=>array(), 'topics'=>$GLOBALS['topics'], 'selected'=>$GLOBALS['topics'][2] ?? null);
    }
    public static function topic_used($topic, $language, $post_type, $exclude_job_id = 0) {
        if (($topic['keyword'] ?? '') === 'already used') return true;
        $keyword = strtolower(trim((string) ($topic['keyword'] ?? '')));
        $title = strtolower(trim((string) ($topic['title'] ?? '')));
        foreach (LISUN_AI_Writer_Job_Repository::reserved_topics($language, $post_type, $exclude_job_id) as $held) {
            if ($keyword !== '' && $keyword === strtolower(trim((string) ($held['keyword'] ?? '')))) return true;
            if ($title !== '' && $title === strtolower(trim((string) ($held['title'] ?? '')))) return true;
        }
        return false;
    }
    public static function select_best($topics, $sources, $language, $post_type = 'post', $exclude_job_id = 0) {
        foreach ($topics as $topic) {
            if (($topic['recommendation'] ?? '') !== 'new' || empty($topic['sources'])) continue;
            if (!self::topic_used($topic, $language, $post_type, $exclude_job_id)) return $topic;
        }
        return null;
    }
}
class LISUN_AI_Writer_Logger {
    public static function error($s, $ctx = array()) {}
    public static function warning($s, $ctx = array()) {}
    public static function info($s, $ctx = array()) {}
}
class LISUN_AI_Writer_Job_Repository {
    const STATUS_SUCCEEDED = 'succeeded';
    const STATUS_FAILED = 'failed';
    public static function claim_next($seconds) { return clone $GLOBALS['job']; }
    public static function has_runnable() { return false; }
    public static function owns_lease($id, $owner) { return $GLOBALS['owns_lease']; }
    public static function save_topic_config($id, $owner, $config) {
        if (!$GLOBALS['owns_lease']) return false;
        $GLOBALS['job']->config_snapshot=json_encode($config);
        $GLOBALS['saved_under_lock'] = LISUN_AI_Writer_Admission_Lock::$depth > 0;
        $topic = $config['researched_topic'] ?? array();
        if (!empty($topic['keyword'])) {
            $GLOBALS['reservations'][(int) $id] = array('job_id'=>(int) $id, 'language'=>$GLOBALS['job']->language,
                'post_type'=>$config['topic_workflow']['post_type'] ?? '', 'keyword'=>$topic['keyword'], 'title'=>$topic['title'] ?? '');
        }
        return true;
    }
    public static function reserved_topics($language, $post_type = 'post', $exclude_job_id = 0) {
        $out = array();
        foreach ($GLOBALS['reservations'] as $row) {
            if ((int) $row['job_id'] === (int) $exclude_job_id) continue;
            if ($row['language'] !== $language || $row['post_type'] !== $post_type) continue;
            $out[] = $row;
        }
        return $out;
    }
    public static function mark_succeeded($id, $owner, $post) { return true; }
    public static function mark_failed($id, $owner, $code, $message) { return true; }
    public static function has_active_for_group($group_id, $language = '') { return !empty($GLOBALS['active_group_jobs']); }
    public static function utc_now() { return '2026-12-21 03:30:00'; }
}
final class TestWriter {
    public function generate($id, $language, $status, $by, $options) {
        $GLOBALS['writer_calls']++;
        $GLOBALS['writer_input'] = $options;
        if (is_callable($GLOBALS['during_write'] ?? null)) {
            $callback = $GLOBALS['during_write'];
            $GLOBALS['during_write'] = null;
            $callback();
        }
        return array('post_id'=>3);
    }
}

$idea = array('title'=>'New angle', 'keyword'=>'new idea', 'intent'=>'test planning', 'recommendation'=>'new',
    'sources'=>array('https://source.example/guide'=>'Official source'));
function prep($mode = 'web_publish', $trigger = 'schedule') {
    global $idea;
    $profile = array('mode'=>$mode, 'publisher'=>42, 'post_type'=>'post', 'revision'=>'stable');
    $GLOBALS['options'] = array(
        LISUN_AI_Writer_Scheduled_Topics::OPTION=>array(2=>$profile),
        LISUN_AI_Writer_Settings::OPTION_NAME=>array('worker_enabled'=>true, 'target_post_type'=>'post', 'seo_metadata_enabled'=>true),
    );
    $GLOBALS['option_cache'] = array();
    $GLOBALS['reservations'] = array();
    $GLOBALS['saved_under_lock'] = false;
    LISUN_AI_Writer_Admission_Lock::$depth = 0;
    LISUN_AI_Writer_Admission_Lock::$acquire_calls = 0;
    LISUN_AI_Writer_Settings::$snapshot = null;
    LISUN_AI_Writer_Settings::$active_cache = null;
    (new LISUN_AI_Writer_Settings())->get('worker_enabled'); // prime this request's stale settings cache
    $GLOBALS['during_write'] = null;
    $GLOBALS['enabled']=$GLOBALS['permissions']=$GLOBALS['owns_lease']=$GLOBALS['wp_publish_ok']=true;
    $GLOBALS['edited']=$GLOBALS['duplicate_title']=false;
    $GLOBALS['writer_calls']=$GLOBALS['publication_calls']=$GLOBALS['research_calls']=0;
    $GLOBALS['group_updates']=array();
    $GLOBALS['group_completed_at_utc']=null;
    $GLOBALS['active_group_jobs']=false;
    $GLOBALS['next_unprocessed']=null;
    $GLOBALS['job']=(object) array('id'=>7, 'lease_owner'=>'worker', 'product_id'=>1, 'group_id'=>2, 'post_id'=>0,
        'language'=>'en', 'attempt'=>1,'trigger_type'=>$trigger, 'provider'=>'openai','model'=>'writer',
        'cycle_no'=>1,'requested_by'=>42,'last_error_message'=>'',
        'config_snapshot'=>json_encode(array('topic_workflow'=>$profile)));
    $GLOBALS['posts'] = array(
        1=>(object) array('post_status'=>'publish','post_password'=>'','post_type'=>'products'),
        3=>(object) array('post_status'=>'draft','post_password'=>'','post_type'=>'post','post_author'=>42,'post_title'=>'Generated title'),
    );
    $GLOBALS['meta'] = array(3=>array('_lisun_job_id'=>7,'_lisun_review_status'=>'pending_review','_lisun_seo_status'=>'ai',
        '_lisun_generated_core_content_hash'=>'hash1','_lisun_generated_theme_content_hash'=>'hash2'));
    $GLOBALS['topics'] = array(
        array_merge($idea, array('recommendation'=>'update')),
        array_merge($idea, array('keyword'=>'already used')),
        $idea,
    );
}
$tests=$failed=0;
function chk($condition, $name) {
    global $tests,$failed; $tests++; if (!$condition) $failed++;
    echo ($condition?'ok ':'not ok ').$tests.' - '.$name.PHP_EOL;
}

prep();
chk(is_wp_error(LISUN_AI_Writer_Scheduled_Topics::save(2,'web_publish',false)), 'cannot activate publication by merely selecting a mode');
chk(LISUN_AI_Writer_Scheduled_Topics::save(2,'web_publish',true) === true, 'an authorized operator can opt a group in');
prep();
chk(LISUN_AI_Writer_Scheduled_Topics::has_saved_authorization(2) === true && LISUN_AI_Writer_Scheduled_Topics::has_saved_authorization(2,'news') === false,
    'saved full-auto authorization is recognized only for its recorded active content type');
chk(LISUN_AI_Writer_Scheduled_Topics::save(2,'web_publish',LISUN_AI_Writer_Scheduled_Topics::has_saved_authorization(2)) === true,
    'an already authorized group can save the same full-auto mode again without a hidden confirmation checkbox');
prep();
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['status']==='succeeded' && $r['post_status']==='publish' && $publication_calls===1, 'scheduled job researches, writes and confirms publication');
chk(empty($GLOBALS['group_updates']), 'normal successful scheduled jobs leave cycle bookkeeping to the scheduler so auto-restart remains reachable');
chk($research_calls===1 && $writer_calls===1 && $writer_input['target_keyword']==='new idea', 'update-only and already-targeted ideas are skipped');
chk((json_decode($job->config_snapshot,true)['researched_topic']['title'] ?? '')==='New angle', 'selected topic is checkpointed before calling the writer');
$job->post_id=3;
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='publish' && $publication_calls===1 && $writer_calls===1 && $research_calls===1, 'published checkpoint restart does not repeat work');
prep('web_draft');
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['status']==='succeeded' && $r['post_status']==='draft' && $research_calls===1 && !$publication_calls, 'automatic draft mode researches but never publishes');
prep('web_publish','manual');
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['status']==='succeeded' && $r['post_status']==='draft' && !$research_calls && !$publication_calls, 'manual jobs cannot inherit scheduled publication');
prep(); $permissions=false;
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='draft' && !$publication_calls, 'revoked permissions keep the article a draft');
prep();
$GLOBALS['during_write'] = function () {
    // Another request revokes automatic publication in storage after this
    // request already cached the old workflow option during prepare().
    unset($GLOBALS['options'][LISUN_AI_Writer_Scheduled_Topics::OPTION]);
};
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='draft' && !$publication_calls && empty($GLOBALS['options'][LISUN_AI_Writer_Scheduled_Topics::OPTION]), 'workflow revoked during writing is reloaded outside the request option cache and cannot publish');
prep();
$GLOBALS['during_write'] = function () {
    $GLOBALS['options'][LISUN_AI_Writer_Settings::OPTION_NAME]['worker_enabled'] = false;
};
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='draft' && !$publication_calls && get_post(3)->post_status==='draft', 'global worker switch disabled during writing is reloaded uncached and publication keeps the draft');
prep();
$GLOBALS['during_write'] = function () {
    $GLOBALS['options'][LISUN_AI_Writer_Settings::OPTION_NAME]['target_post_type'] = 'news';
};
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='draft' && !$publication_calls && get_post(3)->post_status==='draft' && get_post(3)->post_type==='post', 'global target post type changed during writing invalidates the old-type publication and keeps that draft');
prep(); $edited=true;
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='draft' && !$publication_calls, 'manual edits prevent publication');
prep(); $duplicate_title=true;
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='draft' && !$publication_calls, 'duplicate final title is left for editorial review');
prep(); $enabled=false;
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk(($r['error_code'] ?? '')==='topic_workflow_changed' && !$research_calls && !$publication_calls, 'disabling the group cancels unpublished queued research');
prep(); $enabled=false;
$cfg=json_decode($GLOBALS['job']->config_snapshot,true); $cfg['manual_run_once']=true; $GLOBALS['job']->config_snapshot=json_encode($cfg);
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['status']==='succeeded' && $r['post_status']==='publish' && $research_calls===1 && $writer_calls===1 && $publication_calls===1,
    'explicit run-once uses the saved authorized full-auto workflow even while the recurring schedule is paused');
chk(!empty($GLOBALS['group_updates']) && $GLOBALS['group_completed_at_utc'] === '2026-12-21 03:30:00',
    'only an exhausted explicit run-once on a paused group marks the cycle complete after success');
prep();
$GLOBALS['options'][LISUN_AI_Writer_Settings::OPTION_NAME]['auto_restart_after_complete']=true;
$cfg=json_decode($GLOBALS['job']->config_snapshot,true); $cfg['manual_run_once']=true; $GLOBALS['job']->config_snapshot=json_encode($cfg);
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status']==='publish' && empty($GLOBALS['group_updates']) && empty($GLOBALS['group_completed_at_utc']),
    'enabled groups with auto_restart_after_complete are never marked completed by the paused manual-run bookkeeping');
prep(); $enabled=false; $permissions=false;
$cfg=json_decode($GLOBALS['job']->config_snapshot,true); $cfg['manual_run_once']=true; $GLOBALS['job']->config_snapshot=json_encode($cfg);
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['status']==='succeeded' && $r['post_status']==='draft' && $publication_calls===0,
    'explicit run-once still keeps a draft when the operator publication permission is no longer valid');
prep(); $wp_publish_ok=false;
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk(($r['error_code'] ?? '')==='publish_failed' && get_post_status(3)==='draft', 'WordPress rejection does not report a successful publication');
prep(); $topics=array(array_merge($idea,array('recommendation'=>'review')));
$r=LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk(($r['error_code'] ?? '')==='topic_no_new' && !$writer_calls && !$publication_calls, 'no grounded original topic means no writing or publishing');

// Two unresolved jobs may have independently researched the same winner before
// either wrote a draft. Selection + reservation + config save are one locked step.
prep();
$job1 = $GLOBALS['job'];
$config1 = json_decode($job1->config_snapshot, true);
$prepared1 = LISUN_AI_Writer_Scheduled_Topics::prepare($job1, 'worker', $config1);
chk(is_array($prepared1) && ($prepared1['target_keyword'] ?? '') === 'new idea' && ($prepared1['researched_topic']['keyword'] ?? '') === 'new idea', 'first worker selects and persists its keyword on the active job');
chk(!empty($reservations[7]) && $reservations[7]['keyword'] === 'new idea' && $GLOBALS['saved_under_lock'], 'selected keyword reservation is saved while holding the cross-request admission lock');
$job2 = clone $job1;
$job2->id = 8; $job2->product_id = 44; $job2->lease_owner = 'worker2';
$GLOBALS['job'] = $job2;
$config2 = array('topic_workflow' => $config1['topic_workflow']);
$job2->config_snapshot = json_encode($config2);
$prepared2 = LISUN_AI_Writer_Scheduled_Topics::prepare($job2, 'worker2', $config2);
chk(is_wp_error($prepared2) && $prepared2->get_error_code() === 'topic_no_new' && !isset($reservations[8]), 'second worker ignores its stale research winner and cannot reserve the keyword already held by the first job');
chk(strpos($GLOBALS['job']->config_snapshot, 'researched_topic') === false && LISUN_AI_Writer_Admission_Lock::$depth === 0, 'rejected second job starts no generation and the selection lock is released');
prep();
$GLOBALS['during_write'] = function () {
    $GLOBALS['reservations'][99] = array('job_id'=>99, 'language'=>'en', 'post_type'=>'post',
        'keyword'=>'new idea', 'title'=>'A differently polished title');
};
$r = LISUN_AI_Writer_Job_Service::run_next(new TestWriter());
chk($r['post_status'] === 'draft' && !$publication_calls && get_post_status(3) === 'draft', 'final publication also refuses a keyword claimed by another active brief even when the polished title differs');
echo "$tests checks, $failed failed".PHP_EOL;
exit($failed ? 1 : 0);
