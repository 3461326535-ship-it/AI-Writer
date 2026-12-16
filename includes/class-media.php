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
    public static function product_image_html($product) {
        $alt = trim((string) ($product['title'] ?? ''));
        if ($alt === '') {
            $alt = __('Product image', 'lisun-ai-writer');
        }

        $img_html = '';
        $attachment_id = !empty($product['id'])
            ? (new LISUN_AI_Writer_Product_Fetcher())->get_product_image_id((int) $product['id'])
            : 0;
        if ($attachment_id) {
            $img_html = wp_get_attachment_image($attachment_id, 'large', false, array(
                'alt'     => $alt,
                'loading' => 'lazy',
                'decoding' => 'async',
            ));
        }

        if (!$img_html && !empty($product['image_url'])) {
            $img_html = '<img src="' . esc_url($product['image_url']) . '" alt="' . esc_attr($alt)
                . '" loading="lazy" decoding="async" />';
        }

        if (!$img_html) {
            return '';
        }

        return '<figure class="lisun-ai-product-figure">' . $img_html
            . '<figcaption>' . esc_html($alt) . '</figcaption></figure>';
    }
}
