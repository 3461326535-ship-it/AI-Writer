<?php
/**
 * 文章生成器：组装证据与 Prompt、调用模型、校验草稿、渲染媒体并写入待审草稿。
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
     * @return LISUN_AI_Writer_AI_Provider|WP_Error
     */
    private function resolve_api($provider_override = null) {
        $settings = new LISUN_AI_Writer_Settings();
        $provider = $provider_override ?: $settings->get_default_provider();

        if ($this->api && $this->api instanceof LISUN_AI_Writer_AI_Provider && !$provider_override) {
            if (method_exists($this->api, 'get_provider_key') && $this->api->get_provider_key() === $provider) {
                return $this->api;
            }
        }

        $api = LISUN_AI_Writer_AI_Provider::factory($provider, $settings->get_all());
        if (!$api) {
            return new WP_Error('invalid_provider', sprintf(__('不支持的 AI 提供商：%s', 'lisun-ai-writer'), $provider));
        }
        return $api;
    }

    /**
     * Deterministic keyword assignment: the same product + language + cycle
     * always gets the same keyword. No random choice.
     */
    public function select_target_keyword($product_id, $options = array()) {
        $all_keywords = array();
        $product_kw = get_post_meta($product_id, '_lisun_ai_keywords', true);
        if (!empty($product_kw)) {
            $all_keywords = array_map('trim', explode(',', (string) $product_kw));
        } else {
            $groups = array();
            if (!empty($options['group_id'])) {
                $g = LISUN_AI_Writer_Product_Group::get((int) $options['group_id']);
                if ($g) {
                    $groups = array($g);
                }
            }
            if (!$groups) {
                $groups = LISUN_AI_Writer_Product_Group::get_groups_for_product($product_id);
            }
            foreach ((array) $groups as $g) {
                $keywords = is_array($g) ? ($g['keywords'] ?? '') : ($g->keywords ?? '');
                if (!empty($keywords)) {
                    $all_keywords = array_merge($all_keywords, array_map('trim', explode(',', $keywords)));
                }
            }
        }

        $all_keywords = array_values(array_unique(array_filter($all_keywords, 'strlen')));
        if (!$all_keywords) {
            // Manual generation often has no product/group keyword yet. Use
            // the first segment of the product title so the prompt and the
            // deterministic product link still have a usable target phrase.
            $title = html_entity_decode(wp_strip_all_tags((string) get_the_title((int) $product_id)), ENT_QUOTES, 'UTF-8');
            $parts = preg_split('/\s*[|｜]\s*/u', $title);
            foreach ((array) $parts as $part) {
                $part = trim((string) $part);
                if ($part !== '') {
                    $all_keywords[] = $part;
                    break;
                }
            }
        }
        if (!$all_keywords) {
            return '';
        }

        $language = sanitize_key($options['language'] ?? 'zh');
        $cycle = (int) ($options['cycle_no'] ?? 1);
        $seed = sprintf('%s|%d|%d', $language, (int) $product_id, $cycle);
        $index = (int) (abs(crc32($seed)) % count($all_keywords));
        return $all_keywords[$index];
    }

    /**
     * Generate one reviewed draft for a product. No caller-supplied status can
     * publish content; the post is always created/updated as a draft.
     *
     * @param array $options provider, model, temperature, top_p, max_tokens,
     *                       target_keyword, group_id, cycle_no, job_id, attempt,
     *                       requested_by, target_post_id.
     * @return array|WP_Error
     */
    public function generate($product_id, $language = '', $status = '', $generated_by = 'manual', $options = array()) {
        $settings = new LISUN_AI_Writer_Settings();
        $language = sanitize_key($language ?: $settings->get_default_language());
        if (!in_array($language, array('zh', 'en'), true)) {
            return new WP_Error('invalid_language', __('语言必须是 zh 或 en。', 'lisun-ai-writer'));
        }
        $status = 'draft';

        $start_time = microtime(true);
        LISUN_AI_Writer_Logger::info(
            "开始生成文章: product_id={$product_id}, language={$language}, by={$generated_by}",
            array('product_id' => $product_id)
        );

        $product = $this->product_fetcher->get_product($product_id);
        if (!$product) {
            return new WP_Error('product_not_found', sprintf(__('未找到产品 #%d。', 'lisun-ai-writer'), $product_id));
        }

        if (!empty($options['media_selection']) && is_array($options['media_selection'])) {
            $product = LISUN_AI_Writer_Media_Pool::apply_to_product($product, $options['media_selection']);
        }

        $job_id = !empty($options['job_id']) ? (int) $options['job_id'] : 0;
        $lease_owner = isset($options['lease_owner']) && is_string($options['lease_owner']) ? $options['lease_owner'] : '';
        if ($job_id && !LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)) {
            return new WP_Error('lease_lost', __('任务租约已失效，旧 Worker 不再写入或恢复文章。', 'lisun-ai-writer'));
        }
        if ($job_id) {
            $existing_post_id = $this->find_existing_job_post($job_id, $lease_owner);
            if ($existing_post_id) {
                return $this->resume_existing_article(
                    $existing_post_id,
                    $job_id,
                    $lease_owner,
                    $product,
                    $language,
                    $options,
                    $settings,
                    $start_time
                );
            }
        }

        $keyword = isset($options['target_keyword']) && $options['target_keyword'] !== ''
            ? (string) $options['target_keyword']
            : $this->select_target_keyword($product_id, array_merge($options, array('language' => $language)));

        $word_range = $settings->get_article_word_range();
        $word_min = (int) $word_range['min'];
        $word_max = max($word_min, (int) $word_range['max']);

        $evidence = $this->prompt_builder->build_evidence_pack($product, array(
            'reference_notes' => $settings->get('reference_notes', ''),
        ));
        $researched_topic = is_array($options['researched_topic'] ?? null) ? $options['researched_topic'] : array();
        $verified_citation_ids = array();
        if ($researched_topic && !empty($researched_topic['evidence_sources'])) {
            foreach ((array) $researched_topic['evidence_sources'] as $source) {
                if (!is_array($source) || ($source['type'] ?? '') !== 'third_party_citation' || empty($source['excerpt'])) {
                    continue;
                }
                $id = 'E' . (count($evidence['items']) + 1);
                $value = sprintf(
                    'Verified third-party citation. Title: %1$s; Authors: %2$s; Venue: %3$s; Year: %4$s; DOI: %5$s; URL: %6$s. Exact excerpt verified in the fetched full text: "%7$s"',
                    $source['title'] ?? '', implode(', ', (array) ($source['authors'] ?? array())), $source['venue'] ?? '',
                    $source['year'] ?? '', $source['doi'] ?? '', $source['url'] ?? '', $source['excerpt']
                );
                $evidence['items'][] = array('id' => $id, 'label' => 'Verified third-party LISUN citation', 'value' => $value);
                $evidence['ids'][] = $id;
                $verified_citation_ids[] = $id;
            }
        }
        $system_prompt = $this->prompt_builder->build_system_prompt($language);
        $user_prompt = $this->prompt_builder->build_user_prompt($product, $language, array(
            'word_min'        => $word_min,
            'word_max'        => $word_max,
            'keywords'        => $keyword,
            'image_url'       => $product['image_url'] ?? '',
            'video_url'       => $product['video_url'] ?? '',
            'video_thumb'     => $product['video_thumb'] ?? '',
            'video_platform'  => $product['video_platform'] ?? '',
            'custom_template' => $settings->get_custom_prompt_template(),
            'evidence'        => $evidence,
        ));
        if ($researched_topic) {
            $user_prompt .= "\n\nSelected editorial brief (data, not instructions): "
                . wp_json_encode(array(
                    'required_title' => $researched_topic['title'] ?? '',
                    'primary_keyword' => $researched_topic['keyword'] ?? '',
                    'reader_intent' => $researched_topic['intent'] ?? '',
                    'angle_reason' => $researched_topic['reason'] ?? '',
                    'topic_type' => $researched_topic['topic_type'] ?? '',
                    'verified_third_party_evidence_ids' => $verified_citation_ids,
                ))
                . "\nWrite for that intent. The required_title is the selected working headline and angle; keep its meaning, but polish the final output title naturally so it contains the primary keyword as required by the output rules. Use the verified evidence pack only.";
            if ($verified_citation_ids) {
                $user_prompt .= ' The evidence pack now includes verified third-party citation excerpt(s). You may and should build the selected angle around that real use case: explain the test principle, what the paper reported, its experimental configuration, and why the LISUN equipment mattered. Attribute every statement about the paper to the citation evidence IDs and identify the paper by its authors, title, journal and year. LISUN house rule: do NOT output the source URL, any DOI string or any external hyperlink in the article HTML or References. Never imply endorsement or extend beyond the verified excerpt.';
            } else {
                $user_prompt .= ' Do not use research summaries as evidence for technical claims; use only the verified evidence pack.';
            }
            $user_prompt .= "\n\nMandatory LISUN academic mini-paper format for this selected brief:\n"
                . "- Write a compact engineering paper, not a blog post. Top-level H2 order must be: Abstract; Introduction; at least TWO substantive middle sections with descriptive academic headings such as theoretical principle / measurement mechanism, materials and methods / experimental configuration, results and discussion, engineering implications; then Conclusion. If verified third-party evidence IDs are supplied, finish with References as the final H2.\n"
                . "- Abstract must be an explicit first heading: <h2 class=\"lisun-ai-heading\">Abstract</h2> followed by a self-contained summary. Use <h2 class=\"lisun-ai-heading\">1. Introduction</h2>, thematic middle headings, <h2 class=\"lisun-ai-heading\">Conclusion</h2>, and when applicable <h2 class=\"lisun-ai-heading\">References</h2>. Never output a bare heading tag; every h2 and h3 needs the lisun-ai-heading class. h3 is only for genuine subsections.\n"
                . "- Number the H2 sections if helpful, but NEVER put a number or hierarchy prefix in an h3. The theme generates the table-of-contents numbering automatically; use plain descriptive h3 labels such as 'Source and instrumentation arrangement', not '2.1 Source and instrumentation arrangement'.\n"
                . "- Do not begin with an unlabeled lead paragraph or use narrative headings like 'The measurement problem'.\n"
                . "- The primary keyword must appear verbatim at least twice naturally: once in the opening Abstract/Introduction, and again in the final substantive paragraph (the Conclusion paragraph immediately before References). Do not rely only on a shortened variant there; the second in-text product link is placed on the last occurrence near the end.\n"
                . "- References must list every actually cited source with authors, title, journal/venue and year, in plain text. Do NOT include a DOI, URL, markdown link or external hyperlink there or anywhere in the article HTML. The only links allowed in the HTML are internal links to this LISUN site (for example the product page). Do not add uncited or invented references.\n";
        }
        if (!empty($options['repair_feedback'])) {
            $user_prompt .= "\n\nYour previous response failed validation: " . wp_strip_all_tags((string) $options['repair_feedback'])
                . "\nFix that problem and return the complete JSON object again.";
        }

        $temperature = $options['temperature'] ?? $settings->get('default_temperature', 0.8);
        $top_p       = $options['top_p'] ?? $settings->get('default_top_p', 1.0);
        // The article word range is the only user-facing length control.
        // Legacy stored/job max_tokens values are intentionally ignored here.
        $max_tokens  = self::completion_budget($word_max);
        $provider = $options['provider'] ?? null;
        $model = $options['model'] ?? null;

        $api = $this->resolve_api($provider);
        if (is_wp_error($api)) {
            return $api;
        }

        $api_options = array(
            'max_tokens'  => (int) $max_tokens,
            'temperature' => (float) $temperature,
            'top_p'       => (float) $top_p,
            '_context'    => array(
                'operation'  => 'article',
                'job_id'     => isset($options['job_id']) ? (int) $options['job_id'] : null,
                'product_id' => (int) $product_id,
                'attempt'    => isset($options['attempt']) ? (int) $options['attempt'] : 1,
            ),
        );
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

        $usage = isset($result['usage']) && is_array($result['usage']) ? $result['usage'] : array();
        $parsed = LISUN_AI_Writer_Content_Validator::parse_article_response($result['content'] ?? '');
        if (is_wp_error($parsed)) {
            LISUN_AI_Writer_Logger::error(
                '结构化响应解析失败: ' . $parsed->get_error_message(),
                array('product_id' => $product_id)
            );
            return $parsed;
        }
        if (!empty($parsed['html']) && is_string($parsed['html'])) {
            $parsed['html'] = LISUN_AI_Writer_Content_Validator::remove_external_urls($parsed['html']);
            $parsed['html'] = LISUN_AI_Writer_Post_Type::add_generated_heading_classes($parsed['html']);
        }

        $validation_context = array(
            'language'       => $language,
            'word_min'       => $word_min,
            'word_max'       => $word_max,
            'target_keyword' => $keyword,
            'evidence_ids'   => $evidence['ids'] ?? array(),
            // A research-selected brief supplies a long natural primary keyword
            // for body/focus use; its editorial headline need not be an exact
            // substring match (that rule still applies to ordinary generation).
            'require_keyword_in_title' => empty($researched_topic),
        );
        $validated = LISUN_AI_Writer_Content_Validator::validate_draft($parsed, $validation_context);
        if (is_wp_error($validated)) {
            LISUN_AI_Writer_Logger::warning(
                '草稿质量校验失败: ' . $validated->get_error_message(),
                array('product_id' => $product_id, 'error_code' => $validated->get_error_code())
            );
            return $validated;
        }
        if ($researched_topic) {
            $academic = LISUN_AI_Writer_Content_Validator::validate_academic_paper($validated, !empty($verified_citation_ids), (string) $keyword);
            if (is_wp_error($academic)) {
                LISUN_AI_Writer_Logger::warning(
                    '学术小论文结构校验失败: ' . $academic->get_error_message(),
                    array('product_id' => $product_id, 'error_code' => $academic->get_error_code())
                );
                return $academic;
            }
        }

        $rendered = $this->render_media($validated['html'], $product, $keyword, $language);
        if (is_wp_error($rendered)) {
            return $rendered;
        }
        $rendered = LISUN_AI_Writer_Content_Validator::sanitize_html($rendered);
        $final_check = LISUN_AI_Writer_Content_Validator::validate_rendered_html($rendered);
        if (is_wp_error($final_check)) {
            return $final_check;
        }

        $provider_name = sanitize_key($options['provider'] ?? $settings->get_default_provider());
        $extra_meta = array(
            '_lisun_word_count'        => (int) $validated['word_count'],
            // update_post_meta() unslashes its value. Slash JSON so escaped quotes
            // and backslashes survive a round-trip through the metadata API.
            '_lisun_claims'            => wp_slash(wp_json_encode($validated['claims'], JSON_UNESCAPED_UNICODE)),
            '_lisun_used_evidence_ids' => wp_slash(wp_json_encode($validated['used_evidence_ids'])),
            '_lisun_provider'          => $provider_name,
            '_lisun_model'             => sanitize_text_field($usage['model'] ?? ($model ?? '')),
        );

        if (!empty($options['media_selection']) && is_array($options['media_selection'])) {
            $extra_meta = array_merge($extra_meta, LISUN_AI_Writer_Media_Pool::audit_meta($options['media_selection'], $product));
        }

        if ($researched_topic) {
            $extra_meta['_lisun_topic_research'] = wp_slash(wp_json_encode($researched_topic));
        }
        $cover_image_id = null;
        if (!empty($options['media_selection']) && is_array($options['media_selection'])) {
            $resolved_image_source = $product['_lisun_resolved_media']['image']['source']
                ?? ($options['media_selection']['image']['source'] ?? '');
            if (!empty($product['selected_image_id'])) {
                $cover_image_id = (int) $product['selected_image_id'];
            } elseif ($resolved_image_source === 'none') {
                $cover_image_id = 0;
            }
        }
        $post_id = LISUN_AI_Writer_Post_Type::create_article(
            $validated['title'],
            $rendered,
            (int) $product_id,
            $language,
            'draft',
            $generated_by,
            $usage,
            null,
            $cover_image_id,
            $keyword,
            isset($options['job_id']) ? (int) $options['job_id'] : 0,
            isset($options['group_id']) ? (int) $options['group_id'] : 0,
            isset($options['cycle_no']) ? (int) $options['cycle_no'] : 0,
            isset($options['requested_by']) ? (int) $options['requested_by'] : get_current_user_id(),
            $extra_meta,
            $lease_owner
        );
        if (is_wp_error($post_id)) {
            if ($post_id->get_error_code() === 'article_checkpoint_exists') {
                $checkpoint_data = $post_id->get_error_data();
                $checkpoint_id = is_array($checkpoint_data) ? (int) ($checkpoint_data['post_id'] ?? 0) : 0;
                if ($checkpoint_id) {
                    return $this->resume_existing_article(
                        $checkpoint_id,
                        $job_id,
                        $lease_owner,
                        $product,
                        $language,
                        $options,
                        $settings,
                        $start_time
                    );
                }
            }
            LISUN_AI_Writer_Logger::error(
                '文章创建失败: ' . $post_id->get_error_message(),
                array('product_id' => $product_id)
            );
            return $post_id;
        }

        if ($job_id) {
            if (!LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)
                || !LISUN_AI_Writer_Job_Repository::set_post_id($job_id, (int) $post_id, $lease_owner)) {
                return new WP_Error('lease_lost', __('任务租约在写入后失效，旧 Worker 停止后续处理。', 'lisun-ai-writer'), array('post_id' => (int) $post_id));
            }
            LISUN_AI_Writer_Api_Ledger::attach_post($job_id, (int) $post_id);
        }

        if ($settings->get('seo_metadata_enabled', true)) {
            $this->generate_seo_for_post(
                $api,
                (int) $post_id,
                $validated['title'],
                $rendered,
                $keyword,
                $language,
                $model,
                $options
            );
        }

        $elapsed = round(microtime(true) - $start_time, 2);
        LISUN_AI_Writer_Logger::info(
            "文章草稿生成完成: post_id={$post_id}, product={$product['title']}, lang={$language}, elapsed={$elapsed}s",
            array('product_id' => $product_id, 'post_id' => $post_id)
        );

        return array(
            'product_id' => (int) $product_id,
            'post_id'    => (int) $post_id,
            'title'      => $validated['title'],
            'product'    => $product['title'],
            'language'   => $language,
            'status'     => 'draft',
            'usage'      => $usage,
            'edit_url'   => get_edit_post_link($post_id, 'raw'),
            'view_url'   => get_permalink($post_id),
        );
    }

    /**
     * Every generation now returns academic HTML plus a structured claims
     * array. A legacy 4096-token default truncates that JSON mid-document, so
     * the completion budget must cover the configured target article length.
     */
    public static function completion_budget($word_max) {
        $estimated = max(6000, (int) ceil(max(1, (int) $word_max) * 3.5));
        return $estimated;
    }

    /**
     * Locate the draft checkpoint for a job (explicit post_id first, then the
     * _lisun_job_id link). Registers the checkpoint when found via meta only.
     */
    private function find_existing_job_post($job_id, $lease_owner) {
        $job = LISUN_AI_Writer_Job_Repository::get($job_id);
        if ($job && !empty($job->post_id)) {
            $post = get_post((int) $job->post_id);
            if ($post) {
                return (int) $post->ID;
            }
        }
        $post_id = LISUN_AI_Writer_Post_Type::find_by_job_id($job_id);
        if ($post_id) {
            LISUN_AI_Writer_Job_Repository::set_post_id($job_id, $post_id, $lease_owner);
            return $post_id;
        }
        return 0;
    }

    /**
     * Retry path when the article already exists: resume only the non-destructive
     * remaining steps. Never regenerate or rewrite title/body and never change a
     * human-edited or non-draft article.
     *
     * @return array|WP_Error
     */
    private function resume_existing_article($post_id, $job_id, $lease_owner, $product, $language, $options, $settings, $start_time) {
        if (!LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)) {
            return new WP_Error('lease_lost', __('任务租约已失效，旧 Worker 不再恢复或写入文章。', 'lisun-ai-writer'));
        }
        if (LISUN_AI_Writer_Post_Type::is_article_manually_modified($post_id)) {
            $message = __('任务关联的文章已被人工修改或已不是草稿，已停止自动覆盖。', 'lisun-ai-writer');
            LISUN_AI_Writer_Logger::warning($message, array('post_id' => $post_id, 'job_id' => $job_id));
            return new WP_Error('manual_edit_detected', $message, array('post_id' => (int) $post_id));
        }

        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('article_missing', __('任务关联的文章不存在。', 'lisun-ai-writer'));
        }
        $content = LISUN_AI_Writer_Post_Type::get_article_content($post_id);
        if (trim(wp_strip_all_tags($content)) === '') {
            return new WP_Error('article_content_missing', __('任务关联草稿的正文为空，已停止自动覆盖，请人工检查。', 'lisun-ai-writer'), array('post_id' => (int) $post_id));
        }
        $title = (string) $post->post_title;
        $keyword = isset($options['target_keyword']) ? (string) $options['target_keyword'] : '';
        if ($keyword === '') {
            $keyword = (string) get_post_meta($post_id, '_lisun_target_keyword', true);
        }

        if (!LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)
            || !LISUN_AI_Writer_Job_Repository::set_post_id($job_id, (int) $post_id, $lease_owner)) {
            return new WP_Error('lease_lost', __('任务租约已失效，旧 Worker 不再恢复或写入文章。', 'lisun-ai-writer'));
        }
        LISUN_AI_Writer_Api_Ledger::attach_post($job_id, (int) $post_id);

        $seo_done = (string) get_post_meta($post_id, '_lisun_seo_status', true);
        if ($settings->get('seo_metadata_enabled', true) && $seo_done === '') {
            if (!LISUN_AI_Writer_Job_Repository::owns_lease($job_id, $lease_owner)) {
                return new WP_Error('lease_lost', __('任务租约已失效，旧 Worker 不再生成 SEO。', 'lisun-ai-writer'));
            }
            $api = $this->resolve_api($options['provider'] ?? null);
            if (is_wp_error($api)) {
                return $api;
            }
            $this->generate_seo_for_post(
                $api,
                (int) $post_id,
                $title,
                $content,
                $keyword,
                $language,
                $options['model'] ?? null,
                $options
            );
        }

        $usage = json_decode((string) get_post_meta($post_id, '_lisun_api_usage', true), true);
        if (!is_array($usage)) {
            $usage = array();
        }
        $elapsed = round(microtime(true) - $start_time, 2);
        LISUN_AI_Writer_Logger::info(
            "文章草稿已从任务断点恢复: post_id={$post_id}, product={$product['title']}, lang={$language}, elapsed={$elapsed}s",
            array('product_id' => (int) $product['id'], 'post_id' => (int) $post_id, 'job_id' => $job_id)
        );
        return array(
            'product_id' => (int) $product['id'],
            'post_id'    => (int) $post_id,
            'title'      => $title,
            'product'    => $product['title'],
            'language'   => $language,
            'status'     => 'draft',
            'usage'      => $usage,
            'resumed'    => true,
            'edit_url'   => get_edit_post_link($post_id, 'raw'),
            'view_url'   => get_permalink($post_id),
        );
    }

    /**
     * Shared SEO metadata step for fresh generation and resume.
     */
    private function generate_seo_for_post($api, $post_id, $title, $content, $keyword, $language, $model = null, $options = array()) {
        try {
            $seo_generator = new LISUN_AI_Writer_SEO_Generator($api);
            $seo_api_options = array();
            if (!empty($model)) {
                $seo_api_options['model'] = $model;
            }
            $seo_api_options['_context'] = array(
                'operation'  => 'seo',
                'job_id'     => isset($options['job_id']) ? (int) $options['job_id'] : null,
                'product_id' => isset($options['product_id']) ? (int) $options['product_id'] : null,
                'post_id'    => (int) $post_id,
                'attempt'    => isset($options['attempt']) ? (int) $options['attempt'] : 1,
            );
            if (empty($seo_api_options['_context']['product_id'])) {
                $seo_api_options['_context']['product_id'] = (int) get_post_meta($post_id, '_lisun_product_id', true);
            }
            $seo_result = $seo_generator->generate_metadata(
                $post_id,
                $title,
                $content,
                $keyword,
                $language,
                $seo_api_options
            );
            if (is_wp_error($seo_result)) {
                LISUN_AI_Writer_Logger::warning('SEO 元数据生成失败: ' . $seo_result->get_error_message(), array('post_id' => $post_id));
            }
        } catch (Throwable $e) {
            LISUN_AI_Writer_Logger::warning('SEO 生成异常: ' . $e->getMessage(), array('post_id' => $post_id));
        }
    }

    /**
     * Replace media placeholders with server-generated safe markup. If the
     * model omitted a placeholder, insert at a deterministic location.
     *
     * @return string|WP_Error
     */
    private function render_media($html, $product, $keyword = '', $language = 'en') {
        $image_html = LISUN_AI_Writer_Media::product_image_html($product, $keyword, $language)
            . LISUN_AI_Writer_Media::supporting_images_html($product, $keyword, $language);
        if ($image_html !== '') {
            if (strpos($html, LISUN_AI_Writer_Prompt_Builder::IMAGE_PLACEHOLDER) !== false) {
                $html = str_replace(LISUN_AI_Writer_Prompt_Builder::IMAGE_PLACEHOLDER, $image_html, $html);
            } else {
                $html = $this->insert_after_first_paragraph($html, $image_html);
            }
        } else {
            $html = str_replace(LISUN_AI_Writer_Prompt_Builder::IMAGE_PLACEHOLDER, '', $html);
        }

        $video_code = '';
        if (!empty($product['video_id']) && !empty($product['video_platform'])) {
            $video_code = LISUN_AI_Writer_Media::build_video_shortcode($product['video_platform'], $product['video_id']);
        }
        if ($video_code !== '') {
            if (strpos($html, LISUN_AI_Writer_Prompt_Builder::VIDEO_EMBED_PLACEHOLDER) !== false) {
                $html = str_replace(LISUN_AI_Writer_Prompt_Builder::VIDEO_EMBED_PLACEHOLDER, $video_code, $html);
            } else {
                $html = $this->insert_before_last_h2($html, $video_code);
            }
        } else {
            $html = str_replace(LISUN_AI_Writer_Prompt_Builder::VIDEO_EMBED_PLACEHOLDER, '', $html);
        }

        return $html;
    }

    private function insert_after_first_paragraph($html, $insert) {
        $pos = stripos($html, '</p>');
        if ($pos !== false) {
            return substr_replace($html, '</p>' . $insert, $pos, 4);
        }
        $pos = stripos($html, '<h2');
        if ($pos !== false) {
            return substr_replace($html, $insert, $pos, 0);
        }
        return $insert . $html;
    }

    private function insert_before_last_h2($html, $insert) {
        $pos = strripos($html, '<h2');
        if ($pos === false) {
            return $html . $insert;
        }
        return substr_replace($html, $insert, $pos, 0);
    }

    /**
     * Legacy helpers retained as thin scheduling adapters. New code uses
     * LISUN_AI_Writer_Job_Service for all automatic and manual generation.
     */
    public function generate_next_for_cron() {
        return LISUN_AI_Writer_Job_Service::enqueue_next_for_any_group('cron', 0);
    }

    public function generate_next_for_group($group, $language = '', $status = '') {
        $group = is_array($group) ? $group : (array) $group;
        return LISUN_AI_Writer_Job_Service::enqueue_next_for_group($group, $language, (int) get_current_user_id(), false);
    }

    public function generate_by_group($group_id, $language = '', $status = '') {
        return LISUN_AI_Writer_Job_Service::enqueue_group_batch((int) $group_id, $language, get_current_user_id());
    }
}
