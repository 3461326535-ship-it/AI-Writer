<?php
// Isolated admin import tests. No WordPress instance or live product records.
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
require __DIR__ . '/../includes/class-product-import.php';

class LISUN_AI_Writer_Inventory_Planner {
    public static function products_by_id() { return array(12 => array(), 13 => array(), 14 => array()); }
}
$cache = $meta = array();
function get_current_user_id() { return 1; }
function current_user_can($cap, $id) { return $cap === 'edit_post' && $id !== 13; }
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; return true; }
function sanitize_key($value) { return $value; }
function wp_unslash($value) { return $value; }
function wp_slash($value) { return $value; }
function wp_generate_password() { return 'test'; }
function set_transient($key, $data, $ttl) { $GLOBALS['cache'][$key] = $data; }
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); return true; }

$checks = 0;
function verify_import($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    ++$GLOBALS['checks'];
}
$import = 'LISUN_AI_Writer_Product_Import';
verify_import($import::valid('external', 'https://example.com/foo'), 'HTTPS URL');
verify_import(!$import::valid('external', 'javascript:alert(1)'), 'reject unsafe scheme');
verify_import($import::valid('playlist', 'PL1234567890'), 'playlist ID');
verify_import(!$import::valid('video', '<b>invalid</b>'), 'reject HTML video');
verify_import(!$import::valid('arbitrary', 'https://example.com'), 'reject unknown field');
$_POST = array('kind' => 'video', 'media_csv' => "产品ID,备用视频\n12,first\n12,second\n13,restricted\n14,stale\n15,missing");
$_GET = $import::handle('media_preview', 'zh');
verify_import(!$meta, 'preview must not write');
verify_import(array_column($import::preview()['rows'], 'valid') === array(true,false,false,true,false), 'permissions and deduplication');
$meta[14]['_lisun_fallback_video'] = 'edited';
$_POST = $_GET;
$result = $import::handle('media_commit', 'zh');
verify_import($result === array('media_saved' => 1, 'skipped' => 4), 'skip concurrent changes');
verify_import($meta[12]['_lisun_fallback_video'] === 'first' && $meta[14]['_lisun_fallback_video'] === 'edited', 'correct product changed');
verify_import(isset($import::handle('media_commit', 'zh')['product_error']), 'one-time preview');
$_POST = array('kind' => 'external', 'media_csv' => "产品ID,型号,产品名称,外站链接\n12,X,Unfilled,\n13,X,Restricted,https://example.com/blocked\n14,X,Allowed,https://example.com/new\n");
$_GET = $import::handle('media_preview', 'zh');
$wide_preview = $import::preview();
verify_import(count($wide_preview['rows']) === 2 && array_column($wide_preview['rows'], 'valid') === array(false, true) && $wide_preview['rows'][1]['id'] === 14, 'all-product template skips blank rows and keeps legacy validation/permissions');
$_POST = $_GET;
$result = $import::handle('media_commit', 'zh');
verify_import($result === array('media_saved' => 1, 'skipped' => 1) && $meta[14]['_lisun_external_link'] === 'https://example.com/new', 'wide template commits only the filled, current, permitted product row');
verify_import(!isset($meta[12]['_lisun_external_link']) && !isset($meta[13]['_lisun_external_link']), 'blank template rows and restricted products are not written');
echo "$checks checks, 0 failed\n";
