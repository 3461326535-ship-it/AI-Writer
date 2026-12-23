<?php
/**
 * DeepSeek API 调用封装
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Deepseek_API extends LISUN_AI_Writer_AI_Provider {

    const API_ENDPOINT  = 'https://api.deepseek.com/v1/chat/completions';
    const DEFAULT_MODEL = 'deepseek-chat';
    const MAX_RETRIES   = 2;
    const TIMEOUT       = 120;

    public function __construct($settings = array()) {
        $this->api_key = $settings['deepseek_api_key'] ?? $settings['api_key'] ?? '';
    }

    public static function get_provider_key() { return 'deepseek'; }
    public static function get_display_name() { return 'DeepSeek'; }

    public function get_models() {
        return array(
            'deepseek-chat'     => 'DeepSeek Chat (V3)',
            'deepseek-reasoner' => 'DeepSeek Reasoner (R1)',
        );
    }

    /**
     * 实现抽象方法：发送聊天请求（支持任意数量的消息）
     */
    public function generate($messages, $options = array()) {
        $api_key = $this->get_api_key();
        if (empty($api_key)) {
            LISUN_AI_Writer_Logger::error('API Key 未配置');
            return new WP_Error('no_api_key', __('DeepSeek API Key 未配置。', 'lisun-ai-writer'));
        }

        $model       = $options['model'] ?? self::DEFAULT_MODEL;
        $temperature = isset($options['temperature']) ? (float) $options['temperature'] : 0.8;
        $max_tokens  = isset($options['max_tokens']) ? (int) $options['max_tokens'] : 4096;

        $body = array(
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => $temperature,
            'max_tokens'  => $max_tokens,
            'stream'      => false,
        );
        if (isset($options['top_p'])) {
            $body['top_p'] = (float) $options['top_p'];
        }

        LISUN_AI_Writer_Logger::debug(
            "API 请求: model={$model}, max_tokens={$max_tokens}, temperature={$temperature}"
        );

        $start = microtime(true);
        $response = $this->make_request($body);
        $elapsed = round(microtime(true) - $start, 2);

        if (is_wp_error($response)) {
            LISUN_AI_Writer_Logger::error(
                "API 请求失败: {$response->get_error_message()} (耗时: {$elapsed}s)"
            );
            return $response;
        }

        LISUN_AI_Writer_Logger::debug("API 响应收到 (耗时: {$elapsed}s)");

        return $this->parse_response($response);
    }

    /**
     * 发送 HTTP 请求（委托给基类 make_http_request）
     */
    private function make_request($body) {
        $api_key = $this->get_api_key();

        $args = array(
            'method'      => 'POST',
            'timeout'     => self::TIMEOUT,
            'redirection' => 5,
            'httpversion' => '1.1',
            'blocking'    => true,
            'headers'     => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
                'Accept'        => 'application/json',
            ),
            'body'        => wp_json_encode($body),
            'data_format' => 'body',
        );

        return $this->make_http_request(self::API_ENDPOINT, $args, self::MAX_RETRIES, self::TIMEOUT);
    }

    /**
     * 解析响应（使用基类的 clean_response / extract_title / remove_title_from_content）
     */
    private function parse_response($response) {
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return new WP_Error('parse_error', __('无法解析 API 响应。', 'lisun-ai-writer'));
        }

        $finish_reason = $data['choices'][0]['finish_reason'] ?? 'unknown';
        $message = $data['choices'][0]['message']['content'] ?? '';

        if (empty($message)) {
            return new WP_Error('empty_response', __('API 返回空内容。', 'lisun-ai-writer'));
        }

        $usage = array(
            'prompt_tokens'     => $data['usage']['prompt_tokens'] ?? 0,
            'completion_tokens' => $data['usage']['completion_tokens'] ?? 0,
            'total_tokens'      => $data['usage']['total_tokens'] ?? 0,
            'model'             => $data['model'] ?? self::DEFAULT_MODEL,
        );
        if (isset($data['usage']['prompt_cache_hit_tokens'])) {
            $usage['cached_tokens'] = max(0, (int) $data['usage']['prompt_cache_hit_tokens']);
        }
        if ($finish_reason === 'length') {
            LISUN_AI_Writer_Logger::warning('DeepSeek 响应被截断 (finish_reason=length)');
            return new WP_Error('truncated_response', __('AI 输出被截断，草稿未保存。', 'lisun-ai-writer'), array(
                'finish_reason' => $finish_reason,
                'model'         => $usage['model'],
                'usage'         => $usage,
                'retryable'     => true,
            ));
        }

        $message = $this->clean_response($message);
        $title   = $this->extract_title($message);
        $content = $this->remove_title_from_content($message, $title);

        LISUN_AI_Writer_Logger::debug(
            "API 用量: prompt={$usage['prompt_tokens']}, completion={$usage['completion_tokens']}, total={$usage['total_tokens']}"
        );

        return array('title' => $title, 'content' => $content, 'usage' => $usage, 'finish_reason' => $finish_reason);
    }

    public function test_connection() {
        $body = array(
            'model'       => self::DEFAULT_MODEL,
            'messages'    => array(
                array('role' => 'user', 'content' => 'Hello, respond with just "OK".'),
            ),
            'max_tokens'  => 10,
            'temperature' => 0,
            'stream'      => false,
        );
        return $this->make_request($body);
    }
}
