<?php
/**
 * 插件设置管理
 *
 * 使用 WordPress Settings API 管理插件配置
 * v2.3.0: 新增 Claude / Gemini / OpenRouter 提供商 + 多 Key 支持 + 外部 Cron Token + 成本定价
 * v2.4.0: 新增 post 类型支持（默认）+ 摘要/结论强制关键词
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Settings {

    const OPTION_GROUP = 'lisun_ai_writer_options';
    const OPTION_NAME  = 'lisun_ai_writer_settings';

    /**
     * 默认设置
     */
    private $defaults = array(
        'api_key'                 => '',          // 向后兼容
        'deepseek_api_key'        => '',
        'openai_api_key'          => '',
        'claude_api_key'          => '',
        'gemini_api_key'          => '',
        'openrouter_api_key'      => '',
        'target_post_type'        => 'post',          // post 或 news
        'default_provider'        => 'deepseek',
        'default_language'        => 'zh',
        'default_status'          => 'draft',
        'cron_interval'           => 'daily',
        'article_min_words'       => 800,
        'article_max_words'       => 1500,
        'custom_prompt_template'  => '',
        'system_prompt_zh'         => '',
        'system_prompt_en'         => '',
        'enable_logging'          => true,
        'seo_metadata_enabled'    => true,
        'default_temperature'    => 0.8,
        'default_top_p'          => 1.0,
        'external_cron_token'    => '',
        'external_cron_token_hash' => '',
        // 各 Provider 的每百万 token 成本（人民币）
        'pricing_deepseek'       => 0.14,
        'pricing_openai'         => 10.0,
        'pricing_claude'         => 21.0,
        'pricing_gemini'         => 0.0,
        'pricing_openrouter'     => 5.0,
        'auto_restart_after_complete' => false,
        // 产品数据源配置（v2.5.0）
        'product_source_mode'        => 'cpt',       // cpt 或 category
        'product_source_category_id' => 0,            // category 模式下的分类 term_id
        'product_model_source'       => 'meta',      // meta 或 tag — 型号来源
        // 内链模式（v2.5.0）
        'internal_link_mode'         => 'local',      // local 或 external
        // v2.8 operational safeguards
        'worker_enabled'             => true,
        'pricing_rules'              => array(),
        'daily_budget_cny'           => 0.0,
        'monthly_budget_cny'         => 0.0,
        'daily_job_limit'            => 0,
        'monthly_job_limit'          => 0,
        'article_category_id'        => 0,
        'reference_notes'            => '',
        // Global media credentials/switches. Per-group pools live on the group.
        'youtube_api_key'            => '',
        'youtube_rotation_enabled'   => false,
        'youtube_video_fallback'     => true,
    );

    /**
     * 内存缓存（避免同一请求中重复 get_option）
     */
    private static $cache = null;

    /**
     * 构造函数
     */
    public function __construct() {
        // 初始化选项
        add_action('init', array($this, 'init_options'));
    }

    /**
     * 刷新内存缓存（外部修改 option 后调用）
     */
    public static function flush_cache() {
        self::$cache = null;
        if (function_exists('wp_cache_delete')) {
            // Another request may have changed settings while this worker was
            // writing. Reset WordPress's request/persistent option caches too;
            // clearing only the class property still returns the stale option.
            wp_cache_delete(self::OPTION_NAME, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    /**
     * Read publication-sensitive switches from storage, bypassing this
     * request's cached settings. Called inside the final publication lock.
     */
    public static function fresh_runtime() {
        self::flush_cache();
        $instance = new self();
        $options = $instance->get_all();
        $pt = isset($options['target_post_type']) ? $options['target_post_type'] : '';
        return array(
            'worker_enabled'   => !empty($options['worker_enabled']),
            'target_post_type' => in_array($pt, array('post', 'news'), true) ? $pt : 'post',
        );
    }

    /**
     * 初始化选项
     */
    public function init_options() {
        $options = get_option(self::OPTION_NAME, array());
        if (!is_array($options)) {
            $options = array();
        }
        $missing_keys = array_diff_key($this->defaults, $options);
        if (!empty($missing_keys)) {
            $merged = wp_parse_args($options, $this->defaults);
            update_option(self::OPTION_NAME, $merged);
        }
    }

    /**
     * 获取所有设置（带内存缓存，避免重复 get_option）
     */
    public function get_all() {
        if (self::$cache === null) {
            $options = get_option(self::OPTION_NAME, array());
            self::$cache = wp_parse_args($options, $this->defaults);
        }
        return self::$cache;
    }

    /**
     * 获取单个设置值
     */
    public function get($key, $default = null) {
        $options = $this->get_all();
        return isset($options[$key]) ? $options[$key] : $default;
    }

    /**
     * 更新单个设置值
     */
    public function set($key, $value) {
        $options = $this->get_all();
        $options[$key] = $value;
        $result = update_option(self::OPTION_NAME, $options);
        self::flush_cache();
        return $result;
    }

    /**
     * 批量更新设置
     */
    public function set_all($values) {
        $options = wp_parse_args($values, $this->get_all());
        $result = update_option(self::OPTION_NAME, $options);
        self::flush_cache();
        return $result;
    }

    // ==================== 便捷方法 ====================

    /**
     * 获取 API Key（向后兼容：优先读 deepseek_api_key，fallback api_key）
     */
    public function get_api_key() {
        $ds_key = $this->get('deepseek_api_key', '');
        if (!empty($ds_key)) return $ds_key;
        return $this->get('api_key', '');
    }

    /**
     * 获取指定提供商的 API Key
     */
    public function get_api_key_for_provider($provider) {
        if ($provider === 'deepseek') return $this->get_api_key();
        return $this->get($provider . '_api_key', '');
    }

    /**
     * 获取指定提供商的 API Key 列表（支持多 Key，逗号分隔）
     *
     * @param string $provider
     * @return array Key 数组，至少包含一个元素
     */
    public function get_api_keys_for_provider($provider) {
        $raw = $this->get_api_key_for_provider($provider);
        if (empty($raw)) return array('');
        // 支持逗号分隔的多 Key
        $keys = array_map('trim', explode(',', $raw));
        $keys = array_filter($keys);
        return !empty($keys) ? array_values($keys) : array('');
    }

    /**
     * 获取默认 AI 提供商
     */
    public function get_default_provider() {
        return $this->get('default_provider', 'deepseek');
    }

    /**
     * 获取默认语言
     */
    public function get_default_language() {
        return $this->get('default_language', 'zh');
    }

    /**
     * 获取默认发布状态
     */
    public function get_default_status() {
        return $this->get('default_status', 'draft') === 'publish' ? 'publish' : 'draft';
    }

    /**
     * 获取 Cron 间隔
     */
    public function get_cron_interval() {
        return $this->get('cron_interval', 'daily');
    }

    /**
     * 获取文章字数范围
     */
    public function get_article_word_range() {
        return array(
            'min' => (int) $this->get('article_min_words', 800),
            'max' => (int) $this->get('article_max_words', 1500),
        );
    }

    /**
     * 获取自定义 Prompt 模板
     */
    public function get_custom_prompt_template() {
        return $this->get('custom_prompt_template', '');
    }

    public function get_system_prompt_template($language = 'zh') {
        $language = $language === 'en' ? 'en' : 'zh';
        $saved = (string) $this->get('system_prompt_' . $language, '');
        if (trim($saved) !== '') return $saved;
        return class_exists('LISUN_AI_Writer_Prompt_Builder') ? LISUN_AI_Writer_Prompt_Builder::built_in_system_prompt($language) : '';
    }

    /**
     * 是否开启日志
     */
    public function is_logging_enabled() {
        return (bool) $this->get('enable_logging', true);
    }

    /**
     * 获取指定 Provider 的每百万 token 成本（人民币）
     */
    public function get_pricing($provider) {
        return (float) $this->get('pricing_' . $provider, 0);
    }

    /**
     * 计算 token 成本
     *
     * @param int    $tokens    消耗的 token 数
     * @param string $provider  提供商标识符
     * @return float 成本（人民币）
     */
    public function calculate_cost($tokens, $provider = 'deepseek') {
        $per_million = $this->get_pricing($provider);
        if ($per_million <= 0) return 0;
        return ($tokens / 1000000) * $per_million;
    }

    /**
     * 获取外部 Cron Token
     */
    public function get_external_cron_token() {
        return $this->get('external_cron_token', '');
    }

    /**
     * 获取产品数据源模式：cpt 或 category
     *
     * @return string 'cpt' 或 'category'
     */
    public function get_product_source_mode() {
        $mode = $this->get('product_source_mode', 'cpt');
        return in_array($mode, array('cpt', 'category'), true) ? $mode : 'cpt';
    }

    /**
     * 获取产品数据源的分类 ID（category 模式专用）
     *
     * @return int
     */
    public function get_product_source_category_id() {
        return (int) $this->get('product_source_category_id', 0);
    }

    /**
     * 获取型号来源：meta（postmeta product-no）或 tag（post_tag）
     *
     * @return string 'meta' 或 'tag'
     */
    public function get_product_model_source() {
        $mode = $this->get('product_model_source', 'meta');
        return in_array($mode, array('meta', 'tag'), true) ? $mode : 'meta';
    }

    /**
     * 获取内链模式：local（本站链接）或 external（外站链接）
     *
     * @return string 'local' 或 'external'
     */
    public function get_internal_link_mode() {
        $mode = $this->get('internal_link_mode', 'local');
        return in_array($mode, array('local', 'external'), true) ? $mode : 'local';
    }

    // ==================== 静态辅助方法（v2.7.0） ====================

    /**
     * 获取当前生效的目标文章类型
     *
     * @return string 'post' 或 'news'
     */
    public static function get_active_post_type() {
        $settings = get_option(self::OPTION_NAME, array());
        $pt = isset($settings['target_post_type']) ? $settings['target_post_type'] : '';
        return in_array($pt, array('post', 'news'), true) ? $pt : 'post';
    }

    /**
     * 获取产品数据源的 post_type
     *
     * @return string 'products' 或 'post'
     */
    public static function get_product_source_type_static() {
        static $cache = null;
        if ($cache !== null) return $cache;
        $settings = get_option(self::OPTION_NAME, array());
        $mode = isset($settings['product_source_mode']) ? $settings['product_source_mode'] : 'cpt';
        $cache = ($mode === 'category') ? 'post' : 'products';
        return $cache;
    }

    /**
     * 获取产品数据源分类 ID
     *
     * @return int
     */
    public static function get_product_source_category_id_static() {
        static $cache = null;
        if ($cache !== null) return $cache;
        $settings = get_option(self::OPTION_NAME, array());
        $cache = isset($settings['product_source_category_id']) ? (int) $settings['product_source_category_id'] : 0;
        return $cache;
    }

    /**
     * 是否为 category 产品源模式
     *
     * @return bool
     */
    public static function is_category_product_source_static() {
        return self::get_product_source_type_static() === 'post';
    }

    /**
     * 获取型号来源模式
     *
     * @return string 'meta' 或 'tag'
     */
    public static function get_model_source_static() {
        static $cache = null;
        if ($cache !== null) return $cache;
        $settings = get_option(self::OPTION_NAME, array());
        $cache = isset($settings['product_model_source']) && $settings['product_model_source'] === 'tag' ? 'tag' : 'meta';
        return $cache;
    }

    /**
     * 获取 Cron 间隔对应的秒数和显示名称
     */
    public static function get_cron_intervals() {
        return array(
            'every10minutes' => array(
                'label'  => __('每10分钟', 'lisun-ai-writer'),
                'seconds' => 10 * MINUTE_IN_SECONDS,
            ),
            'every30minutes' => array(
                'label'  => __('每30分钟', 'lisun-ai-writer'),
                'seconds' => 30 * MINUTE_IN_SECONDS,
            ),
            'hourly'     => array(
                'label'  => __('每小时', 'lisun-ai-writer'),
                'seconds' => HOUR_IN_SECONDS,
            ),
            'twicedaily' => array(
                'label'  => __('每12小时', 'lisun-ai-writer'),
                'seconds' => 12 * HOUR_IN_SECONDS,
            ),
            'daily'      => array(
                'label'  => __('每天', 'lisun-ai-writer'),
                'seconds' => DAY_IN_SECONDS,
            ),
            'every3days' => array(
                'label'  => __('每3天', 'lisun-ai-writer'),
                'seconds' => 3 * DAY_IN_SECONDS,
            ),
            'weekly'     => array(
                'label'  => __('每周', 'lisun-ai-writer'),
                'seconds' => WEEK_IN_SECONDS,
            ),
        );
    }

    /**
     * 保存设置（从 POST 数据）
     */
    public function save_from_post($data, $section = null) {
        $sanitized = array();

        // DeepSeek API Key（支持逗号分隔多 Key）
        if (isset($data['deepseek_api_key']) && trim((string) $data['deepseek_api_key']) !== '') {
            $sanitized['deepseek_api_key'] = sanitize_text_field($data['deepseek_api_key']);
        } else {
            $sanitized['deepseek_api_key'] = $this->get('deepseek_api_key', '');
        }

        // OpenAI API Key
        if (isset($data['openai_api_key']) && trim((string) $data['openai_api_key']) !== '') {
            $sanitized['openai_api_key'] = sanitize_text_field($data['openai_api_key']);
        } else {
            $sanitized['openai_api_key'] = $this->get('openai_api_key', '');
        }

        // Claude API Key
        if (isset($data['claude_api_key']) && trim((string) $data['claude_api_key']) !== '') {
            $sanitized['claude_api_key'] = sanitize_text_field($data['claude_api_key']);
        } else {
            $sanitized['claude_api_key'] = $this->get('claude_api_key', '');
        }

        // Gemini API Key
        if (isset($data['gemini_api_key']) && trim((string) $data['gemini_api_key']) !== '') {
            $sanitized['gemini_api_key'] = sanitize_text_field($data['gemini_api_key']);
        } else {
            $sanitized['gemini_api_key'] = $this->get('gemini_api_key', '');
        }

        // OpenRouter API Key
        if (isset($data['openrouter_api_key']) && trim((string) $data['openrouter_api_key']) !== '') {
            $sanitized['openrouter_api_key'] = sanitize_text_field($data['openrouter_api_key']);
        } else {
            $sanitized['openrouter_api_key'] = $this->get('openrouter_api_key', '');
        }

        // 向后兼容 api_key
        $sanitized['api_key'] = $this->get('api_key', '');

        // 默认 AI 提供商
        if (isset($data['default_provider'])) {
            $valid_providers = array_keys(LISUN_AI_Writer_AI_Provider::get_available_providers());
            if (in_array($data['default_provider'], $valid_providers, true)) {
                $sanitized['default_provider'] = $data['default_provider'];
            }
        }

        // 文章类型
        if (isset($data['target_post_type']) && in_array($data['target_post_type'], array('post', 'news'), true)) {
            $sanitized['target_post_type'] = $data['target_post_type'];
        }

        // 默认语言
        if (isset($data['default_language']) && in_array($data['default_language'], array('zh', 'en'), true)) {
            $sanitized['default_language'] = $data['default_language'];
        }

        // 默认状态
        if (isset($data['default_status']) && in_array($data['default_status'], array('draft', 'publish'), true)) {
            $sanitized['default_status'] = $data['default_status'] === 'publish' ? 'publish' : 'draft';
        }

        // Cron 间隔
        $valid_intervals = array_keys(self::get_cron_intervals());
        if (isset($data['cron_interval']) && in_array($data['cron_interval'], $valid_intervals, true)) {
            $sanitized['cron_interval'] = $data['cron_interval'];
        }

        // 字数范围
        if (isset($data['article_min_words'])) {
            $sanitized['article_min_words'] = max(100, (int) $data['article_min_words']);
        }
        if (isset($data['article_max_words'])) {
            $sanitized['article_max_words'] = max(200, (int) $data['article_max_words']);
        }

        // 自定义 Prompt 模板
        if (isset($data['custom_prompt_template'])) {
            $sanitized['custom_prompt_template'] = sanitize_textarea_field($data['custom_prompt_template']);
        }
        foreach (array('system_prompt_zh', 'system_prompt_en') as $system_key) {
            if (!isset($data[$system_key])) continue;
            $prompt = wp_check_invalid_utf8((string) $data[$system_key]);
            $prompt = str_replace(array("\r\n", "\r"), "\n", $prompt);
            $sanitized[$system_key] = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $prompt));
        }

        // 日志开关
        $sanitized['enable_logging'] = !empty($data['enable_logging']);

        // SEO 元数据
        $sanitized['seo_metadata_enabled'] = !empty($data['seo_metadata_enabled']);

        // AI 参数
        if (isset($data['default_temperature'])) {
            $sanitized['default_temperature'] = max(0, min(2, (float) $data['default_temperature']));
        }
        if (isset($data['default_top_p'])) {
            $sanitized['default_top_p'] = max(0, min(1, (float) $data['default_top_p']));
        }

        // Global media credentials/switches. Image pools are configured per group.
        if (isset($data['youtube_api_key']) && trim((string) $data['youtube_api_key']) !== '') {
            $sanitized['youtube_api_key'] = sanitize_text_field(trim((string) $data['youtube_api_key']));
        } else {
            $sanitized['youtube_api_key'] = $this->get('youtube_api_key', '');
        }
        $sanitized['youtube_rotation_enabled'] = !empty($data['youtube_rotation_enabled']);
        $sanitized['youtube_video_fallback'] = !empty($data['youtube_video_fallback']);

        // External Cron Token: store only a one-way hash, never render it back.
        $sanitized['external_cron_token'] = '';
        if (!empty($data['external_cron_token_clear'])) {
            $sanitized['external_cron_token_hash'] = '';
        } elseif (isset($data['external_cron_token']) && trim((string) $data['external_cron_token']) !== '') {
            $raw = trim(sanitize_text_field(wp_unslash($data['external_cron_token'])));
            $sanitized['external_cron_token_hash'] = hash('sha256', $raw);
        }

        // Worker kill switch.
        $sanitized['worker_enabled'] = !empty($data['worker_enabled']);

        // Budgets and job-count limits. 0 = not configured.
        foreach (array('daily_budget_cny', 'monthly_budget_cny') as $field) {
            if (isset($data[$field])) {
                $sanitized[$field] = max(0, (float) $data[$field]);
            }
        }
        foreach (array('daily_job_limit', 'monthly_job_limit') as $field) {
            if (isset($data[$field])) {
                $sanitized[$field] = max(0, (int) $data[$field]);
            }
        }
        if (isset($data['article_category_id'])) {
            $sanitized['article_category_id'] = max(0, (int) $data['article_category_id']);
        }
        if (isset($data['reference_notes'])) {
            $sanitized['reference_notes'] = sanitize_textarea_field(wp_unslash($data['reference_notes']));
        }
        if (isset($data['pricing_rules'])) {
            $rules = is_array($data['pricing_rules']) ? $data['pricing_rules'] : json_decode((string) wp_unslash($data['pricing_rules']), true);
            $sanitized['pricing_rules'] = is_array($rules) ? $rules : array();
        }

        // 自动重启循环（产品全部生成完后是否重新开始）
        $sanitized['auto_restart_after_complete'] = !empty($data['auto_restart_after_complete']);

        // 产品数据源模式（v2.5.0）
        if (isset($data['product_source_mode']) && in_array($data['product_source_mode'], array('cpt', 'category'), true)) {
            $sanitized['product_source_mode'] = $data['product_source_mode'];
        }
        // 产品数据源分类 ID（category 模式）
        if (isset($data['product_source_category_id'])) {
            $sanitized['product_source_category_id'] = (int) $data['product_source_category_id'];
        }

        // 型号来源（v2.5.0）
        if (isset($data['product_model_source']) && in_array($data['product_model_source'], array('meta', 'tag'), true)) {
            $sanitized['product_model_source'] = $data['product_model_source'];
        }

        // 内链模式（v2.5.0）
        if (isset($data['internal_link_mode']) && in_array($data['internal_link_mode'], array('local', 'external'), true)) {
            $sanitized['internal_link_mode'] = $data['internal_link_mode'];
        }

        // 成本定价
        foreach (array('deepseek', 'openai', 'claude', 'gemini', 'openrouter') as $provider) {
            if (isset($data['pricing_' . $provider])) {
                $sanitized['pricing_' . $provider] = max(0, (float) $data['pricing_' . $provider]);
            }
        }

        // Only checkboxes in the submitted section can be implicitly unchecked.
        // Legacy callers that submit the complete form retain their old behavior.
        if ($section !== null) {
            $fields = array(
                'writing' => array('default_language', 'target_post_type', 'default_status', 'article_category_id',
                    'article_min_words', 'article_max_words', 'seo_metadata_enabled'),
                'ai' => array('default_provider', 'deepseek_api_key', 'openai_api_key', 'claude_api_key',
                    'gemini_api_key', 'openrouter_api_key', 'default_temperature', 'default_top_p'),
                'products' => array('product_source_mode', 'product_source_category_id', 'product_model_source', 'internal_link_mode'),
                'media' => array('youtube_api_key', 'youtube_rotation_enabled', 'youtube_video_fallback'),
            'prompt' => array('custom_prompt_template', 'reference_notes', 'system_prompt_zh', 'system_prompt_en'),
                'budget' => array('daily_budget_cny', 'monthly_budget_cny', 'daily_job_limit', 'monthly_job_limit',
                    'auto_restart_after_complete', 'pricing_deepseek', 'pricing_openai', 'pricing_claude', 'pricing_gemini', 'pricing_openrouter'),
                'advanced' => array('external_cron_token', 'external_cron_token_hash', 'worker_enabled', 'enable_logging'),
            );
            if (!isset($fields[$section])) {
                return false;
            }
            $sanitized = array_intersect_key($sanitized, array_flip($fields[$section]));
        }
        $result = $this->set_all($sanitized);

        // Settings 变更后重置 Logger 缓存（enable_logging 可能已变化）
        if (class_exists('LISUN_AI_Writer_Logger')) {
            LISUN_AI_Writer_Logger::reset_logging_cache();
        }

        return $result;
    }
}
