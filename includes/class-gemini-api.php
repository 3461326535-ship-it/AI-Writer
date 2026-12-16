<?php
/**
 * Google Gemini API 调用封装
 *
 * 使用 Gemini REST API (https://ai.google.dev/gemini-api/docs)
 * Gemini 参数格式与 OpenAI 不兼容，需要特殊处理。
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Gemini_API extends LISUN_AI_Writer_AI_Provider {

    const API_ENDPOINT  = 'https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent';
    const DEFAULT_MODEL = 'gemini-2.5-flash';
    const MAX_RETRIES   = 2;
    const TIMEOUT       = 180;

    public function __construct($settings = array()) {
        $this->api_key = $settings['gemini_api_key'] ?? '';
    }

    public static function get_provider_key() { return 'gemini'; }
    public static function get_display_name() { return 'Google Gemini'; }

    public function get_models() {
        return array(
            'gemini-2.5-flash'   => 'Gemini 2.5 Flash',
            'gemini-2.5-pro'     => 'Gemini 2.5 Pro',
        );
    }

    /**
     * 实现抽象方法：发送聊天请求
     */
    public function generate($messages, $options = array()) {
        $api_key = $this->get_api_key();
        if (empty($api_key)) {
            LISUN_AI_Writer_Logger::error('Gemini API Key 未配置');
            return new WP_Error('no_api_key', __('Gemini API Key 未配置。', 'lisun-ai-writer'));
        }

        $model       = $options['model'] ?? self::DEFAULT_MODEL;
        $temperature = isset($options['temperature']) ? (float) $options['temperature'] : 0.8;
        $max_tokens  = isset($options['max_tokens']) ? (int) $options['max_tokens'] : 4096;

        // 合并 messages 为 Gemini 格式的 contents 数组
        $contents = array();
        $system_instruction = '';

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system_instruction = $msg['content'];
            } else {
                $contents[] = array(
                    'role'  => 'user',
                    'parts' => array(
                        array('text' => $msg['content']),
                    ),
                );
            }
        }

        $body = array(
            'contents'          => $contents,
            'generationConfig'  => array(
                'temperature'   => $temperature,
                'maxOutputTokens' => $max_tokens,
            ),
        );

        if (!empty($system_instruction)) {
            $body['systemInstruction'] = array(
                'parts' => array(
                    array('text' => $system_instruction),
                ),
            );
        }

        if (isset($options['top_p'])) {
            $body['generationConfig']['topP'] = (float) $options['top_p'];
        }

        LISUN_AI_Writer_Logger::debug(
            "Gemini API 请求: model={$model}, max_tokens={$max_tokens}, temperature={$temperature}"
        );

        $start = microtime(true);
        $response = $this->make_request($body, $api_key, $model);
        $elapsed = round(microtime(true) - $start, 2);

        if (is_wp_error($response)) {
            LISUN_AI_Writer_Logger::error(
                "Gemini API 请求失败: {$response->get_error_message()} (耗时: {$elapsed}s)"
            );
            return $response;
        }

        LISUN_AI_Writer_Logger::debug("Gemini API 响应收到 (耗时: {$elapsed}s)");

        return $this->parse_response($response, $model);
    }

    /**
     * 发送 HTTP 请求
     */
    private function make_request($body, $api_key, $model) {
        // Gemini 端点需要替换 {model} 占位符
        $endpoint = str_replace('{model}', $model, self::API_ENDPOINT);

        $args = array(
            'method'      => 'POST',
            'timeout'     => self::TIMEOUT,
            'redirection' => 5,
            'httpversion' => '1.1',
            'blocking'    => true,
            'headers'     => array(
                'Content-Type'   => 'application/json',
                // Keep credentials out of URLs/logs; the base class updates
                // this header when rotating keys.
                'x-goog-api-key' => $api_key,
            ),
            'body'        => wp_json_encode($body),
            'data_format' => 'body',
        );

        return $this->make_http_request($endpoint, $args, self::MAX_RETRIES, self::TIMEOUT);
    }

    /**
     * 解析 Gemini API 响应
     */
    private function parse_response($response, $model) {
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            LISUN_AI_Writer_Logger::error('Gemini 响应 JSON 解析失败: ' . json_last_error_msg());
            return new WP_Error('parse_error', __('无法解析 API 返回数据。', 'lisun-ai-writer'));
        }

        // Gemini 响应结构: candidates[0].content.parts[0].text
        $candidates = $data['candidates'] ?? array();
        if (empty($candidates)) {
            LISUN_AI_Writer_Logger::error('Gemini 返回空候选列表');
            return new WP_Error('empty_response', __('API 返回空内容。', 'lisun-ai-writer'));
        }

        $message = '';
        $parts = $candidates[0]['content']['parts'] ?? array();
        foreach ($parts as $part) {
            if (isset($part['text'])) {
                $message .= $part['text'];
            }
        }

        if (empty($message)) {
            LISUN_AI_Writer_Logger::error('Gemini 返回空文本');
            return new WP_Error('empty_response', __('API 返回空内容。', 'lisun-ai-writer'));
        }

        $finish_reason = $candidates[0]['finishReason'] ?? 'UNKNOWN';
        $usage_meta = $data['usageMetadata'] ?? array();
        $usage = array(
            'prompt_tokens'     => $usage_meta['promptTokenCount'] ?? 0,
            'completion_tokens' => $usage_meta['candidatesTokenCount'] ?? 0,
            'total_tokens'      => $usage_meta['totalTokenCount'] ?? 0,
            'model'             => $data['modelVersion'] ?? $model,
        );
        if ($finish_reason === 'MAX_TOKENS') {
            LISUN_AI_Writer_Logger::warning('Gemini 响应被截断 (finishReason=MAX_TOKENS)');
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
            "Gemini 用量: prompt={$usage['prompt_tokens']}, completion={$usage['completion_tokens']}, total={$usage['total_tokens']}"
        );

        return array('title' => $title, 'content' => $content, 'usage' => $usage, 'finish_reason' => $finish_reason);
    }

    /**
     * 测试连接
     */
    public function test_connection() {
        $body = array(
            'contents' => array(
                array(
                    'role'  => 'user',
                    'parts' => array(
                        array('text' => 'Say just "OK" with nothing else.'),
                    ),
                ),
            ),
            'generationConfig' => array(
                'maxOutputTokens' => 10,
                'temperature'     => 0,
            ),
        );

        $response = $this->make_request($body, $this->get_api_key(), self::DEFAULT_MODEL);
        if (is_wp_error($response)) {
            return false;
        }

        $body_data = json_decode(wp_remote_retrieve_body($response), true);
        return !empty($body_data['candidates']);
    }

}
