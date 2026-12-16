<?php
/**
 * AI 提供商抽象基类
 *
 * 定义统一接口，各提供商实现具体的 API 调用逻辑。
 * v2.2.0: 新增多 Key 轮换容错、新增 Provider 注册。
 */

if (!defined('ABSPATH')) {
    exit;
}

abstract class LISUN_AI_Writer_AI_Provider {

    /**
     * Raw configured credential string (may contain comma-separated keys).
     * Subclasses used to redeclare this privately, which made consistent key
     * rotation impossible.
     */
    protected $api_key = '';

    protected $last_request_attempts = 0;
    protected $last_request_http = 0;

    /**
     * 发送聊天请求（子类实现）
     *
     * @param array $messages 消息数组 [['role'=>'system','content'=>'...'], ['role'=>'user','content'=>'...']]
     * @param array $options  可选参数：model, temperature, top_p, max_tokens
     * @return array ['content' => string, 'usage' => ['prompt_tokens'=>int, 'completion_tokens'=>int, 'total_tokens'=>int, 'model'=>string]]
     * @throws WP_Error
     */
    abstract public function generate(array $messages, array $options = array());

    /**
     * 测试 API 连接是否正常
     *
     * @return bool
     */
    abstract public function test_connection();

    /**
     * 返回提供商标识符（用于存储和识别）
     *
     * @return string 如 'deepseek', 'openai', 'gemini', 'claude'
     */
    abstract public static function get_provider_key();

    /**
     * 返回提供商显示名称
     *
     * @return string 如 'DeepSeek', 'OpenAI'
     */
    abstract public static function get_display_name();

    /**
     * 返回支持的模型列表
     *
     * @return array ['model_key' => 'Display Name']
     */
    abstract public function get_models();

    /**
     * 工厂方法：根据提供商名称创建实例
     *
     * @param string $provider 提供商标识符
     * @param array  $settings 设置数据（含 API key 等）
     * @return self|null
     */
    public static function factory($provider, $settings = array()) {
        switch ($provider) {
            case 'deepseek':
                if (!class_exists('LISUN_AI_Writer_Deepseek_API')) {
                    require_once LISUN_AI_WRITER_DIR . 'includes/class-deepseek-api.php';
                }
                return new LISUN_AI_Writer_Deepseek_API($settings);

            case 'openai':
                if (!class_exists('LISUN_AI_Writer_OpenAI_API')) {
                    require_once LISUN_AI_WRITER_DIR . 'includes/class-openai-api.php';
                }
                return new LISUN_AI_Writer_OpenAI_API($settings);

            case 'claude':
                if (!class_exists('LISUN_AI_Writer_Claude_API')) {
                    require_once LISUN_AI_WRITER_DIR . 'includes/class-claude-api.php';
                }
                return new LISUN_AI_Writer_Claude_API($settings);

            case 'gemini':
                if (!class_exists('LISUN_AI_Writer_Gemini_API')) {
                    require_once LISUN_AI_WRITER_DIR . 'includes/class-gemini-api.php';
                }
                return new LISUN_AI_Writer_Gemini_API($settings);

            case 'openrouter':
                if (!class_exists('LISUN_AI_Writer_OpenRouter_API')) {
                    require_once LISUN_AI_WRITER_DIR . 'includes/class-openrouter-api.php';
                }
                return new LISUN_AI_Writer_OpenRouter_API($settings);

            default:
                return null;
        }
    }

    /**
     * 获取所有可用提供商的列表
     *
     * @return array ['key' => 'Display Name']
     */
    public static function get_available_providers() {
        $providers = array();

        // DeepSeek 始终可用
        $providers['deepseek'] = 'DeepSeek';

        // OpenAI
        if (class_exists('LISUN_AI_Writer_OpenAI_API') || file_exists(LISUN_AI_WRITER_DIR . 'includes/class-openai-api.php')) {
            $providers['openai'] = 'OpenAI';
        }

        // Anthropic Claude
        if (class_exists('LISUN_AI_Writer_Claude_API') || file_exists(LISUN_AI_WRITER_DIR . 'includes/class-claude-api.php')) {
            $providers['claude'] = 'Anthropic Claude';
        }

        // Google Gemini
        if (class_exists('LISUN_AI_Writer_Gemini_API') || file_exists(LISUN_AI_WRITER_DIR . 'includes/class-gemini-api.php')) {
            $providers['gemini'] = 'Google Gemini';
        }

        // OpenRouter
        if (class_exists('LISUN_AI_Writer_OpenRouter_API') || file_exists(LISUN_AI_WRITER_DIR . 'includes/class-openrouter-api.php')) {
            $providers['openrouter'] = 'OpenRouter';
        }

        return $providers;
    }

