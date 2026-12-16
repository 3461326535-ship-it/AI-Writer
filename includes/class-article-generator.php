<?php
/**
 * 文章生成器
 *
 * 编排生成流程 + 完整的 INFO/WARNING/ERROR/DEBUG 日志记录
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Article_Generator {

    private $product_fetcher;
    private $prompt_builder;
    private $api;

    public function __construct($product_fetcher, $prompt_builder, $api = null) {
        $this->product_fetcher = $product_fetcher;
        $this->prompt_builder  = $prompt_builder;
        $this->api             = $api;
    }

    /**
     * 解析 AI 提供商实例
     *
     * @param string|null $provider_override 强制使用某提供商（如 'openai'），null=自动
     * @param string|null $model_override    强制使用某模型，null=自动
     * @return LISUN_AI_Writer_AI_Provider
     */
    private function resolve_api($provider_override = null, $model_override = null) {
        $settings  = new LISUN_AI_Writer_Settings();
        $provider  = $provider_override ?: $settings->get_default_provider();

        // 用 provider 做缓存 key，修复旧代码中始终返回 DeepSeek 的问题
        if ($this->api && $this->api instanceof LISUN_AI_Writer_AI_Provider) {
            if (!$provider_override && method_exists($this->api, 'get_provider_key')) {
                $cached_provider = $this->api->get_provider_key();
                if ($cached_provider === $provider) {
                    return $this->api;
                }
            }
        }

        $api = LISUN_AI_Writer_AI_Provider::factory($provider, $settings->get_all());
        if (!$api) {
            return $this->api ?: LISUN_AI_Writer_AI_Provider::factory('deepseek', $settings->get_all());
        }

        return $api;
    }

    /**
     * 为指定产品生成文章
     */
    public function generate($product_id, $language = '', $status = '', $generated_by = 'manual', $options = array()) {
        $settings = new LISUN_AI_Writer_Settings();
        if (empty($language)) $language = $settings->get_default_language();
        if (empty($status))   $status   = $settings->get_default_status();

        $start_time = microtime(true);

        LISUN_AI_Writer_Logger::info(
            "开始生成文章: product_id={$product_id}, language={$language}, status={$status}, by={$generated_by}",
            array('product_id' => $product_id)
        );

        // 1. 获取产品数据
        $product = $this->product_fetcher->get_product($product_id);
        if (!$product) {
            LISUN_AI_Writer_Logger::error(
                "产品未找到或未发布: product_id={$product_id}",
                array('product_id' => $product_id)
            );
            return new WP_Error('product_not_found',
                sprintf(__('未找到产品 #%d。', 'lisun-ai-writer'), $product_id));
        }

        LISUN_AI_Writer_Logger::debug(
            "产品数据已获取: title={$product['title']}, model=" . ($product['model'] ?? 'N/A'),
            array('product_id' => $product_id)
        );

        // 2. 获取 SEO 关键词：产品级优先，否则从所属分组收集 → 随机选一个
        $all_keywords = array();
        $product_kw = get_post_meta($product_id, '_lisun_ai_keywords', true) ?: '';
        if (!empty($product_kw)) {
            // 产品级关键词（逗号分隔）
            $all_keywords = array_map('trim', explode(',', $product_kw));
        } else {
            // 从所属分组收集关键词
            $groups = LISUN_AI_Writer_Product_Group::get_groups_for_product($product_id);
            foreach ($groups as $g) {
                if (!empty($g['keywords'])) {
                    $kw_parts = array_map('trim', explode(',', $g['keywords']));
                    $all_keywords = array_merge($all_keywords, $kw_parts);
                }
            }
        }
        // 去重 + 过滤空值 + 随机选一个
        $all_keywords = array_unique(array_filter($all_keywords));
        $keywords = !empty($all_keywords) ? $all_keywords[array_rand($all_keywords)] : '';

        if ($keywords) {
            LISUN_AI_Writer_Logger::debug(
                "SEO 关键词: 从 " . count($all_keywords) . " 个中随机选中 [" . $keywords . "]",
                array('product_id' => $product_id)
            );
        }

        // 3. 构建 Prompt（注入产品图 URL + 关键词）
        $word_range = $settings->get_article_word_range();
        $image_url  = $product['image_url'] ?? '';
        $video_url  = $product['video_url'] ?? '';
        $video_thumb = $product['video_thumb'] ?? '';
        $video_platform = $product['video_platform'] ?? '';
        $system_prompt = $this->prompt_builder->build_system_prompt($language);
        $user_prompt   = $this->prompt_builder->build_user_prompt($product, $language, array(
            'word_min'        => $word_range['min'],
            'word_max'        => $word_range['max'],
            'keywords'        => $keywords,
            'image_url'       => $image_url,
            'video_url'       => $video_url,
            'video_thumb'     => $video_thumb,
            'video_platform'  => $video_platform,
            'custom_template' => $settings->get_custom_prompt_template(),
        ));

        LISUN_AI_Writer_Logger::debug(
            "Prompt 已构建: system=" . mb_strlen($system_prompt) . "chars, user=" . mb_strlen($user_prompt) . "chars",
            array('product_id' => $product_id)
        );

        // 3. 调用 API（参数优先级：分组 > 全局设置 > 默认值）
        $max_tokens_est = max(4096, (int) ceil($word_range['max'] * 3.5));
        $temperature = $options['temperature'] ?? $settings->get('default_temperature', 0.8);
        $top_p       = $options['top_p'] ?? $settings->get('default_top_p', 1.0);
        $max_tokens  = $options['max_tokens'] ?? $settings->get('default_max_tokens', $max_tokens_est);

        $model = $options['model'] ?? null;
        $provider = $options['provider'] ?? null;

        $api = $this->resolve_api($provider);
        $api_options = array(
            'max_tokens'  => (int) $max_tokens,
            'temperature' => (float) $temperature,
            'top_p'       => (float) $top_p,
        );
        // 分组级 Model 覆盖（优先级：分组 > 全局默认）
        if (!empty($model)) {
            $api_options['model'] = $model;
        }

        $result = $api->generate_article($system_prompt, $user_prompt, $api_options);

        if (is_wp_error($result)) {
            LISUN_AI_Writer_Logger::error(
                "API 调用失败: {$result->get_error_message()}",
                array('product_id' => $product_id)
            );
            return $result;
        }

        $tokens = $result['usage']['total_tokens'] ?? 0;
        LISUN_AI_Writer_Logger::info(
            "API 调用成功: tokens={$tokens}, title=" . mb_substr($result['title'], 0, 50),
            array('product_id' => $product_id, 'tokens' => $tokens)
        );

        // 3b. 替换占位符（图片 + 视频）
        // 图片：{{PRODUCT_IMAGE}} → 实际 URL
        if ($image_url && strpos($result['content'], '{{PRODUCT_IMAGE}}') !== false) {
            $result['content'] = str_replace('{{PRODUCT_IMAGE}}', esc_url($image_url), $result['content']);
            LISUN_AI_Writer_Logger::debug('图片占位符已替换', array('product_id' => $product_id));
        }
        // 视频：{{PRODUCT_VIDEO_EMBED}} → 实际嵌入 HTML
        if ($video_url && strpos($result['content'], '{{PRODUCT_VIDEO_EMBED}}') !== false) {
            if ($video_platform === 'youtube') {
                $embed_html = LISUN_AI_Writer_Prompt_Builder::build_youtube_embed($video_url, $video_thumb, true);
            } elseif ($video_platform === 'bilibili') {
                $embed_html = '<p><iframe style="width:100%;height:540px;max-width:100%" src="' . esc_url($video_url) . '" frameborder="no" scrolling="no" allowfullscreen="allowfullscreen"></iframe></p>';
            } else {
                // 未知平台：跳过替换，保留占位符原样（避免输出异常 HTML）
                $embed_html = null;
                LISUN_AI_Writer_Logger::warning('未知视频平台，跳过占位符替换', array('product_id' => $product_id, 'platform' => $video_platform));
            }
            if ($embed_html !== null) {
                $result['content'] = str_replace('{{PRODUCT_VIDEO_EMBED}}', $embed_html, $result['content']);
                LISUN_AI_Writer_Logger::debug('视频占位符已替换', array('product_id' => $product_id, 'platform' => $video_platform));
            }
        }

        // 4. 生成标题（fallback）
        if (empty($result['title'])) {
            $result['title'] = $this->generate_fallback_title($product, $language);
            LISUN_AI_Writer_Logger::warning(
                "API 未返回标题，使用回退标题: {$result['title']}",
                array('product_id' => $product_id)
            );
        }

        // 5. 创建文章（传入关键词用于内链）
        $post_id = LISUN_AI_Writer_Post_Type::create_article(
            $result['title'],
            $result['content'],
            $product_id,
            $language,
            $status,
            $generated_by,
            $result['usage'],
            null,     // category_id — 自动选第一个
            null,     // cover_image_id — 自动从产品取
            $keywords // focus_keyword → 正文中第一个/最后一个出现处加产品链接
        );

        if (is_wp_error($post_id)) {
            LISUN_AI_Writer_Logger::error(
                "文章创建失败: {$post_id->get_error_message()}",
                array('product_id' => $product_id)
            );
            return $post_id;
        }

        // 6. SEO 元数据生成（可选，默认启用）
        $seo_enabled = $settings->get('seo_metadata_enabled', true);
        if ($seo_enabled) {
            try {
                $seo_generator = new LISUN_AI_Writer_SEO_Generator($api);
                $seo_result = $seo_generator->generate_metadata(
                    $post_id,
                    $result['title'],
                    $result['content'],
                    $keywords,
                    $language
                );
                if (is_wp_error($seo_result)) {
                    LISUN_AI_Writer_Logger::warning(
                        "SEO 元数据生成失败: {$seo_result->get_error_message()}",
                        array('post_id' => $post_id)
                    );
                } else {
                    LISUN_AI_Writer_Logger::info(
                        "SEO 元数据已生成: meta_title=" . ($seo_result['meta_title'] ?? 'N/A'),
                        array('post_id' => $post_id)
                    );
                }
            } catch (Exception $e) {
                LISUN_AI_Writer_Logger::warning("SEO 生成异常: {$e->getMessage()}");
            }
        }

        $elapsed = round(microtime(true) - $start_time, 2);
        LISUN_AI_Writer_Logger::info(
            "文章生成完成: post_id={$post_id}, product={$product['title']}, lang={$language}, elapsed={$elapsed}s",
            array('product_id' => $product_id, 'post_id' => $post_id, 'tokens' => $tokens)
        );

        return array(
            'product_id' => $product_id,
            'post_id'    => $post_id,
            'title'      => $result['title'],
            'product'    => $product['title'],
            'language'   => $language,
            'status'     => $status,
            'usage'      => $result['usage'],
            'edit_url'   => get_edit_post_link($post_id, 'raw'),
            'view_url'   => get_permalink($post_id),
        );
    }

    /**
     * Cron 生成：获取下一个待处理产品并生成（旧全局模式，保留向后兼容）
     */
    public function generate_next_for_cron() {
        $settings = new LISUN_AI_Writer_Settings();
        $language = $settings->get_default_language();
        $status   = $settings->get_default_status();

        $product = $this->product_fetcher->get_next_unprocessed_product($language);

        if (!$product) {
            LISUN_AI_Writer_Logger::info('Cron: 组内产品已全部生成完毕（仅轮询已分组产品）');
            return null;
        }

        return $this->generate($product['id'], $language, $status, 'cron');
    }

    /**
     * 分组独立调度：处理指定分组内的下一个待处理产品
     *
     * @param object $group    分组对象
     * @param string $language
     * @param string $status
     * @return array|null|WP_Error
     */
    public function generate_next_for_group($group, $language = '', $status = '') {
        $settings = new LISUN_AI_Writer_Settings();
        if (empty($language)) $language = $settings->get_default_language();
        if (empty($status))   $status   = $settings->get_default_status();

        $product = $this->product_fetcher->get_next_unprocessed_product_in_group(
            (int) $group->id,
            $language
        );

        if (!$product) {
            LISUN_AI_Writer_Logger::info(
                "分组 {$group->name} 内产品已全部生成完毕，重新轮询",
                array('group_id' => $group->id)
            );
            return null;
        }

        LISUN_AI_Writer_Logger::info(
            "分组调度: group={$group->name}, product={$product['title']}",
            array('group_id' => $group->id, 'product_id' => $product['id'])
        );

        // 分组级别的 AI 参数覆盖
        $options = array();
        if (!empty($group->ai_temperature)) $options['temperature'] = (float) $group->ai_temperature;
        if (!empty($group->ai_top_p))       $options['top_p']       = (float) $group->ai_top_p;
        if (!empty($group->ai_max_tokens))  $options['max_tokens']  = (int) $group->ai_max_tokens;
        if (!empty($group->ai_provider))    $options['provider']    = $group->ai_provider;
        if (!empty($group->ai_model))       $options['model']       = $group->ai_model;

        return $this->generate($product['id'], $language, $status, 'cron', $options);
    }

    /**
     * 按分组批量生成
     *
     * @param int    $group_id
     * @param string $language
     * @param string $status
     * @return array ['success' => int, 'failed' => int, 'skipped' => int]
     */
    public function generate_by_group($group_id, $language = '', $status = '') {
        $product_ids = LISUN_AI_Writer_Product_Group::get_product_ids($group_id);
        $group = LISUN_AI_Writer_Product_Group::get($group_id);

        LISUN_AI_Writer_Logger::info(
            "开始批量生成: group={$group->name}, products=" . count($product_ids),
            array('product_id' => 0)
        );

        $counts = array('success' => 0, 'failed' => 0, 'skipped' => 0);

        $processed = $this->product_fetcher->get_processed_product_ids($language);

        foreach ($product_ids as $pid) {
            if (in_array($pid, $processed)) {
                $counts['skipped']++;
                continue;
            }

            $result = $this->generate($pid, $language, $status, 'manual');
            if (is_wp_error($result)) {
                $counts['failed']++;
            } else {
                $counts['success']++;
            }
        }

        LISUN_AI_Writer_Logger::info(
            "批量生成完成: success={$counts['success']}, failed={$counts['failed']}, skipped={$counts['skipped']}"
        );

        return $counts;
    }

    private function generate_fallback_title($product, $language) {
        if ('en' === $language) {
            return implode(' — ', array_filter(array(
                $product['lisun_cats']['category_name'] ?? '',
                $product['title'],
                'Testing Solution by LISUN',
            )));
        }
        return implode(' | ', array_filter(array(
            $product['lisun_cats']['category_name'] ?? '',
            $product['title'],
            '检测方案与应用',
        )));
    }
}
