<?php
/**
 * Editorial improvements that align generated articles with Rank Math's
 * on-page tests without inflating keyword density or changing factual claims.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LISUN_AI_Writer_RankMath_Aligner {

    const DESCRIPTION_MAX = 160;
    const PARAGRAPH_SOFT_MAX = 105;

    /**
     * Build a concise post slug from a Latin-script focus keyword.
     * Non-Latin keywords keep WordPress's normal title-derived slug.
     */
    public static function slug_from_keyword($keyword, $fallback_title = '') {
        $keyword = trim(wp_strip_all_tags((string) $keyword));
        foreach (array($keyword, wp_strip_all_tags((string) $fallback_title)) as $source) {
            if ($source === '') {
                continue;
            }
            $ascii = html_entity_decode((string) $source, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $ascii = remove_accents($ascii);
            // Non-Latin text (for example Chinese) must never end up in a
            // public slug, either raw or percent-encoded. Keep only the real
            // ASCII model/standard fragments that were already in the title.
            $ascii = preg_replace('/[^\x20-\x7E]+/', ' ', $ascii);
            $slug = sanitize_title($ascii);
            if (preg_match('/[a-z]/i', $slug)) {
                if (strlen($slug) > 80) {
                    $cut = substr($slug, 0, 80);
                    $slug = rtrim(substr($cut, 0, (int) strrpos($cut, '-')), '-');
                }
                return $slug;
            }
        }
        return '';
    }

    /**
     * Keep the operator/AI metadata, but make the high-value invariants
     * deterministic: exact primary keyword in title/description, a concise
     * search snippet, and a primary keyword that cannot be replaced by AI.
     *
     * @return array
     */
    public static function normalize_metadata($metadata, $primary_keyword, $title, $content, $language = 'en', $model = '') {
        $metadata = is_array($metadata) ? $metadata : array();
        $primary_keyword = trim(wp_strip_all_tags((string) $primary_keyword));
        $meta_title = trim(sanitize_text_field((string) ($metadata['meta_title'] ?? '')));
        $meta_description = trim(sanitize_textarea_field((string) ($metadata['meta_description'] ?? '')));
        if ($primary_keyword !== '') {
            $meta_title = self::title_with_keyword($meta_title, $primary_keyword, (string) $title);
            $meta_title = self::editorial_title($meta_title, $primary_keyword, (string) $title, (string) $model, (string) $language);
            $meta_description = self::description_with_keyword($meta_description, $primary_keyword, (string) $title);
            $metadata['focus_keyword'] = $primary_keyword;
            $metadata['rank_math_focus_keyword'] = self::rank_math_keywords($primary_keyword, (string) $content, (string) $model);
        } else {
            $meta_title = self::trim_text($meta_title, 60, '');
            $meta_description = self::trim_text($meta_description, self::DESCRIPTION_MAX, '…');
        }
        $metadata['meta_title'] = $meta_title;
        $metadata['meta_description'] = $meta_description;
        return $metadata;
    }

    private static function title_with_keyword($meta_title, $keyword, $fallback_title) {
        $meta_title = trim($meta_title);
        if ($meta_title === '') {
            $meta_title = trim(wp_strip_all_tags($fallback_title));
        }
        if (self::contains_keyword($meta_title, $keyword)) {
            return self::trim_text($meta_title, 60, '…');
        }
        $display = self::display_keyword($keyword);
        if (mb_strlen($display) > 60) {
            // Never replace the actual primary keyword with a shortened term.
            return $display;
        }
        $candidate = $meta_title !== '' ? $display . ': ' . $meta_title : $display;
        if (mb_strlen($candidate) <= 60) {
            return $candidate;
        }
        // The primary phrase itself is useful even when the prior title had no room.
        return $display;
    }

    /**
     * Rank Math rewards an accurate number and a positive/negative sentiment
     * word in the SEO title. For English articles with a real alphanumeric
     * product model, use a concise guide title that naturally includes both.
     * Never invent a number, best/top claim or alter an already compliant title.
     */
    private static function editorial_title($meta_title, $keyword, $fallback_title, $model, $language) {
        if (!preg_match('/^en(?:[-_]|$)/i', $language)) {
            return $meta_title;
        }
        $model = trim(sanitize_text_field(html_entity_decode((string) $model, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($model === '' || !preg_match('/\d/', $model)) {
            return $meta_title;
        }
        if (preg_match('/\d/', $meta_title) && preg_match('/\b(?:clear|reliable|accurate)\b/i', $meta_title)) {
            return $meta_title;
        }
        $display = self::display_keyword_phrase($keyword, $fallback_title);
        $candidates = array(
            $display . ': A Clear ' . $model . ' Guide',
            $display . ': Clear ' . $model . ' Guide',
            $display . ': ' . $model . ' Guide',
        );
        foreach ($candidates as $candidate) {
            if (mb_strlen($candidate) <= 60 && self::contains_keyword($candidate, $keyword)) {
                return $candidate;
            }
        }
        return $meta_title;
    }

    private static function display_keyword_phrase($keyword, $original_title) {
        // Reuse the writer's capitalization ("Needle Flame Test") while keeping
        // the operator's exact keyword spelling and order.
        if ($original_title !== '') {
            $position = mb_stripos(html_entity_decode(wp_strip_all_tags($original_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $keyword);
            if ($position !== false) {
                $visible = html_entity_decode(wp_strip_all_tags($original_title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $phrase = mb_substr($visible, (int) $position, mb_strlen($keyword));
                if (mb_strtolower($phrase) === mb_strtolower($keyword)) {
                    return $phrase;
                }
            }
        }
        return self::display_keyword($keyword);
    }

    private static function description_with_keyword($description, $keyword, $fallback_title) {
        $description = trim(preg_replace('/\s+/u', ' ', $description));
        $display = self::display_keyword($keyword);
        $has_keyword = self::contains_keyword($description, $keyword);
        if ($description === '') {
            $description = trim(wp_strip_all_tags($fallback_title));
        }
        if (!$has_keyword) {
            $lead = $display . ': ';
            $budget = self::DESCRIPTION_MAX - mb_strlen($lead);
            $rest = self::trim_description_rest($description, max(0, $budget));
            return trim($lead . $rest);
        }
        if (mb_strlen($description) <= self::DESCRIPTION_MAX) {
            return $description;
        }
        $short = self::trim_text($description, self::DESCRIPTION_MAX, '…');
        if (self::contains_keyword($short, $keyword)) {
            return $short;
        }
        // The keyword was near the end and got cropped. Rebuild with it first.
        $lead = $display . ': ';
        $rest = self::trim_description_rest($description, max(0, self::DESCRIPTION_MAX - mb_strlen($lead)));
        return trim($lead . $rest);
    }

    /**
     * Rank Math Pro accepts comma-separated focus keywords and uses the first
     * one as primary. Add the product model (and, only when needed, naturally
     * occurring shorter forms of the primary phrase) until exact-match density
     * sits in the tool's healthy 1–2.5% band. No keyword is invented.
     */
    public static function rank_math_keywords($primary_keyword, $content, $model = '') {
        $primary_keyword = trim((string) $primary_keyword);
        if ($primary_keyword === '') {
            return '';
        }
        $keywords = array($primary_keyword);
        $plain = self::plain_text($content);
        $word_count = self::word_count($plain);
        if ($word_count <= 0) {
            return $primary_keyword;
        }
        $matches = self::density_matches($plain, $keywords);
        $primary_density = $matches / $word_count * 100;
        if ($primary_density >= 1.05 || $primary_density > 2.25) {
            // The primary phrase is already in the healthy band (or above it);
            // adding more focus terms would only be stuffing.
            return $primary_keyword;
        }
        $model = trim((string) $model);
        $candidates = array();
        if ($model !== '') {
            $candidates[] = $model;
            foreach (preg_split('/\s*[\/,]\s*/u', $model, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                if (mb_strlen($part) >= 3) {
                    $candidates[] = $part;
                }
            }
        }
        $tokens = preg_split('/\s+/u', $primary_keyword, -1, PREG_SPLIT_NO_EMPTY);
        for ($words = count($tokens) - 1; $words >= 2; $words--) {
            $candidates[] = implode(' ', array_slice($tokens, 0, $words));
        }
        $seen = array(mb_strtolower($primary_keyword) => true);
        $secondary = 0;
        foreach ($candidates as $candidate) {
            $key = mb_strtolower($candidate);
            if (isset($seen[$key]) || $candidate === '' || self::density_matches($plain, array($candidate)) === 0) {
                continue;
            }
            $next = array_merge($keywords, array($candidate));
            $next_matches = self::density_matches($plain, $next);
            $density = $next_matches / $word_count * 100;
            if ($density > 2.25) {
                continue;
            }
            $seen[$key] = true;
            $keywords[] = $candidate;
            $matches = $next_matches;
            $secondary++;
            if ($density >= 1.05 || $secondary >= 3) {
                break;
            }
        }
        return implode(', ', $keywords);
    }

    private static function density_matches($plain, $keywords) {
        $parts = array();
        foreach ((array) $keywords as $keyword) {
            $keyword = trim((string) $keyword);
            if ($keyword !== '') {
                $parts[] = preg_quote($keyword, '/');
            }
        }
        if (empty($parts)) {
            return 0;
        }
        return (int) preg_match_all('/' . implode('|', $parts) . '/iu', (string) $plain);
    }

    /**
     * Keyword-aware image alt text. Keep the attachment's descriptive alt,
     * but make the article's primary phrase present for accessibility/search.
     */
    public static function alt_with_keyword($alt, $keyword) {
        $alt = trim(wp_strip_all_tags((string) $alt));
        $keyword = trim(wp_strip_all_tags((string) $keyword));
        if ($keyword !== '' && !self::contains_keyword($alt, $keyword)) {
            $display = self::display_keyword($keyword);
            $alt = $alt !== '' ? $display . ' — ' . $alt : $display;
        }
        return $alt;
    }

    /**
     * Structural readability edits performed after content validation:
     * split only overlong paragraphs at real sentence boundaries, give
     * headings stable anchors, and add a genuine navigable table of contents.
     */
    public static function enhance_body($html, $keyword = '', $language = 'en') {
        // Table of contents belongs to the site's existing Easy Table of
        // Contents plugin. Never generate or inject a second TOC here.
        $html = (string) $html;
        if (preg_match('/^zh(?:[-_]|$)/i', (string) $language)) {
            $html = self::localize_zh_headings($html);
        }
        return self::split_long_paragraphs($html);
    }

    /**
     * The Chinese house style must read as Chinese. The old prompt leaked
     * English structural labels into otherwise Chinese articles; normalize
     * only those standard section labels, preserving wording and numbering.
     */
    public static function localize_zh_headings($html) {
        $labels = array(
            'abstract' => '摘要',
            'introduction' => '引言',
            'conclusion' => '结论',
            'conclusions' => '结论',
            'references' => '参考文献',
            'reference' => '参考文献',
        );
        return preg_replace_callback('/<(h[23])([^>]*)>([\s\S]*?)<\/\1>/i', function ($match) use ($labels) {
            $text = trim((string) html_entity_decode(wp_strip_all_tags($match[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (!preg_match('/^(\d+[.、]\s*)?(abstract|introduction|conclusions?|references?)$/i', $text, $label)) {
                return $match[0];
            }
            $prefix = !empty($label[1]) ? $label[1] : '';
            return '<' . $match[1] . $match[2] . '>' . $prefix . $labels[strtolower($label[2])] . '</' . $match[1] . '>';
        }, (string) $html);
    }

    /**
     * Our own website/manual is first-party product information, never an
     * academic reference. If the model hallucinated a final References section
     * without any verified third-party citation, remove that section only.
     */
    public static function strip_unverified_references($html) {
        $pattern = '/<h[23]\b[^>]*>\s*(?:\d+[.、]\s*)?(?:参考文献|參考文獻|References|Reference)\s*<\/h[23]>\s*$/iu';
        if (preg_match($pattern, (string) $html)) {
            return (string) preg_replace($pattern, '', (string) $html);
        }
        $pattern = '/<h[23]\b[^>]*>\s*(?:\d+[.、]\s*)?(?:参考文献|參考文獻|References|Reference)\s*<\/h[23]>[\s\S]*$/iu';
        return (string) preg_replace($pattern, '', (string) $html);
    }

    /**
     * Enforce the house content skeleton deterministically before server
     * media/link injection: at most one table; model-written img tags are
     * discarded because the server supplies exactly one real product image.
     */
    public static function enforce_house_structure($html) {
        $html = (string) preg_replace('/<img\b[^>]*>/i', '', (string) $html);
        $seen_table = false;
        return (string) preg_replace_callback('/<table\b[^>]*>[\s\S]*?<\/table>/i', function ($match) use (&$seen_table) {
            if ($seen_table) {
                return '';
            }
            $seen_table = true;
            return $match[0];
        }, $html);
    }

    /**
     * Every article must contain exactly one table. Prefer the model's own
     * evidence-grounded table; if it omitted the table, build a compact
     * "key points" table strictly from the validated claims (no new facts).
     */
    public static function ensure_required_table($html, $claims, $language = 'en') {
        $html = (string) $html;
        if (stripos($html, '<table') !== false) {
            return $html;
        }
        $is_zh = (bool) preg_match('/^zh(?:[-_]|$)/i', (string) $language);
        $rows = array();
        foreach ((array) $claims as $claim) {
            $text = is_array($claim) ? (string) ($claim['text'] ?? '') : (string) $claim;
            $text = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($text)));
            if ($text !== '') {
                $rows[] = $text;
            }
            if (count($rows) >= 4) {
                break;
            }
        }
        if (empty($rows)) {
            // Never invent domain advice (for example chamber airflow) for an
            // arbitrary instrument. With no claims, use only complete sentences
            // already present in the validated article body.
            $blocks = array();
            if (preg_match_all('/<(?:p|li)\b[^>]*>([\s\S]*?)<\/(?:p|li)>/i', $html, $matches)) {
                foreach ($matches[1] as $block) $blocks[] = wp_strip_all_tags($block);
            }
            $plain = html_entity_decode(implode(' ', $blocks) !== '' ? implode(' ', $blocks) : wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $plain = trim((string) preg_replace('/\s+/u', ' ', $plain));
            $sentences = preg_split('/(?<=[。！？])|(?<=[.!?])\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
            foreach ((array) $sentences as $sentence) {
                $sentence = trim((string) $sentence);
                if ($sentence === '' || strpos($sentence, '{{') !== false) continue;
                $words = preg_split('/\s+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY);
                if (($is_zh ? mb_strlen($sentence) : count($words)) < ($is_zh ? 12 : 6)) continue;
                $rows[] = $sentence;
                if (count($rows) >= 4) break;
            }
        }
        if (empty($rows)) {
            return $html;
        }
        $head_a = $is_zh ? '序号' : 'No.';
        $head_b = $is_zh ? '核心要点' : 'Key point';
        $intro = $is_zh
            ? '为便于现场核对，我们将本文的关键判断归纳如下：'
            : 'For quick reference on site, the key points of this article are summarized below:';
        $table = '<p class="lisun-ai-table-intro">' . esc_html($intro) . '</p><table class="lisun-ai-summary-table"><thead><tr><th>' . esc_html($head_a) . '</th><th>' . esc_html($head_b) . '</th></tr></thead><tbody>';
        foreach ($rows as $index => $row) {
            $display = mb_strlen($row) > 180 ? rtrim(mb_substr($row, 0, 179)) . '…' : $row;
            $table .= '<tr><td>' . (int) ($index + 1) . '</td><td>' . esc_html($display) . '</td></tr>';
        }
        $table .= '</tbody></table>';
        $last_h2 = strrpos($html, '<h2');
        if ($last_h2 === false) {
            return $html . $table;
        }
        return substr($html, 0, $last_h2) . $table . substr($html, $last_h2);
    }

    public static function split_long_paragraphs($html, $max_words = self::PARAGRAPH_SOFT_MAX) {
        return preg_replace_callback('/<p(\s[^>]*)?>([\s\S]*?)<\/p>/i', function ($match) use ($max_words) {
            $attrs = isset($match[1]) ? $match[1] : '';
            $inner = $match[2];
            if (self::word_count(wp_strip_all_tags($inner)) <= $max_words) {
                return $match[0];
            }
            // A sentence boundary inside an inline element can split a tag
            // across two paragraphs. Keep marked-up paragraphs intact rather
            // than emitting malformed HTML; plain long paragraphs still split.
            if (preg_match('/<[^>]+>/', $inner)) {
                return $match[0];
            }
            $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"\'(\[])/u', $inner);
            if (!$sentences || count($sentences) < 2) {
                // A single enormous sentence is first given a chance at clause boundaries.
                $sentences = preg_split('/(?<=[;:])\s+/u', $inner);
            }
            if (!$sentences || count($sentences) < 2) {
                return $match[0];
            }
            $chunks = array();
            $current = '';
            foreach ($sentences as $sentence) {
                $candidate = trim($current . ' ' . $sentence);
                if ($current !== '' && self::word_count(wp_strip_all_tags($candidate)) > $max_words) {
                    $chunks[] = trim($current);
                    $current = trim($sentence);
                } else {
                    $current = $candidate;
                }
            }
            if (trim($current) !== '') {
                $chunks[] = trim($current);
            }
            // If a single sentence was still oversized, keep that paragraph
            // unchanged rather than cutting through a word or an HTML tag.
            foreach ($chunks as $chunk) {
                if (self::word_count(wp_strip_all_tags($chunk)) > 120) {
                    return $match[0];
                }
            }
            $out = '';
            foreach ($chunks as $chunk) {
                $out .= '<p' . $attrs . '>' . $chunk . '</p>';
            }
            return $out;
        }, (string) $html);
    }

    private static function contains_keyword($text, $keyword) {
        $text = mb_strtolower(html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $keyword = mb_strtolower(html_entity_decode(wp_strip_all_tags((string) $keyword), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $keyword !== '' && mb_strpos($text, $keyword) !== false;
    }

    private static function display_keyword($keyword) {
        $keyword = trim((string) $keyword);
        if ($keyword === '') {
            return '';
        }
        return mb_strtoupper(mb_substr($keyword, 0, 1)) . mb_substr($keyword, 1);
    }

    private static function trim_text($text, $max_chars, $ellipsis = '…') {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
        $max_chars = max(0, (int) $max_chars);
        if (mb_strlen($text) <= $max_chars) {
            return $text;
        }
        $ellipsis_len = mb_strlen($ellipsis);
        $cut = mb_substr($text, 0, max(0, $max_chars - $ellipsis_len));
        $cut = preg_replace('/\s+\S*$/u', '', $cut);
        return rtrim((string) $cut, " \t\n\r\0\x0B,;:-–—") . $ellipsis;
    }

    /**
     * Shorten explanatory prose without leaving dangling "and how." fragments.
     * Prefer a completed sentence or a complete clause; ellipsis is last resort.
     */
    private static function trim_description_rest($text, $max_chars) {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));
        $max_chars = max(0, (int) $max_chars);
        if (mb_strlen($text) <= $max_chars) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max_chars);
        if (preg_match('/^(.+[.!?])(?:\s|$)/u', $cut, $sentence) && mb_strlen($sentence[1]) >= (int) (mb_strlen($cut) * 0.55)) {
            return rtrim($sentence[1]);
        }
        $separator_at = -1;
        foreach (array(', ', '; ', ': ') as $separator) {
            $at = mb_strrpos($cut, $separator);
            if ($at !== false && $at > $separator_at) {
                $separator_at = $at;
            }
        }
        if ($separator_at >= (int) (mb_strlen($cut) * 0.5)) {
            $clause = rtrim(mb_substr($cut, 0, $separator_at), " \t\n\r\0\x0B,;:-–—");
            if ($clause !== '') {
                return $clause . '.';
            }
        }
        return self::trim_text($text, $max_chars, '…');
    }

    public static function plain_text($html) {
        // Keep word boundaries at block edges for density/word-count checks.
        $text = preg_replace('/<\/(?:p|div|li|h[1-6]|figcaption|figure|tr|td|th)>/i', ' ', (string) $html);
        $text = wp_strip_all_tags((string) $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function word_count($text) {
        $text = trim((string) $text);
        if ($text === '') {
            return 0;
        }
        return count((array) preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
    }
}
