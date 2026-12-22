<?php
/**
 * Small, dependency-free WordPress stub layer for the pure unit tests.
 *
 * The real WordPress test suite is the authoritative integration environment;
 * this file exists so repository checks can run on a stock PHP CLI as well.
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('LISUN_AI_WRITER_DIR', dirname(__DIR__) . '/');
define('LISUN_AI_WRITER_VERSION', '2.8.0');

$GLOBALS['test_filters'] = array();
$GLOBALS['test_http_queue'] = array();
$GLOBALS['test_transients'] = array();
$GLOBALS['test_http_requests'] = array();
$GLOBALS['test_options'] = array();
$GLOBALS['test_logs'] = array();

if (!function_exists('mb_strlen')) {
    function mb_strlen($string, $encoding = null) {
        return preg_match_all('/./us', (string) $string, $m) ?: 0;
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr($string, $start, $length = null, $encoding = null) {
        preg_match_all('/./us', (string) $string, $m);
        $chars = $m[0];
        return implode('', array_slice($chars, $start, $length));
    }
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower($string, $encoding = null) {
        return strtolower((string) $string);
    }
}
if (!function_exists('mb_stripos')) {
    function mb_stripos($haystack, $needle, $offset = 0, $encoding = null) {
        return stripos((string) $haystack, (string) $needle, $offset);
    }
}
if (!function_exists('mb_strpos')) {
    function mb_strpos($haystack, $needle, $offset = 0, $encoding = null) {
        return strpos((string) $haystack, (string) $needle, $offset);
    }
}
if (!function_exists('mb_strtoupper')) {
    function mb_strtoupper($string, $encoding = null) {
        return strtoupper((string) $string);
    }
}
if (!function_exists('mb_strrpos')) {
    function mb_strrpos($haystack, $needle, $offset = 0, $encoding = null) {
        $haystack = (string) $haystack;
        $needle = (string) $needle;
        if ($needle === '') return false;
        $last = false;
        $start = 0;
        while (($pos = mb_strpos($haystack, $needle, $start)) !== false) {
            $last = $pos;
            $start = $pos + 1;
        }
        return $last;
    }
}

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code = '', $message = '', $data = '') {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error($thing) { return $thing instanceof WP_Error; }
function __($text, $domain = null) { return $text; }
function esc_html__($text, $domain = null) { return $text; }
function esc_attr__($text, $domain = null) { return $text; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_textarea($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw($text) { return trim((string) $text); }
function wp_json_encode($value) { return json_encode($value, JSON_UNESCAPED_UNICODE); }
function wp_strip_all_tags($text) {
    $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $text);
    return trim(strip_tags($text));
}
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_text_field($text) { return trim(strip_tags((string) $text)); }
function sanitize_textarea_field($text) { return trim(strip_tags((string) $text)); }
function wp_kses($string, $allowed_html = array(), $allowed_protocols = array()) {
    // Test-only approximation. Production uses WordPress' wp_kses().
    $string = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*>.*?</\1>#is', '', (string) $string);
    $string = preg_replace('/\son[a-z]+\s*=\s*(["\']).*?\1/is', '', $string);
    return strip_tags($string, '<' . implode('><', array_keys((array) $allowed_html)) . '>');
}
function force_balance_tags($text) { return $text; }
function apply_filters($tag, $value) {
    $args = func_get_args();
    foreach ($GLOBALS['test_filters'][$tag] ?? array() as $callback) {
        $value = call_user_func_array($callback, array_merge(array($value), array_slice($args, 2)));
    }
    return $value;
}
function add_filter($tag, $callback) { $GLOBALS['test_filters'][$tag][] = $callback; return true; }
function get_option($key, $default = false) { return array_key_exists($key, $GLOBALS['test_options']) ? $GLOBALS['test_options'][$key] : $default; }
function update_option($key, $value) { $GLOBALS['test_options'][$key] = $value; return true; }
function get_transient($key) {
    return array_key_exists($key, $GLOBALS['test_transients']) ? $GLOBALS['test_transients'][$key] : false;
}
function set_transient($key, $value, $ttl = 0) {
    $GLOBALS['test_transients'][$key] = $value;
    return true;
}
function delete_transient($key) {
    unset($GLOBALS['test_transients'][$key]);
    return true;
}
function get_post_meta($post_id, $key = '', $single = false) {
    if (isset($GLOBALS['test_post_meta'][(int) $post_id]) && array_key_exists($key, $GLOBALS['test_post_meta'][(int) $post_id])) {
        return $GLOBALS['test_post_meta'][(int) $post_id][$key];
    }
    return '';
}
function current_user_can($cap) { return false; }
function wp_timezone() { return new DateTimeZone('UTC'); }

function test_reset_http($queue = array()) {
    $GLOBALS['test_http_queue'] = $queue;
    $GLOBALS['test_http_requests'] = array();
}

function test_http_response($code, $body = '{}', $headers = array()) {
    return array(
        'response' => array('code' => (int) $code, 'message' => 'test'),
        'body'     => $body,
        'headers'  => $headers,
        'cookies'  => array(),
        'filename' => null,
    );
}

function wp_remote_post($url, $args = array()) {
    $GLOBALS['test_http_requests'][] = array('url' => $url, 'args' => $args);
    if (empty($GLOBALS['test_http_queue'])) {
        return new WP_Error('http_request_failed', 'No queued test response');
    }
    return array_shift($GLOBALS['test_http_queue']);
}

if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response) {
        return is_array($response) ? ($response['response']['code'] ?? 0) : 0;
    }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response) {
        return is_array($response) ? ($response['body'] ?? '') : '';
    }
}
if (!function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, $header) {
        if (!is_array($response)) return '';
        foreach (($response['headers'] ?? array()) as $key => $value) {
            if (strtolower($key) === strtolower($header)) return $value;
        }
        return '';
    }
}

if (!function_exists('absint')) {
    function absint($value) { return abs((int) $value); }
}
if (!function_exists('wp_get_attachment_url')) {
    function wp_get_attachment_url($id) { return $GLOBALS['test_media_urls'][(int) $id] ?? false; }
}
if (!function_exists('wp_get_attachment_image')) {
    function wp_get_attachment_image($id, $size = 'medium', $icon = false, $attr = array()) {
        $alt = isset($attr['alt']) ? (string) $attr['alt'] : '';
        return '<img src="https://example.test/' . (int) $id . '.jpg" class="' . esc_attr($attr['class'] ?? '') . '" alt="' . esc_attr($alt) . '" loading="lazy" decoding="async">';
    }
}
if (!function_exists('wp_attachment_is_image')) {
    function wp_attachment_is_image($id) { return !empty($GLOBALS['test_media_is_image'][(int) $id]); }
}
if (!function_exists('get_post_status')) {
    function get_post_status($id) { return $GLOBALS['test_media_status'][(int) $id] ?? false; }
}
if (!function_exists('get_post')) {
    function get_post($id) { return $GLOBALS['test_media_posts'][(int) $id] ?? null; }
}
if (!function_exists('sanitize_title')) {
    function sanitize_title($title) {
        $title = strtolower(remove_accents((string) $title));
        return trim(preg_replace('/[^a-z0-9]+/', '-', $title), '-');
    }
}
if (!function_exists('remove_accents')) {
    function remove_accents($text) {
        return strtr((string) $text, array('À'=>'A','Á'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','Å'=>'A','à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','Ç'=>'C','ç'=>'c','È'=>'E','É'=>'E','Ê'=>'E','Ë'=>'E','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','Ñ'=>'N','ñ'=>'n','Ö'=>'O','ö'=>'o','Ü'=>'U','ü'=>'u'));
    }
}

if (!class_exists('LISUN_AI_Writer_Logger')) {
    class LISUN_AI_Writer_Logger {
        public static function debug($message, $context = array()) { $GLOBALS['test_logs'][] = array('debug', $message); }
        public static function info($message, $context = array()) { $GLOBALS['test_logs'][] = array('info', $message); }
        public static function warning($message, $context = array()) { $GLOBALS['test_logs'][] = array('warning', $message); }
        public static function error($message, $context = array()) { $GLOBALS['test_logs'][] = array('error', $message); }
    }
}
