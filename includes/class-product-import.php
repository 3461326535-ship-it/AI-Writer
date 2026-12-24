<?php
if (!defined('ABSPATH')) exit;

final class LISUN_AI_Writer_Product_Import {
    const FIELDS = array(
        'external' => '_lisun_external_link',
        'video' => '_lisun_fallback_video',
        'playlist' => '_lisun_ai_youtube_playlist',
    );

    private static function key($token) {
        return 'lisun_media_' . get_current_user_id() . '_' . sanitize_key($token);
    }

    public static function preview() {
        return empty($_GET['media_token']) ? false : get_transient(self::key($_GET['media_token']));
    }

    public static function valid($type, $value) {
        if (!isset(self::FIELDS[$type]) || $value === '' || strlen($value) > 500) return false;
        if ($type === 'video') return (bool) preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $value);
        if ($type === 'playlist' && preg_match('/^[a-zA-Z0-9_-]{10,200}$/D', $value)) return true;
        return preg_match('~^https?://~i', $value) && filter_var($value, FILTER_VALIDATE_URL);
    }

    // Called only after Inventory_Admin checks the admin capability and nonce.
    public static function handle($action, $language) {
        $catalog = LISUN_AI_Writer_Inventory_Planner::products_by_id();
        if ($action === 'export') {
            $ids = array_unique(array_map('absint', (array) ($_POST['ids'] ?? array())));
            if (!$ids) return array('product_error' => '请先选择要导出的产品。');
            self::export($ids, $catalog, $language);
        }
        if ($action === 'media_commit') {
            $key = self::key($_POST['media_token'] ?? '');
            $data = get_transient($key);
            if (!$data || !delete_transient($key)) return array('product_error' => '请重新预览。');
            $field = self::FIELDS[$data['type']];
            $count = 0;
            foreach ($data['rows'] as $row) {
                $id = $row['id'];
                if (!$row['valid'] || !isset($catalog[$id]) || !current_user_can('edit_post', $id)) continue;
                if (get_post_meta($id, $field, true) !== $row['old']) continue;
                if (update_post_meta($id, $field, wp_slash($row['value']))) $count++;
            }
            return array('media_saved' => $count, 'skipped' => count($data['rows']) - $count);
        }
        $type = sanitize_key($_POST['kind'] ?? '');
        if (!isset(self::FIELDS[$type])) return array('product_error' => '导入类型无效。');
        $text = wp_unslash($_POST['media_csv'] ?? '');
        $file = $_FILES['media_file'] ?? array();
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($file['error'] || $file['size'] > 1048576 || !is_uploaded_file($file['tmp_name'])) {
                return array('product_error' => '上传失败，请使用 1 MB 以内的文件。');
            }
            $text = file_get_contents($file['tmp_name']);
        }
        $rows = array();
        $seen = array();
        $wide_template = false; $header_checked = false;
        foreach (preg_split('/\R/u', ltrim($text, "\xEF\xBB\xBF")) as $line) {
            if (trim($line) === '') continue;
            $cols = str_getcsv($line, strpos($line, "\t") === false ? ',' : "\t", '"', '');
            $input = trim($cols[0] ?? '');
            if (!$header_checked) {
                $header_checked = true;
                if ($input === '产品ID') {
                    $wide_template = count($cols) >= 4;
                    continue;
                }
            }
            if (count($cols) >= 4) $wide_template = true;
            $id = ctype_digit($input) ? (int) $input : 0;
            $value = trim($cols[$wide_template ? 3 : 1] ?? '');
            // Blank value cells in the downloaded all-product template are
            // intentionally unfilled rows, not import errors/skipped records.
            if ($wide_template && $value === '') continue;
            $allowed = isset($catalog[$id]) && current_user_can('edit_post', $id);
            $old = $allowed ? get_post_meta($id, self::FIELDS[$type], true) : '';
            $valid = $allowed && ($wide_template || count($cols) === 2) && self::valid($type, $value) && !isset($seen[$id]) && $old !== $value;
            if ($valid) $seen[$id] = true;
            $rows[] = compact('id', 'value', 'valid', 'old') + array('title' => (string) ($catalog[$id]['title'] ?? ''));
            if (count($rows) > 500) return array('product_error' => '每次最多 500 行。');
        }
        if (!$rows) return array('product_error' => '请粘贴或上传数据。');
        $token = strtolower(wp_generate_password(24, false));
        set_transient(self::key($token), compact('rows', 'type'), 15 * MINUTE_IN_SECONDS);
        return array('media_token' => $token);
    }

    private static function export($ids, $catalog, $language) {
        $keywords = LISUN_AI_Writer_Inventory_Planner::available_keywords_for_products($ids, $language);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="products-' . $language . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array('产品ID', '型号', '产品', '关键词', '外站链接', '备用视频', '播放列表'), ',', '"', '');
        foreach ($ids as $id) {
            if (!isset($catalog[$id]) || !current_user_can('edit_post', $id)) continue;
            $values = array($id, $catalog[$id]['model'] ?? '', get_the_title($id), implode("\n", $keywords[$id] ?? array()));
            foreach (self::FIELDS as $field) $values[] = get_post_meta($id, $field, true);
            foreach ($values as $i => $value) {
                if (preg_match('/^\s*[=+@-]/', $value)) $values[$i] = "'" . $value;
            }
            fputcsv($out, $values, ',', '"', '');
        }
        fclose($out);
        exit;
    }
}
