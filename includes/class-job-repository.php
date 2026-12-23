<?php
/**
 * Durable generation jobs and atomic leases.
 *
 * active_key is the idempotency guard: it is unique while a target has an
 * unresolved job (queued, running, waiting, or failed awaiting an operator).
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Job_Repository {

    const STATUS_QUEUED    = 'queued';
    const STATUS_RUNNING   = 'running';
    const STATUS_RETRY     = 'retry_wait';
    const STATUS_SUCCEEDED = 'succeeded';
    const STATUS_FAILED    = 'failed';
    const STATUS_CANCELLED = 'cancelled';

    public static function table() {
        return LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_JOBS);
    }

    public static function utc_now($timestamp = null) {
        return gmdate('Y-m-d H:i:s', $timestamp === null ? time() : (int) $timestamp);
    }

    public static function active_key($product_id, $language) {
        return hash('sha256', (int) $product_id . '|' . strtolower((string) $language));
    }

    public static function get($id) {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", (int) $id));
    }

    /**
     * Insert an idempotent job. A duplicate active_key returns WP_Error with
     * the existing job id in error data.
     *
     * @return int|WP_Error
     */
    public static function enqueue($data) {
        global $wpdb;

        $product_id = (int) ($data['product_id'] ?? 0);
        $language = sanitize_key($data['language'] ?? 'en');
        if (!$product_id || !$language) {
            return new WP_Error('invalid_job', __('生成任务缺少产品或语言。', 'lisun-ai-writer'));
        }

        $now = self::utc_now();
        $active_key = self::active_key($product_id, $language);
        $table = self::table();
        $config = isset($data['config']) && is_array($data['config']) ? $data['config'] : array();
        $snapshot = wp_json_encode($config, JSON_UNESCAPED_UNICODE);
        $available = !empty($data['available_at_utc']) ? $data['available_at_utc'] : $now;
        $cycle = isset($data['cycle_no']) && $data['cycle_no'] !== null ? (int) $data['cycle_no'] : null;
        $group_id = !empty($data['group_id']) ? (int) $data['group_id'] : null;
        $requested_by = !empty($data['requested_by']) ? (int) $data['requested_by'] : null;

        $sql = $wpdb->prepare(
            "INSERT IGNORE INTO {$table}
             (active_key, group_id, product_id, language, cycle_no, trigger_type, requested_by,
              status, attempt, max_attempts, available_at_utc, provider, model, config_snapshot,
              created_at_utc, updated_at_utc)
             VALUES (%s,%d,%d,%s,%d,%s,%d,%s,0,%d,%s,%s,%s,%s,%s,%s)",
            $active_key,
            $group_id,
            $product_id,
            $language,
            $cycle,
            sanitize_key($data['trigger_type'] ?? 'manual'),
            $requested_by,
            self::STATUS_QUEUED,
            max(1, (int) ($data['max_attempts'] ?? 3)),
            $available,
            sanitize_text_field($data['provider'] ?? ''),
            sanitize_text_field($data['model'] ?? ''),
            $snapshot,
            $now,
            $now
        );
        $result = $wpdb->query($sql);
        if ($result === 1) {
            return (int) $wpdb->insert_id;
        }
        if ($result === 0) {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT id, status FROM {$table} WHERE active_key = %s LIMIT 1",
                $active_key
            ));
            return new WP_Error(
                'job_exists',
                __('该产品/语言已有未完成的生成任务。', 'lisun-ai-writer'),
                array('job_id' => $existing ? (int) $existing->id : 0, 'status' => $existing ? $existing->status : '')
            );
        }
        return new WP_Error('job_insert_failed', __('创建生成任务失败。', 'lisun-ai-writer'), array('db_error' => $wpdb->last_error));
    }

    /**
     * Recover running jobs whose worker died or exceeded the lease.
     */
    public static function recover_expired($now = null) {
        global $wpdb;
        $now = $now ?: self::utc_now();
        $table = self::table();
        $expired = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE status = %s AND lease_expires_at_utc IS NOT NULL AND lease_expires_at_utc < %s",
            self::STATUS_RUNNING,
            $now
        ));
        if (!$expired) {
            return;
        }
        foreach ($expired as $job) {
            $failed = (int) $job->attempt >= (int) $job->max_attempts;
            $data = array(
                'status' => $failed ? self::STATUS_FAILED : self::STATUS_RETRY,
                'available_at_utc' => $now,
                'lease_owner' => null,
                'lease_expires_at_utc' => null,
                'last_error_code' => 'lease_expired',
                'last_error_message' => __('执行租约已过期，任务已安全回收。', 'lisun-ai-writer'),
                'updated_at_utc' => $now,
            );
            $wpdb->update(
                $table,
                $data,
                array('id' => (int) $job->id, 'status' => self::STATUS_RUNNING, 'lease_owner' => $job->lease_owner),
                array('%s', '%s', '%s', '%s', '%s', '%s', '%s'),
                array('%d', '%s', '%s')
            );
        }
    }

    /**
     * Atomically claim one runnable job. Returns the claimed DB row or false.
     */
    public static function claim_next($lease_seconds = 1800) {
        // Serialize with the article-write critical section. A worker whose
        // lease just expired cannot be writing while a new owner is assigned.
        if (!LISUN_AI_Writer_Admission_Lock::acquire(10)) {
            return false;
        }
        try {
            return self::claim_next_unlocked($lease_seconds);
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    private static function claim_next_unlocked($lease_seconds = 1800) {
        global $wpdb;
        $now_ts = time();
        $now = self::utc_now($now_ts);
        self::recover_expired($now);
        $table = self::table();

        $candidates = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE status IN (%s,%s) AND available_at_utc <= %s AND attempt < max_attempts
             ORDER BY available_at_utc ASC, id ASC LIMIT 10",
            self::STATUS_QUEUED,
            self::STATUS_RETRY,
            $now
        ));
        if (!$candidates) {
            return false;
        }

        foreach ($candidates as $candidate) {
            $owner = wp_generate_uuid4();
            $lease_until = self::utc_now($now_ts + max(60, (int) $lease_seconds));
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                 SET status = %s, attempt = attempt + 1, lease_owner = %s,
                     lease_expires_at_utc = %s, updated_at_utc = %s
                 WHERE id = %d AND status IN (%s,%s) AND available_at_utc <= %s AND attempt < max_attempts",
                self::STATUS_RUNNING,
                $owner,
                $lease_until,
                $now,
                (int) $candidate->id,
                self::STATUS_QUEUED,
                self::STATUS_RETRY,
                $now
            ));
            if ((int) $updated === 1) {
                return self::get((int) $candidate->id);
            }
        }
        return false;
    }

    /**
     * True only while this exact owner holds a live, unrecovered lease.
     */
    public static function owns_lease($id, $owner) {
        if (empty($id) || !is_string($owner) || $owner === '') {
            return false;
        }
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE id = %d AND status = %s AND lease_owner = %s
               AND lease_expires_at_utc IS NOT NULL AND lease_expires_at_utc >= %s",
            (int) $id,
            self::STATUS_RUNNING,
            $owner,
            self::utc_now()
        )) === 1;
    }

    public static function renew_lease($id, $owner, $lease_seconds = 1800) {
        global $wpdb;
        $table = self::table();
        $now = self::utc_now();
        $until = self::utc_now(time() + max(60, (int) $lease_seconds));
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET lease_expires_at_utc = %s, updated_at_utc = %s
             WHERE id = %d AND status = %s AND lease_owner = %s",
            $until,
            $now,
            (int) $id,
            self::STATUS_RUNNING,
            $owner
        )) === 1;
    }

    public static function save_topic_config($id, $owner, array $config) {
        global $wpdb;
        $table = self::table();
        $json = wp_json_encode($config);
        if (!is_string($json) || !$owner) return false;
        $now = self::utc_now();
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET config_snapshot = %s, updated_at_utc = %s
             WHERE id = %d AND status = %s AND lease_owner = %s AND lease_expires_at_utc >= %s",
            $json, $now, (int) $id, self::STATUS_RUNNING, $owner, $now
        )) === 1;
    }

    /**
     * Keywords/titles held by unresolved jobs. The brief is persisted on the
     * active job row while the selection/admission lock is still held, so the
     * active job itself is the durable reservation. Clearing active_key on
     * success/cancel or reusing the row for another target releases it.
     */
    public static function reserved_topics($language, $post_type = 'post', $exclude_job_id = 0) {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, language, config_snapshot FROM {$table}
             WHERE active_key IS NOT NULL AND language = %s AND id <> %d",
            (string) $language,
            (int) $exclude_job_id
        ));
        $reserved = array();
        foreach ((array) $rows as $row) {
            $config = json_decode((string) $row->config_snapshot, true);
            if (!is_array($config) || empty($config['topic_workflow']) || !is_array($config['topic_workflow'])) {
                continue;
            }
            $profile = $config['topic_workflow'];
            if (($profile['post_type'] ?? '') !== (string) $post_type) {
                continue;
            }
            $topic = isset($config['researched_topic']) && is_array($config['researched_topic']) ? $config['researched_topic'] : array();
            $keyword = trim((string) ($topic['keyword'] ?? ($config['target_keyword'] ?? '')));
            $title = trim((string) ($topic['title'] ?? ''));
            if ($keyword === '' && $title === '') {
                continue;
            }
            $reserved[] = array(
                'job_id' => (int) $row->id,
                'language' => (string) $row->language,
                'post_type' => (string) $post_type,
                'keyword' => $keyword,
                'title' => $title,
            );
        }
        return $reserved;
    }

    public static function mark_succeeded($id, $owner, $post_id) {
        global $wpdb;
        $table = self::table();
        $now = self::utc_now();
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = %s, post_id = %d, active_key = NULL, lease_owner = NULL,
                 lease_expires_at_utc = NULL, last_error_code = NULL, last_error_message = NULL,
                 updated_at_utc = %s
             WHERE id = %d AND status = %s AND lease_owner = %s",
            self::STATUS_SUCCEEDED,
            (int) $post_id,
            $now,
            (int) $id,
            self::STATUS_RUNNING,
            $owner
        )) === 1;
    }

    /**
     * Checkpoint the draft ID as soon as it exists, before later SEO/mark-success
     * steps. Expired leases can then resume from the same post.
     */
    public static function set_post_id($id, $post_id, $owner) {
        global $wpdb;
        $table = self::table();
        if (!is_string($owner) || $owner === '') {
            return false;
        }
        $updated = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET post_id = %d, updated_at_utc = %s
             WHERE id = %d AND status = %s AND lease_owner = %s
               AND lease_expires_at_utc IS NOT NULL AND lease_expires_at_utc >= %s",
            (int) $post_id,
            self::utc_now(),
            (int) $id,
            self::STATUS_RUNNING,
            $owner,
            self::utc_now()
        ));
        // MySQL reports 0 affected rows when the same checkpoint is written
        // again; that is still success while this owner's lease is live.
        return $updated === 1 || self::owns_lease($id, $owner);
    }

    /**
     * Schedule a retry, or mark failed once the attempt budget is exhausted.
     *
     * @return string|false New job status.
     */
    public static function mark_retry($id, $owner, $error_code, $message, $delay_seconds = 60) {
        global $wpdb;
        $job = self::get($id);
        if (!$job || $job->status !== self::STATUS_RUNNING || $job->lease_owner !== $owner) {
            return false;
        }

        $table = self::table();
        $now_ts = time();
        $exhausted = (int) $job->attempt >= (int) $job->max_attempts;
        $status = $exhausted ? self::STATUS_FAILED : self::STATUS_RETRY;
        $available = $exhausted ? self::utc_now($now_ts) : self::utc_now($now_ts + max(0, (int) $delay_seconds));
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = %s, available_at_utc = %s, lease_owner = NULL, lease_expires_at_utc = NULL,
                 last_error_code = %s, last_error_message = %s, updated_at_utc = %s
             WHERE id = %d AND status = %s AND lease_owner = %s",
            $status,
            $available,
            substr(sanitize_key($error_code), 0, 64),
            wp_strip_all_tags((string) $message),
            self::utc_now($now_ts),
            (int) $id,
            self::STATUS_RUNNING,
            $owner
        ));
        return (int) $updated === 1 ? $status : false;
    }

    public static function mark_failed($id, $owner, $error_code, $message) {
        global $wpdb;
        $job = self::get($id);
        if (!$job || $job->status !== self::STATUS_RUNNING || $job->lease_owner !== $owner) {
            return false;
        }
        $table = self::table();
        $now = self::utc_now();
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = %s, lease_owner = NULL, lease_expires_at_utc = NULL,
                 last_error_code = %s, last_error_message = %s, updated_at_utc = %s
             WHERE id = %d AND status = %s AND lease_owner = %s",
            self::STATUS_FAILED,
            substr(sanitize_key($error_code), 0, 64),
            wp_strip_all_tags((string) $message),
            $now,
            (int) $id,
            self::STATUS_RUNNING,
            $owner
        )) === 1;
    }

    /**
     * A terminal failed plan job has already returned its keyword stock. It
     * must also stop occupying the product's active-job slot, otherwise the
     * automatic retry cannot select that product again.
     */
    public static function release_failed_reservation($id) {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET active_key = NULL, updated_at_utc = %s WHERE id = %d AND status = %s AND active_key IS NOT NULL",
            self::utc_now(), (int) $id, self::STATUS_FAILED
        ));
    }

    /**
     * Park a job until a budget/job-limit window resets without consuming an
     * attempt. The next claim will try it again after available_at_utc.
     */
    public static function park_until($id, $owner, $retry_at_ts, $error_code, $message) {
        global $wpdb;
        $job = self::get($id);
        if (!$job || $job->status !== self::STATUS_RUNNING || $job->lease_owner !== $owner) {
            return false;
        }
        $table = self::table();
        $now_ts = time();
        $available = self::utc_now(max($now_ts + 60, (int) $retry_at_ts));
        $next_attempt = max(0, (int) $job->attempt - 1);
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = %s, attempt = %d, available_at_utc = %s, lease_owner = NULL,
                 lease_expires_at_utc = NULL, last_error_code = %s, last_error_message = %s,
                 updated_at_utc = %s
             WHERE id = %d AND status = %s AND lease_owner = %s",
            self::STATUS_RETRY,
            $next_attempt,
            $available,
            substr(sanitize_key($error_code), 0, 64),
            wp_strip_all_tags((string) $message),
            self::utc_now($now_ts),
            (int) $id,
            self::STATUS_RUNNING,
            $owner
        )) === 1;
    }

    public static function retry_failed($id) {
        global $wpdb;
        $job = self::get($id);
        if (!$job || $job->status !== self::STATUS_FAILED) {
            return new WP_Error('job_not_retryable', __('只有失败的任务可以手动重试。', 'lisun-ai-writer'));
        }
        $config = json_decode((string) $job->config_snapshot, true);
        if (!empty($config['inventory_item_id'])) {
            return new WP_Error('job_plan_managed', __('内容计划任务由调度自动补跑，不使用任务页的手动重试。', 'lisun-ai-writer'));
        }
        $table = self::table();
        $now = self::utc_now();
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = %s, attempt = 0, available_at_utc = %s, lease_owner = NULL,
                 lease_expires_at_utc = NULL, last_error_code = NULL, last_error_message = NULL,
                 updated_at_utc = %s
             WHERE id = %d AND status = %s",
            self::STATUS_QUEUED,
            $now,
            $now,
            (int) $id,
            self::STATUS_FAILED
        ));
        return (int) $updated === 1 ? true : new WP_Error('job_retry_failed', __('任务重试入队失败。', 'lisun-ai-writer'));
    }

    public static function cancel($id) {
        global $wpdb;
        $job = self::get($id);
        if (!$job) {
            return false;
        }
        if ($job->status === self::STATUS_RUNNING) {
            return false;
        }
        $table = self::table();
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = %s, active_key = NULL, lease_owner = NULL, lease_expires_at_utc = NULL,
                 updated_at_utc = %s
             WHERE id = %d AND status IN (%s,%s,%s)",
            self::STATUS_CANCELLED,
            self::utc_now(),
            (int) $id,
            self::STATUS_QUEUED,
            self::STATUS_RETRY,
            self::STATUS_FAILED
        )) === 1;
    }

    public static function find_active($product_id, $language) {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE active_key = %s LIMIT 1",
            self::active_key($product_id, $language)
        ));
    }

    public static function has_runnable() {
        global $wpdb;
        $table = self::table();
        $now = self::utc_now();
        self::recover_expired($now);
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE status IN (%s,%s) AND available_at_utc <= %s AND attempt < max_attempts LIMIT 1",
            self::STATUS_QUEUED,
            self::STATUS_RETRY,
            $now
        ));
        return !empty($found);
    }

    /**
     * Earliest available_at of any queued/retry job, including future retries.
     * Used by the recurring tick to re-arm the worker after a lost event.
     */
    public static function next_available_at() {
        global $wpdb;
        $table = self::table();
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(available_at_utc) FROM {$table}
             WHERE status IN (%s,%s) AND attempt < max_attempts",
            self::STATUS_QUEUED,
            self::STATUS_RETRY
        ));
        return $value ?: null;
    }

    /**
     * Whether any member product of this group has an unresolved job.
     * Deliberately ignores jobs.group_id: manual jobs and jobs admitted by a
     * different group also block this product, so the group must not declare
     * its cycle complete while such a job is still unresolved.
     */
    public static function has_active_for_group($group_id, $language = '') {
        global $wpdb;
        $table = self::table();
        $gp_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);
        $sql = "SELECT j.id FROM {$table} j
                INNER JOIN {$gp_table} gp ON gp.product_id = j.product_id
                WHERE gp.group_id = %d AND j.active_key IS NOT NULL";
        $args = array((int) $group_id);
        if ($language !== '') {
            $sql .= " AND j.language = %s";
            $args[] = $language;
        }
        $sql .= " LIMIT 1";
        return !empty($wpdb->get_var($wpdb->prepare($sql, $args)));
    }

    /**
     * Return the unresolved jobs that already reserve a group's products.
     * Used for precise operator feedback instead of guessing that a limit
     * was reached when an active job is the real reason for no new queue row.
     */
    public static function active_jobs_for_group($group_id, $language = '') {
        global $wpdb;
        $table = self::table();
        $gp_table = LISUN_AI_Writer_DB::table(LISUN_AI_Writer_DB::TABLE_GROUP_PRODUCTS);
        $sql = "SELECT j.id, j.status, j.product_id FROM {$table} j
                INNER JOIN {$gp_table} gp ON gp.product_id = j.product_id
                WHERE gp.group_id = %d AND j.active_key IS NOT NULL";
        $args = array((int) $group_id);
        if ($language !== '') {
            $sql .= " AND j.language = %s";
            $args[] = $language;
        }
        $sql .= " ORDER BY j.id DESC";
        return (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
    }

    /**
     * Active jobs for this group that do not yet have a group-attributed post.
     * These reserve slots against cron_max_posts while queued/running/retrying
     * or failed-awaiting-operator.
     */
    public static function count_unmaterialized_active_for_group($group_id) {
        global $wpdb;
        $table = self::table();
        $job_meta = $wpdb->postmeta;
        $posts = $wpdb->posts;
        $group_id = (int) $group_id;
        $active_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$table} WHERE group_id = %d AND active_key IS NOT NULL",
            $group_id
        ));
        $unmaterialized = 0;
        foreach ((array) $active_ids as $job_id) {
            $materialized = $wpdb->get_var($wpdb->prepare(
                "SELECT p.ID
                 FROM {$job_meta} jm
                 INNER JOIN {$posts} p ON p.ID = jm.post_id
                 INNER JOIN {$job_meta} gm ON gm.post_id = p.ID
                      AND gm.meta_key = '_lisun_group_id'
                      AND CAST(gm.meta_value AS UNSIGNED) = %d
                 WHERE jm.meta_key = '_lisun_job_id'
                   AND CAST(jm.meta_value AS UNSIGNED) = %d
                   AND p.post_status IN ('publish','draft','pending','private','future')
                 LIMIT 1",
                $group_id,
                (int) $job_id
            ));
            if (empty($materialized)) {
                $unmaterialized++;
            }
        }
        return $unmaterialized;
    }

    /**
     * Paginated task list with status filter and product/job search.
     *
     * @return array{jobs:array,total:int,pages:int,page:int,per_page:int}
     */
    public static function query($args = array()) {
        global $wpdb;
        $table = self::table();
        $valid_statuses = array(
            self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_RETRY,
            self::STATUS_SUCCEEDED, self::STATUS_FAILED, self::STATUS_CANCELLED,
        );
        $page = max(1, (int) ($args['page'] ?? 1));
        $per_page = max(1, min(100, (int) ($args['per_page'] ?? 20)));
        $status = sanitize_key($args['status'] ?? '');
        $search = trim(sanitize_text_field($args['search'] ?? ''));

        $where = array('1=1');
        $values = array();
        if ($status !== '' && in_array($status, $valid_statuses, true)) {
            $where[] = 'j.status = %s';
            $values[] = $status;
        }
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $parts = array('p.post_title LIKE %s', 'CAST(j.product_id AS CHAR) LIKE %s');
            $values[] = $like;
            $values[] = $like;
            if (ctype_digit($search)) {
                $parts[] = 'j.id = %d';
                $values[] = (int) $search;
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        $from = "FROM {$table} j LEFT JOIN {$wpdb->posts} p ON p.ID = j.product_id";
        $where_sql = implode(' AND ', $where);
        $count_sql = "SELECT COUNT(*) {$from} WHERE {$where_sql}";
        $total = $values
            ? (int) $wpdb->get_var($wpdb->prepare($count_sql, $values))
            : (int) $wpdb->get_var($count_sql);
        $pages = max(1, (int) ceil($total / $per_page));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $per_page;
        $data_sql = "SELECT j.*, p.post_title AS product_title {$from} WHERE {$where_sql}
                     ORDER BY j.id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($data_sql, array_merge($values, array($per_page, $offset))));
        return array(
            'jobs' => $rows ?: array(),
            'total' => $total,
            'pages' => $pages,
            'page' => $page,
            'per_page' => $per_page,
        );
    }

    public static function list_recent($limit = 50) {
        $limit = max(1, min(200, (int) $limit));
        $result = self::query(array('page' => 1, 'per_page' => $limit));
        return $result['jobs'];
    }

    public static function status_counts() {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results("SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A);
        $counts = array();
        foreach ((array) $rows as $row) {
            $counts[$row['status']] = (int) $row['cnt'];
        }
        return $counts;
    }

    public static function count_jobs_since($from_utc) {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE created_at_utc >= %s",
            $from_utc
        ));
    }

    public static function latest_cycle($group_id, $language) {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(cycle_no) FROM {$table} WHERE group_id = %d AND language = %s",
            (int) $group_id,
            $language
        ));
    }
}