    /**
     * 便捷方法：构建 messages 数组并调用 generate()
     *
     * 保持与现有代码兼容的签名
     *
     * @param string $system_prompt
     * @param string $user_prompt
     * @param array  $options
     * @return array|WP_Error ['title', 'content', 'usage']
     */
    public function generate_article($system_prompt, $user_prompt, $options = array()) {
        $messages = array(
            array('role' => 'system', 'content' => $system_prompt),
            array('role' => 'user',   'content' => $user_prompt),
        );

        $context = isset($options['_context']) && is_array($options['_context']) ? $options['_context'] : array();
        $this->last_request_attempts = 0;
        $this->last_request_http = 0;

        // Only spending is checked here. Job-count limits are an admission
        // gate: a job that already consumed the last daily slot must finish.
        $guard = LISUN_AI_Writer_Budget_Guard::check_budget();
        if (is_wp_error($guard)) {
            LISUN_AI_Writer_Logger::warning('API 调用被预算/任务上限拦截: ' . $guard->get_error_message(), $context);
            return $guard;
        }

        $started = microtime(true);
        $result = $this->generate($messages, $options);
        $latency_ms = (int) round((microtime(true) - $started) * 1000);
        $model_requested = isset($options['model']) ? (string) $options['model'] : '';
        if ($model_requested === '') {
            $class = get_class($this);
            if (defined($class . '::DEFAULT_MODEL')) {
                $model_requested = (string) constant($class . '::DEFAULT_MODEL');
            }
        }

        if (is_wp_error($result)) {
            if ($result->get_error_code() !== 'no_api_key') {
                $error_data = $result->get_error_data();
                if (!is_array($error_data)) {
                    $error_data = array();
                }
                LISUN_AI_Writer_Api_Ledger::record(array(
                    'job_id'            => $context['job_id'] ?? null,
                    'post_id'           => $context['post_id'] ?? null,
                    'product_id'        => $context['product_id'] ?? null,
                    'operation'         => $context['operation'] ?? 'article',
                    'provider'          => static::get_provider_key(),
                    'model_requested'   => $model_requested,
                    'model_returned'    => $error_data['model'] ?? $model_requested,
                    'attempt_count'     => !empty($error_data['attempts']) ? $error_data['attempts'] : max(1, $this->last_request_attempts),
                    'http_code'         => $error_data['http_status'] ?? ($this->last_request_http ?: null),
                    'status'            => 'failed',
                    'finish_reason'     => $error_data['finish_reason'] ?? null,
                    'usage'             => isset($error_data['usage']) && is_array($error_data['usage']) ? $error_data['usage'] : array(),
                    'latency_ms'        => $latency_ms,
                    'error_code'        => $result->get_error_code(),
                    'error_message'     => $result->get_error_message(),
                ));
            }
            return $result;
        }

        $usage = isset($result['usage']) && is_array($result['usage']) ? $result['usage'] : array();
        LISUN_AI_Writer_Api_Ledger::record(array(
            'job_id'            => $context['job_id'] ?? null,
            'post_id'           => $context['post_id'] ?? null,
            'product_id'        => $context['product_id'] ?? null,
            'operation'         => $context['operation'] ?? 'article',
            'provider'          => static::get_provider_key(),
            'model_requested'   => $model_requested,
            'model_returned'    => $usage['model'] ?? $model_requested,
            'attempt_count'     => max(1, $this->last_request_attempts),
            'http_code'         => $this->last_request_http ?: 200,
            'status'            => 'succeeded',
            'finish_reason'     => $result['finish_reason'] ?? null,
            'usage'             => $usage,
            'latency_ms'        => $latency_ms,
        ));

        return $result;
    }

    // ==================== 共享工具方法（子类复用） ====================

