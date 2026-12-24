<?php
/**
 * Product keyword inventory and a single central daily content plan.
 *
 * The group/cycle scheduler is retired for automatic enqueueing. Products are
 * inventory units; model cooldowns and per-day distinctness are enforced here.
 */
if (!defined('ABSPATH')) exit;

class LISUN_AI_Writer_Inventory_Planner {
    const OPTION = 'lisun_ai_writer_content_plan';
    const CUTOVER_OPTION = 'lisun_ai_writer_inventory_cutover';
    const SLOT_GRACE = 1800;
    const MAX_BATCH = 2000;
    const MAX_AUTO_RETRIES = 3;

    public static function tables_ready() {
        return (bool) get_transient('lisun_ai_writer_tables_ok');
    }

    public static function defaults() {
        $settings = new LISUN_AI_Writer_Settings();
        return array(
            'enabled' => false,
            'language' => $settings->get_default_language() === 'en' ? 'en' : 'zh',
            'slots' => array('09:00', '13:00', '17:00'),
            'cooldown_days' => 7,
            'low_stock_threshold' => 2,
            'enabled_at_utc' => '',
        );
    }

    public static function plan() {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) $saved = array();
        $plan = array_merge(self::defaults(), $saved);
        $plan['enabled'] = !empty($plan['enabled']);
        $plan['slots'] = self::normalize_slots($plan['slots']);
        $plan['cooldown_days'] = max(0, min(365, (int) $plan['cooldown_days']));
        $plan['low_stock_threshold'] = max(0, min(100, (int) $plan['low_stock_threshold']));
        return $plan;
    }

    public static function enabled() {
        $plan = self::plan();
        return !empty($plan['enabled']);
    }

    public static function normalize_slots($raw) {
        $parts = is_array($raw) ? $raw : preg_split('/[\s,，;；]+/u', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);
        $slots = array();
        foreach ((array) $parts as $part) {
            $time = trim((string) $part);
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) continue;
            $slots[$time] = $time;
        }
        $slots = array_values($slots);
        sort($slots);
        return $slots;
    }

    public static function save_plan($input) {
        if (!is_array($input)) return new WP_Error('invalid_plan', __('无效的设置。', 'lisun-ai-writer'));
        $old = self::plan();
        $language = sanitize_key($input['language'] ?? $old['language']);
        if (!in_array($language, array('zh', 'en'), true)) return new WP_Error('invalid_language', __('语言无效。', 'lisun-ai-writer'));
        $raw_slots = is_array($input['slots'] ?? null) ? implode(',', $input['slots']) : (string) ($input['slots'] ?? '');
        $slots = self::normalize_slots($raw_slots);
        $tokens = preg_split('/[\s,，;；]+/u', trim($raw_slots), -1, PREG_SPLIT_NO_EMPTY);
        if (!$slots || count($slots) !== count((array) $tokens) || count($slots) > 24) {
            return new WP_Error('invalid_slots', __('执行时间格式应为 HH:MM，逗号分隔，最多24个。', 'lisun-ai-writer'));
        }
        $cooldown = (int) ($input['cooldown_days'] ?? 7);
        $threshold = (int) ($input['low_stock_threshold'] ?? 2);
        if ($cooldown < 0 || $cooldown > 365) return new WP_Error('invalid_cooldown', __('冷却天数应为0–365。', 'lisun-ai-writer'));
        if ($threshold < 0 || $threshold > 100) return new WP_Error('invalid_threshold', __('低库存阈值应为0–100。', 'lisun-ai-writer'));
        $enabled = !empty($input['enabled']);
        $enabled_at = (string) ($old['enabled_at_utc'] ?? '');
        if ($enabled && !$old['enabled']) $enabled_at = gmdate('Y-m-d H:i:s');
        if (!$enabled) $enabled_at = '';
        update_option(self::OPTION, array(
            'enabled' => $enabled, 'language' => $language, 'slots' => $slots,
            'cooldown_days' => $cooldown, 'low_stock_threshold' => $threshold,
            'enabled_at_utc' => $enabled_at,
        ), false);
        return true;
    }

    public static function inventory_table() { return LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_INVENTORY); }
    public static function slots_table() { return LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_PLAN_SLOTS); }
    public static function members_table() { return LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_PLAN_PRODUCTS); }
    public static function jobs_table() { return LISUN_AI_Writer_Job_Repository::table(); }

    public static function normalize_keyword($keyword) {
        $keyword = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags((string) $keyword), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return function_exists('mb_substr') ? mb_substr($keyword, 0, 240) : substr($keyword, 0, 240);
    }

    public static function keyword_hash($keyword) {
        return hash('sha256', function_exists('mb_strtolower') ? mb_strtolower($keyword) : strtolower($keyword));
    }

    public static function normalize_model($model, $product_id = 0) {
        $model = trim((string) $model);
        if ($model !== '') {
            $key = preg_replace('/[^\p{L}\p{N}]+/u', '', function_exists('mb_strtoupper') ? mb_strtoupper($model) : strtoupper($model));
            if ($key !== '') return $key;
        }
        return 'PRODUCT' . (int) $product_id;
    }

    /** @return array<int,array> product id => product data */
    public static function products_by_id() {
        static $cache = null;
        if (is_array($cache)) return $cache;
        $cache = array();
        $pt = LISUN_AI_Writer_Product_Fetcher::get_product_post_type();
        $ids = get_posts(array('post_type' => $pt, 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => -1));
        $fetcher = new LISUN_AI_Writer_Product_Fetcher();
        foreach ((array) $ids as $id) {
            $p = $fetcher->get_product((int) $id);
            if ($p) $cache[(int) $id] = $p;
        }
        return $cache;
    }

    private static function product_model($product_id) {
        $products = self::products_by_id();
        $p = $products[(int) $product_id] ?? null;
        $model = is_array($p) ? (string) ($p['model'] ?? '') : '';
        if ($model === '') $model = (string) get_post_meta((int) $product_id, LISUN_AI_Writer_Product_Fetcher::ACF_MODEL, true);
        return self::normalize_model($model, (int) $product_id);
    }

    public static function parse_csv($text) {
        $text = (string) $text;
        if (substr($text, 0, 3) === "\xEF\xBB\xBF") $text = substr($text, 3);
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        $lines = explode("\n", $text);
        $rows = array(); $errors = array(); $line_no = 0;
        $wide_template = false; $header_checked = false;
        foreach ($lines as $line) {
            $line_no++;
            if (trim($line) === '') continue;
            $delim = strpos($line, "\t") !== false ? "\t" : ',';
            $cols = str_getcsv($line, $delim, '"', '\\');
            $first = trim((string) ($cols[0] ?? ''));
            if (!$header_checked) {
                $header_checked = true;
                if (preg_match('/^(产品|产品id|型号|product|product id|model)$/iu', $first)) {
                    // Downloaded templates list every product and leave only the
                    // value column blank. Old two-column headers still work.
                    $wide_template = count($cols) >= 4;
                    continue;
                }
            }
            if (count($cols) >= 4) $wide_template = true;
            if ($wide_template) {
                $product = $first !== '' ? $first : trim((string) ($cols[1] ?? ''));
                $keyword = self::normalize_keyword($cols[3] ?? '');
                // An unfilled row in the all-products template is not an error.
                if ($keyword === '') continue;
            } else {
                $product = $first;
                $keyword = self::normalize_keyword($cols[1] ?? '');
            }
            if (($wide_template ? $product === '' : count($cols) < 2 || $product === '') || $keyword === '') { $errors[] = array('line' => $line_no, 'message' => '产品与关键词不能为空'); continue; }
            if ($keyword === '' || strlen($keyword) > 240) { $errors[] = array('line' => $line_no, 'message' => '关键词无效或过长'); continue; }
            $rows[] = array('line' => $line_no, 'product' => $product, 'keyword' => $keyword);
            if (count($rows) >= self::MAX_BATCH) break;
        }
        return array('rows' => $rows, 'errors' => $errors);
    }

    /** UTF-8 CSV text for a table of rows, without an output/side effect. */
    private static function csv_text(array $rows) {
        $stream = fopen('php://temp', 'r+');
        foreach ($rows as $row) fputcsv($stream, $row, ',', '"', '');
        rewind($stream);
        $text = (string) stream_get_contents($stream);
        fclose($stream);
        return $text;
    }

    /**
     * Build downloadable import sheets from the complete product catalogue.
     * IDs, models and names are prefilled so operators only fill value cells.
     */
    public static function build_import_templates($products) {
        $products = (array) $products;
        ksort($products, SORT_NUMERIC);
        $value_heads = array(
            'keywords' => '关键词',
            'external' => '外站链接',
            'video' => '备用视频',
            'playlist' => 'YouTube 播放列表',
        );
        $sheets = array();
        foreach ($value_heads as $kind => $value_head) $sheets[$kind] = array(array('产品ID', '型号', '产品名称', $value_head));
        $sheets['models'] = array(array('产品ID', '型号', '产品名称'));
        foreach ($products as $id => $p) {
            $title = trim((string) preg_replace('/\s+/u', ' ', (string) ($p['title'] ?? '')));
            $model = trim((string) preg_replace('/\s+/u', ' ', (string) ($p['model'] ?? '')));
            if ($model !== '' && preg_match('/^[=+\-@]/', $model)) $model = "'" . $model;
            if ($title !== '' && preg_match('/^[=+\-@]/', $title)) $title = "'" . $title;
            $base = array((int) $id, $model, $title);
            foreach ($value_heads as $kind => $value_head) $sheets[$kind][] = array_merge($base, array(''));
            $sheets['models'][] = $base;
        }
        $out = array();
        foreach ($sheets as $kind => $rows) $out[$kind] = self::csv_text($rows);
        return $out;
    }

    public static function import_templates() {
        return self::build_import_templates(self::products_by_id());
    }

    public static function preview_import($text, $language) {
        global $wpdb;
        $parsed = self::parse_csv($text);
        $products = self::products_by_id();
        $bymodel = array();
        foreach ($products as $id => $p) {
            $m = self::product_model($id);
            if (strpos($m, 'PRODUCT') === 0 && $m === 'PRODUCT' . $id) continue;
            $bymodel[$m][] = (int) $id;
        }
        $table = self::inventory_table();
        $seen = array(); $rows = array(); $counts = array('new' => 0, 'duplicate' => 0, 'invalid' => 0, 'valid' => array());
        foreach ($parsed['errors'] as $e) {
            $rows[] = array('line' => $e['line'], 'product' => '', 'title' => '', 'model' => '', 'keyword' => '', 'outcome' => 'invalid', 'message' => $e['message']);
            $counts['invalid']++;
        }
        foreach ($parsed['rows'] as $r) {
            $pid = 0; $message = '';
            if (ctype_digit($r['product'])) {
                $pid = (int) $r['product'];
                if (!isset($products[$pid])) { $message = '产品ID不存在或未发布'; $pid = 0; }
            } else {
                $m = self::normalize_model($r['product']);
                $matches = $bymodel[$m] ?? array();
                if (count($matches) === 1) $pid = (int) $matches[0];
                elseif (count($matches) > 1) $message = '型号匹配到多个产品，请改用产品ID';
                else {
                    $aliases = preg_match('/\p{L}/u', $r['product']) ? self::description_model_matches($r['product'], $products) : array();
                    if (count($aliases) === 1) { $pid = (int) $aliases[0]; $message = '按产品描述中的型号匹配'; }
                    elseif (count($aliases) > 1) $message = '多个产品描述含此型号，请改用主型号或产品ID';
                    else $message = '未找到型号';
                }
            }
            $title = $pid ? (string) get_the_title($pid) : '';
            $model = $pid ? (string) ($products[$pid]['model'] ?? '') : '';
            $hash = self::keyword_hash($r['keyword']);
            $outcome = 'new';
            if (!$pid) { $outcome = 'invalid'; $counts['invalid']++; }
            elseif (isset($seen[$pid . '|' . $hash])) { $outcome = 'duplicate'; $message = '文件内重复'; }
            else {
                $seen[$pid . '|' . $hash] = true;
                $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE product_id=%d AND language=%s AND keyword_hash=%s LIMIT 1", $pid, $language, $hash));
                if ($exists) { $outcome = 'duplicate'; $message = '库存中已存在'; }
            }
            if ($outcome === 'new') { $counts['new']++; $counts['valid'][] = array('product_id' => $pid, 'keyword' => $r['keyword'], 'hash' => $hash); }
            elseif ($outcome === 'duplicate') $counts['duplicate']++;
            $rows[] = array('line' => $r['line'], 'product' => $r['product'], 'title' => $title, 'model' => $model, 'keyword' => $r['keyword'], 'outcome' => $outcome, 'message' => $message);
        }
        return array('language' => $language, 'rows' => $rows, 'counts' => $counts, 'created' => time());
    }

    public static function commit_import($preview) {
        global $wpdb;
        if (!is_array($preview) || empty($preview['counts']['valid'])) return 0;
        $table = self::inventory_table(); $now = gmdate('Y-m-d H:i:s'); $added = 0;
        foreach ((array) $preview['counts']['valid'] as $r) {
            $ok = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$table} (product_id,language,keyword,keyword_hash,status,created_at_utc,updated_at_utc) VALUES (%d,%s,%s,%s,'available',%s,%s)",
                (int) $r['product_id'], sanitize_key($preview['language'] ?? 'zh'), $r['keyword'], $r['hash'], $now, $now
            ));
            if ($ok) $added++;
        }
        return $added;
    }

    public static function migrate_legacy_product_keywords() {
        global $wpdb;
        $table = self::inventory_table();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) return 0;
        $language = self::defaults()['language'];
        $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s", '_lisun_ai_keywords'), ARRAY_A);
        $added = 0; $now = gmdate('Y-m-d H:i:s');
        foreach ((array) $rows as $row) {
            $pid = (int) $row['post_id'];
            if (get_post_type($pid) !== LISUN_AI_Writer_Product_Fetcher::get_product_post_type()) continue;
            foreach (preg_split('/[,，\r\n]+/u', (string) $row['meta_value'], -1, PREG_SPLIT_NO_EMPTY) as $term) {
                $kw = self::normalize_keyword($term); if ($kw === '') continue;
                $ok = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$table} (product_id,language,keyword,keyword_hash,status,created_at_utc,updated_at_utc) VALUES (%d,%s,%s,%s,'available',%s,%s)", $pid, $language, $kw, self::keyword_hash($kw), $now, $now));
                if ($ok) $added++;
            }
        }
        return $added;
    }

    public static function stock_rows($language) {
        global $wpdb; $table = self::inventory_table(); $members = self::members_table();
        $raw = $wpdb->get_results($wpdb->prepare(
            "SELECT m.product_id, m.active included, COALESCE(SUM(i.status='available'),0) available, COALESCE(SUM(i.status='reserved'),0) reserved, COALESCE(SUM(i.status='used'),0) used, COUNT(i.id) total, COALESCE(MAX(i.is_sample),0) is_sample
             FROM {$members} m LEFT JOIN {$table} i ON i.product_id=m.product_id AND i.language=m.language
             WHERE m.language=%s AND m.active=1 GROUP BY m.product_id, m.active ORDER BY available ASC, m.product_id ASC",
            $language
        ), ARRAY_A);
        $products = self::products_by_id(); $out = array();
        foreach ((array) $raw as $r) {
            $pid = (int) $r['product_id'];
            $p = $products[$pid] ?? array();
            $out[] = array('product_id' => $pid, 'title' => (string) ($p['title'] ?? get_the_title($pid)), 'model' => (string) ($p['model'] ?? ''), 'available' => (int) $r['available'], 'reserved' => (int) $r['reserved'], 'used' => (int) $r['used'], 'total' => (int) $r['total'], 'included' => !empty($r['included']), 'sample' => !empty($r['is_sample']));
        }
        return $out;
    }

    public static function summary($plan = null) {
        global $wpdb; $plan = $plan ?: self::plan(); $table = self::inventory_table(); $members = self::members_table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(i.status='available'),0) available, COALESCE(SUM(i.status='reserved'),0) reserved, COALESCE(SUM(i.status='used'),0) used FROM {$table} i INNER JOIN {$members} m ON m.product_id=i.product_id AND m.language=i.language AND m.active=1 WHERE i.language=%s", $plan['language']), ARRAY_A) ?: array();
        $available = (int) ($row['available'] ?? 0); $daily = max(1, count($plan['slots']));
        $rows = self::stock_rows($plan['language']); $low = array(); $empty = array();
        foreach ($rows as $r) {
            if (!$r['included']) continue;
            if ($r['available'] > 0 && $r['available'] <= $plan['low_stock_threshold']) $low[] = $r;
            if ($r['available'] === 0 && $r['reserved'] === 0) $empty[] = $r;
        }
        return array('available' => $available, 'reserved' => (int) ($row['reserved'] ?? 0), 'used' => (int) ($row['used'] ?? 0), 'daily' => $daily, 'days' => (int) floor($available / $daily), 'low' => $low, 'empty' => $empty, 'rows' => $rows);
    }

    private static function blocked_models($plan, $now_ts) {
        global $wpdb; $tz = wp_timezone(); $now = (new DateTimeImmutable('@' . $now_ts))->setTimezone($tz);
        $today_start = $now->setTime(0, 0, 0)->getTimestamp();
        $cutoff = min($now_ts - ((int) $plan['cooldown_days'] * DAY_IN_SECONDS), $today_start);
        $cutoff_sql = gmdate('Y-m-d H:i:s', $cutoff);
        $blocked = array(); $table = self::inventory_table();
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT product_id FROM {$table} WHERE language=%s AND (status='reserved' OR (status='used' AND used_at_utc >= %s))", $plan['language'], $cutoff_sql));
        $posts = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT pm.meta_value AS product_id FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_lisun_product_id' WHERE p.post_type=%s AND p.post_status IN ('publish','draft','pending','private','future') AND p.post_date_gmt >= %s",
            lisun_ai_writer_get_post_type(), $cutoff_sql
        ), ARRAY_A);
        foreach ((array) $posts as $p) $ids[] = (int) $p['product_id'];
        foreach ((array) $ids as $pid) $blocked[self::product_model((int) $pid)] = true;
        return $blocked;
    }

    /** Randomly select and reserve one available item. Returns WP_Error('inventory_shortage') when rules cannot be met. */
    public static function reserve_item($plan, $now_ts = null) {
        global $wpdb; $now_ts = $now_ts ?: time();
        $table = self::inventory_table();
        $members = self::members_table();
        $groups = $wpdb->get_results($wpdb->prepare("SELECT i.product_id, COUNT(*) available FROM {$table} i INNER JOIN {$members} m ON m.product_id=i.product_id AND m.language=i.language AND m.active=1 WHERE i.language=%s AND i.status='available' GROUP BY i.product_id", $plan['language']), ARRAY_A);
        $products = self::products_by_id(); $blocked = self::blocked_models($plan, $now_ts); $eligible = array();
        foreach ((array) $groups as $g) {
            $pid = (int) $g['product_id'];
            if (isset($blocked[self::product_model($pid)])) continue;
            if (!isset($products[$pid]) || get_post_status($pid) !== 'publish') continue;
            if (LISUN_AI_Writer_Job_Repository::find_active($pid, $plan['language'])) continue;
            $eligible[] = $pid;
        }
        if (!$eligible) {
            $stock = self::summary($plan);
            $reason = $stock['available'] ? __('可用产品都在冷却中或有任务', 'lisun-ai-writer') : __('关键词库存不足', 'lisun-ai-writer');
            return new WP_Error('inventory_shortage', $reason);
        }
        $pid = $eligible[random_int(0, count($eligible) - 1)];
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE product_id=%d AND language=%s AND status='available' ORDER BY id ASC", $pid, $plan['language']));
        if (!$ids) return new WP_Error('inventory_shortage', __('关键词库存不足', 'lisun-ai-writer'));
        $item_id = (int) $ids[random_int(0, count($ids) - 1)];
        $now = gmdate('Y-m-d H:i:s');
        $ok = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status='reserved', reserved_job_id=NULL, updated_at_utc=%s WHERE id=%d AND status='available'", $now, $item_id));
        if ($ok !== 1) return new WP_Error('inventory_race', __('库存已被其他任务占用，请重试。', 'lisun-ai-writer'));
        $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d", $item_id), ARRAY_A);
        return $item;
    }

    private static function release_item($item_id) {
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE " . self::inventory_table() . " SET status='available', reserved_job_id=NULL, updated_at_utc=%s WHERE id=%d AND status='reserved'", gmdate('Y-m-d H:i:s'), (int) $item_id));
    }

    private static function enqueue_reserved($plan, $item, $slot_id = 0) {
        global $wpdb;
        $budget = LISUN_AI_Writer_Budget_Guard::check_admission();
        if (is_wp_error($budget)) { self::release_item((int) $item['id']); return $budget; }
        $config = LISUN_AI_Writer_Job_Service::build_config(null, $plan['language'], 1);
        if (is_wp_error($config)) { self::release_item((int) $item['id']); return $config; }
        $config['target_keyword'] = (string) $item['keyword'];
        $config['inventory_item_id'] = (int) $item['id'];
        $config['inventory_slot_id'] = (int) $slot_id;
        $products = self::products_by_id();
        if (!empty($products[(int) $item['product_id']]) && class_exists('LISUN_AI_Writer_Media_Pool')) {
            try {
                $selection = LISUN_AI_Writer_Media_Pool::select_for_product((int) $item['product_id'], $products[(int) $item['product_id']]);
                if (is_array($selection)) $config['media_selection'] = $selection;
            } catch (Throwable $ignored) {}
        }
        $job_id = LISUN_AI_Writer_Job_Repository::enqueue(array(
            'group_id' => null, 'product_id' => (int) $item['product_id'], 'language' => $plan['language'], 'cycle_no' => null,
            'trigger_type' => 'schedule', 'requested_by' => get_current_user_id(),
            'provider' => $config['provider'], 'model' => $config['model'], 'config' => $config,
        ));
        if (is_wp_error($job_id)) { self::release_item((int) $item['id']); return $job_id; }
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->query($wpdb->prepare("UPDATE " . self::inventory_table() . " SET reserved_job_id=%d, updated_at_utc=%s WHERE id=%d", (int) $job_id, $now, (int) $item['id']));
        if ($slot_id) $wpdb->update(self::slots_table(), array('status' => 'queued', 'job_id' => (int) $job_id, 'product_id' => (int) $item['product_id'], 'inventory_id' => (int) $item['id'], 'reason' => null, 'updated_at_utc' => $now), array('id' => (int) $slot_id), array('%s','%d','%d','%d','%s','%s'), array('%d'));
        LISUN_AI_Writer_Job_Service::schedule_worker(0);
        return array('job_id' => (int) $job_id, 'product_id' => (int) $item['product_id'], 'inventory_id' => (int) $item['id'], 'keyword' => (string) $item['keyword']);
    }

    public static function enqueue_now() {
        global $wpdb;
        self::reconcile();
        $plan = self::plan();
        if (!$plan['enabled']) return new WP_Error('plan_paused', __('内容计划未开启。', 'lisun-ai-writer'));
        if (!LISUN_AI_Writer_Admission_Lock::acquire(5)) return new WP_Error('admission_busy', __('其他任务正在入队，请稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
        try {
            $item = self::reserve_item($plan);
            if (is_wp_error($item)) return $item;
            return self::enqueue_reserved($plan, $item, 0);
        } finally { LISUN_AI_Writer_Admission_Lock::release(); }
    }

    public static function run_due($now_ts = null) {
        global $wpdb;
        self::reconcile();
        $plan = self::plan();
        if (!$plan['enabled'] || !$plan['slots']) return array();
        if (!LISUN_AI_Writer_Admission_Lock::acquire(5)) return array(array('status' => 'busy'));
        $tz = wp_timezone(); $now_ts = $now_ts ?: time(); $local = (new DateTimeImmutable('@' . $now_ts))->setTimezone($tz); $date = $local->format('Y-m-d');
        $enabled_ts = $plan['enabled_at_utc'] ? strtotime($plan['enabled_at_utc'] . ' UTC') : 0;
        $results = array(); $table = self::slots_table(); $now_sql = gmdate('Y-m-d H:i:s', $now_ts);
        try {
            $retries = self::retry_failed_slots($plan, $now_ts);
            foreach ($retries as $retry) $results[] = $retry;
            foreach ($plan['slots'] as $time) {
                $ts = (new DateTimeImmutable($date . ' ' . $time . ':00', $tz))->getTimestamp();
                if ($ts > $now_ts || ($enabled_ts && $ts < $enabled_ts)) continue;
                $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE plan_date=%s AND slot_key=%s", $date, $time));
                if ($exists) continue;
                $late = $now_ts - $ts;
                if ($late > self::SLOT_GRACE) {
                    $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$table} (plan_date,slot_key,slot_time,status,reason,created_at_utc,updated_at_utc) VALUES (%s,%s,%s,'missed',%s,%s,%s)", $date, $time, $time, '超过执行窗口', $now_sql, $now_sql));
                    continue;
                }
                $claimed = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$table} (plan_date,slot_key,slot_time,status,created_at_utc,updated_at_utc) VALUES (%s,%s,%s,'planning',%s,%s)", $date, $time, $time, $now_sql, $now_sql));
                if (!$claimed) continue;
                $slot_id = (int) $wpdb->insert_id;
                $item = self::reserve_item($plan, $now_ts);
                if (is_wp_error($item)) {
                    $wpdb->update($table, array('status' => 'shortage', 'reason' => $item->get_error_message(), 'updated_at_utc' => $now_sql), array('id' => $slot_id), array('%s','%s','%s'), array('%d'));
                    $results[] = array('status' => 'shortage', 'slot' => $time, 'message' => $item->get_error_message());
                    continue;
                }
                $queued = self::enqueue_reserved($plan, $item, $slot_id);
                if (is_wp_error($queued)) {
                    $wpdb->update($table, array('status' => 'blocked', 'reason' => $queued->get_error_message(), 'updated_at_utc' => $now_sql), array('id' => $slot_id), array('%s','%s','%s'), array('%d'));
                    $results[] = array('status' => 'blocked', 'slot' => $time, 'message' => $queued->get_error_message());
                } else { $queued['status'] = 'queued'; $queued['slot'] = $time; $results[] = $queued; }
            }
        } finally { LISUN_AI_Writer_Admission_Lock::release(); }
        return $results;
    }

    /** Whether the currently selected AI provider has at least one non-empty key. */
    public static function credentials_available() {
        $settings = new LISUN_AI_Writer_Settings();
        $provider = $settings->get_default_provider();
        foreach ((array) $settings->get_api_keys_for_provider($provider) as $key) {
            if (trim((string) $key) !== '') return true;
        }
        return false;
    }

    /**
     * Retry today's terminal failed plan slots with a fresh reservation/job.
     * Missing credentials are not a failure worth burning retries on: wait
     * until a key exists. Other failures get up to MAX_AUTO_RETRIES retries.
     */
    public static function retry_failed_slots($plan, $now_ts = null) {
        global $wpdb; $now_ts = $now_ts ?: time(); $tz = wp_timezone();
        $date = (new DateTimeImmutable('@' . $now_ts))->setTimezone($tz)->format('Y-m-d');
        $table = self::slots_table(); $now_sql = gmdate('Y-m-d H:i:s', $now_ts); $results = array();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE plan_date=%s AND status='failed' AND retry_count < %d ORDER BY slot_time ASC", $date, self::MAX_AUTO_RETRIES), ARRAY_A);
        foreach ((array) $rows as $slot) {
            $job = $slot['job_id'] ? LISUN_AI_Writer_Job_Repository::get((int) $slot['job_id']) : null;
            if (!$job || $job->status !== LISUN_AI_Writer_Job_Repository::STATUS_FAILED) continue;
            if ($job->last_error_code === 'no_api_key' && !self::credentials_available()) {
                $wpdb->update($table, array('reason' => '等待配置 API Key', 'updated_at_utc' => $now_sql), array('id' => (int) $slot['id']), array('%s','%s'), array('%d'));
                continue;
            }
            // Older failed plan jobs may still hold the product's active slot.
            // Their stock is released here/reconcile, so retire that slot
            // before drawing a fresh retry for the same product.
            LISUN_AI_Writer_Job_Repository::release_failed_reservation((int) $job->id);
            $item = self::reserve_item($plan, $now_ts);
            if (is_wp_error($item)) {
                $wpdb->update($table, array('reason' => $item->get_error_message(), 'updated_at_utc' => $now_sql), array('id' => (int) $slot['id']), array('%s','%s'), array('%d'));
                continue;
            }
            $queued = self::enqueue_reserved($plan, $item, 0);
            if (is_wp_error($queued)) {
                $wpdb->update($table, array('reason' => $queued->get_error_message(), 'updated_at_utc' => $now_sql), array('id' => (int) $slot['id']), array('%s','%s'), array('%d'));
                continue;
            }
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET status='queued', reason=NULL, job_id=%d, product_id=%d, inventory_id=%d, retry_count=retry_count+1, last_retry_at_utc=%s, updated_at_utc=%s WHERE id=%d AND status='failed'", (int) $queued['job_id'], (int) $queued['product_id'], (int) $queued['inventory_id'], $now_sql, $now_sql, (int) $slot['id']));
            $results[] = array('status' => 'retry_queued', 'slot' => $slot['slot_time'], 'job_id' => (int) $queued['job_id'], 'retry' => (int) $slot['retry_count'] + 1);
        }
        return $results;
    }

    public static function reconcile() {
        global $wpdb; $inv = self::inventory_table(); $jobs = self::jobs_table(); $slots = self::slots_table();
        if (!LISUN_AI_Writer_Admission_Lock::acquire(5)) return false;
        try {
            $rows = $wpdb->get_results("SELECT id,reserved_job_id FROM {$inv} WHERE status='reserved'", ARRAY_A);
            foreach ((array) $rows as $r) {
                $job = $r['reserved_job_id'] ? LISUN_AI_Writer_Job_Repository::get((int) $r['reserved_job_id']) : null;
                if ($job && $job->status === LISUN_AI_Writer_Job_Repository::STATUS_SUCCEEDED) { self::on_job_succeeded($job, (int) $job->post_id); continue; }
                if (!$job || in_array($job->status, array(LISUN_AI_Writer_Job_Repository::STATUS_FAILED, LISUN_AI_Writer_Job_Repository::STATUS_CANCELLED), true)) {
                    $now = gmdate('Y-m-d H:i:s');
                    $wpdb->query($wpdb->prepare("UPDATE {$inv} SET status='available',reserved_job_id=NULL,updated_at_utc=%s WHERE id=%d AND status='reserved'", $now, (int) $r['id']));
                    if ($job) {
                        $wpdb->query($wpdb->prepare("UPDATE {$slots} SET status='failed',updated_at_utc=%s WHERE job_id=%d AND status='queued'", $now, (int) $job->id));
                        if ($job->status === LISUN_AI_Writer_Job_Repository::STATUS_FAILED) {
                            LISUN_AI_Writer_Job_Repository::release_failed_reservation((int) $job->id);
                        }
                    }
                }
            }
            // Failed inventory jobs must not keep the product's active slot
            // after their keyword reservation has already been returned.
            $failed_jobs = $wpdb->get_results("SELECT * FROM {$jobs} WHERE status='failed' AND active_key IS NOT NULL", OBJECT);
            foreach ((array) $failed_jobs as $failed_job) {
                $config = json_decode((string) $failed_job->config_snapshot, true);
                if (is_array($config) && !empty($config['inventory_item_id'])) self::release_job($failed_job, 'failed');
            }
            return true;
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    public static function on_job_succeeded($job, $post_id) {
        global $wpdb; $config = json_decode((string) $job->config_snapshot, true); if (!is_array($config)) return;
        $item_id = (int) ($config['inventory_item_id'] ?? 0); if (!$item_id) return;
        $now = gmdate('Y-m-d H:i:s'); $inv = self::inventory_table();
        $wpdb->query($wpdb->prepare("UPDATE {$inv} SET status='used',reserved_job_id=NULL,used_post_id=%d,used_at_utc=%s,updated_at_utc=%s WHERE id=%d AND status='reserved' AND (reserved_job_id=%d OR reserved_job_id IS NULL)", (int) $post_id, $now, $now, $item_id, (int) $job->id));
        $wpdb->query($wpdb->prepare("UPDATE " . self::slots_table() . " SET status='produced',updated_at_utc=%s WHERE job_id=%d", $now, (int) $job->id));
    }

    public static function release_job($job, $status = 'failed') {
        global $wpdb; $config = json_decode((string) $job->config_snapshot, true); if (!is_array($config)) return;
        $item_id = (int) ($config['inventory_item_id'] ?? 0); if (!$item_id) return;
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->query($wpdb->prepare("UPDATE " . self::inventory_table() . " SET status='available',reserved_job_id=NULL,updated_at_utc=%s WHERE id=%d AND status='reserved' AND reserved_job_id=%d", $now, $item_id, (int) $job->id));
        $wpdb->query($wpdb->prepare("UPDATE " . self::slots_table() . " SET status=%s,updated_at_utc=%s WHERE job_id=%d AND status='queued'", sanitize_key($status), $now, (int) $job->id));
        if ($status === 'failed') LISUN_AI_Writer_Job_Repository::release_failed_reservation((int) $job->id);
    }

    /** Explicit opt-in: only checked products with stock take part in draws. */
    public static function set_memberships($language, array $product_ids) {
        global $wpdb; $members = self::members_table();
        $valid = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT product_id FROM {$members} WHERE language=%s", $language)));
        $checked = array_intersect($valid, array_map('intval', $product_ids));
        $now = gmdate('Y-m-d H:i:s');
        foreach ($valid as $pid) {
            if (in_array($pid, $checked, true)) {
                $wpdb->update($members, array('active' => 1, 'updated_at_utc' => $now), array('product_id' => $pid, 'language' => $language), array('%d','%s'), array('%d','%s'));
            } else {
                // Removing from the plan deletes membership only; keyword stock stays for re-adding.
                $wpdb->delete($members, array('product_id' => $pid, 'language' => $language), array('%d','%s'));
            }
        }
        return count($checked);
    }

    /** Add any published catalog product to the plan, even before it has keywords. */
    public static function add_product_to_plan($language, $product_id) {
        global $wpdb; $product_id = (int) $product_id;
        if (!in_array($language, array('zh', 'en'), true)) return new WP_Error('invalid_language', __('语言无效。', 'lisun-ai-writer'));
        $products = self::products_by_id();
        if (!isset($products[$product_id])) return new WP_Error('product_not_found', __('产品不存在或未发布。', 'lisun-ai-writer'));
        $members = self::members_table(); $now = gmdate('Y-m-d H:i:s');
        $ok = $wpdb->query($wpdb->prepare("INSERT INTO {$members} (product_id,language,active,created_at_utc,updated_at_utc) VALUES (%d,%s,1,%s,%s) ON DUPLICATE KEY UPDATE active=1,updated_at_utc=VALUES(updated_at_utc)", $product_id, $language, $now, $now));
        if ($ok === false) return new WP_Error('membership_failed', __('加入计划失败。', 'lisun-ai-writer'));
        return true;
    }

    /** Published products not yet actively included in the plan. */
    public static function picker_products($language) {
        global $wpdb; $members = self::members_table();
        // Legacy keyword migration may create an inactive (active=0) membership
        // row. Such a product is not shown in the plan table yet and must stay
        // selectable here; add_product_to_plan() reactivates that same row.
        $existing = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT product_id FROM {$members} WHERE language=%s AND active=1", $language)));
        $out = array();
        foreach (self::products_by_id() as $pid => $p) {
            if (in_array((int) $pid, $existing, true)) continue;
            $out[] = array('id' => (int) $pid, 'title' => (string) ($p['title'] ?? get_the_title($pid)), 'model' => (string) ($p['model'] ?? ''));
        }
        usort($out, function ($a, $b) { return strcasecmp($a['title'], $b['title']); });
        return $out;
    }

    /** All available plan keywords for the given products and language. */
    public static function available_keywords_for_products($product_ids, $language) {
        global $wpdb; $ids = array_values(array_unique(array_filter(array_map('intval', (array) $product_ids))));
        if (!$ids) return array();
        $table = self::inventory_table();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $params = array_merge(array((string) $language), $ids);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT product_id,keyword FROM {$table} WHERE language=%s AND status='available' AND product_id IN ({$placeholders}) ORDER BY product_id ASC,id ASC",
            $params
        ), ARRAY_A);
        $out = array();
        foreach ((array) $rows as $row) {
            $kw = trim((string) $row['keyword']); if ($kw === '') continue;
            $out[(int) $row['product_id']][] = $kw;
        }
        // Keep legacy per-product keywords readable until they are imported.
        foreach ($ids as $id) {
            if (!empty($out[$id])) continue;
            $legacy = (string) get_post_meta($id, '_lisun_ai_keywords', true);
            if ($legacy === '') continue;
            $out[$id] = array_values(array_unique(array_filter(array_map('trim', explode(',', $legacy)), 'strlen')));
        }
        return $out;
    }

    /** Parse a one-model-per-line list (or first column of CSV/TSV). */
    public static function parse_model_list($text) {
        $text = (string) $text;
        if (substr($text, 0, 3) === "\xEF\xBB\xBF") $text = substr($text, 3);
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        $out = array(); $line_no = 0;
        foreach (explode("\n", $text) as $line) {
            $line_no++;
            if (trim($line) === '') continue;
            $delim = strpos($line, "\t") !== false ? "\t" : ',';
            $cols = str_getcsv($line, $delim, '"', '\\');
            $model = trim((string) ($cols[0] ?? ''));
            if ($model === '') continue;
            if ($line_no === 1 && preg_match('/^(型号|产品型号|型号清单|产品id|产品名称|model|model no\.?|models)$/iu', $model)) continue;
            if (function_exists('mb_substr')) $model = mb_substr($model, 0, 160);
            $out[] = array('line' => $line_no, 'model' => $model);
            if (count($out) >= self::MAX_BATCH) break;
        }
        return $out;
    }

    /** Preview model matching for adding products to the plan. Nothing is saved here. */
    public static function preview_model_import($text, $language) {
        global $wpdb; $parsed = self::parse_model_list($text); $products = self::products_by_id(); $members = self::members_table();
        $bymodel = array();
        foreach ($products as $id => $p) {
            $raw = trim((string) ($p['model'] ?? ''));
            if ($raw === '') continue;
            $m = self::normalize_model($raw, $id);
            $bymodel[$m][] = (int) $id;
        }
        $active = array_flip(array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT product_id FROM {$members} WHERE language=%s AND active=1", $language))));
        $seen = array(); $rows = array(); $counts = array('new' => 0, 'included' => 0, 'invalid' => 0, 'valid' => array());
        foreach ($parsed as $r) {
            $input = $r['model']; $pid = 0; $outcome = 'new'; $message = '';
            $matches = $bymodel[self::normalize_model($input)] ?? array();
            if (count($matches) === 1) $pid = (int) $matches[0];
            elseif (count($matches) > 1) { $outcome = 'invalid'; $message = '匹配到多个产品，请改用产品ID或检查型号'; }
            elseif (ctype_digit($input) && isset($products[(int) $input])) $pid = (int) $input;
            elseif (preg_match('/\p{L}/u', $input)) {
                $aliases = self::description_model_matches($input, $products);
                if (count($aliases) === 1) { $pid = (int) $aliases[0]; $message = '按产品描述中的型号匹配'; }
                elseif (count($aliases) > 1) { $outcome = 'invalid'; $message = '多个产品描述含此型号，请改用主型号或产品ID'; }
                else { $outcome = 'invalid'; $message = '未找到该型号'; }
            }
            else { $outcome = 'invalid'; $message = '未找到该型号'; }
            $title = $pid ? (string) ($products[$pid]['title'] ?? get_the_title($pid)) : '';
            $real_model = $pid ? (string) ($products[$pid]['model'] ?? '') : '';
            if ($pid) {
                if (isset($seen[$pid])) { $outcome = 'included'; $message = '清单内重复'; }
                elseif (isset($active[$pid])) { $outcome = 'included'; $message = '已在计划'; }
                else { $seen[$pid] = true; $counts['valid'][] = $pid; }
            }
            if ($outcome === 'new') $counts['new']++;
            elseif ($outcome === 'included') $counts['included']++;
            else $counts['invalid']++;
            $rows[] = array('line' => $r['line'], 'input' => $input, 'product_id' => $pid, 'title' => $title, 'model' => $real_model, 'outcome' => $outcome, 'message' => $message);
        }
        return array('language' => $language, 'rows' => $rows, 'counts' => $counts, 'created' => time());
    }

    /** Variant model names listed inside published product descriptions (exact token, not prefixes). */
    private static function description_model_matches($input, array $products) {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $input, -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts) return array();
        $pattern = implode('[\s\p{Z}\x{2010}-\x{2015}_-]*', array_map(function ($part) { return preg_quote($part, '/'); }, $parts));
        $regex = '/(?<![\p{L}\p{N}])' . $pattern . '(?![\p{L}\p{N}])/iu'; $hits = array();
        foreach ($products as $id => $p) {
            $raw = (string) get_post_meta((int) $id, 'product-description', true);
            if ($raw === '') continue;
            $plain = html_entity_decode(wp_strip_all_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match($regex, $plain)) $hits[] = (int) $id;
        }
        return $hits;
    }

    public static function commit_model_import($preview) {
        if (!is_array($preview) || empty($preview['counts']['valid'])) return 0;
        $added = 0; foreach (array_unique(array_map('intval', (array) $preview['counts']['valid'])) as $pid) {
            if (!is_wp_error(self::add_product_to_plan((string) ($preview['language'] ?? 'zh'), $pid))) $added++;
        }
        return $added;
    }

    /**
     * Read-only schedule simulation. It never reserves/deletes inventory or
     * creates jobs; it models the same cooldown, distinct-model and stock rules.
     */
    public static function simulate($plan, $days = 14, $now_ts = null) {
        global $wpdb;
        $tz = wp_timezone(); $now_ts = $now_ts ?: time(); $now = (new DateTimeImmutable('@' . $now_ts))->setTimezone($tz);
        $inv = self::inventory_table(); $members = self::members_table();
        $available = $wpdb->get_results($wpdb->prepare("SELECT i.id,i.product_id,i.keyword FROM {$inv} i INNER JOIN {$members} m ON m.product_id=i.product_id AND m.language=i.language AND m.active=1 WHERE i.language=%s AND i.status='available' ORDER BY i.id ASC", $plan['language']), ARRAY_A);
        $stocks = array(); foreach ((array) $available as $row) $stocks[(int) $row['product_id']][] = $row;
        $until = self::blocked_until($plan, $now_ts); $products = self::products_by_id(); $rows = array(); $planned = 0; $shortage = 0;
        $today = $now->setTime(0, 0, 0);
        for ($d = 0; $d < $days; $d++) {
            $date_obj = $today->modify('+' . $d . ' days'); $date = $date_obj->format('Y-m-d');
            foreach ($plan['slots'] as $time) {
                $when = new DateTimeImmutable($date . ' ' . $time . ':00', $tz); $ts = $when->getTimestamp();
                if ($ts <= $now_ts) continue;
                $label = $d === 0 ? __('今天', 'lisun-ai-writer') : ($d === 1 ? __('明天', 'lisun-ai-writer') : wp_date('n月j日', $ts, $tz));
                $candidates = array();
                foreach (array_keys($stocks) as $pid) {
                    if (empty($stocks[$pid])) continue;
                    $model = self::product_model((int) $pid);
                    if (isset($until[$model]) && $until[$model] > $ts) continue;
                    $candidates[] = (int) $pid;
                }
                if (!$candidates) {
                    $rows[] = array('status' => 'shortage', 'label' => $label, 'time' => $time, 'date' => $date, 'product_id' => 0, 'title' => '—', 'model' => '—', 'keyword' => '—'); $shortage++; continue;
                }
                $pid = $candidates[random_int(0, count($candidates) - 1)];
                $idx = random_int(0, count($stocks[$pid]) - 1); $item = $stocks[$pid][$idx]; array_splice($stocks[$pid], $idx, 1);
                $model = self::product_model($pid);
                $next_midnight = (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->setTime(0, 0, 0)->modify('+1 day')->getTimestamp();
                $until[$model] = max($ts + ((int) $plan['cooldown_days'] * DAY_IN_SECONDS), $next_midnight);
                $rows[] = array('status' => 'planned', 'label' => $label, 'time' => $time, 'date' => $date, 'product_id' => $pid, 'title' => (string) ($products[$pid]['title'] ?? get_the_title($pid)), 'model' => (string) ($products[$pid]['model'] ?? ''), 'keyword' => (string) $item['keyword']); $planned++;
            }
        }
        return array('days' => $days, 'rows' => $rows, 'planned' => $planned, 'shortage' => $shortage, 'started_local' => $now->format('Y-m-d H:i'));
    }

    /** Model => timestamp when it may next be drawn. Used only by simulate(). */
    private static function blocked_until($plan, $now_ts) {
        global $wpdb; $tz = wp_timezone(); $until = array(); $inv = self::inventory_table(); $d = (int) $plan['cooldown_days'];
        $rows = $wpdb->get_results($wpdb->prepare("SELECT product_id,status,used_at_utc FROM {$inv} WHERE language=%s AND status IN ('reserved','used')", $plan['language']), ARRAY_A);
        foreach ((array) $rows as $r) {
            $model = self::product_model((int) $r['product_id']);
            if ($r['status'] === 'reserved') { $until[$model] = PHP_INT_MAX; continue; }
            $used_ts = $r['used_at_utc'] ? strtotime($r['used_at_utc'] . ' UTC') : false;
            if ($used_ts === false) continue;
            $midnight = (new DateTimeImmutable('@' . $used_ts))->setTimezone($tz)->setTime(0, 0, 0)->modify('+1 day')->getTimestamp();
            $release = max($used_ts + $d * DAY_IN_SECONDS, $midnight);
            if ($release > ($until[$model] ?? 0)) $until[$model] = $release;
        }
        $since = gmdate('Y-m-d H:i:s', $now_ts - max(86400, ($d + 1) * DAY_IN_SECONDS));
        $posts = $wpdb->get_results($wpdb->prepare("SELECT pm.meta_value product_id, p.post_date_gmt FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_lisun_product_id' WHERE p.post_type=%s AND p.post_status IN ('publish','draft','pending','private','future') AND p.post_date_gmt>=%s", lisun_ai_writer_get_post_type(), $since), ARRAY_A);
        foreach ((array) $posts as $p) {
            $used_ts = strtotime((string) $p['post_date_gmt'] . ' UTC'); if ($used_ts === false) continue;
            $model = self::product_model((int) $p['product_id']);
            $midnight = (new DateTimeImmutable('@' . $used_ts))->setTimezone($tz)->setTime(0, 0, 0)->modify('+1 day')->getTimestamp();
            $release = max($used_ts + $d * DAY_IN_SECONDS, $midnight);
            if ($release > ($until[$model] ?? 0)) $until[$model] = $release;
        }
        return $until;
    }

    /** Add clearly labelled example stock on a test site. Returns number added. */
    public static function seed_samples($language = 'zh') {
        global $wpdb; $inv = self::inventory_table(); $members = self::members_table(); $products = self::products_by_id();
        $chosen = array(); $models = array();
        foreach ($products as $pid => $p) {
            $m = self::product_model($pid); if (isset($models[$m])) continue; $models[$m] = true; $chosen[] = $pid; if (count($chosen) >= 24) break;
        }
        if (count($chosen) < 20) return 0;
        $topics = array('选型要点','测试方法','校准与核查','常见误差','日常维护','典型应用','操作步骤','验收检查','现场布置','结果判读');
        $now = gmdate('Y-m-d H:i:s'); $added = 0;
        foreach ($chosen as $i => $pid) {
            $p = $products[$pid]; $name = trim((string) ($p['model'] ?? '')); if ($name === '') $name = (string) ($p['title'] ?? ('#' . $pid));
            $count = $i < 18 ? 10 : (($i === 18) ? 3 : (($i === 19) ? 2 : (($i === 20) ? 1 : 5)));
            $active = $i < 21 ? 1 : 0;
            for ($j = 0; $j < $count; $j++) {
                $kw = '示例·' . $name . ' ' . $topics[$j % count($topics)];
                $ok = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$inv} (product_id,language,keyword,keyword_hash,status,is_sample,created_at_utc,updated_at_utc) VALUES (%d,%s,%s,%s,'available',1,%s,%s)", $pid, $language, $kw, self::keyword_hash($kw), $now, $now));
                if ($ok) $added++;
            }
            $wpdb->query($wpdb->prepare("INSERT INTO {$members} (product_id,language,active,created_at_utc,updated_at_utc) VALUES (%d,%s,%d,%s,%s) ON DUPLICATE KEY UPDATE active=VALUES(active),updated_at_utc=VALUES(updated_at_utc)", $pid, $language, $active, $now, $now));
        }
        return $added;
    }

    public static function clear_samples() {
        global $wpdb; $inv = self::inventory_table(); $members = self::members_table();
        $pids = array_map('intval', (array) $wpdb->get_col("SELECT DISTINCT product_id FROM {$inv} WHERE is_sample=1"));
        $deleted = (int) $wpdb->query("DELETE FROM {$inv} WHERE is_sample=1");
        foreach ($pids as $pid) {
            $left = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$inv} WHERE product_id=%d", $pid));
            if (!$left) $wpdb->delete($members, array('product_id' => $pid), array('%d'));
        }
        return $deleted;
    }

    public static function today_slots() {
        global $wpdb; $tz = wp_timezone(); $now = new DateTimeImmutable('now', $tz); $date = $now->format('Y-m-d');
        $table = self::slots_table(); $jobs = self::jobs_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.*, j.status job_status, j.last_error_message job_error, p.post_status output_status FROM {$table} s LEFT JOIN {$jobs} j ON j.id=s.job_id LEFT JOIN {$wpdb->posts} p ON p.ID=j.post_id WHERE s.plan_date=%s ORDER BY s.slot_time ASC",
            $date
        ), ARRAY_A);
        return array('date' => $date, 'rows' => (array) $rows);
    }

    public static function upcoming($limit = 3) {
        $plan = self::plan(); if (!$plan['enabled'] || !$plan['slots']) return array();
        $tz = wp_timezone(); $now = new DateTimeImmutable('now', $tz); $out = array();
        for ($d = 0; $d <= 14 && count($out) < $limit; $d++) {
            $date = $now->setTime(0, 0, 0)->modify('+' . $d . ' days');
            foreach ($plan['slots'] as $time) {
                $ts = (new DateTimeImmutable($date->format('Y-m-d') . ' ' . $time . ':00', $tz))->getTimestamp();
                if ($ts <= $now->getTimestamp()) continue;
                $label = $d === 0 ? __('今天', 'lisun-ai-writer') : ($d === 1 ? __('明天', 'lisun-ai-writer') : wp_date('n月j日', $ts, $tz));
                $out[] = array('timestamp' => $ts, 'time' => $time, 'label' => $label . ' ' . $time);
                if (count($out) >= $limit) break;
            }
        }
        return $out;
    }
}
