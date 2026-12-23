<?php
/**
 * Safe server-rendered product media for generated articles.
 *
 * Video markup is produced on render through a shortcode. No script or
 * executable iframe is stored inside post content or an ACF field.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Media {

    public function __construct() {
        add_shortcode('lisun_ai_video', array($this, 'render_video_shortcode'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_frontend_assets'));
    }

    /**
     * Load the scoped article reset only on generated singular content.
     * The LISUN theme has broad global heading rules, so generated articles
     * opt into a neutral (all: revert) heading baseline instead of bare h tags.
     */
    public function enqueue_frontend_assets() {
        if (!is_singular()) {
            return;
        }
        $post_id = get_queried_object_id();
        if (!$post_id) {
            return;
        }
        $generated = (bool) get_post_meta($post_id, '_lisun_job_id', true);
        $content = (string) get_post_field('post_content', $post_id);
        if (!$generated && strpos($content, 'lisun-ai-article') === false) {
            return;
        }
        wp_enqueue_style(
            'lisun-ai-writer-article',
            LISUN_AI_WRITER_URL . 'assets/css/article.css',
            array(),
            (string) (filemtime(LISUN_AI_WRITER_DIR . 'assets/css/article.css') ?: LISUN_AI_WRITER_VERSION)
        );
        wp_enqueue_script(
            'lisun-ai-writer-article-video',
            LISUN_AI_WRITER_URL . 'assets/js/article-video.js',
            array('jquery'),
            (string) (filemtime(LISUN_AI_WRITER_DIR . 'assets/js/article-video.js') ?: LISUN_AI_WRITER_VERSION),
            true
        );
    }

    public static function build_video_shortcode($platform, $video_id) {
        $platform = sanitize_key($platform);
        $video_id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $video_id);
        if ($video_id === '' || !in_array($platform, array('youtube', 'bilibili'), true)) {
            return '';
        }
        return '[lisun_ai_video platform="' . esc_attr($platform) . '" id="' . esc_attr($video_id) . '"]';
    }

    public function render_video_shortcode($atts) {
        $atts = shortcode_atts(array(
            'platform' => '',
            'id'       => '',
        ), (array) $atts, 'lisun_ai_video');

        $platform = sanitize_key($atts['platform']);
        $id = (string) $atts['id'];
        $src = '';

        if ($platform === 'youtube' && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id)) {
            // The LISUN news template uses click-to-play thumbnails with the
            // same .video/data-url contract as its legacy articles. The
            // bundled tiny script handles clicks on themes without the LISUN
            // handler; LISUN's own detail-shared.js keeps ownership there.
            $post_id = function_exists('get_the_ID') ? (int) get_the_ID() : 0;
            $wrapped = false;
            if ($post_id) {
                $post_type = get_post_type($post_id);
                $raw = $post_type === 'news'
                    ? get_post_meta($post_id, 'news-text', true)
                    : get_post_meta($post_id, 'articles-text', true);
                if (!is_string($raw) || $raw === '') {
                    $post = get_post($post_id);
                    $raw = $post ? (string) $post->post_content : '';
                }
                $wrapped = is_string($raw) && strpos($raw, 'lisun-ai-article') !== false;
            }
            $theme_handles_video = function_exists('get_stylesheet') && in_array(get_stylesheet(), array('lisun'), true);
            if ($wrapped || $theme_handles_video) {
            $embed = 'https://www.youtube.com/embed/' . rawurlencode($id) . '?autoplay=1';
            $thumbnail = 'https://i.ytimg.com/vi/' . rawurlencode($id) . '/sddefault.jpg';
            return '<div class="video" data-url="' . esc_url($embed) . '"><i class="video_play fa"></i> '
                . '<img src="' . esc_url($thumbnail) . '" alt="video" width="640" height="480" loading="lazy" decoding="async" /></div>';
            }
            // Legacy generated articles predate the wrapper and may run on a
            // theme without the LISUN handler: preserve their working iframe.
            $src = 'https://www.youtube.com/embed/' . rawurlencode($id) . '?autoplay=0';
            $title = __('Product video', 'lisun-ai-writer');
        } elseif ($platform === 'bilibili' && ctype_digit($id)) {
            $src = 'https://player.bilibili.com/player.html?aid=' . $id . '&page=1&autoplay=0';
            $title = __('Product video', 'lisun-ai-writer');
        }

        if ($src === '') {
            return '';
        }

        return '<div class="lisun-ai-video"><iframe loading="lazy" src="' . esc_url($src)
            . '" title="' . esc_attr($title)
            . '" allow="autoplay; encrypted-media; fullscreen" allowfullscreen></iframe></div>';
    }

    /**
     * Build the product image without relying on the model to write img HTML.
     */
    public static function product_image_html($product, $focus_keyword = '', $language = 'en') {
        if (!empty($product['suppress_product_image'])) {
            return '';
        }
        $title = trim((string) ($product['title'] ?? ''));
        $model = trim((string) ($product['model'] ?? ''));
        $name_parts = preg_split('/[|｜]/u', $title);
        if (!empty($name_parts[0])) {
            $title = trim($name_parts[0]);
        }
        $alt = ($model !== '' && stripos($title, $model) === false) ? trim($model . ' ' . $title) : $title;
        if ($alt === '') {
            $alt = __('Product image', 'lisun-ai-writer');
        }

        $img_html = '';
        $generated_alt = $alt;
        $selected_id = !empty($product['selected_image_id']) ? absint($product['selected_image_id']) : 0;
        $attachment_id = $selected_id ?: (!empty($product['id'])
            ? (new LISUN_AI_Writer_Product_Fetcher())->get_product_image_id((int) $product['id'])
            : 0);
        $caption = $alt;
        if ($selected_id) {
            $selected_alt = trim((string) ($product['selected_image_alt'] ?? ''));
            $selected_caption = trim((string) ($product['selected_image_caption'] ?? ''));
            $alt = $selected_alt !== '' ? $selected_alt : $generated_alt;
            $caption = $selected_caption !== '' ? $selected_caption : $alt;
        }
        $is_zh = (bool) preg_match('/^zh(?:[-_]|$)/i', (string) $language);
        if ($is_zh) {
            $localized_label = ($model !== '' ? $model : '产品');
            $line = $localized_label . ' 设备图';
            $alt = $focus_keyword !== '' ? $focus_keyword : $line;
            $caption = $line;
        } else {
            if (!self::caption_is_clean($caption)) {
                $caption = $generated_alt;
            }
            $alt = LISUN_AI_Writer_RankMath_Aligner::alt_with_keyword($alt, $focus_keyword);
        }
        if ($attachment_id) {
            $img_html = wp_get_attachment_image($attachment_id, 'medium', false, array(
                'alt'      => $alt,
                'loading'  => 'lazy',
                'decoding' => 'async',
                'class'    => 'wp-image-' . (int) $attachment_id . ' size-medium',
            ));
        }

        if (!$img_html && !empty($product['image_url'])) {
            $img_html = '<img src="' . esc_url($product['image_url']) . '" alt="' . esc_attr($alt)
                . '" loading="lazy" decoding="async" />';
        }

        if (!$img_html) {
            return '';
        }

        if ($attachment_id) {
            // Match the classic caption block already used throughout the
            // LISUN news archive: centered 400px medium image, 410px wrapper,
            // linked to the product page with a red caption.
            $product_url = !empty($product['id'])
                ? LISUN_AI_Writer_Post_Type::resolve_product_url((int) $product['id'])
                : '';
            $image_html = $product_url ? '<a href="' . esc_url($product_url) . '">' . $img_html . '</a>' : $img_html;
            return '<div class="wp-caption aligncenter" id="attachment_' . (int) $attachment_id . '" style="width: 410px">'
                . $image_html
                . '<p class="wp-caption-text"><span style="color: #ff0000;">' . esc_html($caption) . '</span></p></div>';
        }

        return '<figure class="lisun-ai-product-figure">' . $img_html
            . '<figcaption>' . esc_html($caption) . '</figcaption></figure>';
    }

    /**
     * Render optional supplementary images already frozen in the group media
     * snapshot. These are real, same-model assets from the curated folder;
     * missing extras are simply omitted and never trigger a legacy fallback.
     */
    public static function supporting_images_html($product, $focus_keyword = '', $language = 'en') {
        $images = isset($product['selected_supporting_images']) && is_array($product['selected_supporting_images'])
            ? $product['selected_supporting_images'] : array();
        if (empty($images)) {
            return '';
        }
        $figures = '';
        $is_zh = (bool) preg_match('/^zh(?:[-_]|$)/i', (string) $language);
        $model = trim((string) ($product['model'] ?? ''));
        foreach (array_slice($images, 0, 2) as $index => $image) {
            $id = !empty($image['attachment_id']) ? absint($image['attachment_id']) : 0;
            if (!$id) {
                continue;
            }
            $alt = trim((string) ($image['alt'] ?? ''));
            if ($alt === '') {
                $alt = trim((string) ($image['caption'] ?? ''));
            }
            $caption = trim((string) ($image['caption'] ?? ''));
            if ($caption === '') {
                $caption = $alt;
            }
            if ($is_zh) {
                $label = ($model !== '' ? $model : '产品') . ' 设备细节图 ' . ((int) $index + 1);
                $caption = $label;
                $alt = $focus_keyword !== '' ? $focus_keyword . ' — ' . $label : $label;
            } else {
                if (!self::caption_is_clean($caption)) {
                    $caption = $alt;
                }
                $alt = LISUN_AI_Writer_RankMath_Aligner::alt_with_keyword($alt, $focus_keyword);
            }
            $img = wp_get_attachment_image($id, 'medium', false, array(
                'alt'      => $alt,
                'loading'  => 'lazy',
                'decoding' => 'async',
                'class'    => 'lisun-ai-supporting-image wp-image-' . $id . ' size-medium',
            ));
            if (!$img) {
                continue;
            }
            $figures .= '<figure class="lisun-ai-supporting-figure">' . $img
                . '<figcaption>' . esc_html($caption) . '</figcaption></figure>';
        }
        return $figures !== '' ? '<div class="lisun-ai-supporting-gallery">' . $figures . '</div>' : '';
    }

    private static function caption_is_clean($caption) {
        $caption = trim(wp_strip_all_tags((string) $caption));
        if ($caption === '' || mb_strlen($caption) > 160) {
            return false;
        }
        if (substr_count($caption, ',') + substr_count($caption, '，') >= 5) {
            return false;
        }
        return count(preg_split('/\s+/u', $caption, -1, PREG_SPLIT_NO_EMPTY)) <= 22;
    }
}
