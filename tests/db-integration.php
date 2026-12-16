<?php
/**
 * MySQL integration checks for schema + Job_Repository.
 *
 * Intended for a disposable MySQL/MariaDB database supplied via env:
 *   AIW_TEST_DB_HOST, AIW_TEST_DB_USER, AIW_TEST_DB_PASS, AIW_TEST_DB_NAME
 *
 * It creates tables with the plugin's schema and never points at production
 * tables unless you explicitly give it such a database (do not do that).
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/aiw-test-wp-' . getmypid();
$upgrade_dir = $tmp . '/wp-admin/includes';
if (!is_dir($upgrade_dir)) {
    mkdir($upgrade_dir, 0777, true);
}
file_put_contents($upgrade_dir . '/upgrade.php', "<?php\nfunction dbDelta(\$sql){ global \$wpdb; \$r=\$wpdb->query(\$sql); if(\$r===false){return array('error'=>\$wpdb->last_error);} return array(); }\n");
define('ABSPATH', $tmp . '/');

class WP_Error {
    public $code; public $message; public $data;
    public function __construct($code='', $message='', $data='') { $this->code=$code; $this->message=$message; $this->data=$data; }
    public function get_error_code(){ return $this->code; }
    public function get_error_message(){ return $this->message; }
    public function get_error_data(){ return $this->data; }
}
function is_wp_error($x){ return $x instanceof WP_Error; }
function __($s,$d=null){ return $s; }
function sanitize_key($k){ return preg_replace('/[^a-z0-9_\-]/','',strtolower((string)$k)); }
function sanitize_text_field($s){ return trim(strip_tags((string)$s)); }
function wp_strip_all_tags($s){ return trim(strip_tags((string)$s)); }
function wp_json_encode($v){ return json_encode($v, JSON_UNESCAPED_UNICODE); }
function wp_generate_uuid4(){
    $b=random_bytes(16); $b[6]=chr((ord($b[6])&0x0f)|0x40); $b[8]=chr((ord($b[8])&0x3f)|0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b),4));
}
function delete_transient($k){ return true; }
function wp_timezone(){ return new DateTimeZone('UTC'); }
class LISUN_AI_Writer_Settings {
    public static $data = array();
    public function get($key, $default = null) {
        return array_key_exists($key, self::$data) ? self::$data[$key] : $default;
    }
}

class Test_WPDB {
    public $prefix = 'wptest_';
    public $posts = 'wptest_posts';
    public $postmeta = 'wptest_postmeta';
    public $insert_id = 0;
    public $last_error = '';
    private $db;
    public function __construct($host,$user,$pass,$name){
        $this->db = new mysqli($host,$user,$pass,$name);
        if ($this->db->connect_error) { throw new RuntimeException('DB connect failed: '.$this->db->connect_error); }
        $this->db->set_charset('utf8mb4');
    }
    public function get_charset_collate(){ return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
    public function suppress_errors($v=true){ return false; }
    public function esc_like($s){ return addcslashes((string)$s, '_%\\'); }
    public function prepare($query, ...$args){
        if (count($args)===1 && is_array($args[0])) { $args=$args[0]; }
        $i=0;
        return preg_replace_callback('/(?<!%)%(?:(\d+)\$)?([sdf])/', function($m) use ($args,&$i){
            $v = $args[$i++];
            if ($m[2]==='s') return $v===null ? 'NULL' : "'".$this->db->real_escape_string((string)$v)."'";
            if ($m[2]==='d') return (string)(int)$v;
            return (string)(float)$v;
        }, $query);
    }
    public function query($sql){
        $r=$this->db->query($sql);
        if ($r===false) { $this->last_error=$this->db->error; return false; }
        $this->last_error='';
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i',$sql)) {
            if (preg_match('/^\s*INSERT/i',$sql)) $this->insert_id=$this->db->insert_id;
            return $this->db->affected_rows;
        }
        if ($r===true) return true;
        return $this->db->affected_rows;
    }
    private function rows($sql,$mode){
        $r=$this->db->query($sql);
        if ($r===false) { $this->last_error=$this->db->error; return array(); }
        $out=array();
        while($row=$r->fetch_assoc()) { $out[] = $mode==='ASSOC' ? $row : (object)$row; }
        $r->free();
        return $out;
    }
    public function get_results($sql,$output=OBJECT){ return $this->rows($sql, $output===ARRAY_A ? 'ASSOC' : 'OBJ'); }
    public function get_row($sql,$output=OBJECT){ $rows=$this->rows($sql, $output===ARRAY_A ? 'ASSOC' : 'OBJ'); return $rows ? $rows[0] : null; }
    public function get_col($sql,$col=0){ $r=$this->db->query($sql); if(!$r)return array(); $out=array(); while($row=$r->fetch_row()){$out[]=$row[(int)$col];} return $out; }
    public function get_var($sql,$x=0,$y=0){ $r=$this->db->query($sql); if(!$r)return null; $row=$r->fetch_row(); return $row ? $row[0] : null; }
    private function values($data,$formats){ $out=array(); foreach($data as $v){ if($v===null)$out[]='NULL'; elseif(is_int($v)||is_float($v))$out[]=(string)$v; else $out[]="'".$this->db->real_escape_string((string)$v)."'"; } return implode(',',$out); }
    public function insert($table,$data,$format=null){ $cols='`'.implode('`,`',array_keys($data)).'`'; $sql="INSERT INTO `{$table}` ({$cols}) VALUES (".$this->values($data,$format).")"; return $this->query($sql); }
    public function update($table,$data,$where,$format=null,$where_format=null){ $sets=array(); foreach($data as $k=>$v){$sets[]='`'.$k.'`='.($v===null?'NULL':(is_int($v)||is_float($v)?(string)$v:"'".$this->db->real_escape_string((string)$v)."'"));} $wh=array(); foreach($where as $k=>$v){$wh[]='`'.$k.'`'.($v===null?' IS NULL':'='.(is_int($v)||is_float($v)?(string)$v:"'".$this->db->real_escape_string((string)$v)."'"));} $sql="UPDATE `{$table}` SET ".implode(',',$sets)." WHERE ".implode(' AND ',$wh); return $this->query($sql); }
    public function delete($table,$where,$where_format=null){ $wh=array(); foreach($where as $k=>$v){$wh[]='`'.$k.'`='.($v===null?'NULL':(is_int($v)||is_float($v)?(string)$v:"'".$this->db->real_escape_string((string)$v)."'"));} return $this->query("DELETE FROM `{$table}` WHERE ".implode(' AND ',$wh)); }
}

define('OBJECT', 'OBJECT');
define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WEEK_IN_SECONDS', 604800);

$host = getenv('AIW_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('AIW_TEST_DB_USER');
$pass = getenv('AIW_TEST_DB_PASS');
$name = getenv('AIW_TEST_DB_NAME');
if (!$user || !$name) { fwrite(STDERR, "Set AIW_TEST_DB_USER and AIW_TEST_DB_NAME to a disposable test database.\n"); exit(2); }
if (!defined('DB_NAME')) define('DB_NAME', $name);
putenv('AIW_TEST_DB_PASS='.$pass);

$wpdb = new Test_WPDB($host,$user,$pass,$name);
$GLOBALS['wpdb']=$wpdb;
require $root . '/includes/class-db.php';
require $root . '/includes/class-job-repository.php';
require $root . '/includes/class-api-ledger.php';
require $root . '/includes/class-budget-guard.php';
require $root . '/includes/class-admission-lock.php';

$tests=0; $failed=0;
function check($cond,$name){ global $tests,$failed; $tests++; if($cond){echo "ok: {$name}\n";}else{$failed++;echo "FAIL: {$name}\n";} }

// Reset only this test database's prefixed tables.
foreach (array('jobs','api_calls','logs','group_products','groups') as $suffix) {
    $wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}lisun_ai_writer_{$suffix}`");
}

check(LISUN_AI_Writer_DB::create_tables() === true, 'schema creates and verifies all tables/columns/indexes');
$wpdb->query("CREATE TABLE IF NOT EXISTS `{$wpdb->posts}` (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_title VARCHAR(255) NOT NULL DEFAULT '',
    post_status VARCHAR(20) NOT NULL DEFAULT 'publish',
    PRIMARY KEY (ID)
) {$wpdb->get_charset_collate()}");
$wpdb->query("CREATE TABLE IF NOT EXISTS `{$wpdb->postmeta}` (
    meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    meta_key VARCHAR(255) NOT NULL DEFAULT '',
    meta_value LONGTEXT,
    PRIMARY KEY (meta_id),
    KEY post_id (post_id)
) {$wpdb->get_charset_collate()}");

$now=LISUN_AI_Writer_Job_Repository::utc_now();
$j1=LISUN_AI_Writer_Job_Repository::enqueue(array(
    'product_id'=>101,'language'=>'en','group_id'=>7,'cycle_no'=>1,'trigger_type'=>'schedule','provider'=>'openai','model'=>'gpt-test',
    'config'=>array('language'=>'en','provider'=>'openai','model'=>'gpt-test','target_keyword'=>'widget'),'max_attempts'=>2,
));
if (is_wp_error($j1)) { echo '  enqueue error: ' . $j1->get_error_message() . ' ' . json_encode($j1->get_error_data()) . "\n"; }
check(is_int($j1) && $j1>0, 'enqueue returns a job id');
$j2=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>101,'language'=>'en','max_attempts'=>2));
check(is_wp_error($j2) && $j2->get_error_code()==='job_exists','second active job is rejected by unique active_key');
$dup=$j2->get_error_data(); check(isset($dup['job_id']) && (int)$dup['job_id']===$j1,'duplicate error identifies existing job');

$claimed=LISUN_AI_Writer_Job_Repository::claim_next(300);
check($claimed && (int)$claimed->id===$j1 && $claimed->status==='running' && (int)$claimed->attempt===1 && strlen($claimed->lease_owner)>=32,'claim_next atomically claims job and records owner/attempt');
$again=LISUN_AI_Writer_Job_Repository::claim_next(300);
check($again===false,'a running job is not claimed twice');
$owner=$claimed->lease_owner;
check(LISUN_AI_Writer_Job_Repository::owns_lease($j1,$owner)===true && LISUN_AI_Writer_Job_Repository::owns_lease($j1,'wrong-owner')===false,'lease ownership accepts only the live owner token');
check(LISUN_AI_Writer_Job_Repository::set_post_id($j1,55,'wrong-owner')===false,'wrong lease owner cannot checkpoint a draft');
check(LISUN_AI_Writer_Job_Repository::set_post_id($j1,55,$owner)===true,'live owner can checkpoint draft post id');
check(LISUN_AI_Writer_Job_Repository::set_post_id($j1,55,$owner)===true,'repeating the same draft checkpoint with live lease stays successful');
check((int)LISUN_AI_Writer_Job_Repository::get($j1)->post_id===55,'checkpoint post id is persisted');
check(LISUN_AI_Writer_Job_Repository::mark_succeeded($j1,'wrong-owner',55)===false,'wrong lease owner cannot complete job');
check(LISUN_AI_Writer_Job_Repository::mark_succeeded($j1,$owner,55)===true,'owner can complete job');
check(LISUN_AI_Writer_Job_Repository::owns_lease($j1,$owner)===false,'completed job no longer has a live lease for its old worker');
check(LISUN_AI_Writer_Job_Repository::find_active(101,'en')===null,'succeeded job releases active_key');

$j3=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>101,'language'=>'en','max_attempts'=>2));
check(is_int($j3) && $j3!==$j1,'a completed target can be explicitly enqueued again');
$c3=LISUN_AI_Writer_Job_Repository::claim_next(300); $own3=$c3->lease_owner;
$s=LISUN_AI_Writer_Job_Repository::mark_retry($j3,$own3,'rate_limited','slow down',0);
check($s==='retry_wait','retryable failure becomes retry_wait when attempts remain');
$c3b=LISUN_AI_Writer_Job_Repository::claim_next(300);
check($c3b && (int)$c3b->attempt===2,'retry is claimed with incremented attempt');
$s=LISUN_AI_Writer_Job_Repository::mark_retry($j3,$c3b->lease_owner,'rate_limited','still limited',60);
check($s==='failed','failure becomes terminal when attempts exhausted');
$blocked=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>101,'language'=>'en'));
check(is_wp_error($blocked) && (int)$blocked->get_error_data()['job_id']===$j3,'failed job keeps active key and blocks automatic re-enqueue');
check(LISUN_AI_Writer_Job_Repository::retry_failed($j3)===true,'operator retry resets failed job');
$c3c=LISUN_AI_Writer_Job_Repository::claim_next(300); check($c3c && (int)$c3c->attempt===1,'manual retry gets a fresh attempt budget');
$s=LISUN_AI_Writer_Job_Repository::mark_retry($j3,$c3c->lease_owner,'timeout','wait',60);
check($s==='retry_wait','fresh attempt can enter retry_wait');
check(LISUN_AI_Writer_Job_Repository::cancel($j3)!==false,'waiting retry can be cancelled');
check(LISUN_AI_Writer_Job_Repository::find_active(101,'en')===null,'cancel releases active key');

$j4=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>202,'language'=>'zh','max_attempts'=>3));
$c4=LISUN_AI_Writer_Job_Repository::claim_next(300); $own4=$c4->lease_owner;
$wpdb->query($wpdb->prepare("UPDATE `{$wpdb->prefix}lisun_ai_writer_jobs` SET lease_expires_at_utc = %s WHERE id = %d",'2000-01-01 00:00:00',$j4));
$c4b=LISUN_AI_Writer_Job_Repository::claim_next(300);
check($c4b && (int)$c4b->id===$j4 && (int)$c4b->attempt===2 && $c4b->lease_owner!==$own4,'expired lease is recovered with a new owner and attempt');
check(LISUN_AI_Writer_Job_Repository::mark_succeeded($j4,$own4,999)===false,'stale owner cannot complete a recovered job');

$j5=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>303,'language'=>'en','max_attempts'=>3));
$c5=LISUN_AI_Writer_Job_Repository::claim_next(300); $own5=$c5->lease_owner;
$park=LISUN_AI_Writer_Job_Repository::park_until($j5,$own5,time()+3600,'budget_exceeded','budget');
$row5=LISUN_AI_Writer_Job_Repository::get($j5);
check($park===true && $row5->status==='retry_wait' && (int)$row5->attempt===0,'budget park does not consume attempts');
check(LISUN_AI_Writer_Job_Repository::claim_next(300)===false,'parked job is not runnable before available_at');
$wpdb->query($wpdb->prepare("UPDATE `{$wpdb->prefix}lisun_ai_writer_jobs` SET available_at_utc = %s WHERE id = %d",'2000-01-01 00:00:00',$j5));
$c5b=LISUN_AI_Writer_Job_Repository::claim_next(300);
check($c5b && (int)$c5b->id===$j5 && (int)$c5b->attempt===1,'parked job runs again after reset window');

check(count(LISUN_AI_Writer_Job_Repository::list_recent(10))>=4,'job list returns recent jobs');
check(LISUN_AI_Writer_Job_Repository::count_jobs_since('2000-01-01 00:00:00')>=4,'count_jobs_since works');

// ---------- API ledger / budget ----------
LISUN_AI_Writer_Settings::$data = array(
    'pricing_rules' => array('openai' => array('gpt-test' => array('input' => 2, 'output' => 8))),
    'pricing_openai' => 10,
    'daily_budget_cny' => 0.0005,
    'monthly_budget_cny' => 0,
    'daily_job_limit' => 0,
    'monthly_job_limit' => 0,
);
$call=LISUN_AI_Writer_Api_Ledger::record(array(
    'job_id'=>$j1,'post_id'=>55,'product_id'=>101,'operation'=>'article','provider'=>'openai',
    'model_requested'=>'gpt-test','model_returned'=>'gpt-test-2026','attempt_count'=>1,'http_code'=>200,
    'status'=>'succeeded','finish_reason'=>'stop','usage'=>array('prompt_tokens'=>100,'completion_tokens'=>50,'total_tokens'=>150),'latency_ms'=>1200,
));
check(is_int($call)&&$call>0,'API ledger accepts one successful call');
$sum=LISUN_AI_Writer_Api_Ledger::summary();
check($sum['calls']===1&&$sum['succeeded']===1&&$sum['failed']===0,'ledger summary counts calls and successes');
check($sum['prompt_tokens']===100&&$sum['completion_tokens']===50&&$sum['total_tokens']===150,'ledger stores input/output tokens separately');
if (abs($sum['estimated_cost']-0.0006)>=0.0000001) { echo '  actual estimated_cost=' . var_export($sum['estimated_cost'], true) . ' row=' . json_encode($wpdb->get_row("SELECT * FROM `{$wpdb->prefix}lisun_ai_writer_api_calls` WHERE id=$call")) . "\n"; }
check(abs($sum['estimated_cost']-0.0006)<0.0000001,'ledger computes input/output model-specific cost');
$call2=LISUN_AI_Writer_Api_Ledger::record(array(
    'job_id'=>$j1,'product_id'=>101,'operation'=>'seo','provider'=>'openai','model_requested'=>'gpt-test','model_returned'=>'gpt-test',
    'status'=>'failed','http_code'=>429,'error_code'=>'rate_limited','error_message'=>'slow down','usage'=>array(),
));
check(is_int($call2)&&$call2>0,'API ledger records a failed call');
$sum=LISUN_AI_Writer_Api_Ledger::summary();
check($sum['calls']===2&&$sum['failed']===1&&abs($sum['error_rate']-50)<0.01,'ledger error rate is API-call based');
check(LISUN_AI_Writer_Api_Ledger::attach_post($j1,55)===1,'ledger attaches post_id to call rows');
$budget=LISUN_AI_Writer_Budget_Guard::check();
check(is_wp_error($budget)&&$budget->get_error_code()==='budget_exceeded','budget guard blocks before next paid call when spent exceeds daily cap');
$err=$budget->get_error_data(); check(!empty($err['retry_at'])&&$err['retry_at']>time(),'budget block reports next reset time');

// ---------- Admission quota is separate from paid-call budget ----------
$wpdb->query("TRUNCATE TABLE `{$wpdb->prefix}lisun_ai_writer_jobs`");
LISUN_AI_Writer_Settings::$data = array(
    'pricing_rules' => array(),
    'pricing_openai' => 10,
    'daily_budget_cny' => 100,
    'monthly_budget_cny' => 0,
    'daily_job_limit' => 1,
    'monthly_job_limit' => 0,
);
check(LISUN_AI_Writer_Budget_Guard::check_admission() === true, 'first job under daily quota is admitted');
$admitted=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>505,'language'=>'en','max_attempts'=>2));
check(is_int($admitted)&&$admitted>0,'admitted job is inserted');
$admission=LISUN_AI_Writer_Budget_Guard::check_admission();
check(is_wp_error($admission)&&$admission->get_error_code()==='job_limit_exceeded','job-count limit blocks only the next admission');
check(LISUN_AI_Writer_Budget_Guard::check_budget() === true, 'paid-call budget check stays open for the already admitted job at quota');
$admitted_claim=LISUN_AI_Writer_Job_Repository::claim_next(300);
check($admitted_claim && (int)$admitted_claim->id===$admitted,'already admitted job can still be claimed at quota');

// A manual or other-group active job on a member product must delay group completion.
$wpdb->query("TRUNCATE TABLE `{$wpdb->prefix}lisun_ai_writer_jobs`");
$wpdb->insert($wpdb->prefix.'lisun_ai_writer_group_products',array('group_id'=>88,'product_id'=>606));
$external_job=LISUN_AI_Writer_Job_Repository::enqueue(array('group_id'=>null,'product_id'=>606,'language'=>'en','trigger_type'=>'manual','max_attempts'=>2));
check(is_int($external_job),'manual job for group member is queued');
check(LISUN_AI_Writer_Job_Repository::has_active_for_group(88,'en') === true,'member-product manual job blocks this group from declaring completion');
$ext_claim=LISUN_AI_Writer_Job_Repository::claim_next(300);
LISUN_AI_Writer_Job_Repository::mark_failed($external_job,$ext_claim->lease_owner,'failed','test failure');
check(LISUN_AI_Writer_Job_Repository::has_active_for_group(88,'en') === true,'failed unresolved member job still blocks group completion');
LISUN_AI_Writer_Job_Repository::cancel($external_job);
check(LISUN_AI_Writer_Job_Repository::has_active_for_group(88,'en') === false,'cancelled external job no longer blocks group');

// ---------- Group cap counts unresolved active jobs as reservations ----------
$wpdb->query("TRUNCATE TABLE `{$wpdb->prefix}lisun_ai_writer_jobs`");
$wpdb->query("TRUNCATE TABLE `{$wpdb->posts}`");
$wpdb->query("TRUNCATE TABLE `{$wpdb->postmeta}`");
$wpdb->query("TRUNCATE TABLE `{$wpdb->prefix}lisun_ai_writer_group_products`");
$reserved_job=LISUN_AI_Writer_Job_Repository::enqueue(array('group_id'=>77,'product_id'=>707,'language'=>'en','cycle_no'=>1,'trigger_type'=>'schedule'));
check(LISUN_AI_Writer_Job_Repository::count_unmaterialized_active_for_group(77)===1,'queued/running/retry job reserves one group slot before any post exists');
$wpdb->insert($wpdb->posts,array('ID'=>9001,'post_title'=>'Reserved output','post_status'=>'draft'));
$wpdb->insert($wpdb->postmeta,array('post_id'=>9001,'meta_key'=>'_lisun_job_id','meta_value'=>(string)$reserved_job));
$wpdb->insert($wpdb->postmeta,array('post_id'=>9001,'meta_key'=>'_lisun_group_id','meta_value'=>'77'));
$unmaterialized_after=LISUN_AI_Writer_Job_Repository::count_unmaterialized_active_for_group(77);
check($unmaterialized_after===0,'active job already materialized as a group post is not double-counted');

// ---------- Paginated/filterable task list ----------
$wpdb->query("TRUNCATE TABLE `{$wpdb->prefix}lisun_ai_writer_jobs`");
$wpdb->query("TRUNCATE TABLE `{$wpdb->posts}`");
$wpdb->query("TRUNCATE TABLE `{$wpdb->postmeta}`");
$wpdb->insert($wpdb->posts,array('ID'=>111,'post_title'=>'Alpha Widget','post_status'=>'publish'));
$wpdb->insert($wpdb->posts,array('ID'=>222,'post_title'=>'Beta Sensor','post_status'=>'publish'));
$wpdb->insert($wpdb->posts,array('ID'=>333,'post_title'=>'Gamma Meter','post_status'=>'publish'));
$failed_id=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>111,'language'=>'en','max_attempts'=>1));
$queued_id=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>222,'language'=>'en'));
$done_id=LISUN_AI_Writer_Job_Repository::enqueue(array('product_id'=>333,'language'=>'zh'));
$wpdb->update($wpdb->prefix.'lisun_ai_writer_jobs',array('status'=>'failed','last_error_code'=>'old_failure'),array('id'=>$failed_id));
$wpdb->update($wpdb->prefix.'lisun_ai_writer_jobs',array('status'=>'succeeded','active_key'=>null),array('id'=>$done_id));
$failed_page=LISUN_AI_Writer_Job_Repository::query(array('status'=>'failed'));
check($failed_page['total']===1&&(int)$failed_page['jobs'][0]->id===(int)$failed_id,'status filter always exposes failed task even after newer jobs');
$search_page=LISUN_AI_Writer_Job_Repository::query(array('search'=>'Alpha'));
check($search_page['total']===1&&(int)$search_page['jobs'][0]->id===(int)$failed_id,'product-name search finds task');
$id_search=LISUN_AI_Writer_Job_Repository::query(array('search'=>'222'));
check($id_search['total']===1&&(int)$id_search['jobs'][0]->id===(int)$queued_id,'numeric product ID search finds task');
$paged=LISUN_AI_Writer_Job_Repository::query(array('page'=>2,'per_page'=>1));
check($paged['total']===3&&$paged['pages']===3&&$paged['page']===2&&count($paged['jobs'])===1,'task list is paginated instead of truncating at 100');

// ---------- Cross-connection admission lock ----------
$second = new Test_WPDB($host,$user,$pass,$name);
$name_method = new ReflectionMethod('LISUN_AI_Writer_Admission_Lock','name');
@$name_method->setAccessible(true);
$lock_name = $name_method->invoke(null);
check(LISUN_AI_Writer_Admission_Lock::acquire(0)===true,'first connection acquires admission lock');
check(LISUN_AI_Writer_Admission_Lock::acquire(0)===true && LISUN_AI_Writer_Admission_Lock::is_held(),'nested acquire in the same request is reentrant');
LISUN_AI_Writer_Admission_Lock::release();
check(LISUN_AI_Writer_Admission_Lock::is_held(),'inner reentrant release does not drop the outer lock');
$contended = $second->get_var($second->prepare('SELECT GET_LOCK(%s, 0)',$lock_name));
check((string)$contended==='0','second DB connection still cannot acquire admission lock after inner release');
LISUN_AI_Writer_Admission_Lock::release();
$acquired_after_release = $second->get_var($second->prepare('SELECT GET_LOCK(%s, 0)',$lock_name));
check((string)$acquired_after_release==='1','second connection acquires lock after first releases it');
$second->get_var($second->prepare('SELECT RELEASE_LOCK(%s)',$lock_name));

echo "\n{$tests} DB checks, {$failed} failed\n";
exit($failed ? 1 : 0);
