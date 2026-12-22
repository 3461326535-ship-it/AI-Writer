<?php
/** Explicit, per-group permission for scheduled web research and publishing. */
if (!defined('ABSPATH')) exit;

final class LISUN_AI_Writer_Scheduled_Topics {
    const OPTION = 'lisun_aiw_scheduled_workflows';

    public static function modes() {
        return array(
            'configured' => __('原流程：使用已配置关键词，生成草稿', 'lisun-ai-writer'),
            'web_draft' => __('自动选题 → 写作 → 待审草稿', 'lisun-ai-writer'),
            'web_publish' => __('全自动：选题 → 写作 → 发布', 'lisun-ai-writer'),
        );
    }

    public static function get($group_id) {
        $all = get_option(self::OPTION, array());
        return is_array($all[$group_id] ?? null) ? $all[$group_id] : array();
    }

    /**
     * Whether this group already holds a structurally complete full-auto
     * authorization for the currently active content type. Capability and
     * revocation checks still run again at save and publication time.
     */
    public static function has_saved_authorization($group_id, $post_type = null) {
        $profile = self::get($group_id);
        if (($profile['mode'] ?? '') !== 'web_publish' || empty($profile['revision']) || empty($profile['publisher'])) {
            return false;
        }
        if ($post_type === null) {
            $post_type = LISUN_AI_Writer_Settings::get_active_post_type();
        }
        return !empty($profile['post_type']) && (string) $profile['post_type'] === (string) $post_type;
    }

