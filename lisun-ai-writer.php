<?php
/**
 * LISUN AI Writer — WordPress 插件
 *
 * @package           LISUN_AI_Writer
 * @author            LISUN Group
 * @copyright         2026 LISUN Group
 * @license           GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       LISUN AI Writer
 * Plugin URI:        https://www.lisungroup.com
 * Description:       读取产品数据，通过 AI 自动生成学术论文格式行业文章。支持产品分组独立调度、多 AI 提供商、SEO 元数据生成、四级日志系统，中英文双语。
 * Version:           2.8.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            LISUN Group
 * Author URI:        https://www.lisungroup.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lisun-ai-writer
 * Domain Path:       /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

// ==================== 插件常量 ====================
define('LISUN_AI_WRITER_VERSION', '2.8.0');
define('LISUN_AI_WRITER_DIR', plugin_dir_path(__FILE__));
define('LISUN_AI_WRITER_URL', plugin_dir_url(__FILE__));
define('LISUN_AI_WRITER_BASENAME', plugin_basename(__FILE__));
define('LISUN_AI_WRITER_POST_TYPE', 'post'); // 默认文章类型，可到设置页切换为 news

// 获取当前生效的文章类型（优先取设置中的 target_post_type，fallback 常量）
function lisun_ai_writer_get_post_type() {
    return LISUN_AI_Writer_Settings::get_active_post_type();
}

/** @deprecated v2.7.0 Use LISUN_AI_Writer_Settings::get_product_source_type_static() */
function lisun_ai_writer_get_product_source_type() {
    return LISUN_AI_Writer_Settings::get_product_source_type_static();
}

/** @deprecated v2.7.0 Use LISUN_AI_Writer_Settings::get_product_source_category_id_static() */
function lisun_ai_writer_get_product_source_category_id() {
    return LISUN_AI_Writer_Settings::get_product_source_category_id_static();
}

/** @deprecated v2.7.0 Use LISUN_AI_Writer_Settings::is_category_product_source_static() */
function lisun_ai_writer_is_category_product_source() {
    return LISUN_AI_Writer_Settings::is_category_product_source_static();
}

/** @deprecated v2.7.0 Use LISUN_AI_Writer_Settings::get_model_source_static() */
function lisun_ai_writer_get_model_source() {
    return LISUN_AI_Writer_Settings::get_model_source_static();
}

/** @deprecated v2.7.0 Use LISUN_AI_Writer_Product_Fetcher::get_model_from_tag_static() */
function lisun_ai_writer_get_model_from_tag($post_id) {
    return LISUN_AI_Writer_Product_Fetcher::get_model_from_tag_static($post_id);
}

// ==================== 加载模块 ====================
require_once LISUN_AI_WRITER_DIR . 'includes/class-db.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-capabilities.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-logger.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-settings.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-api-ledger.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-content-planner.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-inventory-admin.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-budget-guard.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-admission-lock.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-job-repository.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-job-service.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-product-group.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-post-type.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-product-fetcher.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-ai-provider.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-deepseek-api.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-openai-api.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-claude-api.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-gemini-api.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-openrouter-api.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-prompt-builder.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-content-validator.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-rankmath-aligner.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-media-pool.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-media.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-article-generator.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-group-scheduler.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-seo-generator.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-cron.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-admin-pages.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-admin-ajax.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-topic-research.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-scheduled-topics.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-topic-admin.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-admin-ui.php';

// ==================== 初始化插件 ====================
class LISUN_AI_Writer {

    private static $instance = null;
    private $settings;
    private $post_type;
    private $product_fetcher;
    private $ai_api;
    private $prompt_builder;
    private $article_generator;
    private $group_scheduler;
    private $cron;
    private $admin_ui;
    private $media;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->init_modules();
        $this->register_hooks();
    }

    private function init_modules() {
        $this->settings          = new LISUN_AI_Writer_Settings();
        $this->post_type         = new LISUN_AI_Writer_Post_Type();
        $this->product_fetcher   = new LISUN_AI_Writer_Product_Fetcher();
        $this->ai_api             = new LISUN_AI_Writer_Deepseek_API();
        $this->prompt_builder    = new LISUN_AI_Writer_Prompt_Builder();
        $this->article_generator = new LISUN_AI_Writer_Article_Generator(
            $this->product_fetcher,
            $this->prompt_builder,
            $this->ai_api
        );
        $this->group_scheduler  = new LISUN_AI_Writer_Group_Scheduler();
        $this->cron              = new LISUN_AI_Writer_Cron(
            $this->article_generator,
            $this->group_scheduler
        );
        $this->admin_ui          = new LISUN_AI_Writer_Admin_UI(
            $this->article_generator,
            $this->product_fetcher
        );
        $this->media             = new LISUN_AI_Writer_Media();
        LISUN_AI_Writer_Inventory_Admin::init();
    }

    private function register_hooks() {
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
        add_action('init', array($this, 'load_textdomain'));
        add_action('init', array($this, 'maybe_upgrade'), 1);
    }

    /**
     * 插件激活：建表 + 安排 Cron
     */
    public function activate() {
        LISUN_AI_Writer_Capabilities::install();
        LISUN_AI_Writer_DB::maybe_create_tables();
        $this->cron->schedule();
        LISUN_AI_Writer_Logger::info('Plugin activated');
    }

    /**
     * Cheap version check; actual DDL only runs when schema/version is behind.
     */
    public function maybe_upgrade() {
        LISUN_AI_Writer_DB::maybe_create_tables();
    }

    /**
     * 插件停用
     */
    public function deactivate() {
        $this->cron->unschedule();
        LISUN_AI_Writer_Logger::info('Plugin deactivated');
    }

    public function load_textdomain() {
        load_plugin_textdomain(
            'lisun-ai-writer',
            false,
            dirname(LISUN_AI_WRITER_BASENAME) . '/languages'
        );
    }

    public function get_settings()          { return $this->settings; }
    public function get_post_type()         { return $this->post_type; }
    public function get_product_fetcher()   { return $this->product_fetcher; }
    public function get_ai_api()            { return $this->ai_api; }
    public function get_deepseek_api()      { return $this->ai_api; } // backward compatibility
    public function get_prompt_builder()    { return $this->prompt_builder; }
    public function get_article_generator() { return $this->article_generator; }
    public function get_cron()              { return $this->cron; }
    public function get_admin_ui()          { return $this->admin_ui; }
}

LISUN_AI_Writer::get_instance();
