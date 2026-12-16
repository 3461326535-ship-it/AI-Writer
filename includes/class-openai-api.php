<?php
/**
 * OpenAI API 调用封装
 *
 * 兼容 GPT-4o-mini / GPT-4o / GPT-3.5-turbo 等模型
 * 与 DeepSeek API 共享相同的响应格式，通过抽象基类统一接口
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_OpenAI_API extends LISUN_AI_Writer_AI_Provider {

    const API_ENDPOINT  = 'https://api.openai.com/v1/chat/completions';
    const DEFAULT_MODEL = 'gpt-4o-mini';
    const MAX_RETRIES   = 2;
    const TIMEOUT       = 120;

    public function __construct($settings = array()) {
        $this->api_key = $settings['openai_api_key'] ?? '';
    }

    public static function get_provider_key() { return 'openai'; }
    public static function get_display_name() { return 'OpenAI'; }

    public function get_models() {
        return array(
            'gpt-4o-mini'   => 'GPT-4o Mini',
            'gpt-4o'        => 'GPT-4o',
            'gpt-3.5-turbo' => 'GPT-3.5 Turbo',
        );
    }

    /**
     * 实现抽象方法：发送聊天请求（支持任意数量的消息）
     */
    public function generate($messages, $options = array()) {
        $api_key = $this->get_api_key();
        if (empty($api_key)) {
            return new WP_Error('no_api_key', __('OpenAI API Key 未配置。', 'lisun-ai-writer'));
        }

        $model = $options['model'] ?? self::DEFAULT_MODEL;

        $body = array(
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => isset($options['temperature']) ? (float) $options['temperature'] : 0.8,
            'max_tokens'  => isset($options['max_tokens'])  ? (int) $options['max_tokens']   : 4096,
        );

        if (isset($options['top_p'])) {
            $body['top_p'] = (float) $options['top_p'];
        }

        $response = $this->make_request($body, $api_key);
        if (is_wp_error($response)) {
            return $response;
        }

        return $this->parse_response($response, $model);
    }

    /**
     * 发送 HTTP 请求（委托给基类 make_http_request）
     */
    private function make_request($body, $api_key) {
        $args = array(
            'method'      => 'POST',
            'timeout'     => self::TIMEOUT,
            'redirection' => 5,
            'httpversion' => '1.1',
            'blocking'    => true,
            'headers'     => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ),
            'body'        => wp_json_encode($body),
            'data_format' => 'body',
        );

        return $this->make_http_request(self::API_ENDPOINT, $args, self::MAX_RETRIES, self::TIMEOUT);
    }

    /**
     * 解析 OpenAI API 响应（使用基类的 clean_response / extract_title / remove_title_from_content）
     */
    private function parse_response($response, $model) {
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            LISUN_AI_Writer_Logger::error('OpenAI 响应 JSON 解析失败: ' . json_last_error_msg());
            return new WP_Error('parse_error', __('无法解析 API 返回数据。', 'lisun-ai-writer'));
        }

        $content = $data['choices'][0]['message']['content'] ?? '';
        if (empty($content)) {
            LISUN_AI_Writer_Logger::error('OpenAI 返回空内容');
            return new WP_Error('empty_response', __('API 返回空内容。', 'lisun-ai-writer'));
        }

        $finish_reason = $data['choices'][0]['finish_reason'] ?? '';
        $usage = array(
            'prompt_tokens'     => $data['usage']['prompt_tokens'] ?? 0,
            'completion_tokens' => $data['usage']['completion_tokens'] ?? 0,
            'total_tokens'      => $data['usage']['total_tokens'] ?? 0,
            'model'             => $data['model'] ?? $model,
        );
        if ($finish_reason === 'length') {
            LISUN_AI_Writer_Logger::warning('OpenAI 响应被截断 (finish_reason=length)');
            return new WP_Error('truncated_response', __('AI 输出被截断，草稿未保存。', 'lisun-ai-writer'), array(
                'finish_reason' => $finish_reason,
                'model'         => $usage['model'],
                'usage'         => $usage,
                'retryable'     => true,
            ));
        }

        // 使用基类方法
        $content = $this->clean_response($content);
        $title   = $this->extract_title($content);
        $content = $this->remove_title_from_content($content, $title);

        return array(
            'title'   => $title,
            'content' => $content,
            'usage'   => $usage,
            'finish_reason' => $finish_reason,
        );
    }

    /**
     * 测试连接
     */
    public function test_connection() {
        $api_key = $this->get_api_key();
        if (empty($api_key)) return false;

        $body = array(
            'model'       => self::DEFAULT_MODEL,
            'messages'    => array(
                array('role' => 'user', 'content' => 'Say just "OK".'),
            ),
            'max_tokens'  => 10,
            'temperature' => 0,
        );

        $response = $this->make_request($body, $api_key);
        return !is_wp_error($response);
    }

}