    /**
     * 清理 AI 响应内容：去除 markdown 代码块标记，必要时转换为 HTML
     *
     * @param string $text
     * @return string
     */
    protected function clean_response($text) {
        // 1. 去掉首尾的 markdown 代码块标记
        $text = preg_replace('/^```[a-zA-Z0-9_-]*\s*\n?/', '', trim((string) $text));
        $text = preg_replace('/\n?```\s*$/', '', $text);
        $text = trim($text);

        // A top-level JSON envelope must be preserved byte-for-byte for the
        // content validator; markdown conversion would corrupt its HTML field.
        if ($this->looks_like_json_object($text)) {
            return $text;
        }

        // 2. 如果内容包含明显的 markdown 语法（表格、标题），转换为 HTML
        if ($this->needs_markdown_conversion($text)) {
            // 尝试使用 Parsedown 库
            if (class_exists('Parsedown')) {
                $Parsedown = new Parsedown();
                $text = $Parsedown->text($text);
                // 清理 Parsedown 添加的 <pre><code> 包裹
                $text = preg_replace('/<pre><code class="language-html">/', '', $text);
                $text = preg_replace('/<\/code><\/pre>/', '', $text);
            } else {
                $text = $this->convert_markdown_to_html($text);
            }
        }

        return $text;
    }

    protected function looks_like_json_object($text) {
        $trimmed = ltrim((string) $text);
        return isset($trimmed[0]) && $trimmed[0] === '{';
    }

    /**
     * 检测内容是否需要 markdown → HTML 转换
     *
     * @param string $text
     * @return bool
     */
    protected function needs_markdown_conversion($text) {
        // 检测 markdown 表格
        if (preg_match('/^\s*\|.+\|\s*$/m', $text)) return true;
        // 检测 markdown 标题（但排除已包含 HTML 标题的情况）
        if (preg_match('/^#{1,4}\s+\S/m', $text) && !preg_match('/<h[1-4]/i', $text)) return true;
        return false;
    }

    /**
     * 将 markdown 关键元素转换为 HTML（fallback，当 Parsedown 不可用时）
     * 处理：表格、标题、加粗、斜体、水平线
     *
     * @param string $text
     * @return string
     */
    protected function convert_markdown_to_html($text) {
        // ---- 表格转换（必须在其他转换之前） ----
        $text = preg_replace_callback(
            '/((?:^\|.+\|\s*$\n?)+)/m',
            function ($m) {
                $lines = explode("\n", trim($m[1]));
                if (count($lines) < 2) return $m[1];

                $html = '<table><thead>';
                $row_idx = 0;

                foreach ($lines as $line) {
                    $line = trim($line);
                    if (preg_match('/^\|[\s\-:]+\|[\s\-:|]+$/', $line)) {
                        $html .= '</thead><tbody>';
                        continue;
                    }
                    $cells = array_map('trim', explode('|', trim($line, '|')));
                    $tag = ($row_idx === 0 && strpos($html, '<tbody>') === false) ? 'th' : 'td';
                    $html .= '<tr>';
                    foreach ($cells as $cell) {
                        $cell = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $cell);
                        $cell = preg_replace('/\*(.+?)\*/', '<em>$1</em>', $cell);
                        $html .= '<' . $tag . '>' . trim($cell) . '</' . $tag . '>';
                    }
                    $html .= '</tr>';
                    $row_idx++;
                }

                if (strpos($html, '<tbody>') === false) {
                    $html .= '<tbody></tbody>';
                }
                $html .= '</tbody></table>';
                return $html;
            },
            $text
        );

        // ---- 标题转换 ----
        if (!preg_match('/<h[1-4]/i', $text)) {
            $text = preg_replace('/^# (.+)$/m', '<h1>$1</h1>', $text);
            $text = preg_replace('/^## (.+)$/m', '<h2>$1</h2>', $text);
            $text = preg_replace('/^### (.+)$/m', '<h3>$1</h3>', $text);
            $text = preg_replace('/^#### (.+)$/m', '<h4>$1</h4>', $text);
        }

