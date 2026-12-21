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
    const TOC_CLASS = 'wp-block-rank-math-toc-block';
    const PARAGRAPH_SOFT_MAX = 105;

    /**
     * Build a concise post slug from a Latin-script focus keyword.
     * Non-Latin keywords keep WordPress's normal title-derived slug.
     */
    public static function slug_from_keyword($keyword) {
        $keyword = trim(wp_strip_all_tags((string) $keyword));
        if ($keyword === '' || !preg_match('/[A-Za-z]/', $keyword)) {
            return '';
        }
        $slug = sanitize_title($keyword);
        return preg_match('/[a-z]/i', $slug) ? $slug : '';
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
        $html = (string) $html;
        if ($html === '') {
            return $html;
        }
        if (strpos($html, self::TOC_CLASS) !== false) {
            return $html;
        }
        $html = self::split_long_paragraphs($html);
        return self::add_toc($html, $language);
    }

    public static function split_long_paragraphs($html, $max_words = self::PARAGRAPH_SOFT_MAX) {
        return preg_replace_callback('/<p(\s[^>]*)?>([\s\S]*?)<\/p>/i', function ($match) use ($max_words) {
            $attrs = isset($match[1]) ? $match[1] : '';
            $inner = $match[2];
            if (self::word_count(wp_strip_all_tags($inner)) <= $max_words) {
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

    private static function add_toc($html, $language = 'en') {
        $headings = array();
        $used = array();
        $updated = preg_replace_callback('/<(h[23])(\s[^>]*)?>(.*?)<\/\1>/is', function ($match) use (&$headings, &$used) {
            $tag = strtolower($match[1]);
            $attrs = isset($match[2]) ? $match[2] : '';
            $inner = isset($match[3]) ? $match[3] : '';
            $text = trim((string) html_entity_decode(wp_strip_all_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($text === '') {
                return $match[0];
            }
            $id = '';
            if (preg_match('/\bid\s*=\s*(["\'])(.*?)\1/is', $attrs, $id_match)) {
                $id = trim($id_match[2]);
            }
            $existing_id = $id !== '';
            if (!$existing_id) {
                $base = 'lisun-ai-section-' . sanitize_title($text);
                $id = $base;
                $suffix = 2;
                while (isset($used[$id])) {
                    $id = $base . '-' . $suffix++;
                }
                $used[$id] = true;
            }
            $headings[] = array('level' => (int) substr($tag, 1), 'id' => $id, 'text' => $text);
            if ($existing_id) {
                return $match[0];
            }
            return '<' . $tag . ' id="' . esc_attr($id) . '"' . $attrs . '>' . $inner . '</' . $tag . '>';
        }, (string) $html);
        if (count($headings) < 3) {
            return $updated;
        }

        // Insert after the Introduction section when present, otherwise after
        // the first paragraph. The TOC itself deliberately does not add an H2,
        // so the academic heading order remains unchanged.
        $insert_at = null;
        if (preg_match_all('/<h2(?:\s[^>]*)?>/i', $updated, $h2_matches, PREG_OFFSET_CAPTURE)) {
            $h2_ordinal = -1;
            $intro_ordinal = -1;
            foreach ($headings as $heading) {
                if ($heading['level'] !== 2) {
                    continue;
                }
                $h2_ordinal++;
                if ($intro_ordinal < 0 && stripos($heading['text'], 'introduction') !== false) {
                    $intro_ordinal = $h2_ordinal;
                }
            }
            if ($intro_ordinal >= 0 && isset($h2_matches[0][$intro_ordinal + 1])) {
                $insert_at = (int) $h2_matches[0][$intro_ordinal + 1][1];
            }
        }
        if ($insert_at === null) {
            $end = stripos($updated, '</p>');
            if ($end !== false) {
                $insert_at = $end + 4;
            } else {
                return $updated;
            }
        }

        $title = $language === 'zh' ? '目录' : 'Contents';
        $toc = '<div class="' . self::TOC_CLASS . ' lisun-ai-toc" id="rank-math-toc"><p class="lisun-ai-toc-title"><strong>' . esc_html($title) . '</strong></p><nav aria-label="' . esc_attr($title) . '"><ul>';
        $open_child = false;
        $open_parent = false;
        foreach ($headings as $heading) {
            if ($heading['level'] === 2) {
                if ($open_child) {
                    $toc .= '</ul>';
                    $open_child = false;
                }
                if ($open_parent) {
                    $toc .= '</li>';
                }
                $toc .= '<li><a href="#' . esc_attr($heading['id']) . '">' . esc_html($heading['text']) . '</a>';
                $open_parent = true;
            } elseif ($open_parent) {
                if (!$open_child) {
                    $toc .= '<ul>';
                    $open_child = true;
                }
                $toc .= '<li><a href="#' . esc_attr($heading['id']) . '">' . esc_html($heading['text']) . '</a></li>';
            }
        }
        if ($open_child) {
            $toc .= '</ul>';
        }
        if ($open_parent) {
            $toc .= '</li>';
        }
        $toc .= '</ul></nav></div>';
        return substr($updated, 0, $insert_at) . $toc . substr($updated, $insert_at);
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