    public static function save($group_id, $mode, $confirmed) {
        if (!LISUN_AI_Writer_Capabilities::can_manage() || !isset(self::modes()[$mode])
            || !LISUN_AI_Writer_Product_Group::get($group_id)) {
            return new WP_Error('workflow_invalid', __('无法保存此分组的定时流程。', 'lisun-ai-writer'));
        }
        $user = get_current_user_id();
        $post_type = LISUN_AI_Writer_Settings::get_active_post_type();
        if ($mode === 'web_publish' && (!$confirmed || !self::can_publish($user, $post_type))) {
            return new WP_Error('workflow_confirmation', __('启用自动发布需要明确勾选确认，并拥有当前文章类型的发布权限。', 'lisun-ai-writer'));
        }
        if ($mode !== 'configured') {
            $settings = new LISUN_AI_Writer_Settings();
            if (empty($settings->get_api_keys_for_provider('deepseek')[0])) {
                return new WP_Error('topic_missing_key', __('自动选题需要先配置 DeepSeek API Key。', 'lisun-ai-writer'));
            }
        }
        if (!LISUN_AI_Writer_Admission_Lock::acquire(5)) {
            return new WP_Error('workflow_busy', __('分组设置正在使用，请稍后再试。', 'lisun-ai-writer'));
        }
        try {
            $all = get_option(self::OPTION, array());
            if (!is_array($all)) $all = array();
            if ($mode === 'configured') {
                if (!isset($all[$group_id])) return true;
                unset($all[$group_id]);
            } else {
                $all[$group_id] = array(
                    'mode' => $mode, 'publisher' => $user, 'post_type' => $post_type,
                    'revision' => wp_generate_uuid4(),
                );
            }
            return update_option(self::OPTION, $all, false) ? true
                : new WP_Error('workflow_save_failed', __('定时流程未保存。', 'lisun-ai-writer'));
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    private static function can_publish($user_id, $post_type) {
        $type = get_post_type_object($post_type);
        return $user_id > 0 && !empty($type->cap->publish_posts)
            && user_can($user_id, $type->cap->publish_posts)
            && (user_can($user_id, LISUN_AI_Writer_Capabilities::MANAGE) || user_can($user_id, 'manage_options'));
    }

    private static function is_current($group_id, array $profile, $fresh_authorization = false, $active_post_type = null, $allow_paused = false) {
        if ($fresh_authorization) {
            // Workflow changes happen in another request under this same lock.
            // Drop this request's option cache so a revoked/changed mode cannot
            // survive in memory and authorize publication at the final check.
            wp_cache_delete(self::OPTION, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
        $group = LISUN_AI_Writer_Product_Group::get($group_id);
        $active_post_type = $active_post_type === null ? LISUN_AI_Writer_Settings::get_active_post_type() : $active_post_type;
        return $group && ($allow_paused || !empty($group->cron_enabled)) && !empty($profile['revision'])
            && $profile === self::get($group_id)
            && ($profile['post_type'] ?? '') === $active_post_type;
    }

    /** The worker alone may turn a research suggestion into a stable job input. */
    public static function prepare($job, $owner, array $config) {
        $profile = $config['topic_workflow'] ?? array();
        if ($job->trigger_type !== 'schedule' || !$profile) return $config;
        if (!empty($config['researched_topic'])) return $config; // durable input for retries
        if (!self::is_current((int) $job->group_id, $profile, false, null, !empty($config['manual_run_once']))) {
            return new WP_Error('topic_workflow_changed', __('分组定时模式已更改，未执行网页选题。', 'lisun-ai-writer'));
        }
        $product = (new LISUN_AI_Writer_Product_Fetcher())->get_product((int) $job->product_id);
        if (!$product) {
            return new WP_Error('product_not_found', __('产品不存在或尚未发布。', 'lisun-ai-writer'));
        }
        $run = LISUN_AI_Writer_Topic_Research::research($product, $job->language, array(
            'group_id' => (int) $job->group_id,
            'cycle_no' => (int) ($config['cycle_no'] ?? $job->cycle_no ?? 1),
        ));
        if (is_wp_error($run)) return $run;
        // Selection and reservation are one critical section. A research run
        // may have been computed before another worker persisted its brief, so
        // recompute eligibility from the source/candidate pool while holding the
        // cross-request admission lock, then save the chosen brief on this
        // active job row before releasing it.
        if (!LISUN_AI_Writer_Admission_Lock::acquire(10)) {
            return new WP_Error('topic_busy', __('有其他任务正在选取主题，请稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
        }
        try {
            $topic = LISUN_AI_Writer_Topic_Research::select_best(
                (array) ($run['topics'] ?? array()),
                (array) ($run['sources'] ?? array()),
                $job->language,
                $profile['post_type'],
                (int) $job->id
            );
            if (!$topic) {
                $topic = self::select_new((array) ($run['topics'] ?? array()), $job->language, $profile['post_type'], (int) $job->id);
            }
            if (!$topic) {
                return new WP_Error('topic_no_new', __('没有证据充分且不重复的新选题，未写稿或发布。', 'lisun-ai-writer'));
            }
            $config['researched_topic'] = $topic;
            $config['target_keyword'] = $topic['keyword'];
            if (!LISUN_AI_Writer_Job_Repository::save_topic_config((int) $job->id, $owner, $config)) {
                return new WP_Error('lease_lost', __('任务租约已失效，未继续写稿。', 'lisun-ai-writer'));
            }
            return $config;
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    public static function select_new(array $topics, $language, $post_type, $exclude_job_id = 0) {
        foreach ($topics as $topic) {
            if (($topic['recommendation'] ?? '') !== 'new' || empty($topic['sources']) || empty($topic['keyword'])) continue;
            // Factual demand is not search volume. Do not auto-create pages targeting a keyword
            // already assigned to an existing draft/article or reserved by
            // another unresolved job in this language.
            if (!LISUN_AI_Writer_Topic_Research::topic_used($topic, $language, $post_type, (int) $exclude_job_id, !empty($topic['keyword_directed']))) return $topic;
        }
        return null;
    }

    public static function published_checkpoint($job) {
        $config = json_decode((string) $job->config_snapshot, true);
        if ($job->trigger_type !== 'schedule' || ($config['topic_workflow']['mode'] ?? '') !== 'web_publish'
            || empty($config['researched_topic']) || empty($job->post_id)) return 0;
        $id = (int) $job->post_id;
        return get_post_status($id) === 'publish'
            && (int) get_post_meta($id, '_lisun_job_id', true) === (int) $job->id
            && (int) get_post_meta($id, '_lisun_auto_publish_job_id', true) === (int) $job->id ? $id : 0;
    }

    /** Return published/draft, or WP_Error when an attempted publication cannot be confirmed. */
    public static function finish($job, $owner, array $config, $post_id) {
        $profile = $config['topic_workflow'] ?? array();
        if ($job->trigger_type !== 'schedule' || ($profile['mode'] ?? '') !== 'web_publish') return 'draft';
        if (!LISUN_AI_Writer_Admission_Lock::acquire(5)) {
            return new WP_Error('publish_busy', __('自动发布稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
        }
        try {
            if (!LISUN_AI_Writer_Job_Repository::owns_lease((int) $job->id, $owner)) {
                return new WP_Error('lease_lost', __('租约失效，未发布。', 'lisun-ai-writer'));
            }
            // The writer primed post/meta caches earlier in this request. An
            // editor may have changed the draft while SEO generation was in
            // flight, so drop both caches before reading final status/hashes.
            self::refresh_publication_post_cache((int) $post_id);
            self::refresh_publication_post_cache((int) $job->product_id);
            $runtime = LISUN_AI_Writer_Settings::fresh_runtime();
            $settings = new LISUN_AI_Writer_Settings();
            $worker_enabled = !empty($runtime['worker_enabled']);
            $active_post_type = (string) $runtime['target_post_type'];
            $publisher = (int) ($profile['publisher'] ?? 0);
            $post = get_post($post_id);
            $product = get_post((int) $job->product_id);
            // An explicit "run once now" is an operator-initiated execution of
            // the saved full-auto workflow. Its manual_run_once marker permits
            // that one frozen job to publish while the recurring schedule is
            // paused. Ordinary queued/scheduled jobs still require an enabled
            // group, so pausing the plan keeps those drafts unpublished.
            if (!$worker_enabled || !self::is_current((int) $job->group_id, $profile, true, $active_post_type, !empty($config['manual_run_once']))
                || !self::can_publish($publisher, $active_post_type) || !user_can($publisher, 'edit_post', $post_id)
                || !$product || $product->post_status !== 'publish' || $product->post_password !== ''
                || !$post || $post->post_type !== $active_post_type || $post->post_status !== 'draft'
                || $post->post_password !== '' || (int) get_post_meta($post_id, '_lisun_job_id', true) !== (int) $job->id
                || get_post_meta($post_id, '_lisun_review_status', true) !== 'pending_review'
                || ($config['researched_topic']['recommendation'] ?? '') !== 'new'
                || empty($config['researched_topic']['sources'])
                || get_post_meta($post_id, '_lisun_generated_core_content_hash', true) === ''
                || get_post_meta($post_id, '_lisun_generated_theme_content_hash', true) === ''
                || LISUN_AI_Writer_Post_Type::is_article_manually_modified($post_id)) {
                LISUN_AI_Writer_Logger::warning('自动发布条件不再满足，保留草稿。', array('job_id' => (int) $job->id, 'post_id' => $post_id));
                return 'draft';
            }
            if (self::keyword_claimed_elsewhere($job, $config, $active_post_type, $post_id)) {
                LISUN_AI_Writer_Logger::warning('Keyword is already used by another article or reserved by another active job; draft kept.', array('job_id' => (int) $job->id, 'post_id' => $post_id));
                return 'draft';
            }
            $duplicates = get_posts(array(
                'post_type' => $post->post_type, 'post_status' => array('publish', 'private', 'future'),
                'title' => $post->post_title, 'post__not_in' => array($post_id), 'fields' => 'ids', 'numberposts' => 1,
            ));
            if ($duplicates) {
                LISUN_AI_Writer_Logger::warning('生成的文章标题与现有文章相同，保留草稿。', array('job_id' => (int) $job->id, 'post_id' => $post_id));
                return 'draft';
            }
            if ($settings->get('seo_metadata_enabled', true) && get_post_meta($post_id, '_lisun_seo_status', true) === '') {
                return new WP_Error('publish_seo_pending', __('SEO 尚未保存，自动发布稍后重试。', 'lisun-ai-writer'), array('retryable' => true));
            }
            if (!$post->post_author) {
                return new WP_Error('publish_missing_author', __('自动发布缺少文章作者，已保留草稿。', 'lisun-ai-writer'));
            }
            $job_id = (int) $job->id;
            update_post_meta($post_id, '_lisun_auto_publish_job_id', $job_id);
            if ((int) get_post_meta($post_id, '_lisun_auto_publish_job_id', true) !== $job_id) {
                return new WP_Error('publish_checkpoint_failed', __('自动发布标记写入失败，已保留草稿。', 'lisun-ai-writer'));
            }
            $updated = wp_update_post(array(
                'ID' => $post_id, 'post_status' => 'publish',
                'post_date' => current_time('mysql'), 'post_date_gmt' => current_time('mysql', true),
            ), true);
            if (!$updated || is_wp_error($updated) || get_post_status($post_id) !== 'publish') {
                return new WP_Error('publish_failed', __('未能确认 WordPress 已发布，保留任务供人工检查。', 'lisun-ai-writer'));
            }
            return 'publish';
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }

    private static function refresh_publication_post_cache($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }
        if (function_exists('clean_post_cache')) {
            clean_post_cache($post_id);
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'posts');
            wp_cache_delete($post_id, 'post_meta');
        }
    }

    /** Final defense: the same keyword cannot be published twice even if titles were polished differently. */
    private static function keyword_claimed_elsewhere($job, array $config, $active_post_type, $post_id) {
        $keyword = trim((string) ($config['researched_topic']['keyword'] ?? ($config['target_keyword'] ?? '')));
        if ($keyword === '') {
            return false;
        }
        $same_keyword = get_posts(array(
            'post_type' => $active_post_type,
            'post_status' => array('publish', 'draft', 'pending', 'private', 'future'),
            'post__not_in' => array((int) $post_id),
            'fields' => 'ids',
            'numberposts' => 1,
            'meta_query' => array(
                array('key' => '_lisun_language', 'value' => (string) ($job->language ?? 'en')),
                array('key' => '_lisun_target_keyword', 'value' => $keyword),
            ),
        ));
        if ($same_keyword) {
            return true;
        }
        if (!class_exists('LISUN_AI_Writer_Job_Repository') || !method_exists('LISUN_AI_Writer_Job_Repository', 'reserved_topics')) {
            return false;
        }
        $needle_keyword = strtolower(trim(preg_replace('/\s+/u', ' ', $keyword)));
        $needle_title = strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($config['researched_topic']['title'] ?? ''))));
        foreach ((array) LISUN_AI_Writer_Job_Repository::reserved_topics((string) ($job->language ?? 'en'), $active_post_type, (int) $job->id) as $reserved) {
            $held_keyword = strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($reserved['keyword'] ?? ''))));
            $held_title = strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($reserved['title'] ?? ''))));
            if (($needle_keyword !== '' && $needle_keyword === $held_keyword)
                || ($needle_title !== '' && $needle_title === $held_title)) {
                return true;
            }
        }
        return false;
    }
}
