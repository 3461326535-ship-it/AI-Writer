<?php
/**
 * Parses and validates structured AI article responses.
 *
 * Model output is untrusted input. Nothing from a response may reach
 * wp_insert_post() or an ACF field before it passes through this class.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Content_Validator {

    /**
     * Pull the first JSON object from a model response, tolerating code fences
     * and a short leading/trailing explanation.
     *
     * @return array|null
     */
    public static function extract_json_object($raw) {
        if (!is_string($raw)) {
            return null;
        }

        $text = trim(preg_replace('/^\xEF\xBB\xBF/', '', $raw));
        $text = preg_replace('/^```[a-zA-Z0-9_-]*\s*\n?/', '', $text);
        $text = preg_replace('/\n?```\s*$/', '', $text);
        $text = trim($text);

        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $length = strlen($text);
        $depth  = 0;
        $start  = null;
        $in_string = false;
        $escaped = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($in_string) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $in_string = false;
                }
                continue;
            }

            if ($char === '"') {
                $in_string = true;
                continue;
            }

            if ($char === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($char === '}') {
                if ($depth > 0) {
                    $depth--;
                    if ($depth === 0 && $start !== null) {
                        $candidate = substr($text, $start, $i - $start + 1);
                        $decoded = json_decode($candidate, true);
                        if (is_array($decoded)) {
                            return $decoded;
                        }
                        $start = null;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Parse the article envelope requested by Prompt_Builder.
     *
     * Required keys: title, html, claims, used_evidence_ids.
     *
     * @return array|WP_Error
     */
    public static function parse_article_response($raw) {
        $data = self::extract_json_object($raw);
        if (!is_array($data)) {
            return new WP_Error('invalid_json', __('AI 返回内容不是合法 JSON。', 'lisun-ai-writer'));
        }

        if (!isset($data['title']) || !is_string($data['title']) || trim($data['title']) === '') {
            return new WP_Error('missing_title', __('AI 返回 JSON 缺少有效 title。', 'lisun-ai-writer'));
        }
        if (!isset($data['html']) || !is_string($data['html']) || trim($data['html']) === '') {
            return new WP_Error('missing_html', __('AI 返回 JSON 缺少有效 html。', 'lisun-ai-writer'));
        }

        $claims = isset($data['claims']) && is_array($data['claims']) ? $data['claims'] : array();
        $used   = isset($data['used_evidence_ids']) && is_array($data['used_evidence_ids'])
            ? $data['used_evidence_ids'] : array();

        return array(
            'title'             => trim(wp_strip_all_tags($data['title'])),
            'html'              => trim($data['html']),
            'claims'            => $claims,
            'used_evidence_ids' => array_values(array_unique(array_filter(array_map('strval', $used)))),
        );
    }

    /**
     * Allowed post-HTML tags. Scripts, styles, iframes, forms, embeds and all
     * event-handler attributes are intentionally absent.
     */
    public static function allowed_html() {
        return array(
            'h2'         => array('class' => true),
            'h3'         => array('class' => true),
            'h4'         => array('class' => true),
            'p'          => array('class' => true),
            'br'         => array(),
            'strong'     => array(),
            'em'         => array(),
            'ul'         => array(),
            'ol'         => array(),
            'li'         => array(),
            'blockquote' => array(),
            'a'          => array('href' => true, 'title' => true, 'target' => true, 'rel' => true),
            'img'        => array(
                'src' => true, 'alt' => true, 'width' => true, 'height' => true,
                'loading' => true, 'decoding' => true, 'class' => true,
                'srcset' => true, 'sizes' => true,
            ),
            'table'      => array(),
            'caption'    => array(),
            'thead'      => array(),
            'tbody'      => array(),
            'tr'         => array(),
            'th'         => array('scope' => true, 'colspan' => true, 'rowspan' => true),
            'td'         => array('colspan' => true, 'rowspan' => true),
            'figure'     => array(),
            'figcaption' => array(),
            'hr'         => array(),
            'code'       => array(),
            'pre'        => array(),
            'sup'        => array(),
            'sub'        => array(),
            'div'        => array('class' => true),
            'span'       => array('class' => true, 'style' => true),
        );
    }

    public static function sanitize_html($html) {
        $clean = wp_kses((string) $html, self::allowed_html(), array(
            'http', 'https', 'mailto',
        ));
        return force_balance_tags($clean);
    }

    /**
     * LISUN house rule: generated articles may contain internal product links
     * but must not expose external URLs or DOI strings in the published HTML.
     * External anchors are unwrapped (keeping descriptive text), then bare
     * URLs and DOI tokens are removed from visible text.
     */
    public static function remove_external_urls($html) {
        $html = (string) $html;
        if ($html === '' || !class_exists('DOMDocument')) {
            return $html;
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $html;
        }
        $xpath = new DOMXPath($doc);
        $home_host = strtolower((string) parse_url(home_url('/'), PHP_URL_HOST));
        $home_host = preg_replace('/^www\./', '', $home_host);
        $anchors = array();
        foreach ($xpath->query('//a[@href]') as $anchor) {
            $anchors[] = $anchor;
        }
        foreach ($anchors as $anchor) {
            $href = trim($anchor->getAttribute('href'));
            $root_relative = $href !== '' && $href[0] === '/' && (strlen($href) < 2 || $href[1] !== '/');
            if ($href === '' || $href[0] === '#' || $root_relative || $href[0] === '?' || stripos($href, 'mailto:') === 0) {
                continue;
            }
            $host = strtolower((string) parse_url($href, PHP_URL_HOST));
            $host = preg_replace('/^www\./', '', $host);
            $internal = $host !== '' && $home_host !== '' && ($host === $home_host || substr($host, -strlen('.' . $home_host)) === '.' . $home_host);
            if ($internal) {
                continue;
            }
            $anchor->parentNode->replaceChild($doc->createTextNode($anchor->textContent), $anchor);
        }
        // Refresh XPath and strip visible URL/DOI strings left in text nodes.
        $xpath = new DOMXPath($doc);
        $nodes = array();
        foreach ($xpath->query('//body//text()') as $node) {
            $nodes[] = $node;
        }
        foreach ($nodes as $node) {
            $text = $node->nodeValue;
            if (stripos($text, 'http') === false && stripos($text, 'www.') === false && stripos($text, 'doi') === false && strpos($text, '10.') === false) {
                continue;
            }
            // URLs/DOIs contain ASCII URL characters. Stop before CJK prose and
            // full-width sentence punctuation instead of consuming every
            // non-whitespace character (which deleted Chinese sentences after
            // a bare URL with no space between them).
            $clean = preg_replace_callback('~(?:https?://|www\.)[A-Za-z0-9._\~:/?#\[\]@!$&\'()*+,;=%{}-]+~i', function ($match) {
                return self::url_sentence_tail($match[0]);
            }, $text);
            $clean = preg_replace_callback('~\b(?:doi\s*:?\s*)?10\.\d{4,9}/[A-Za-z0-9._;()/:\-]+~i', function ($match) {
                return self::url_sentence_tail($match[0]);
            }, $clean);
            $clean = preg_replace('/\s+([.,;:!?])/u', '$1', $clean);
            $clean = preg_replace('/\(\s*\)/u', '', $clean);
            $clean = preg_replace('/[ \t]{2,}/', ' ', $clean);
            $node->nodeValue = $clean;
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }
        return $output;
    }

    /** Keep sentence punctuation that was matched after a bare URL/DOI token. */
    private static function url_sentence_tail($token) {
        $tail = '';
        while ($token !== '' && strpos(".,;:!?'\"", substr($token, -1)) !== false) {
            $tail = substr($token, -1) . $tail;
            $token = substr($token, 0, -1);
        }
        $pairs = array(')' => '(', ']' => '[', '}' => '{');
        while ($token !== '') {
            $close = substr($token, -1);
            if (!isset($pairs[$close])) {
                break;
            }
            $open = $pairs[$close];
            if (substr_count($token, $close) <= substr_count($token, $open)) {
                break;
            }
            $tail = $close . $tail;
            $token = substr($token, 0, -1);
        }
        return $tail;
    }

    /**
     * Count Chinese characters + alphabetic words without requiring mbstring.
     */
    public static function count_words($text, $language = 'en') {
        $plain = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES, 'UTF-8');
        if ($language === 'zh' || preg_match('/\p{Han}/u', $plain)) {
            $han = preg_match_all('/\p{Han}/u', $plain, $unused);
            $rest = preg_replace('/\p{Han}/u', ' ', $plain);
            return (int) $han + str_word_count($rest);
        }
        return (int) str_word_count($plain);
    }

    /**
     * Theme TOC numbering is automatic; normalize stray model-written H3
     * prefixes instead of rejecting an otherwise good long article.
     */
    public static function strip_h3_numbering($html) {
        return (string) preg_replace_callback('/<h3\b([^>]*)>([\s\S]*?)<\/h3>/i', function ($match) {
            $inner = preg_replace('/^\s*(?:\d+(?:\.\d+)*|[IVXivx]+)[\.\)、:：\s]+/u', '', $match[2]);
            return '<h3' . $match[1] . '>' . $inner . '</h3>';
        }, (string) $html);
    }

    /**
     * Count linkable keyword occurrences in substantive article paragraphs and
     * identify whether the first and last such paragraphs contain the keyword.
     * Headings, captions and table cells are not link targets.
     */
    public static function keyword_placement_state($source, $keyword) {
        $state = array(
            'count' => 0, 'paragraphs' => 0, 'first' => false, 'last' => false,
            'distinct' => false, 'front_key' => '', 'back_key' => '',
            'front_count' => 0, 'back_count' => 0,
        );
        $keyword = trim((string) $keyword);
        if ($keyword === '' || !class_exists('DOMDocument')) return $state;
        if ($source instanceof DOMDocument) {
            $doc = $source;
        } else {
            $doc = new DOMDocument('1.0', 'UTF-8');
            $previous = libxml_use_internal_errors(true);
            $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?><html><body>' . (string) $source . '</body></html>');
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if (!$loaded) return $state;
        }
        $xpath = new DOMXPath($doc);
        $paragraphs = $xpath->query('//body//p[not(ancestor::table) and not(ancestor::figcaption) and not(ancestor::*[contains(concat(" ", normalize-space(@class), " "), " wp-caption-text ")]) and not(contains(concat(" ", normalize-space(@class), " "), " wp-caption-text "))]');
        if (!$paragraphs) return $state;
        $pattern = '/' . preg_quote($keyword, '/') . '/iu';
        $entries = array();
        foreach ($paragraphs as $paragraph) {
            if (trim((string) preg_replace('/\s+/u', ' ', $paragraph->textContent)) === '') continue;
            $count = 0;
            $text_nodes = $xpath->query('.//text()[not(ancestor::a) and not(ancestor::code) and not(ancestor::pre) and not(ancestor::script) and not(ancestor::style)]', $paragraph);
            if ($text_nodes) {
                foreach ($text_nodes as $node) {
                    $matches = preg_match_all($pattern, (string) $node->nodeValue);
                    if ($matches) $count += (int) $matches;
                }
            }
            $entries[] = array('key' => spl_object_hash($paragraph), 'count' => $count);
            $state['count'] += $count;
        }
        $state['paragraphs'] = count($entries);
        if ($entries) {
            $front = $entries[0]; $back = $entries[count($entries) - 1];
            $state['front_key'] = $front['key']; $state['back_key'] = $back['key'];
            $state['front_count'] = $front['count']; $state['back_count'] = $back['count'];
            $state['first'] = $front['count'] > 0; $state['last'] = $back['count'] > 0;
            $state['distinct'] = $front['key'] !== $back['key'];
        }
        return $state;
    }

    /** Require keyword frequency >= 2 and occurrences in both front and back paragraphs. */
    public static function validate_keyword_placement($html, $keyword) {
        $keyword = trim((string) $keyword);
        if ($keyword === '') return true;
        if (!class_exists('DOMDocument')) {
            return new WP_Error('keyword_placement_unavailable', __('无法解析正文段落以校验关键词位置。', 'lisun-ai-writer'), array('retryable' => true));
        }
        $state = self::keyword_placement_state((string) $html, $keyword);
        if ($state['count'] < 2) {
            return new WP_Error(
                'keyword_frequency_invalid',
                sprintf(__('目标任务关键词在正文段落中必须至少原样出现2次（当前%d次）。', 'lisun-ai-writer'), $state['count']),
                array('retryable' => true)
            );
        }
        if (!$state['distinct'] || !$state['first'] || !$state['last']) {
            return new WP_Error(
                'keyword_placement_invalid',
                __('目标任务关键词必须原样出现在正文第一段和最后一个实质段落（References前的Conclusion末段），才能把两次内链一前一后放置。', 'lisun-ai-writer'),
                array('retryable' => true)
            );
        }
        return true;
    }

    /**
     * Validate a raw parsed draft. Returns a sanitized copy or WP_Error.
     *
     * Expected context keys: word_min, language, target_keyword, evidence_ids.
     *
     * @return array|WP_Error
     */
    public static function validate_draft($draft, $context = array()) {
        if (!is_array($draft)) {
            return new WP_Error('invalid_draft', __('草稿数据无效。', 'lisun-ai-writer'));
        }

        $title = isset($draft['title']) ? trim((string) $draft['title']) : '';
        $html  = isset($draft['html']) ? (string) $draft['html'] : '';
        $lang  = $context['language'] ?? 'en';

        if ($title === '' || in_array(mb_strtolower($title), array('abstract', '摘要', 'introduction', '引言'), true)) {
            return new WP_Error('invalid_title', __('文章标题为空或误用了章节标题。', 'lisun-ai-writer'));
        }
        if (mb_strlen($title) > 300) {
            return new WP_Error('title_too_long', __('文章标题过长。', 'lisun-ai-writer'));
        }

        if (preg_match('/<h1\b/i', $html)) {
            return new WP_Error('unexpected_h1', __('正文中不应包含 H1；title 字段才是文章标题。', 'lisun-ai-writer'));
        }
        if (self::has_unsafe_markup($html)) {
            return new WP_Error('unsafe_html', __('AI 输出包含不允许的可执行 HTML。', 'lisun-ai-writer'));
        }

        $clean_html = self::sanitize_html($html);
        if (trim(wp_strip_all_tags($clean_html)) === '') {
            return new WP_Error('empty_html', __('清理后的正文为空。', 'lisun-ai-writer'));
        }

        $h2_count = preg_match_all('/<h2\b/i', $clean_html);
        if ($h2_count < 3) {
            return new WP_Error('missing_sections', __('正文 H2 章节少于 3 个，结构不完整。', 'lisun-ai-writer'));
        }

        $word_min = isset($context['word_min']) ? (int) $context['word_min'] : 0;
        $word_count = self::count_words($clean_html, $lang);
        // Chinese is counted as Han characters + English words, so it is directly
        // comparable to the configured 字 range. Allow only a small 2% tolerance
        // for normal model variance (3000 -> 2940), never the old 80% discount.
        $required_words = $lang === 'zh' ? (int) floor($word_min * 0.98) : (int) floor($word_min * 0.8);
        if ($required_words > 0 && $word_count < $required_words) {
            return new WP_Error(
                'content_too_short',
                sprintf(__('正文字数 %1$d 低于最低要求 %2$d。', 'lisun-ai-writer'), $word_count, $required_words)
            );
        }

        $keyword = isset($context['target_keyword']) ? trim((string) $context['target_keyword']) : '';
        if ($keyword !== '') {
            $require_keyword_in_title = !array_key_exists('require_keyword_in_title', $context) || $context['require_keyword_in_title'];
            if ($require_keyword_in_title && mb_stripos($title, $keyword) === false) {
                return new WP_Error('keyword_missing_title', __('标题没有包含目标任务关键词。', 'lisun-ai-writer'));
            }
            if (mb_stripos(wp_strip_all_tags($clean_html), $keyword) === false) {
                return new WP_Error('keyword_missing_body', __('正文没有包含目标任务关键词。', 'lisun-ai-writer'));
            }
            $placement = self::validate_keyword_placement($clean_html, $keyword);
            if (is_wp_error($placement)) return $placement;
        }

        $valid_ids = array_map('strval', $context['evidence_ids'] ?? array());
        $used = isset($draft['used_evidence_ids']) && is_array($draft['used_evidence_ids'])
            ? array_values(array_unique(array_map('strval', $draft['used_evidence_ids']))) : array();
        if (!empty($valid_ids)) {
            if (empty($used)) {
                return new WP_Error('evidence_missing', __('草稿未标明使用了哪些证据。', 'lisun-ai-writer'));
            }
            foreach ($used as $id) {
                if (!in_array($id, $valid_ids, true)) {
                    return new WP_Error('unknown_evidence', sprintf(__('引用了不存在的证据 ID：%s', 'lisun-ai-writer'), $id));
                }
            }
        }

        $claims = isset($draft['claims']) && is_array($draft['claims']) ? $draft['claims'] : array();
        $clean_claims = array();
        foreach ($claims as $claim) {
            if (!is_array($claim) || empty($claim['text']) || !is_string($claim['text'])) {
                return new WP_Error('invalid_claim', __('claims 中存在缺少 text 的条目。', 'lisun-ai-writer'));
            }
            $ids = isset($claim['evidence_ids']) && is_array($claim['evidence_ids'])
                ? array_values(array_unique(array_map('strval', $claim['evidence_ids']))) : array();
            if (!empty($valid_ids)) {
                if (empty($ids)) {
                    return new WP_Error('claim_without_evidence', __('存在没有 evidence_ids 的事实主张。', 'lisun-ai-writer'));
                }
                foreach ($ids as $id) {
                    if (!in_array($id, $valid_ids, true)) {
                        return new WP_Error('unknown_claim_evidence', sprintf(__('claim 引用了不存在的证据 ID：%s', 'lisun-ai-writer'), $id));
                    }
                }
            }
            $clean_claims[] = array(
                'text'         => sanitize_text_field($claim['text']),
                'evidence_ids' => $ids,
            );
        }

        return array(
            'title'             => sanitize_text_field($title),
            'html'              => $clean_html,
            'claims'            => $clean_claims,
            'used_evidence_ids' => $used,
            'word_count'        => $word_count,
        );
    }

    /**
     * Enforce LISUN's compact academic mini-paper format for research-led drafts.
     * The abstract is an explicit first heading, the argument runs through an
     * introduction, substantive body sections and a conclusion, and verified
     * third-party citations are collected in a final References section.
     */
    public static function validate_academic_paper($draft, $requires_references = false, $required_keyword = '') {
        $html = is_array($draft) ? (string) ($draft['html'] ?? '') : '';
        if ($html === '' || !class_exists('DOMDocument')) {
            return new WP_Error('academic_structure_invalid', __('缺少可校验的学术论文结构。', 'lisun-ai-writer'));
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return new WP_Error('academic_structure_invalid', __('无法读取学术论文结构。', 'lisun-ai-writer'));
        }
        $xpath = new DOMXPath($doc);
        $headings = array();
        $h2_nodes = $xpath->query('//h2');
        foreach ($h2_nodes as $h2) {
            $class = ' ' . preg_replace('/\s+/', ' ', $h2->getAttribute('class')) . ' ';
            if (strpos($class, ' lisun-ai-heading ') === false) {
                return new WP_Error('academic_structure_invalid', __('论文 H2 标题未显式作用域化。', 'lisun-ai-writer'));
            }
            $label = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($h2->textContent)));
            $headings[] = $label;
        }
        foreach ($xpath->query('//h3') as $h3) {
            $class = ' ' . preg_replace('/\s+/', ' ', $h3->getAttribute('class')) . ' ';
            if (strpos($class, ' lisun-ai-heading ') === false) {
                return new WP_Error('academic_structure_invalid', __('论文 H3 子标题未显式作用域化。', 'lisun-ai-writer'));
            }
            $h3_label = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($h3->textContent)));
            if (preg_match('/^(?:\d+(?:\.\d+)*|[IVXivx]+)[\.\)、:：\s]/u', $h3_label)) {
                return new WP_Error('academic_structure_invalid', __('H3 子标题不要手写章节编号，主题会自动给目录编号；请使用纯描述性标题。', 'lisun-ai-writer'));
            }
        }
        $plain = array_map(function ($label) {
            $label = preg_replace('/^(?:[0-9]+|[一二三四五六七八九十]+)[\s\.\x{3001}\x{ff1a}:：、)]*/u', '', $label);
            return strtolower(trim($label));
        }, $headings);
        $count = count($plain);
        $is_first = function ($i, $words) use ($plain) {
            foreach ($words as $word) {
                if (stripos($plain[$i], $word) !== false) return true;
            }
            return false;
        };
        if ($count < 5 || !$is_first(0, array('abstract', '摘要'))) {
            return new WP_Error('academic_structure_invalid', __('学术小论文必须以 Abstract 摘要作为首个 H2，不能直接以正文或导语开头。', 'lisun-ai-writer'));
        }
        $intro = null;
        for ($i = 1; $i < $count; $i++) {
            if ($is_first($i, array('introduction', '引言', '绪论'))) { $intro = $i; break; }
        }
        $conclusion = null;
        for ($i = $count - 1; $i > 0; $i--) {
            if ($is_first($i, array('conclusion', '结论'))) { $conclusion = $i; break; }
        }
        if ($intro === null || $conclusion === null || $conclusion <= $intro) {
            return new WP_Error('academic_structure_invalid', __('学术小论文必须包含 Introduction 引言和 Conclusion 结论两个顶层章节。', 'lisun-ai-writer'));
        }
        $references = null;
        for ($i = $count - 1; $i > $conclusion; $i--) {
            if ($is_first($i, array('references', 'bibliography', '参考文献'))) { $references = $i; break; }
        }
        if (($conclusion - $intro - 1) < 2) {
            return new WP_Error('academic_structure_invalid', __('学术小论文在引言与结论之间至少需要两个有实质内容的正文 H2 章节（原理/方法/实验配置、结果讨论、工程意义等）。', 'lisun-ai-writer'));
        }
        if ($references !== null && $references !== $count - 1) {
            return new WP_Error('academic_structure_invalid', __('References 参考文献必须是最后一个顶层章节。', 'lisun-ai-writer'));
        }
        if ($requires_references) {
            if ($references === null || $references < $conclusion) {
                return new WP_Error('academic_structure_invalid', __('引用已核实的第三方文献时，论文末尾必须有独立 References 章节。', 'lisun-ai-writer'));
            }
            $references_text = '';
            $ref_heading = $h2_nodes->item($references);
            if ($ref_heading) {
                for ($n = $ref_heading->nextSibling; $n; $n = $n->nextSibling) {
                    $references_text .= ' ' . trim($n->textContent);
                }
            }
            if (trim(wp_strip_all_tags($references_text)) === '') {
                return new WP_Error('academic_structure_invalid', __('References 章节必须列出已实际引用的文献元数据。', 'lisun-ai-writer'));
            }
        }
        $home_host = strtolower((string) parse_url(home_url('/'), PHP_URL_HOST));
        $home_host = preg_replace('/^www\./', '', $home_host);
        foreach ($xpath->query('//a[@href]') as $anchor) {
            $href = trim($anchor->getAttribute('href'));
            $root_relative = $href !== '' && $href[0] === '/' && (strlen($href) < 2 || $href[1] !== '/');
            if ($href === '' || $href[0] === '#' || $root_relative || $href[0] === '?' || stripos($href, 'mailto:') === 0) continue;
            $host = strtolower((string) parse_url($href, PHP_URL_HOST));
            $host = preg_replace('/^www\./', '', $host);
            if ($host === '' || $host !== $home_host) {
                return new WP_Error('external_links_not_allowed', __('生成文章不得包含站外链接或 DOI URL。', 'lisun-ai-writer'));
            }
        }
        $visible = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');
        if (preg_match('~(?:https?://|www\.|doi\.org/|\b10\.\d{4,9}/|\bdoi\s*:)~iu', $visible)) {
            return new WP_Error('external_links_not_allowed', __('生成文章正文不得列出站外 URL 或 DOI 字符串。', 'lisun-ai-writer'));
        }
        if ($required_keyword !== '') {
            $last_paragraph = '';
            if ($references !== null) {
                for ($n = $h2_nodes->item($references)->previousSibling; $n; $n = $n->previousSibling) {
                    if ($n->nodeType === XML_ELEMENT_NODE && $n->nodeName === 'p' && trim(wp_strip_all_tags($n->textContent)) !== '') {
                        $last_paragraph = trim(wp_strip_all_tags($n->textContent));
                        break;
                    }
                }
            } else {
                for ($n = $h2_nodes->item($conclusion)->nextSibling; $n; $n = $n->nextSibling) {
                    if ($n->nodeType === XML_ELEMENT_NODE && $n->nodeName === 'h2') break;
                    if ($n->nodeType === XML_ELEMENT_NODE && $n->nodeName === 'p' && trim(wp_strip_all_tags($n->textContent)) !== '') {
                        $last_paragraph = trim(wp_strip_all_tags($n->textContent));
                    }
                }
            }
            if ($last_paragraph === '' || stripos($last_paragraph, $required_keyword) === false) {
                return new WP_Error('academic_structure_invalid', __('目标关键词必须原样出现在 References 前的最后一个实质段落（通常为 Conclusion），以便第二次内链放在文章末端。', 'lisun-ai-writer'));
            }
        }
        return true;
    }

    /**
     * Inspect real element/attribute names via the HTML parser instead of
     * matching "on...=" against body text or quoted attribute values.
     */
    private static function has_unsafe_markup($html) {
        if (!class_exists('DOMDocument')) {
            // Conservative fallback for old PHP builds without ext-dom.
            return (bool) preg_match('/<(?:script|style|iframe|object|embed|form)\b|<[^>]*(?:\s|\/)on[a-z]+\s*=/i', $html);
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $loaded = $doc->loadHTML('<html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        if (!$loaded) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            return true;
        }

        $blocked_tags = array('script', 'style', 'iframe', 'object', 'embed', 'form');
        $unsafe = false;
        foreach ($doc->getElementsByTagName('*') as $element) {
            if (in_array(strtolower($element->nodeName), $blocked_tags, true)) {
                $unsafe = true;
                break;
            }
            if (!$element->hasAttributes()) {
                continue;
            }
            foreach ($element->attributes as $attribute) {
                if (strpos(strtolower($attribute->nodeName), 'on') === 0) {
                    $unsafe = true;
                    break 2;
                }
                $value = html_entity_decode((string) $attribute->nodeValue, ENT_QUOTES, 'UTF-8');
                if (preg_match('/^\s*(?:javascript|vbscript)\s*:/i', $value)) {
                    $unsafe = true;
                    break 2;
                }
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $unsafe;
    }

    /**
     * Last check after media placeholders have been replaced.
     *
     * @return true|WP_Error
     */
    public static function validate_rendered_html($html) {
        if (preg_match('/\{\{[A-Z0-9_]+\}\}/', (string) $html, $m)) {
            return new WP_Error('unresolved_placeholder', sprintf(__('正文仍包含未替换的占位符：%s', 'lisun-ai-writer'), $m[0]));
        }
        return true;
    }
}
