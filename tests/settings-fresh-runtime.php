<?php
/** Regression checks against the real Settings class and a request-caching option double. */
define('ABSPATH', __DIR__);
$GLOBALS['persistent_options'] = array(
    'lisun_ai_writer_settings' => array('worker_enabled' => true, 'target_post_type' => 'post', 'seo_metadata_enabled' => true),
);
$GLOBALS['request_options_cache'] = array();
function add_action($hook, $callback) {}
function wp_parse_args($args, $defaults) { return array_merge($defaults, is_array($args) ? $args : array()); }
function get_option($key, $default = false) {
    if (array_key_exists($key, $GLOBALS['request_options_cache'])) return $GLOBALS['request_options_cache'][$key];
    if (!array_key_exists($key, $GLOBALS['persistent_options'])) return $default;
    $GLOBALS['request_options_cache'][$key] = $GLOBALS['persistent_options'][$key];
    return $GLOBALS['persistent_options'][$key];
}
function update_option($key, $value, $autoload = null) {
    $GLOBALS['persistent_options'][$key] = $value;
    $GLOBALS['request_options_cache'][$key] = $value;
    return true;
}
function wp_cache_delete($key, $group = '') {
    if ($group === 'options') {
        if ($key === 'alloptions' || $key === 'notoptions') $GLOBALS['request_options_cache'] = array();
        else unset($GLOBALS['request_options_cache'][$key]);
    }
    return true;
}
require dirname(__DIR__) . '/includes/class-settings.php';
$checks = $failed = 0;
function chk($condition, $name) {
    global $checks, $failed;
    $checks++;
    if (!$condition) $failed++;
    echo ($condition ? 'ok ' : 'not ok ') . $checks . ' - ' . $name . PHP_EOL;
}
$request_settings = new LISUN_AI_Writer_Settings();
chk($request_settings->get('worker_enabled') === true && LISUN_AI_Writer_Settings::get_active_post_type() === 'post', 'request-local settings are primed to enabled/post');
// Another request changes storage while this worker is still writing.
$GLOBALS['persistent_options']['lisun_ai_writer_settings']['worker_enabled'] = false;
$GLOBALS['persistent_options']['lisun_ai_writer_settings']['target_post_type'] = 'news';
$runtime = LISUN_AI_Writer_Settings::fresh_runtime();
chk($runtime['worker_enabled'] === false && $runtime['target_post_type'] === 'news', 'real Settings::fresh_runtime reloads worker switch and target type outside request option cache');
chk($request_settings->get('worker_enabled') === false && LISUN_AI_Writer_Settings::get_active_post_type() === 'news', 'real Settings class remains fresh after the reload (no stale static/local cache)');
echo "$checks checks, $failed failed" . PHP_EOL;
exit($failed ? 1 : 0);