        // ---- 加粗/斜体 ----
        $text = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text);
        $text = preg_replace('/(?<!\*)\*([^*\n]+?)\*(?!\*)/', '<em>$1</em>', $text);

        // ---- 水平线 ----
        $text = preg_replace('/^---+\s*$/m', '<hr>', $text);

        return $text;
    }

    /**
     * 从 AI 生成的内容中提取标题
     *
     * 优先级：HTML H1 → Markdown H1 → HTML H2 → Markdown H2 → 首行文本(fallback)
     *
     * @param string $content
     * @return string
     */
    protected function extract_title($content) {
        if ($this->looks_like_json_object($content)) {
            return '';
        }
        // 1. HTML H1
        if (preg_match('/<h1[^>]*>(.*?)<\/h1>/i', $content, $m)) {
            return wp_strip_all_tags($m[1]);
        }
        // 2. Markdown H1
        if (preg_match('/^# (.+)$/m', $content, $m)) {
            return wp_strip_all_tags(trim($m[1]));
        }
        // 3. HTML H2
        if (preg_match('/<h2[^>]*>(.*?)<\/h2>/i', $content, $m)) {
            return wp_strip_all_tags($m[1]);
        }
        // 4. Markdown H2
        if (preg_match('/^## (.+)$/m', $content, $m)) {
            return wp_strip_all_tags(trim($m[1]));
        }
        // 5. Fallback: 取第一行非空非表格文本
        $lines = explode("\n", trim(strip_tags($content)));
        $first = '';
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line) || preg_match('/^\|[\-\s|:]+$/', $line) || preg_match('/^[-*_]{3,}$/', $line)) {
                continue;
            }
            $first = $line;
            break;
        }
        $first = preg_replace('/\*\*(.+?)\*\*/', '$1', $first);
        $first = preg_replace('/\*(.+?)\*/', '$1', $first);
        $first = preg_replace('/`(.+?)`/', '$1', $first);
        if (!empty($first) && mb_strlen($first) <= 250) {
            return trim($first);
        }
        return '';
    }

    /**
     * 从内容中移除已提取的标题行
     *
     * @param string $content
     * @param string $title
     * @return string
     */
    protected function remove_title_from_content($content, $title) {
        if (empty($title)) return $content;
        // 1. 移除 HTML <h1>/<h2> 标签
        $content = preg_replace('/<h[12][^>]*>' . preg_quote($title, '/') . '<\/h[12]>\s*/i', '', $content, 1);
        // 2. 移除行首纯文本标题
        $content = preg_replace('/^' . preg_quote($title, '/') . '\s*\n*/im', '', $content, 1);
        // 3. 移除 Markdown H1 标题
        $content = preg_replace('/^# ' . preg_quote($title, '/') . '\s*$/im', '', $content, 1);
        // 4. 移除 Markdown H2 标题
        $content = preg_replace('/^## ' . preg_quote($title, '/') . '\s*$/im', '', $content, 1);
        return trim($content);
    }

    /**
     * 获取 API Key 列表（支持多 Key 轮换）
     *
     * 默认从 Settings 中读取当前 Provider 的多个 Key（逗号分隔）。
     * 子类可以覆盖此方法来定义特殊的获取/合并逻辑。
     * 返回数组时，make_http_request 会自动轮换。
     *
     * @return array Key 数组，至少包含一个元素
     */
    protected function parse_api_keys($raw) {
        $parts = preg_split('/[\s,]+/', trim((string) $raw));
        $keys = array();
        foreach ((array) $parts as $part) {
            $part = trim($part);
            if ($part !== '' && !in_array($part, $keys, true)) {
                $keys[] = $part;
            }
        }
        return $keys;
    }

    protected function get_key_candidates() {
        $raw = trim((string) $this->api_key);
        if ($raw === '') {
            $provider = static::get_provider_key();
            $settings = new LISUN_AI_Writer_Settings();
            $raw = (string) $settings->get($provider . '_api_key', '');
            if ($provider === 'deepseek' && $raw === '') {
                $raw = (string) $settings->get('api_key', '');
            }
        }
        return $this->parse_api_keys($raw);
    }

    protected function get_api_key() {
        $keys = $this->get_key_candidates();
        return $keys ? $keys[0] : '';
    }

    protected function apply_api_key($args, $key) {
        if (isset($args['headers']['Authorization'])) {
            $args['headers']['Authorization'] = 'Bearer ' . $key;
        }
        if (isset($args['headers']['x-api-key'])) {
            $args['headers']['x-api-key'] = $key;
        }
        if (isset($args['headers']['x-goog-api-key'])) {
            $args['headers']['x-goog-api-key'] = $key;
        }
        return $args;
    }

    protected function retry_after_seconds($response) {
        $value = wp_remote_retrieve_header($response, 'retry-after');
        if (is_array($value)) {
            $value = reset($value);
        }
        if (is_numeric($value)) {
            return max(0, (int) ceil((float) $value));
        }
        if (is_string($value) && $value !== '') {
            $ts = strtotime($value);
            if ($ts !== false) {
                return max(0, $ts - time());
            }
        }
        return null;
    }

    /**
     * 发送 HTTP POST 请求（带自动重试 + 多 Key 轮换容错）
     *
     * @param string $endpoint    API 端点 URL
     * @param array  $args        wp_remote_post 参数
     * @param int    $max_retries 最大重试次数
     * @param int    $timeout     请求超时秒数（用于日志）
     * @param array  $alt_keys    备用 API Key 列表（可选，用于多 Key 轮换）
     * @return array|WP_Error
     */
    protected function make_http_request($endpoint, $args, $max_retries = 2, $timeout = 120, $alt_keys = array()) {
        $retryable = array(429, 500, 502, 503, 504);
        $auth_fail_codes = array(401, 403);
        $this->last_request_attempts = 0;
        $this->last_request_http = 0;

        $keys = $this->get_key_candidates();
        if (!empty($alt_keys)) {
            $explicit = $this->parse_api_keys(is_array($alt_keys) ? implode(',', $alt_keys) : (string) $alt_keys);
            if ($explicit) {
                $keys = $explicit;
            }
        }
        if (empty($keys)) {
            return new WP_Error('no_api_key', __('API Key 未配置。', 'lisun-ai-writer'));
        }
        $key_index = 0;
        $args = $this->apply_api_key($args, $keys[0]);

        $retry = 0;
        while ($retry <= $max_retries) {
            $this->last_request_attempts++;
            $response = wp_remote_post($endpoint, $args);

            if (is_wp_error($response)) {
                if ($retry < $max_retries) {
                    $retry++;
                    LISUN_AI_Writer_Logger::warning(
                            "HTTP 请求重试 (retry={$retry}): {$response->get_error_message()}"
                        );
                    $delay = (int) apply_filters('lisun_ai_writer_retry_delay', min(10, (int) pow(2, $retry)), $retry, null);
                    if ($delay > 0) {
                        sleep($delay);
                    }
                    continue;
                }
                return new WP_Error(
                    $response->get_error_code(),
                    $response->get_error_message(),
                    array('retryable' => true, 'attempts' => $this->last_request_attempts)
                );
            }

            $code = wp_remote_retrieve_response_code($response);
            $this->last_request_http = (int) $code;

            if ($code >= 200 && $code < 300) {
                return $response;
            }

            $has_next_key = isset($keys[$key_index + 1]);
            // 认证失败或限流时，先尝试下一个 Key；Key 切换不消耗重试次数。
            if ((in_array($code, $auth_fail_codes, true) || $code === 429) && $has_next_key) {
                $key_index++;
                LISUN_AI_Writer_Logger::warning(
                    "HTTP {$code} 切换到备用 Key (index={$key_index})"
                );
                $args = $this->apply_api_key($args, $keys[$key_index]);
                continue;
            }

            if (in_array($code, $retryable, true) && $retry < $max_retries) {
                $retry_after = $this->retry_after_seconds($response);
                if ($code === 429 && $retry_after !== null && $retry_after > 30) {
                    return new WP_Error('rate_limited', __('API 限流，稍后重试。', 'lisun-ai-writer'), array(
                        'http_status'    => $code,
                        'retry_after'    => $retry_after,
                        'attempts'       => $this->last_request_attempts,
                        'retryable'      => true,
                    ));
                }
                $retry++;
                $delay = $retry_after !== null
                    ? min(30, $retry_after)
                    : min(10, (int) pow(2, $retry));
                $delay = (int) apply_filters('lisun_ai_writer_retry_delay', $delay, $retry, $code);
                LISUN_AI_Writer_Logger::warning(
                    "HTTP {$code} 重试 (retry={$retry})"
                );
                if ($delay > 0) {
                    sleep($delay);
                }
                continue;
            }

            // 不可重试的错误，或重试预算已耗尽。
            $body = wp_remote_retrieve_body($response);
            $error_data = json_decode($body, true);
            $error_msg = $error_data['error']['message'] ?? "HTTP {$code}";
            $error_code = $code === 429 ? 'rate_limited' : ($code === 401 || $code === 403 ? 'auth_failed' : 'api_error');
            $data = array(
                'http_status'    => $code,
                'attempts'       => $this->last_request_attempts,
                'retry_after'    => $this->retry_after_seconds($response),
                'retryable'      => in_array($code, $retryable, true),
            );
            return new WP_Error(
                $error_code,
                sprintf(__('API 错误 [%d]: %s', 'lisun-ai-writer'), $code, $error_msg),
                $data
            );
        }

        // 不应到达这里，但作为兜底
        return new WP_Error('api_error', __('API 请求失败：已达最大重试次数。', 'lisun-ai-writer'));
    }
}
