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

        return $this->generate($messages, $options);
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
        $text = preg_replace('/^```(?:html|HTML)?\s*\n?/', '', $text);
        $text = preg_replace('/\n?```\s*$/', '', $text);
        $text = trim($text);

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
    protected function get_api_keys() {
        $provider = static::get_provider_key();
        $settings = new LISUN_AI_Writer_Settings();
        return $settings->get_api_keys_for_provider($provider);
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
        $auth_fail_codes = array(401, 403); // 认证失败，需要切换 Key 而非重试

        // 准备 Key 队列：未显式传入时，自动从 Settings 获取当前 Provider 的多 Key
        $key_queue = $alt_keys ?: $this->get_api_keys();
        // 剔除第一个 Key（它已经在当前请求的 auth header 中），剩余作为备用
        if (count($key_queue) > 1) {
            $key_queue = array_slice($key_queue, 1);
        } else {
            $key_queue = array();
        }
        $current_key_index = 0;

        // 从 args headers 中提取当前 Authorization header 用于轮换
        $auth_header = '';
        if (!empty($args['headers']['Authorization'])) {
            $auth_header = $args['headers']['Authorization'];
        } elseif (!empty($args['headers']['x-api-key'])) {
            $auth_header = $args['headers']['x-api-key'];
        }

        $retry = 0;
        while ($retry <= $max_retries) {
            $response = wp_remote_post($endpoint, $args);

            if (is_wp_error($response)) {
                if ($retry < $max_retries) {
                    $retry++;
                    LISUN_AI_Writer_Logger::warning(
                        "HTTP 请求重试 (retry={$retry}): {$response->get_error_message()}"
                    );
                    sleep(pow(2, $retry + 1));
                    continue;
                }
                return $response;
            }

            $code = wp_remote_retrieve_response_code($response);

            if ($code >= 200 && $code < 300) {
                return $response;
            }

            // 认证失败 → 尝试切换到下一个 API Key（不消耗重试次数）
            if (in_array($code, $auth_fail_codes, true) && !empty($key_queue) && $current_key_index < count($key_queue)) {
                $next_key = $key_queue[$current_key_index];
                $current_key_index++;

                LISUN_AI_Writer_Logger::warning(
                    "HTTP {$code} 认证失败，切换到备用 Key (index={$current_key_index})"
                );

                // 更新 args 中的 Key
                if (!empty($args['headers']['Authorization'])) {
                    $args['headers']['Authorization'] = 'Bearer ' . $next_key;
                }
                if (!empty($args['headers']['x-api-key'])) {
                    $args['headers']['x-api-key'] = $next_key;
                }

                sleep(1);
                continue; // 不递增 retry，Key 切换不算重试
            }

            if (in_array($code, $retryable, true) && $retry < $max_retries) {
                $retry++;
                LISUN_AI_Writer_Logger::warning(
                    "HTTP {$code} 重试 (retry={$retry})"
                );
                sleep(pow(2, $retry + 1));
                continue;
            }

            // 不可重试的错误
            $body = wp_remote_retrieve_body($response);
            $error_data = json_decode($body, true);
            $error_msg = $error_data['error']['message'] ?? "HTTP {$code}";

            return new WP_Error('api_error',
                sprintf(__('API 错误 [%d]: %s', 'lisun-ai-writer'), $code, $error_msg));
        }

        // 不应到达这里，但作为兜底
        return new WP_Error('api_error', __('API 请求失败：已达最大重试次数。', 'lisun-ai-writer'));
    }
}
