<?php
/**
 * OpenRouter API 调用封装
 *
 * OpenRouter 提供 OpenAI 兼容接口，通过单一 API Key 访问 300+ 模型。
 * 端点与 OpenAI 兼容，可复用大部分逻辑。
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_OpenRouter_API extends LISUN_AI_Writer_AI_Provider {

    const API_ENDPOINT  = 'https://openrouter.ai/api/v1/chat/completions';
    const DEFAULT_MODEL = 'deepseek/deepseek-chat';
    const MAX_RETRIES   = 2;
    const TIMEOUT       = 180;

    public function __construct($settings = array()) {
        $this->api_key = $settings['openrouter_api_key'] ?? '';
    }

    public static function get_provider_key() { return 'openrouter'; }
    public static function get_display_name() { return 'OpenRouter'; }

    /**
     * 返回精选模型列表（核心模型，实际支持 300+）
     */
    public function get_models() {
        return array(
            // DeepSeek
            'deepseek/deepseek-chat'       => 'DeepSeek Chat (V3)',
            'deepseek/deepseek-reasoner'   => 'DeepSeek Reasoner (R1)',
            // OpenAI
            'openai/gpt-4o'                => 'GPT-4o',
            'openai/gpt-4o-mini'           => 'GPT-4o Mini',
            'openai/o1'                    => 'OpenAI o1',
            // Anthropic
            'anthropic/claude-3.5-sonnet'  => 'Claude 3.5 Sonnet',
            'anthropic/claude-3-5-haiku'   => 'Claude 3.5 Haiku',
            // Google
            'google/gemini-2.5-flash'      => 'Gemini 2.5 Flash',
            'google/gemini-2.5-pro'        => 'Gemini 2.5 Pro',
            // Meta
            'meta-llama/llama-4-maverick'  => 'Llama 4 Maverick (Free)',
        );
    }

    /**
     * 实现抽象方法：发送聊天请求（OpenAI 兼容格式）
     */
    public function generate($messages, $options = array()) {
        $api_key = $this->get_api_key();
        if (empty($api_key)) {
            LISUN_AI_Writer_Logger::error('OpenRouter API Key 未配置');
            return new WP_Error('no_api_key', __('OpenRouter API Key 未配置。', 'lisun-ai-writer'));
        }

        $model       = $options['model'] ?? self::DEFAULT_MODEL;
        $temperature = isset($options['temperature']) ? (float) $options['temperature'] : 0.8;
        $max_tokens  = isset($options['max_tokens']) ? (int) $options['max_tokens'] : 4096;

        $body = array(
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => $temperature,
            'max_tokens'  => $max_tokens,
        );

        if (isset($options['top_p'])) {
            $body['top_p'] = (float) $options['top_p'];
        }

        LISUN_AI_Writer_Logger::debug(
            "OpenRouter API 请求: model={$model}, max_tokens={$max_tokens}, temperature={$temperature}"
        );

        $start = microtime(true);
        $response = $this->make_request($body, $api_key);
        $elapsed = round(microtime(true) - $start, 2);

        if (is_wp_error($response)) {
            LISUN_AI_Writer_Logger::error(
                "OpenRouter API 请求失败: {$response->get_error_message()} (耗时: {$elapsed}s)"
            );
            return $response;
        }

        LISUN_AI_Writer_Logger::debug("OpenRouter API 响应收到 (耗时: {$elapsed}s)");

        return $this->parse_response($response, $model);
    }

    /**
     * 发送 HTTP 请求
     */
    private function make_request($body, $api_key) {
        $args = array(
            'method'      => 'POST',
            'timeout'     => self::TIMEOUT,
            'redirection' => 5,
            'httpversion' => '1.1',
            'blocking'    => true,
            'headers'     => array(
                'Content-Type'         => 'application/json',
                'Authorization'        => 'Bearer ' . $api_key,
                'HTTP-Referer'         => home_url(),
                'X-Title'              => 'LISUN AI Writer',
            ),
            'body'        => wp_json_encode($body),
            'data_format' => 'body',
        );

        return $this->make_http_request(self::API_ENDPOINT, $args, self::MAX_RETRIES, self::TIMEOUT);
    }

    /**
     * 解析 OpenRouter API 响应（OpenAI 兼容格式）
     */
    private function parse_response($response, $model) {
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            LISUN_AI_Writer_Logger::error('OpenRouter 响应 JSON 解析失败: ' . json_last_error_msg());
            return new WP_Error('parse_error', __('无法解析 API 返回数据。', 'lisun-ai-writer'));
        }

        $choices = $data['choices'] ?? array();
        if (empty($choices)) {
            LISUN_AI_Writer_Logger::error('OpenRouter 返回空选项列表');
            return new WP_Error('empty_response', __('API 返回空内容。', 'lisun-ai-writer'));
        }

        $message = $choices[0]['message']['content'] ?? '';
        if (empty($message)) {
            LISUN_AI_Writer_Logger::error('OpenRouter 返回空消息');
            return new WP_Error('empty_response', __('API 返回空内容。', 'lisun-ai-writer'));
        }

        $finish_reason = $choices[0]['finish_reason'] ?? '';
        $usage = array(
            'prompt_tokens'     => $data['usage']['prompt_tokens'] ?? 0,
            'completion_tokens' => $data['usage']['completion_tokens'] ?? 0,
            'total_tokens'      => $data['usage']['total_tokens'] ?? 0,
            'model'             => $data['model'] ?? $model,
        );
        if ($finish_reason === 'length') {
            LISUN_AI_Writer_Logger::warning('OpenRouter 响应被截断 (finish_reason=length)');
            return new WP_Error('truncated_response', __('AI 输出被截断，草稿未保存。', 'lisun-ai-writer'), array(
                'finish_reason' => $finish_reason,
                'model'         => $usage['model'],
                'usage'         => $usage,
                'retryable'     => true,
            ));
        }

        // 使用基类方法
        $message = $this->clean_response($message);
        $title   = $this->extract_title($message);
        $content = $this->remove_title_from_content($message, $title);

        LISUN_AI_Writer_Logger::debug(
            "OpenRouter 用量: prompt={$usage['prompt_tokens']}, completion={$usage['completion_tokens']}, total={$usage['total_tokens']}"
        );

        return array('title' => $title, 'content' => $content, 'usage' => $usage, 'finish_reason' => $finish_reason);
    }

    /**
     * 测试连接
     */
    public function test_connection() {
        $body = array(
            'model'       => self::DEFAULT_MODEL,
            'messages'    => array(
                array('role' => 'user', 'content' => 'Say just "OK".'),
            ),
            'max_tokens'  => 10,
            'temperature' => 0,
        );

        $response = $this->make_request($body, $this->get_api_key());
        if (is_wp_error($response)) {
            return false;
        }

        $body_data = json_decode(wp_remote_retrieve_body($response), true);
        return !empty($body_data['choices']);
    }

}
