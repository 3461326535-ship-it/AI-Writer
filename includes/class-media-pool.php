<?php
/**
 * Per-group product media pools.
 *
 * Selection happens once, when a group job is enqueued, and is stored in the
 * job's frozen config snapshot. Retries therefore reuse the same image and
 * video. Rotation is a shuffled bag: every eligible item is used once before
 * the pool is shuffled for the next cycle. Network/API/configuration failures
 * fall back to the product's existing media according to the group settings.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LISUN_AI_Writer_Media_Pool {

    const STATE_OPTION = 'lisun_ai_writer_media_rotation';
    const YOUTUBE_CACHE_PREFIX = 'lisun_ai_writer_yt_pool_';
    const IMAGE_TAXONOMY = 'wpmf-category';

    /**
     * Pick and reserve media for one freshly enqueued group job.
     *
     * @param array|object $group
     * @param array        $product Product evidence built by Product_Fetcher.
     * @return array
     */
    public static function select_for_group($group, $product) {
        $group = is_array($group) ? $group : (array) $group;
        $product = is_array($product) ? $product : array();
        $selection = array(
            'selected_at_utc' => gmdate('Y-m-d H:i:s'),
            'image' => array('source' => 'product'),
            'video' => array('source' => 'product'),
        );

        if (($group['image_source_mode'] ?? 'product') === 'wpmf_model') {
            $fallback = !isset($group['image_folder_fallback']) || !empty($group['image_folder_fallback']);
            $selection['image'] = self::select_image($group, $product, $fallback);
        }

        $settings = new LISUN_AI_Writer_Settings();
        $playlist = trim((string) ($group['youtube_playlist'] ?? ''));
        if (!empty($settings->get('youtube_rotation_enabled', false)) && $playlist !== '') {
            $fallback = !empty($settings->get('youtube_video_fallback', true));
            $selection['video'] = self::select_video($group, $product, $playlist, $fallback);
        }

        return $selection;
    }

    /**
     * Per-product YouTube playlist for the central content plan and manual runs.
     * A saved product playlist is an explicit opt-in; it does not depend on the
     * retired group switch.
     */
    public static function select_for_product($product_id, $product) {
        $product_id = (int) $product_id;
        $playlist = trim((string) get_post_meta($product_id, '_lisun_ai_youtube_playlist', true));
        if ($playlist === '') return null;
        $settings = new LISUN_AI_Writer_Settings();
        $fallback = !empty($settings->get('youtube_video_fallback', true));
        return array(
            'selected_at_utc' => gmdate('Y-m-d H:i:s'),
            'image' => array('source' => 'product'),
            'video' => self::select_video(array('id' => 0, 'media_scope' => 'product-' . $product_id), $product, $playlist, $fallback),
        );
    }

    /**
     * Apply the frozen selection to the product evidence immediately before
     * prompt construction and final media rendering.
     *
     * @param array $product
     * @param array $selection
     * @return array
     */
    public static function apply_to_product($product, $selection) {
        if (!is_array($product) || !is_array($selection)) {
            return $product;
        }
        $image = isset($selection['image']) && is_array($selection['image']) ? $selection['image'] : array();
        $resolved_image = array('source' => (string) ($image['source'] ?? 'product'));
        unset($product['selected_supporting_images']);
        if (($image['source'] ?? '') === 'wpmf_model' && !empty($image['attachment_id'])) {
            $id = absint($image['attachment_id']);
            $url = $id ? wp_get_attachment_url($id) : '';
            $attachment = $id ? get_post($id) : null;
            if ($id && $url && wp_attachment_is_image($id) && $attachment
                && $attachment->post_type === 'attachment' && $attachment->post_status === 'inherit') {
                $product['selected_image_id'] = $id;
                $product['selected_image_alt'] = sanitize_text_field((string) ($image['alt'] ?? ''));
                $product['selected_image_caption'] = sanitize_text_field((string) ($image['caption'] ?? ''));
                $product['image_url'] = (string) $url;
                unset($product['suppress_product_image']);
                $supporting = array();
                foreach ((array) ($image['supporting'] ?? array()) as $extra) {
                    $extra_id = !empty($extra['attachment_id']) ? absint($extra['attachment_id']) : 0;
                    $extra_post = $extra_id ? get_post($extra_id) : null;
                    if (!$extra_id || !$extra_post || $extra_post->post_type !== 'attachment' || $extra_post->post_status !== 'inherit'
                        || !wp_attachment_is_image($extra_id) || !wp_get_attachment_url($extra_id)) {
                        continue;
                    }
                    $supporting[] = array(
                        'attachment_id' => $extra_id,
                        'alt' => sanitize_text_field((string) ($extra['alt'] ?? '')),
                        'caption' => sanitize_text_field((string) ($extra['caption'] ?? '')),
                    );
                }
                $product['selected_supporting_images'] = $supporting;
                $resolved_image = array('source' => 'wpmf_model', 'attachment_id' => $id);
            } else {
                // The frozen attachment disappeared between enqueue and this
                // attempt (or before a retry). Honour the fallback policy that
                // was saved with the selection, not just the current setting.
                $fallback_allowed = !array_key_exists('fallback_allowed', $image) || !empty($image['fallback_allowed']);
                $resolved_image['requested_id'] = (int) $image['attachment_id'];
                $resolved_image['fallback_reason'] = 'attachment_unavailable';
                if ($fallback_allowed) {
                    $resolved_image['source'] = 'product_fallback';
                    unset($product['suppress_product_image']);
                } else {
                    $resolved_image['source'] = 'none';
                    $product['image_url'] = '';
                    $product['suppress_product_image'] = true;
                }
            }
        } elseif (($image['source'] ?? '') === 'none') {
            $product['image_url'] = '';
            // Clearing image_url alone is not enough: product_image_html()
            // otherwise resolves the original product attachment again.
            $product['suppress_product_image'] = true;
            $resolved_image['source'] = 'none';
            if (!empty($image['fallback_reason'])) {
                $resolved_image['fallback_reason'] = (string) $image['fallback_reason'];
            }
        } elseif (!empty($image['fallback_reason'])) {
            $resolved_image['fallback_reason'] = (string) $image['fallback_reason'];
        }
        if (empty($product['selected_image_id'])) {
            unset($product['selected_image_id'], $product['selected_image_alt'], $product['selected_image_caption']);
        }
        $resolved_video = array('source' => (string) ($selection['video']['source'] ?? 'product'));

        $video = isset($selection['video']) && is_array($selection['video']) ? $selection['video'] : array();
        if (($video['source'] ?? '') === 'youtube_playlist' && self::is_valid_video_id((string) ($video['video_id'] ?? ''))) {
            $id = (string) $video['video_id'];
            $product['video_id'] = $id;
            $product['video_platform'] = 'youtube';
            $product['video_url'] = 'https://www.youtube.com/embed/' . rawurlencode($id) . '?autoplay=0';
            $product['video_thumb'] = 'https://i.ytimg.com/vi/' . rawurlencode($id) . '/sddefault.jpg';
            $product['video_title'] = sanitize_text_field((string) ($video['title'] ?? ''));
            $resolved_video = array('source' => 'youtube_playlist', 'video_id' => $id, 'playlist_id' => (string) ($video['playlist_id'] ?? ''));
        } elseif (($video['source'] ?? '') === 'none') {
            $product['video_id'] = '';
            $product['video_platform'] = '';
            $product['video_url'] = '';
            $product['video_thumb'] = '';
            $resolved_video = array('source' => 'none');
            if (!empty($video['fallback_reason'])) {
                $resolved_video['fallback_reason'] = (string) $video['fallback_reason'];
            }
        } elseif (!empty($video['fallback_reason'])) {
            $resolved_video['fallback_reason'] = (string) $video['fallback_reason'];
        }
        $product['_lisun_resolved_media'] = array('image' => $resolved_image, 'video' => $resolved_video);
        return $product;
    }

    /**
     * Convert the frozen selection into small audit fields on the article.
     */
    public static function audit_meta($selection, $product = array()) {
        if (!is_array($selection)) {
            return array();
        }
        $meta = array();
        $image = isset($selection['image']) && is_array($selection['image']) ? $selection['image'] : array();
        $video = isset($selection['video']) && is_array($selection['video']) ? $selection['video'] : array();
        if (is_array($product) && isset($product['_lisun_resolved_media']['image']) && is_array($product['_lisun_resolved_media']['image'])) {
            $image = array_merge($image, $product['_lisun_resolved_media']['image']);
        }
        if (is_array($product) && isset($product['_lisun_resolved_media']['video']) && is_array($product['_lisun_resolved_media']['video'])) {
            $video = array_merge($video, $product['_lisun_resolved_media']['video']);
        }
        if (!empty($image['source'])) {
            $meta['_lisun_media_image_source'] = sanitize_key((string) $image['source']);
            if (($image['source'] ?? '') === 'wpmf_model' && !empty($image['attachment_id'])) {
                $meta['_lisun_media_image_id'] = (int) $image['attachment_id'];
            }
            if (!empty($image['requested_id'])) {
                $meta['_lisun_media_image_requested_id'] = (int) $image['requested_id'];
            }
            if (!empty($image['fallback_reason'])) {
                $meta['_lisun_media_image_fallback_reason'] = sanitize_key((string) $image['fallback_reason']);
            }
        }
        if (!empty($video['source'])) {
            $meta['_lisun_media_video_source'] = sanitize_key((string) $video['source']);
            if (($video['source'] ?? '') === 'youtube_playlist' && !empty($video['video_id'])) {
                $meta['_lisun_media_video_id'] = sanitize_text_field((string) $video['video_id']);
            }
            if (!empty($video['playlist_id'])) {
                $meta['_lisun_media_playlist_id'] = sanitize_text_field((string) $video['playlist_id']);
            }
            if (!empty($video['fallback_reason'])) {
                $meta['_lisun_media_video_fallback_reason'] = sanitize_key((string) $video['fallback_reason']);
            }
        }
        if (!empty($selection['selected_at_utc'])) {
            $meta['_lisun_media_selected_at_utc'] = sanitize_text_field((string) $selection['selected_at_utc']);
        }
        return $meta;
    }

    /**
     * Rotate a shuffled bag without replacement. The original product media
     * is kept in the bag but deprioritised while an alternative exists, so
     * the first selected item visibly differs from the old fixed media.
     */
    public static function rotate_pick($remaining, $eligible, $avoid = null) {
        $nonempty = function ($value) { return $value !== '' && $value !== null; };
        $eligible = array_values(array_unique(array_filter(is_array($eligible) ? $eligible : array(), $nonempty)));
        $remaining = array_values(array_intersect(is_array($remaining) ? $remaining : array(), $eligible));
        $new_cycle = false;
        if (empty($remaining)) {
            $remaining = $eligible;
            shuffle($remaining);
            $new_cycle = true;
        }
        if (empty($remaining)) {
            return null;
        }
        $chosen = array_shift($remaining);
        if ($avoid !== null && (string) $chosen === (string) $avoid && !empty($remaining)) {
            foreach ($remaining as $index => $candidate) {
                if ((string) $candidate !== (string) $avoid) {
                    $chosen = $candidate;
                    unset($remaining[$index]);
                    $remaining = array_values($remaining);
                    $remaining[] = $avoid;
                    break;
                }
            }
        }
        return array(
            'chosen' => $chosen,
            'remaining' => array_values($remaining),
            'new_cycle' => $new_cycle,
        );
    }

    private static function select_image($group, $product, $fallback) {
        $model = trim((string) ($product['model'] ?? ''));
        if ($model === '') {
            return self::fallback('image', $fallback, 'missing_model');
        }
        $ids = self::wpmf_image_ids_for_model($model);
        if (empty($ids)) {
            return self::fallback('image', $fallback, 'empty_folder');
        }
        $original_id = !empty($product['id']) ? (int) (new LISUN_AI_Writer_Product_Fetcher())->get_product_image_id((int) $product['id']) : 0;
        $scope = 'image:' . (int) ($group['id'] ?? 0) . ':' . strtolower($model);
        $id = self::take_from_cycle($scope, $ids, $original_id ?: null);
        if (!$id) {
            return self::fallback('image', $fallback, 'rotation_unavailable');
        }
        $id = (int) $id;
        $choice = self::image_choice($id, $model);
        if (!$choice) {
            return self::fallback('image', $fallback, 'attachment_unavailable');
        }
        // House structure allows one body image only. Keep the snapshot's
        // optional array empty for backward compatibility; older snapshots
        // still render through product_image_html() alone.
        $supporting = array();
        return array_merge($choice, array('source' => 'wpmf_model', 'model' => $model, 'fallback_allowed' => (bool) $fallback, 'supporting' => $supporting));
    }

    /**
     * Pick up to two additional distinct same-model images for an article.
     * Preference goes to attachments with human-readable curation metadata;
     * the product's old fixed image is not used as a supporting image.
     */
    public static function supporting_images_for_model($model, $hero_id, $original_id = 0) {
        $model = trim((string) $model);
        $hero_id = (int) $hero_id;
        $original_id = (int) $original_id;
        if ($model === '' || $hero_id <= 0) {
            return array();
        }
        $candidates = array();
        foreach (self::wpmf_image_ids_for_model($model) as $candidate_id) {
            $candidate_id = (int) $candidate_id;
            if ($candidate_id === $hero_id || ($original_id && $candidate_id === $original_id)) {
                continue;
            }
            $candidate = self::image_choice($candidate_id, $model);
            if ($candidate) {
                $candidates[] = array('choice' => $candidate, 'quality' => self::supporting_quality($candidate_id, $candidate), 'id' => $candidate_id);
            }
        }
        usort($candidates, function ($a, $b) {
            return $b['quality'] === $a['quality'] ? $a['id'] <=> $b['id'] : $b['quality'] <=> $a['quality'];
        });
        $supporting = array();
        foreach (array_slice($candidates, 0, 2) as $entry) {
            $supporting[] = $entry['choice'];
        }
        return $supporting;
    }

    private static function image_choice($id, $model) {
        $id = (int) $id;
        $url = $id > 0 ? (string) wp_get_attachment_url($id) : '';
        $attachment = $id > 0 ? get_post($id) : null;
        if ($id <= 0 || $url === '' || !$attachment) {
            return null;
        }
        $decode = function ($text) {
            return trim((string) html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        };
        $alt = $decode(get_post_meta($id, '_wp_attachment_image_alt', true));
        $title = $decode($attachment->post_title);
        $caption = $decode($attachment->post_excerpt);
        if ($alt === '') {
            $alt = $title !== '' ? $title : $model;
        }
        if ($caption === '' || !self::is_clean_caption($caption)) {
            $caption = $alt;
        }
        return array(
            'attachment_id' => $id,
            'url' => $url,
            'alt' => sanitize_text_field($alt),
            'caption' => sanitize_text_field($caption),
        );
    }

    private static function supporting_quality($id, $choice) {
        $score = 0;
        $own_alt = trim((string) get_post_meta($id, '_wp_attachment_image_alt', true));
        $text = (string) $choice['alt'];
        if ($own_alt !== '') {
            $score += 2;
        }
        if (!preg_match('/[_]|aspect-ratio|\.(?:jpe?g|png|webp|gif)|\d{3,}\s*[x×]\s*\d{3,}|&#/iu', $text)) {
            $score += 2;
        }
        if (count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY)) >= 3) {
            $score++;
        }
        return $score;
    }

    private static function is_clean_caption($caption) {
        $caption = trim(wp_strip_all_tags((string) $caption));
        if ($caption === '' || mb_strlen($caption) > 160) {
            return false;
        }
        if (substr_count($caption, ',') + substr_count($caption, '，') >= 5) {
            return false;
        }
        return count(preg_split('/\s+/u', $caption, -1, PREG_SPLIT_NO_EMPTY)) <= 22;
    }

    private static function select_video($group, $product, $configured_playlist, $fallback) {
        $playlist_id = self::playlist_id_from_value($configured_playlist);
        if ($playlist_id === '') {
            return self::fallback('video', $fallback, 'invalid_playlist');
        }
        $settings = new LISUN_AI_Writer_Settings();
        $api_key = trim((string) $settings->get('youtube_api_key', ''));
        if ($api_key === '') {
            return self::fallback('video', $fallback, 'missing_api_key');
        }
        $pool = self::youtube_playlist_videos($playlist_id, $api_key);
        if (empty($pool['videos'])) {
            if (class_exists('LISUN_AI_Writer_Logger')) {
                LISUN_AI_Writer_Logger::warning('YouTube playlist pool unavailable; product video fallback policy applied.', array(
                    'group_id' => (int) ($group['id'] ?? 0),
                    'playlist_id' => $playlist_id,
                    'reason' => (string) ($pool['error'] ?? 'empty'),
                ));
            }
            return self::fallback('video', $fallback, (string) ($pool['error'] ?? 'empty_playlist'));
        }
        $titles = array();
        $ids = array();
        foreach ($pool['videos'] as $video) {
            $id = (string) ($video['id'] ?? '');
            if (self::is_valid_video_id($id) && !isset($titles[$id])) {
                $ids[] = $id;
                $titles[$id] = (string) ($video['title'] ?? '');
            }
        }
            $scope = 'youtube:' . (string) ($group['media_scope'] ?? (int) ($group['id'] ?? 0)) . ':' . $playlist_id;
        $avoid = self::is_valid_video_id((string) ($product['video_id'] ?? '')) ? (string) $product['video_id'] : null;
        $chosen = self::take_from_cycle($scope, $ids, $avoid);
        if (!is_string($chosen) || $chosen === '' || !isset($titles[$chosen])) {
            return self::fallback('video', $fallback, 'rotation_unavailable');
        }
        return array(
            'source' => 'youtube_playlist',
            'video_id' => $chosen,
            'platform' => 'youtube',
            'title' => sanitize_text_field($titles[$chosen]),
            'playlist_id' => $playlist_id,
            'url' => 'https://www.youtube.com/embed/' . rawurlencode($chosen) . '?autoplay=0',
            'fallback_allowed' => (bool) $fallback,
        );
    }

    private static function fallback($kind, $allowed, $reason) {
        if ($kind === 'video') {
            return array('source' => $allowed ? 'product_fallback' : 'none', 'fallback_reason' => $reason, 'fallback_allowed' => (bool) $allowed);
        }
        return array('source' => $allowed ? 'product_fallback' : 'none', 'fallback_reason' => $reason, 'fallback_allowed' => (bool) $allowed);
    }

    /**
     * Resolve a group's WP Media Folder model folder to eligible image IDs.
     */
    public static function wpmf_image_ids_for_model($model) {
        $model = trim((string) $model);
        if ($model === '' || !taxonomy_exists(self::IMAGE_TAXONOMY)) {
            return array();
        }
        $terms = get_terms(array('taxonomy' => self::IMAGE_TAXONOMY, 'hide_empty' => false, 'name' => $model));
        if (is_wp_error($terms) || empty($terms)) {
            return array();
        }
        $ids = array();
        foreach ($terms as $term) {
            $found = get_posts(array(
                'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
                'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true,
                'tax_query' => array(array('taxonomy' => self::IMAGE_TAXONOMY, 'field' => 'term_id', 'terms' => (int) $term->term_id)),
            ));
            foreach ((array) $found as $id) {
                $id = (int) $id;
                if ($id && self::attachment_is_eligible_image($id, $model)) {
                    $ids[$id] = $id;
                }
            }
        }
        return array_values($ids);
    }

    public static function attachment_is_eligible_image($attachment_id, $model) {
        $mime = (string) get_post_mime_type($attachment_id);
        if (!in_array($mime, array('image/jpeg', 'image/png', 'image/webp', 'image/gif'), true)) {
            return false;
        }
        $metadata = wp_get_attachment_metadata($attachment_id);
        if (!is_array($metadata) || (int) ($metadata['width'] ?? 0) < 200 || (int) ($metadata['height'] ?? 0) < 200) {
            return false;
        }
        $attachment = get_post($attachment_id);
        if (!$attachment) {
            return false;
        }
        $file = basename((string) get_attached_file($attachment_id));
        $haystack = (string) $attachment->post_title . ' ' . $file . ' ' . (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
        return self::attachment_text_matches_model($haystack, $model);
    }

    /**
     * A folder may contain several images of the same model. If a file/title
     * explicitly names a directly suffixed variant (ZY-3S in ZY-3), exclude
     * it unless the exact model also appears. Images with no model text are
     * allowed because the operator curated the folder for this model.
     */
    public static function attachment_text_matches_model($text, $model) {
        $text = (string) $text;
        $model = trim((string) $model);
        if ($model === '') {
            return false;
        }
        $tokens = preg_split('/[^A-Za-z0-9]+/u', $model, -1, PREG_SPLIT_NO_EMPTY);
        if (empty($tokens)) {
            return true;
        }
        $quoted = array_map('preg_quote', $tokens);
        $body = implode('[\\s_-]*', $quoted);
        if (preg_match('/(?<![A-Za-z0-9])' . $body . '(?![A-Za-z0-9])/iu', $text)) {
            return true;
        }
        if (preg_match('/(?<![A-Za-z0-9])' . $body . '[A-Za-z0-9]+/iu', $text)) {
            return false;
        }
        return true;
    }

    public static function playlist_id_from_value($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9_-]{10,200}$/', $value)) {
            return $value;
        }
        if (stripos($value, 'youtube.com') !== false && stripos($value, '://') === false) {
            $value = 'https://' . $value;
        }
        $query = parse_url($value, PHP_URL_QUERY);
        if (!$query) {
            return '';
        }
        parse_str($query, $args);
        $id = isset($args['list']) && is_scalar($args['list']) ? trim((string) $args['list']) : '';
        return preg_match('/^[A-Za-z0-9_-]{10,200}$/', $id) ? $id : '';
    }

    private static function is_valid_video_id($id) {
        return preg_match('/^[A-Za-z0-9_-]{6,20}$/', (string) $id) === 1;
    }

    /**
     * Read and cache an embeddable YouTube playlist, preserving its order.
     * Positive cache: 30 minutes. Errors are negatively cached for 5 minutes.
     */
    public static function youtube_playlist_videos($playlist_id, $api_key) {
        $playlist_id = trim((string) $playlist_id);
        $api_key = trim((string) $api_key);
        if (!preg_match('/^[A-Za-z0-9_-]{10,200}$/', $playlist_id) || $api_key === '') {
            return array('videos' => array(), 'error' => 'invalid_request');
        }
        $minute = defined('MINUTE_IN_SECONDS') ? MINUTE_IN_SECONDS : 60;
        $cache_key = self::YOUTUBE_CACHE_PREFIX . md5($playlist_id . '|' . hash('sha256', $api_key));
        $cached = get_transient($cache_key);
        if (is_array($cached) && isset($cached['videos']) && is_array($cached['videos'])) {
            return $cached;
        }
        $result = self::fetch_youtube_playlist($playlist_id, $api_key);
        set_transient($cache_key, $result, empty($result['videos']) ? 5 * $minute : 30 * $minute);
        return $result;
    }

    private static function fetch_youtube_playlist($playlist_id, $api_key) {
        $items = array();
        $seen = array();
        $token = '';
        for ($page = 0; $page < 5; $page++) {
            $args = array('part' => 'snippet,contentDetails', 'playlistId' => $playlist_id, 'maxResults' => 50, 'key' => $api_key);
            if ($token !== '') {
                $args['pageToken'] = $token;
            }
            $response = wp_remote_get('https://www.googleapis.com/youtube/v3/playlistItems?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986), array('timeout' => 15, 'redirection' => 0));
            $parsed = self::decode_youtube_response($response);
            if (!empty($parsed['error'])) {
                return array('videos' => array(), 'error' => $parsed['error']);
            }
            foreach ((array) ($parsed['data']['items'] ?? array()) as $row) {
                $id = (string) ($row['contentDetails']['videoId'] ?? ($row['snippet']['resourceId']['videoId'] ?? ''));
                if (!self::is_valid_video_id($id) || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $items[] = array('id' => $id, 'title' => self::clean_youtube_title((string) ($row['snippet']['title'] ?? '')));
            }
            $token = (string) ($parsed['data']['nextPageToken'] ?? '');
            if ($token === '') {
                break;
            }
        }
        if (empty($items)) {
            return array('videos' => array(), 'error' => 'empty_playlist');
        }

        $allowed = array();
        foreach (array_chunk(array_keys($seen), 50) as $ids) {
            $url = 'https://www.googleapis.com/youtube/v3/videos?' . http_build_query(array(
                'part' => 'status,contentDetails', 'id' => implode(',', $ids), 'key' => $api_key,
            ), '', '&', PHP_QUERY_RFC3986);
            $parsed = self::decode_youtube_response(wp_remote_get($url, array('timeout' => 15, 'redirection' => 0)));
            if (!empty($parsed['error'])) {
                return array('videos' => array(), 'error' => $parsed['error']);
            }
            foreach ((array) ($parsed['data']['items'] ?? array()) as $row) {
                $id = (string) ($row['id'] ?? '');
                $status = isset($row['status']) && is_array($row['status']) ? $row['status'] : array();
                if ($id !== '' && !empty($status['embeddable'])
                    && in_array((string) ($status['privacyStatus'] ?? ''), array('public', 'unlisted'), true)
                    && ($status['uploadStatus'] ?? 'processed') === 'processed') {
                    $allowed[$id] = true;
                }
            }
        }
        $videos = array();
        foreach ($items as $item) {
            if (isset($allowed[$item['id']])) {
                $videos[] = $item;
            }
        }
        return array('videos' => $videos, 'error' => empty($videos) ? 'no_embeddable_videos' : '');
    }

    private static function decode_youtube_response($response) {
        if (is_wp_error($response)) {
            return array('error' => 'transport_' . sanitize_key($response->get_error_code()));
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($data)) {
            $status = isset($data['error']['status']) ? sanitize_key((string) $data['error']['status']) : '';
            $reason = isset($data['error']['errors'][0]['reason']) ? sanitize_key((string) $data['error']['errors'][0]['reason']) : '';
            $suffix = $reason !== '' ? $reason : $status;
            return array('error' => 'http_' . $code . ($suffix !== '' ? '_' . $suffix : ''));
        }
        return array('data' => $data, 'error' => '');
    }

    private static function clean_youtube_title($title) {
        $title = wp_strip_all_tags((string) $title);
        if (function_exists('html_entity_decode')) {
            $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim($title);
    }

    private static function take_from_cycle($scope, $eligible, $avoid = null) {
        $nonempty = function ($value) { return $value !== '' && $value !== null; };
        $eligible = array_values(array_unique(array_filter(is_array($eligible) ? $eligible : array(), $nonempty)));
        if (empty($eligible) || !LISUN_AI_Writer_Admission_Lock::acquire(5)) {
            return null;
        }
        try {
            $state = get_option(self::STATE_OPTION, array());
            if (!is_array($state)) {
                $state = array();
            }
            $entry = isset($state[$scope]) && is_array($state[$scope]) ? $state[$scope] : array();
            $picked = self::rotate_pick((array) ($entry['remaining'] ?? array()), $eligible, $avoid);
            if (!$picked) {
                return null;
            }
            $state[$scope] = array(
                'remaining' => $picked['remaining'],
                'last_id' => $picked['chosen'],
                'last_selected_at_utc' => gmdate('Y-m-d H:i:s'),
                'cycle' => max(1, (int) ($entry['cycle'] ?? 0) + (!empty($picked['new_cycle']) ? 1 : 0)),
            );
            update_option(self::STATE_OPTION, $state, false);
            return $picked['chosen'];
        } finally {
            LISUN_AI_Writer_Admission_Lock::release();
        }
    }
}
