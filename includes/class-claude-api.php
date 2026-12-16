<?php
/**
 * Anthropic Claude API 调用封装
 *
 * 使用 Anthropic Messages API (https://docs.anthropic.com/en/api)
 * 与 OpenAI/DeepSeek 共享相同的基类接口，子类只实现核心差异。
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Claude_API extends LISUN_AI_Writer_AI_Provider {

    const API_ENDPOINT  = 'https://api.anthropic.com/v1/messages';
    const DEFAULT_MODEL = 'claude-3-5-sonnet-20241022';
    const MAX_RETRIES   = 2;
    const TIMEOUT       = 180;
    const API_VERSION   = '2023-06-01';

    public function __construct($settings = array()) {
        $this->api_key = $settings['claude_api_key'] ?? '';
    }

    public static function get_provider_key() { return 'claude'; }
    public static function get_display_name() { return 'Anthropic Claude'; }

    public function get_models() {
        return array(
            'claude-3-5-sonnet-20241022'  => 'Claude 3.5 Sonnet',
            'claude-3-5-haiku-20241022'   => 'Claude 3.5 Haiku',
            'claude-3-opus-20240229'      => 'Claude 3 Opus',
        );
    }

    /**
     * 实现抽象方法：发送聊天请求
     */
    public function generate($messages, $options = array()) {
        $api_key = $this->get_api_key();
        if (empty($api_key)) {
            LISUN_AI_Writer_Logger::error('Claude API Key 未配置');
            return new WP_Error('no_api_key', __('Claude API Key 未配置。', 'lisun-ai-writer'));
        }

        $model       = $options['model'] ?? self::DEFAULT_MODEL;
        $temperature = isset($options['temperature']) ? (float) $options['temperature'] : 0.8;
        $max_tokens  = isset($options['max_tokens']) ? (int) $options['max_tokens'] : 4096;

        // Claude 需要 system 消息单独提取
        $system_prompt = '';
        $user_messages = array();

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system_prompt = $msg['content'];
            } else {
                $user_messages[] = array(
                    'role'    => 'user',
                    'content' => $msg['content'],
                );
            }
        }

        // 合并连续的 user 消息（Claude 要求 user/assistant 交替）
        $merged_messages = array();
        foreach ($user_messages as $msg) {
            $last = end($merged_messages);
            if ($last && $last['role'] === 'user') {
                // 与前一条 user 合并，中间加换行
                $key = array_key_last($merged_messages);
                $merged_messages[$key]['content'] .= "\n\n" . $msg['content'];
            } else {
                $merged_messages[] = $msg;
            }
        }

        $body = array(
            'model'       => $model,
            'messages'    => $merged_messages,
            'temperature' => $temperature,
            'max_tokens'  => $max_tokens,
        );

        if (!empty($system_prompt)) {
            $body['system'] = $system_prompt;
        }

        if (isset($options['top_p'])) {
            $body['top_p'] = (float) $options['top_p'];
        }

        LISUN_AI_Writer_Logger::debug(
            "Claude API 请求: model={$model}, max_tokens={$max_tokens}, temperature={$temperature}"
        );

        $start = microtime(true);
        $response = $this->make_request($body);
        $elapsed = round(microtime(true) - $start, 2);

        if (is_wp_error($response)) {
            LISUN_AI_Writer_Logger::error(
                "Claude API 请求失败: {$response->get_error_message()} (耗时: {$elapsed}s)"
            );
            return $response;
        }

        LISUN_AI_Writer_Logger::debug("Claude API 响应收到 (耗时: {$elapsed}s)");

        return $this->parse_response($response, $model);
    }

    /**
     * 发送 HTTP 请求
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
                'Content-Type'       => 'application/json',
                'x-api-key'          => $api_key,
                'anthropic-version'  => self::API_VERSION,
            ),
            'body'        => wp_json_encode($body),
            'data_format' => 'body',
        );

        return $this->make_http_request(self::API_ENDPOINT, $args, self::MAX_RETRIES, self::TIMEOUT);
    }

    /**
     * 解析 Claude API 响应
     */
    private function parse_response($response, $model) {
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            LISUN_AI_Writer_Logger::error('Claude 响应 JSON 解析失败: ' . json_last_error_msg());
            return new WP_Error('parse_error', __('无法解析 API 返回数据。', 'lisun-ai-writer'));
        }

        // Claude 返回 content 是数组 [{"type":"text","text":"..."}]
        $content_blocks = $data['content'] ?? array();
        $message = '';
        if (is_array($content_blocks)) {
            foreach ($content_blocks as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $message .= $block['text'];
                }
            }
        }

        if (empty($message)) {
            LISUN_AI_Writer_Logger::error('Claude 返回空内容');
            return new WP_Error('empty_response', __('API 返回空内容。', 'lisun-ai-writer'));
        }

        $stop_reason = $data['stop_reason'] ?? '';
        $usage = array(
            'prompt_tokens'     => $data['usage']['input_tokens'] ?? 0,
            'completion_tokens' => $data['usage']['output_tokens'] ?? 0,
            'total_tokens'      => ($data['usage']['input_tokens'] ?? 0) + ($data['usage']['output_tokens'] ?? 0),
            'model'             => $data['model'] ?? $model,
        );
        if ($stop_reason === 'max_tokens') {
            LISUN_AI_Writer_Logger::warning('Claude 响应被截断 (stop_reason=max_tokens)');
            return new WP_Error('truncated_response', __('AI 输出被截断，草稿未保存。', 'lisun-ai-writer'), array(
                'finish_reason' => $stop_reason,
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
            "Claude 用量: input={$usage['prompt_tokens']}, output={$usage['completion_tokens']}, total={$usage['total_tokens']}"
        );

        return array('title' => $title, 'content' => $content, 'usage' => $usage, 'finish_reason' => $stop_reason);
    }

    /**
     * 测试连接
     */
    public function test_connection() {
        $body = array(
            'model'       => self::DEFAULT_MODEL,
            'messages'    => array(
                array('role' => 'user', 'content' => 'Say just "OK" with no other text.'),
            ),
            'max_tokens'  => 10,
            'temperature' => 0,
        );

        $response = $this->make_request($body);
        if (is_wp_error($response)) {
            return false;
        }

        $body_data = json_decode(wp_remote_retrieve_body($response), true);
        return !empty($body_data['content']);
    }

}
