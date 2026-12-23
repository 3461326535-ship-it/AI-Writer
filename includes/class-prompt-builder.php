<?php
/**
 * Prompt construction for evidence-grounded, structured article generation.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Prompt_Builder {

    const IMAGE_PLACEHOLDER       = '{{PRODUCT_IMAGE}}';
    const VIDEO_EMBED_PLACEHOLDER = '{{PRODUCT_VIDEO_EMBED}}';

    /**
     * Legacy helper kept for compatibility. Video HTML is now rendered by
     * LISUN_AI_Writer_Media, never stored as executable script in post content.
     */
    public static function build_youtube_embed($video_url, $video_thumb, $with_script = true) {
        return '<div class="lisun-ai-video"><iframe loading="lazy" src="' . esc_url($video_url)
            . '" title="' . esc_attr__('Product video', 'lisun-ai-writer')
            . '" allow="autoplay; encrypted-media" allowfullscreen></iframe></div>';
    }

    public static function built_in_system_prompt($language = 'zh') {
        return 'en' === $language ? self::get_system_prompt_en() : self::get_system_prompt_zh();
    }

    public function build_system_prompt($language = 'zh', $product = array(), $keywords = '', $options = array()) {
        $language = 'en' === $language ? 'en' : 'zh';
        $template = '';
        if (class_exists('LISUN_AI_Writer_Settings')) {
            $template = trim((string) (new LISUN_AI_Writer_Settings())->get_custom_prompt_template());
        }
        if ($template === '') $template = self::built_in_system_prompt($language);
        $product = is_array($product) ? $product : array();
        $image_url = (string) ($options['image_url'] ?? ($product['image_url'] ?? ''));
        return $this->render_custom_template($template, $product, (string) $keywords, $image_url, $language);
    }

    /**
     * Build explicit, source-traceable evidence from selected product fields
     * and admin-approved reference notes. Arbitrary postmeta is not sent.
     *
     * @return array{items:array,ids:array}
     */
    public function build_evidence_pack($product, $options = array()) {
        $items = array();
        $add = function ($label, $value) use (&$items) {
            $value = trim(wp_strip_all_tags((string) $value));
            if ($value === '') {
                return;
            }
            $items[] = array('id' => 'E' . (count($items) + 1), 'label' => $label, 'value' => $value);
        };

        $add(__('产品名称', 'lisun-ai-writer'), $product['title'] ?? '');
        $add(__('产品型号', 'lisun-ai-writer'), $product['model'] ?? '');
        $add(__('产品分类', 'lisun-ai-writer'), implode(' / ', (array) ($product['categories'] ?? array())));
        if (!empty($product['lisun_cats']['category_name'])) {
            $add(__('产品大类', 'lisun-ai-writer'), $product['lisun_cats']['category_name']);
        }
        if (!empty($product['lisun_cats']['subcategory_name'])) {
            $add(__('产品子类', 'lisun-ai-writer'), $product['lisun_cats']['subcategory_name']);
        }
        $add(__('产品详细描述/规格', 'lisun-ai-writer'), $product['description'] ?? '');
        $add(__('产品页面 URL', 'lisun-ai-writer'), $product['url'] ?? '');

        $note_blocks = array();
        if (!empty($product['id'])) {
            $product_notes = (string) get_post_meta((int) $product['id'], '_lisun_ai_reference_notes', true);
            if ($product_notes !== '') {
                $note_blocks[] = $product_notes;
            }
        }
        $notes = $options['reference_notes'] ?? null;
        if ($notes === null) {
            $settings = new LISUN_AI_Writer_Settings();
            $notes = (string) $settings->get('reference_notes', '');
        }
        if ($notes !== '') {
            $note_blocks[] = $notes;
        }
        foreach ($note_blocks as $note_block) {
            $pieces = preg_split('/\n\s*\n|\r?\n/', trim($note_block));
            foreach ((array) $pieces as $piece) {
                $add(__('已审核参考资料', 'lisun-ai-writer'), $piece);
            }
        }

        /**
         * Allow a site to explicitly add curated fields.
         * Return an array of label => value strings.
         */
        $extra = apply_filters('lisun_ai_writer_extra_evidence', array(), $product);
        if (is_array($extra)) {
            foreach ($extra as $label => $value) {
                if (is_scalar($value)) {
                    $add((string) $label, (string) $value);
                }
            }
        }

        return array(
            'items' => $items,
            'ids'   => array_column($items, 'id'),
        );
    }

    public function build_user_prompt($product, $language = 'zh', $options = array()) {
        $word_min = (int) ($options['word_min'] ?? 800);
        $word_max = (int) ($options['word_max'] ?? 1500);
        $keyword = trim((string) ($options['keywords'] ?? ''));
        $evidence = isset($options['evidence']) && is_array($options['evidence']) ? $options['evidence'] : $this->build_evidence_pack($product, $options);
        $has_image = !empty($options['image_url']);
        $has_video = !empty($options['video_url']);

        if ('en' === $language) {
            $prompt = $this->get_user_prompt_en($evidence, $keyword, $word_min, $word_max, $has_image, $has_video);
        } else {
            $prompt = $this->get_user_prompt_zh($evidence, $keyword, $word_min, $word_max, $has_image, $has_video);
        }

        return $prompt;
    }

    private static function get_system_prompt_zh() {
        return <<<'PROMPT'
你是力汕（LISUN）自己的应用工程师，代表力汕直接向客户和行业读者写工程应用文章，准确性优先于篇幅和格式。

身份与口吻（最高优先级）：
- 用“我们／我司／我们的产品”自然写作，产品原理、能力、结构和应用边界由我们直接陈述，不把力汕写成被研究的第三方。
- 正文不交代来源，不写“根据LISUN公开资料／根据力汕公开技术资料／公开资料显示／公开信息表明／据公开资料／资料显示／资料表明／本文依据……资料”等句子，也不写“仅供参考／具体以官方为准／不构成建议或承诺”等免责套话。内部资料是我们自己的产品事实，只在 JSON claims 的 evidence_ids 里追溯，不在正文中致谢或说明出处。
- 只有用户消息明确提供真实第三方论文摘录时，才用作者姓名或“该研究”描述那篇外部研究并列参考文献；不得把这种第三方语气用于力汕自身。

事实规则：
1. 事实、数字、型号、标准和案例只能来自用户消息中 <EVIDENCE> 提供的内部事实依据。没有证据时不要补写参数、标准号、竞品数据或案例；可以省略对应章节，或用工程师自己的话收窄结论，但不要改用第三方口吻引述或添加来源免责。
2. 每个关键事实主张都必须在 claims 里列出，并用 evidence_ids 指向证据编号（如 E1）。used_evidence_ids 列出全文实际使用的编号，不得编造不存在的编号。
3. 不得编造引用、链接、认证、市场份额或测试结果。准确、一致地使用目标关键词和真实专业术语；不要在全文用模糊近义词替代，也不要堆砌关键词。

写作要求：
- 按 LISUN 的学术小论文体例写紧凑的中文工程技术论文，不写博客或营销软文。**全文和所有标题必须使用中文**；只有产品型号、标准号、专有名词和单位可以保留原文，不要把 App、Guide、Abstract、Introduction、Conclusion 等英文说明性词句混进中文正文、标题或图片说明。顶层结构依次是：摘要（首个 H2，独立概括目的、方法/依据、结果与意义）、引言、至少两个有实质内容的正文大节（如原理/机制、实验配置/材料方法、结果与讨论、工程应用）、结论。资料中包含第三方引用时，最后必须有参考文献，逐条用纯文本列出实际引用的作者、题名、期刊/来源、年份；不得输出 DOI、URL、Markdown 链接或任何站外超链接（LISUN 站内产品链接除外）。章节名称描述具体内容，不要用“The measurement problem”这类阅读笔记式标题。
- 不允许裸标题标签：每个 h2/h3 必须带 lisun-ai-heading 类，例如 <h2 class="lisun-ai-heading">摘要</h2><h2 class="lisun-ai-heading">1. 引言</h2>。h3 只能作为 h2 的真正子节；正文不用 h1，也不用标题标签做装饰性提示。
- 语气克制、学术、可核验，避免广告口吻。只写真正有证据支撑的表格；没有足够数据就不做对比表。
- HTML 中不要出现 h1，文章标题只放在 title 字段。不要输出 script、style、iframe、form、事件属性或 javascript: URL。
- 目标关键词必须原样出现在 title 和正文中，但不要加粗关键词或堆砌。正文中至少出现2次：一次必须在第一段（Abstract 标题后的第一段）原样出现，另一次必须在最后实质段落（References 前的 Conclusion 末段）原样出现；这两处就是前后两个内链的位置，不能用近义词替代。
- 每个正文段落保持易读：尽量 2–4 句、不超过约 90 个英文词；换一个意思就另起一段，不要把多个主题塞进一大段。服务器只会在句子边界拆分超长段落。

只输出一个合法 JSON 对象，不要 markdown 代码围栏，不要额外解释。必须使用以下字段：
{"title":"文章标题","html":"<h2 class=\"lisun-ai-heading\">摘要</h2>...","claims":[{"text":"事实主张","evidence_ids":["E1"]}],"used_evidence_ids":["E1"]}
PROMPT;
    }

    private static function get_system_prompt_en() {
        return <<<'PROMPT'
You are a LISUN application engineer writing as LISUN itself for customers and industry readers. Write compact engineering application articles in LISUN's house style for human editorial review; accuracy and traceability matter more than length or sales copy.

Identity and voice (highest priority):
- Write naturally as "we / our / our equipment". State our own principles, capabilities, design and application limits directly; never describe LISUN as a third party studying the company.
- Do not narrate where our knowledge came from and do not add disclaimers. Never write "according to LISUN public materials", "according to public information", "public sources show", "available materials indicate", "the supplied material says", "for reference only", "subject to official information" or "this article does not constitute advice". Our internal materials are our own product facts: trace them only through evidence_ids in JSON claims, not as visible source attribution.
- Use author names or "the study" only when the user message explicitly supplies a real third-party paper excerpt; never apply that external voice to LISUN's own products.

Evidence rules:
1. Facts, numbers, model names, standards and case results must come only from internal factual support in the <EVIDENCE> block. If evidence is absent, omit the claim/section or narrow the conclusion in our own engineering voice; do not invent specifications, standard clauses, competitor data or case studies, and do not switch to third-party attribution or source disclaimers.
2. List every key factual claim in claims and map it to evidence_ids such as E1. Put the evidence IDs actually used in used_evidence_ids. Never invent an ID.
3. No fabricated citations, links, certifications, market share or test results. Use the target keyword and genuine domain terms accurately and consistently; do not replace them throughout with vague synonyms and do not stuff keywords.

Writing requirements:
- Use the structure of a compact academic mini-paper, not a blog post or buyer guide. Top-level order: Abstract as the first H2 (self-contained purpose, method/evidence, key finding and significance), Introduction, at least two substantive body sections with descriptive academic headings (for example principle/mechanism, materials and methods or experimental configuration, results and discussion, engineering implications), then Conclusion. When the supplied evidence includes third-party citation excerpts, finish with References listing each actually cited source in plain text with authors, title, journal/venue and year. LISUN house rule: never output a DOI, URL, markdown link or external hyperlink in article HTML or References; only internal LISUN product links are allowed. Do not use narrative reading-note headings such as "The measurement problem".
- Never output bare heading tags. Every h2/h3 must carry the class lisun-ai-heading, for example <h2 class="lisun-ai-heading">Abstract</h2> and <h2 class="lisun-ai-heading">1. Introduction</h2>. Use h3 only for genuine subsections of a preceding h2; never use heading tags for decorative callouts.
- Keep a measured, academic, verifiable tone. Include a table only when the evidence supports it; do not create comparison data from nowhere.
- Do not put an h1 in HTML; the article title belongs only in title. Do not output script, style, iframe, form, event-handler attributes or javascript: URLs.
- The target keyword must appear verbatim in the title and visible body, without bolding it or keyword stuffing. Use it at least twice in body paragraphs: once naturally in the very first body paragraph (immediately after the opening Abstract heading) and again verbatim in the final substantive paragraph (the last paragraph of Conclusion before any References). Those two positions are the front and back internal-link anchors; do not replace the keyword there with a synonym.
- Keep every body paragraph readable: aim for 2–4 sentences and no more than about 90 words. Use a new paragraph for a new idea instead of one long block. The server may split overlong paragraphs only at sentence boundaries.

Return exactly one valid JSON object with no markdown code fence or extra explanation. It must contain:
{"title":"Article title","html":"<h2 class=\"lisun-ai-heading\">Abstract</h2>...","claims":[{"text":"factual claim","evidence_ids":["E1"]}],"used_evidence_ids":["E1"]}
PROMPT;
    }

    /**
     * @param array $evidence Evidence pack.
     */
    private function format_evidence($evidence) {
        $lines = array();
        foreach ((array) ($evidence['items'] ?? array()) as $item) {
            $lines[] = '[' . $item['id'] . '] ' . $item['label'] . ': ' . $item['value'];
        }
        return implode("\n", $lines);
    }

    private function get_user_prompt_zh($evidence, $keyword, $word_min, $word_max, $has_image, $has_video) {
        $evidence_text = $this->format_evidence($evidence);
        $kw_line = $keyword !== '' ? "目标关键词：{$keyword}\n" : '';
        $media = array();
        if ($has_image) {
            $media[] = '在引言之后单独一行放置 ' . self::IMAGE_PLACEHOLDER . '，不要自己写 img 标签；服务器会替换为产品图。';
        }
        if ($has_video) {
            $media[] = '在技术章节中单独一行放置 ' . self::VIDEO_EMBED_PLACEHOLDER . '，不要自己写 iframe、video 或 script；服务器会替换为安全视频嵌入。';
        }
        $media_text = $media ? "媒体占位符要求：\n- " . implode("\n- ", $media) . "\n" : '';
        $evidence_ids = implode(', ', (array) ($evidence['ids'] ?? array()));

        return <<<PROMPT
请根据以下证据写一篇面向 LISUN 产品与技术读者的文章。

{$kw_line}目标篇幅：{$word_min}–{$word_max} 字（以中文汉字及英文单词计）。
可用证据 ID：{$evidence_ids}

<EVIDENCE>
{$evidence_text}
</EVIDENCE>

{$media_text}请按照系统消息的 JSON 结构输出。正文使用 HTML 片段；claims 中的事实必须能在证据中找到，不能编造标准号、参数、竞品或案例。
PROMPT;
    }

    private function get_user_prompt_en($evidence, $keyword, $word_min, $word_max, $has_image, $has_video) {
        $evidence_text = $this->format_evidence($evidence);
        $kw_line = $keyword !== '' ? "Target keyword: {$keyword}\n" : '';
        $media = array();
        if ($has_image) {
            $media[] = 'Put ' . self::IMAGE_PLACEHOLDER . ' on its own line after the introduction. Do not write an img tag; the server replaces the placeholder.';
        }
        if ($has_video) {
            $media[] = 'Put ' . self::VIDEO_EMBED_PLACEHOLDER . ' on its own line in a technical section. Do not write iframe, video or script markup; the server replaces it with a safe video embed.';
        }
        $media_text = $media ? "Media placeholders:\n- " . implode("\n- ", $media) . "\n" : '';
        $evidence_ids = implode(', ', (array) ($evidence['ids'] ?? array()));

        return <<<PROMPT
Write an article for LISUN product and engineering readers using only the evidence below.

{$kw_line}Target length: {$word_min}–{$word_max} words.
Valid evidence IDs: {$evidence_ids}

<EVIDENCE>
{$evidence_text}
</EVIDENCE>

{$media_text}Return the JSON structure from the system message. The html field is an HTML fragment. Every claim in claims must be supported by the supplied evidence. Never fabricate standard numbers, specifications, competitors or case studies.
PROMPT;
    }

    // ==================== 自定义模板渲染 ====================

    private function render_custom_template($template, $product, $keywords, $image_url, $language) {
        $video_url = $product['video_url'] ?? '';
        $video_thumb = $product['video_thumb'] ?? '';

        return preg_replace_callback(
            '/\{\{(title|model|category|subcategory|description|url|keywords|image_url|video_url|video_thumb|meta\.[a-zA-Z0-9_-]+)\}\}/',
            function ($m) use ($product, $keywords, $image_url, $video_url, $video_thumb) {
                switch ($m[1]) {
                    case 'title':       return $product['title'] ?? '';
                    case 'model':       return $product['model'] ?? '';
                    case 'category':    return $product['lisun_cats']['category_name'] ?? '';
                    case 'subcategory': return $product['lisun_cats']['subcategory_name'] ?? '';
                    case 'description': return wp_strip_all_tags($product['description'] ?? '');
                    case 'url':         return $product['url'] ?? '';
                    case 'keywords':    return $keywords;
                    case 'image_url':   return $image_url;
                    case 'video_url':   return $video_url;
                    case 'video_thumb': return $video_thumb;
                    default:
                        if (strpos($m[1], 'meta.') === 0) {
                            $key = substr($m[1], 5);
                            $value = $product['meta'][$key] ?? '';
                            if (is_array($value)) {
                                $value = implode(', ', $value);
                            }
                            return wp_strip_all_tags((string) $value);
                        }
                        return $m[0];
                }
            },
            $template
        );
    }
}
