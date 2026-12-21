<?php
/** Regression checks against the real Settings class and a request-caching option double. */
define('ABSPATH', __DIR__);
$GLOBALS['persistent_options'] = array(
    'lisun_ai_writer_settings' => array('worker_enabled' => true, 'target_post_type' => 'post', 'seo_metadata_enabled' => true),
);
$GLOBALS['request_options_cache'] = array();
function add_action($hook, $callback) {}
function wp_parse_args($args, $defaults) { return array_merge($defaults, is_array($args) ? $args : array()); }
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_textarea_field($value) { return trim(strip_tags((string) $value)); }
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
function __($message, $domain) { return $message; }
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WEEK_IN_SECONDS', 604800);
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
$request_settings->set_all(array(
    'worker_enabled' => true, 'enable_logging' => true, 'auto_restart_after_complete' => true,
    'external_cron_token_hash' => 'sentinel', 'daily_job_limit' => 50,
));
$request_settings->save_from_post(array(
    'default_language' => 'en', 'external_cron_token_clear' => '1', 'daily_job_limit' => 0,
), 'writing');
$values = $request_settings->get_all();
chk($values['worker_enabled'] && $values['enable_logging'] && $values['auto_restart_after_complete'],
    'saving writing defaults preserves unrelated switches');
chk($values['external_cron_token_hash'] === 'sentinel' && $values['daily_job_limit'] === 50,
    'cross-section fields cannot change the cron secret or budget');
chk(!$values['seo_metadata_enabled'] && $values['default_language'] === 'en',
    'an omitted checkbox in the active section is unchecked');
$request_settings->save_from_post(array('enable_logging' => '1'), 'advanced');
chk(!$request_settings->get('worker_enabled') && $request_settings->get('auto_restart_after_complete'),
    'pausing the worker does not turn off group cycling');
$defaults = $request_settings->get_all();
chk(($defaults['image_source_mode'] ?? '') === 'product' && !empty($defaults['image_folder_fallback'])
    && ($defaults['youtube_api_key'] ?? null) === '' && empty($defaults['youtube_rotation_enabled'])
    && ($defaults['youtube_playlist_map'] ?? null) === '' && !empty($defaults['youtube_video_fallback']),
    'media configuration defaults preserve the existing product media until the pool executor is enabled');
$media_key = 'AIza-test-youtube-key-1234';
$request_settings->save_from_post(array(
    'image_source_mode' => 'wpmf_model', 'image_folder_fallback' => '1',
    'youtube_api_key' => $media_key, 'youtube_rotation_enabled' => '1',
    'youtube_playlist_map' => "LSG-1800B=https://www.youtube.com/playlist?list=PLtest\nHM-700=PLother",
    'youtube_video_fallback' => '1',
), 'media');
$media = $request_settings->get_all();
chk($media['image_source_mode'] === 'wpmf_model' && !empty($media['image_folder_fallback'])
    && $media['youtube_api_key'] === $media_key && !empty($media['youtube_rotation_enabled'])
    && strpos($media['youtube_playlist_map'], 'LSG-1800B=https://www.youtube.com/playlist?list=PLtest') !== false
    && strpos($media['youtube_playlist_map'], "HM-700=PLother") !== false && !empty($media['youtube_video_fallback']),
    'media tab persists image mode, folder fallback, API key, rotation switch and per-model playlist map');
$request_settings->save_from_post(array(
    'image_source_mode' => 'invalid-mode', 'youtube_api_key' => '',
    'youtube_playlist_map' => 'HM-700=PLother',
), 'media');
$media_after = $request_settings->get_all();
chk($media_after['youtube_api_key'] === $media_key, 'saving the media tab with a blank key input preserves the stored YouTube key');
chk($media_after['image_source_mode'] === 'wpmf_model', 'invalid image mode cannot overwrite the saved media mode');
chk(empty($media_after['image_folder_fallback']) && empty($media_after['youtube_rotation_enabled']) && empty($media_after['youtube_video_fallback']),
    'omitted media checkboxes are saved as disabled');
$request_settings->save_from_post(array('youtube_api_key' => 'AIza-replacement-key-9999'), 'media');
chk($request_settings->get('youtube_api_key') === 'AIza-replacement-key-9999', 'entering a new key replaces the stored YouTube key');
echo "$checks checks, $failed failed" . PHP_EOL;
exit($failed ? 1 : 0);
