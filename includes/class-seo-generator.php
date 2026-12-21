<?php
/**
 * SEO 元数据生成器
 *
 * 文章生成后，用一次廉价 AI 调用自动生成：
 * - Meta Title（≤60字符）
 * - Meta Description（≤160字符）
 * - Focus Keyword
 *
 * 自动写入 Yoast SEO / Rank Math / 自定义 postmeta
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_SEO_Generator {

    private $api;

    public function __construct($api) {
        $this->api = $api;
    }

    /**
     * 为已生成的文章创建 SEO 元数据
     *
     * @param int    $post_id    新闻文章 ID
     * @param string $title      文章标题
     * @param string $content    文章 HTML 内容
     * @param string $keywords   核心 SEO 关键词
     * @param string $language   zh / en
     * @return array|WP_Error    返回生成的元数据数组，失败时返回 WP_Error
     */
    public function generate_metadata($post_id, $title, $content, $keywords = '', $language = 'zh', $api_options = array()) {
        // 构建 SEO 提示词
        $is_en = ($language === 'en');

        $primary_keyword = '';
        if ($keywords !== '') {
            $parts = array_map('trim', explode(',', $keywords));
            $primary_keyword = $parts[0] ?? '';
        }
        $keyword_instruction = $primary_keyword !== ''
            ? ($is_en
                ? "\n- focus_keyword MUST be exactly: \"{$primary_keyword}\""
                : "\n- focus_keyword 必须原样使用：\"{$primary_keyword}\"")
            : '';

        $system_prompt = $is_en
            ? "You are an SEO specialist. Output a single line of valid JSON — nothing else, no markdown, no explanation.\n"
              . "Format: {\"meta_title\":\"...\",\"meta_description\":\"...\",\"focus_keyword\":\"...\"}\n"
              . "Rules:\n"
              . "- meta_title: 30–60 characters, put the primary keyword verbatim at the beginning, then add a specific accurate benefit. No clickbait or unsupported claims.\n"
              . "- meta_description: 120–155 characters, use the primary keyword verbatim near the beginning (do not replace it with synonyms), then state the concrete engineering value. Plain text only, no markdown or double quotes.\n"
              . "- focus_keyword: the single most important keyword phrase from the article" . $keyword_instruction
            : "你是一位 SEO 专家。只输出一行合法 JSON，不要加 markdown、不要解释。\n"
              . "格式：{\"meta_title\":\"...\",\"meta_description\":\"...\",\"focus_keyword\":\"...\"}\n"
              . "规则：\n"
              . "- meta_title：30–60 字符，开头原样使用主关键词，再补充具体、准确的收益点；不写标题党或无依据的承诺。\n"
              . "- meta_description：120–155 字符，开头附近原样包含主关键词（不要换成近义词），再说明文章的具体工程价值；纯文本，不使用 markdown 或双引号。\n"
              . "- focus_keyword：文章最重要的一个关键词短语" . $keyword_instruction;

        // 构建用户提示词：提供标题和纯文本内容摘要
        $plain_content = wp_strip_all_tags($content);
        // 截断内容避免 token 浪费（取前 2000 字符足够 SEO 分析）
        if (mb_strlen($plain_content) > 2000) {
            $plain_content = mb_substr($plain_content, 0, 2000) . '...';
        }

        $user_prompt = $is_en
            ? "Article Title: {$title}\n\nArticle Content (excerpt): {$plain_content}"
            : "文章标题：{$title}\n\n文章内容（摘要）：{$plain_content}";

        if ($keywords) {
            $user_prompt .= $is_en
                ? "\n\nTarget Keywords: {$keywords}"
                : "\n\n目标关键词：{$keywords}";
        }

        // 调用 API（短请求，低 token）
        $options = array_merge(array(
            'max_tokens'  => 300,
            'temperature' => 0.3,
            '_context'    => array(
                'operation'  => 'seo',
                'post_id'    => (int) $post_id,
                'job_id'     => isset($api_options['_context']['job_id']) ? $api_options['_context']['job_id'] : null,
                'product_id' => isset($api_options['_context']['product_id']) ? $api_options['_context']['product_id'] : null,
                'attempt'    => isset($api_options['_context']['attempt']) ? $api_options['_context']['attempt'] : 1,
            ),
        ), $api_options);
        $options['_context']['operation'] = 'seo';
        $options['_context']['post_id'] = (int) $post_id;

        $result = $this->api->generate_article($system_prompt, $user_prompt, $options);

        $metadata = null;

        if (!is_wp_error($result)) {
            // 解析 AI 返回的 JSON
            $metadata = $this->parse_seo_response($result['content'] ?? '');
        } else {
            LISUN_AI_Writer_Logger::warning(
                "SEO AI 调用失败，使用兜底提取: {$result->get_error_message()}",
                array('post_id' => $post_id)
            );
        }
        $used_fallback = false;

        // AI 调用失败 或 JSON 解析失败 → 兜底从标题/正文提取
        if (empty($metadata)) {
            $metadata = $this->fallback_seo_data($title, $plain_content, $keywords);
            $used_fallback = true;
        }

        // The primary keyword is chosen deterministically by the generation job.
        // The SEO call may suggest secondary phrasing but must not replace it.
        if ($primary_keyword !== '') {
            $metadata['focus_keyword'] = sanitize_text_field($primary_keyword);
        }
        if (class_exists('LISUN_AI_Writer_RankMath_Aligner')) {
            $product_model = '';
            $product_id = (int) get_post_meta($post_id, '_lisun_product_id', true);
            if ($product_id) {
                $product = (new LISUN_AI_Writer_Product_Fetcher())->get_product($product_id);
                $product_model = is_array($product) ? trim((string) ($product['model'] ?? '')) : '';
            }
            $metadata = LISUN_AI_Writer_RankMath_Aligner::normalize_metadata(
                $metadata, $primary_keyword, $title, $content, $language, $product_model
            );
        }
        $metadata['seo_status'] = $used_fallback ? 'fallback' : 'ai';

        // 保存到各 SEO 插件和自定义 postmeta
        $this->save_metadata($post_id, $metadata, $language);
        update_post_meta($post_id, '_lisun_seo_status', $metadata['seo_status']);

        return $metadata;
    }

    /**
     * AI 解析失败时的兜底方案：直接从标题和正文提取
     *
     * @param string $title      文章标题
     * @param string $content    纯文本正文
     * @param string $keywords   已选中的 SEO 关键词
     * @return array
     */
    private function fallback_seo_data($title, $content, $keywords = '') {
        // meta_title: 标题前 60 字符，超长截断加 …
        $meta_title = mb_strlen($title) > 60
            ? mb_substr($title, 0, 57) . '...'
            : $title;

        // meta_description: 正文前 160 字符，在词边界截断
        $content = trim($content);
        if (mb_strlen($content) > 160) {
            $desc = mb_substr($content, 0, 157);
            // 回退到最后一个标点或空格截断
            if (preg_match('/[.。!！?？\s][^.\。!！?？\s]*$/u', $desc, $m, PREG_OFFSET_CAPTURE)) {
                $desc = mb_substr($desc, 0, $m[0][1] + 1);
            }
            $meta_description = trim($desc) . '...';
        } else {
            $meta_description = $content;
        }

        // focus_keyword: 直接用已选中的关键词（生成文章时已经随机选好了）
        // 如果关键词是逗号分隔的多个，取第一个
        $focus_keyword = '';
        if (!empty($keywords)) {
            $parts = array_map('trim', explode(',', $keywords));
            $focus_keyword = $parts[0];
        } elseif (!empty($title)) {
            // 完全没有关键词时，用标题作为 fallback
            $focus_keyword = mb_substr($title, 0, 50);
        }

        return array(
            'meta_title'       => sanitize_text_field($meta_title),
            'meta_description' => sanitize_textarea_field($meta_description),
            'focus_keyword'    => sanitize_text_field($focus_keyword),
        );
    }

    /**
     * 解析 AI 返回的 JSON（增强版，处理各种格式变体）
     *
     * @param string $response
     * @return array|null
     */
    private function parse_seo_response($response) {
        $text = trim($response);

        // 安全防护：输入过长时截断，避免递归正则回溯爆炸
        if (mb_strlen($text) > 2000) {
            $text = mb_substr($text, 0, 2000);
        }

        // 0. 尝试修复常见 AI 输出错误：JSON 值中包含未转义的双引号
        //    如 {"meta_description": "This is a "broken" description"} → 转为单引号
        $text = $this->fix_json_quotes($text);

        // 1. 剥离 markdown 代码块标记（支持 3 种变体）
        $text = preg_replace('/^```(?:json|JSON)?\s*\n?/i', '', $text);
        $text = preg_replace('/\n?```\s*$/i', '', $text);
        // 也处理单行内联代码块
        $text = preg_replace('/^`(\{.*\})`$/', '$1', $text);
        $text = trim($text);

        // 2. 尝试直接解析整个文本
        $data = json_decode($text, true);
        if (is_array($data) && $this->has_seo_keys($data)) {
            return $this->normalize_seo_data($data);
        }

        // 2b. 如果整段文本的第一行是说明文字，跳过它
        if (preg_match('/^.*\n(\{.+\})/s', $text, $m_skip)) {
            $data = json_decode($m_skip[1], true);
            if (is_array($data) && $this->has_seo_keys($data)) {
                return $this->normalize_seo_data($data);
            }
        }

        // 3. 尝试提取第一个完整的 JSON 对象（递归匹配 {} 对）
        $prev_limit = ini_set('pcre.backtrack_limit', 100000);
        $matched = preg_match('/\{(?:[^{}]|(?R))*\}/s', $text, $m);
        ini_set('pcre.backtrack_limit', $prev_limit);
        if ($matched) {
            // 清理常见 JSON 语法错误：尾部逗号
            $json_str = preg_replace('/,\s*}/', '}', $m[0]);
            $data = json_decode($json_str, true);
            if (is_array($data) && $this->has_seo_keys($data)) {
                return $this->normalize_seo_data($data);
            }
        }

        // 4. 尝试匹配所有 {...}，逐一尝试解析（取字段最全的那个）
        if (preg_match_all('/\{[^{}]*\}/s', $text, $matches)) {
            $best = null;
            $best_score = 0;
            foreach ($matches[0] as $candidate) {
                $candidate = preg_replace('/,\s*}/', '}', $candidate);
                $data = json_decode($candidate, true);
                if (is_array($data)) {
                    $score = $this->seo_score($data);
                    if ($score > $best_score) {
                        $best_score = $score;
                        $best = $data;
                    }
                }
            }
            if ($best && $best_score > 0) {
                return $this->normalize_seo_data($best);
            }
        }

        return null;
    }

    /**
     * 修复 JSON 值中未转义的双引号（AI 常见错误）
     *
     * 例: {"meta_description": "This is a "broken" quote"} → {"meta_description": "This is a 'broken' quote"}
     * 只在 JSON 值区域内替换，不影响 JSON 结构引号。
     */
    private function fix_json_quotes($text) {
        // 简单策略：匹配 "key": "value" 模式，在 value 内部把成对出现的内嵌双引号换成单引号
        // 不处理太复杂的情况，仅作 best-effort
        return preg_replace_callback(
            '/"((?:meta_title|meta_description|focus_keyword|title|description|keyword|focus_keywords))"\s*:\s*"(.+?)"(?=\s*[,}])/s',
            function ($m) {
                $key   = $m[1];
                $value = $m[2];
                // value 中把 \" 恢复正常引号（AI 可能错误地转义了引号）
                $value = str_replace('\"', '"', $value);
                // 然后把剩余未转义的双引号替换为单引号
                $value = preg_replace('/(?<!\\\)"/', "'", $value);
                return '"' . $key . '": "' . $value . '"';
            },
            $text
        );
    }

    /**
     * 检查数组是否包含 SEO 关键字段
     */
    private function has_seo_keys($data) {
        return isset($data['meta_title']) || isset($data['meta_description']) || isset($data['focus_keyword'])
            || isset($data['title']) || isset($data['description']) || isset($data['keyword']);
    }

    /**
     * 评分：字段越多分数越高
     */
    private function seo_score($data) {
        $score = 0;
        if (!empty($data['meta_title']) || !empty($data['title'])) $score++;
        if (!empty($data['meta_description']) || !empty($data['description'])) $score++;
        if (!empty($data['focus_keyword']) || !empty($data['keyword']) || !empty($data['focus_keywords'])) $score++;
        return $score;
    }

    /**
     * 统一字段名
     */
    private function normalize_seo_data($data) {
        return array(
            'meta_title'       => sanitize_text_field($data['meta_title'] ?? $data['title'] ?? ''),
            'meta_description' => sanitize_textarea_field($data['meta_description'] ?? $data['description'] ?? ''),
            'focus_keyword'    => sanitize_text_field($data['focus_keyword'] ?? $data['keyword'] ?? $data['focus_keywords'] ?? ''),
        );
    }

    /**
     * 保存 SEO 元数据到 WordPress postmeta 和主流 SEO 插件字段
     *
     * @param int    $post_id
     * @param array  $metadata
     * @param string $language
     */
    public function save_metadata($post_id, $metadata, $language = 'zh') {
        $meta_title       = $metadata['meta_title'] ?? '';
        $meta_description = $metadata['meta_description'] ?? '';
        $focus_keyword    = $metadata['focus_keyword'] ?? '';
        $rank_math_keywords = $metadata['rank_math_focus_keyword'] ?? $focus_keyword;

        if (empty($meta_title) && empty($meta_description) && empty($focus_keyword)) {
            return;
        }

        // 1. 自定义 postmeta（始终写入，作为兜底）
        if ($meta_title)       update_post_meta($post_id, '_lisun_meta_title', $meta_title);
        if ($meta_description) update_post_meta($post_id, '_lisun_meta_description', $meta_description);
        if ($focus_keyword)    update_post_meta($post_id, '_lisun_focus_keyword', $focus_keyword);
        if ($rank_math_keywords) update_post_meta($post_id, '_lisun_rankmath_keywords', $rank_math_keywords);

        // 2. Yoast SEO
        if ($meta_title)       update_post_meta($post_id, '_yoast_wpseo_title', $meta_title);
        if ($meta_description) update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_description);
        if ($focus_keyword)    update_post_meta($post_id, '_yoast_wpseo_focuskw', $focus_keyword);

        // 3. Rank Math
        if ($meta_title)       update_post_meta($post_id, 'rank_math_title', $meta_title);
        if ($meta_description) update_post_meta($post_id, 'rank_math_description', $meta_description);
        if ($rank_math_keywords) update_post_meta($post_id, 'rank_math_focus_keyword', $rank_math_keywords);

        // 4. AIOSEO (All in One SEO)
        if ($meta_title)       update_post_meta($post_id, '_aioseo_title', $meta_title);
        if ($meta_description) update_post_meta($post_id, '_aioseo_description', $meta_description);

        // 5. Theme ACF SEO panel (title/keywords/description) when attached.
        if (class_exists('LISUN_AI_Writer_Post_Type') && method_exists('LISUN_AI_Writer_Post_Type', 'sync_theme_acf_seo_fields')) {
            LISUN_AI_Writer_Post_Type::sync_theme_acf_seo_fields((int) $post_id, $metadata);
        }
    }
}
