<?php
/**
 * 后台管理界面 — 协调器
 *
 * 负责菜单注册、资源加载、AJAX 路由。
 * 页面渲染委托给 LISUN_AI_Writer_Admin_Pages，
 * AJAX 处理委托给 LISUN_AI_Writer_Admin_Ajax。
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Admin_UI {

    private $generator;
    private $product_fetcher;
    private $pages;
    private $ajax;

    public function __construct($generator, $product_fetcher) {
        $this->generator       = $generator;
        $this->product_fetcher = $product_fetcher;

        // 实例化委托对象
        $this->pages = new LISUN_AI_Writer_Admin_Pages($generator, $product_fetcher);
        $this->ajax  = new LISUN_AI_Writer_Admin_Ajax($generator, $product_fetcher);

        // 菜单
        add_action('admin_menu', array($this, 'register_menus'));
        // Keep the original routes registered through WordPress access checks.
        add_action('admin_head', array($this, 'hide_tab_routes'));
        add_filter('submenu_file', array($this, 'highlight_section'));

        // AJAX 路由
        add_action('wp_ajax_lisun_generate_article',       array($this->ajax, 'ajax_generate_article'));
        add_action('wp_ajax_lisun_test_api',               array($this->ajax, 'ajax_test_api'));
        add_action('wp_ajax_lisun_cron_trigger',           array($this->ajax, 'ajax_cron_trigger'));
        add_action('wp_ajax_lisun_create_group',           array($this->ajax, 'ajax_create_group'));
        add_action('wp_ajax_lisun_delete_group',           array($this->ajax, 'ajax_delete_group'));
        add_action('wp_ajax_lisun_add_to_group',           array($this->ajax, 'ajax_add_to_group'));
        add_action('wp_ajax_lisun_remove_from_group',      array($this->ajax, 'ajax_remove_from_group'));
        add_action('wp_ajax_lisun_get_group_products',     array($this->ajax, 'ajax_get_group_products'));
        add_action('wp_ajax_lisun_save_keywords',          array($this->ajax, 'ajax_save_keywords'));
        add_action('wp_ajax_lisun_save_group_schedule',    array($this->ajax, 'ajax_save_group_schedule'));
        add_action('wp_ajax_lisun_save_product_keywords',  array($this->ajax, 'ajax_save_product_keywords'));
        add_action('wp_ajax_lisun_get_product_keywords',   array($this->ajax, 'ajax_get_product_keywords'));
        add_action('wp_ajax_lisun_ai_search_products',     array($this->ajax, 'ajax_search_products'));
        add_action('wp_ajax_lisun_get_logs',               array($this->ajax, 'ajax_get_logs'));
        add_action('wp_ajax_lisun_log_stats',              array($this->ajax, 'ajax_log_stats'));
        add_action('wp_ajax_lisun_clear_debug_logs',       array($this->ajax, 'ajax_clear_debug_logs'));
        add_action('wp_ajax_lisun_get_group_articles',     array($this->ajax, 'ajax_get_group_articles'));
        add_action('wp_ajax_lisun_export_group',           array($this->ajax, 'ajax_export_group'));
        add_action('wp_ajax_lisun_import_group',           array($this->ajax, 'ajax_import_group'));
        add_action('wp_ajax_lisun_save_external_link',     array($this->ajax, 'ajax_save_external_link'));
        add_action('wp_ajax_lisun_get_external_link',      array($this->ajax, 'ajax_get_external_link'));
        add_action('wp_ajax_lisun_save_fallback_video',    array($this->ajax, 'ajax_save_fallback_video'));
        add_action('wp_ajax_lisun_get_fallback_video',     array($this->ajax, 'ajax_get_fallback_video'));
        add_action('wp_ajax_lisun_save_product_youtube_playlist', array($this->ajax, 'ajax_save_product_youtube_playlist'));
        add_action('wp_ajax_lisun_get_product_youtube_playlist',  array($this->ajax, 'ajax_get_product_youtube_playlist'));
        add_action('wp_ajax_lisun_get_jobs',                array($this->ajax, 'ajax_get_jobs'));
        add_action('wp_ajax_lisun_retry_job',               array($this->ajax, 'ajax_retry_job'));
        add_action('wp_ajax_lisun_cancel_job',              array($this->ajax, 'ajax_cancel_job'));
        add_action('wp_ajax_lisun_job_status',              array($this->ajax, 'ajax_job_status'));
        add_action('wp_ajax_lisun_restart_group_cycle',     array($this->ajax, 'ajax_restart_group_cycle'));
        add_action('wp_ajax_lisun_run_group_now',            array($this->ajax, 'ajax_run_group_now'));

        add_action('wp_ajax_lisun_inline_topics', array('LISUN_AI_Writer_Topic_Admin', 'inline_topics'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('admin_init', array($this, 'ensure_tables'));
    }

    public function hide_tab_routes() {
        if (current_user_can(LISUN_AI_Writer_Capabilities::GENERATE)) {
            remove_submenu_page('lisun-ai-writer', 'lisun-ai-writer-topics');
        }
        remove_submenu_page('lisun-ai-writer', 'lisun-ai-writer-logs');
        remove_submenu_page('lisun-ai-writer', 'lisun-ai-writer-groups');
    }

    public function highlight_section($file) {
        global $plugin_page;
        if ($plugin_page === 'lisun-ai-writer-topics') {
            return isset($_GET['workflow_group']) ? 'lisun-ai-writer-groups' : 'lisun-ai-writer-products';
        }
        return $plugin_page === 'lisun-ai-writer-logs' ? 'lisun-ai-writer-jobs' : $file;
    }

    public function ensure_tables() {
        LISUN_AI_Writer_DB::maybe_create_tables();
    }

    /**
     * 注册菜单（Dashboard 作为主页面，委托页面渲染给 Admin_Pages）
     */
    public function register_menus() {
        // 仪表盘 — 主菜单入口
        add_menu_page(
            'LISUN AI Writer', 'AI Writer',
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer',
            array($this->pages, 'render_dashboard_page'),
            'dashicons-edit-page', 30
        );

        // 仪表盘
        add_submenu_page(
            'lisun-ai-writer', __('工作台', 'lisun-ai-writer'),
            __('工作台', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer',
            array($this->pages, 'render_dashboard_page')
        );

        // 产品列表 + 生成
        add_submenu_page(
            'lisun-ai-writer', __('内容计划', 'lisun-ai-writer'),
            __('内容计划', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer-plan',
            array('LISUN_AI_Writer_Inventory_Admin', 'render')
        );

        add_submenu_page(
            'lisun-ai-writer', __('产品与创作', 'lisun-ai-writer'),
            __('产品与创作', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::GENERATE, 'lisun-ai-writer-products',
            array($this->pages, 'render_main_page')
        );

        add_submenu_page(
            'lisun-ai-writer', __('文章管理', 'lisun-ai-writer'),
            __('文章管理', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer-articles',
            array($this->pages, 'render_articles_page')
        );

        add_submenu_page(
            'lisun-ai-writer', __('自主选题与关键词', 'lisun-ai-writer'),
            __('自主选题', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer-topics',
            array('LISUN_AI_Writer_Topic_Admin', 'render')
        );

        add_submenu_page(
            'lisun-ai-writer', __('分组与定时', 'lisun-ai-writer'),
            __('分组与定时', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer-groups',
            array($this->pages, 'render_groups_page')
        );

        add_submenu_page(
            'lisun-ai-writer', __('生成日志', 'lisun-ai-writer'),
            __('生成日志', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer-logs',
            array($this->pages, 'render_logs_page')
        );

        add_submenu_page(
            'lisun-ai-writer', __('任务与日志', 'lisun-ai-writer'),
            __('任务与日志', 'lisun-ai-writer'),
            LISUN_AI_Writer_Capabilities::MANAGE, 'lisun-ai-writer-jobs',
            array($this->pages, 'render_jobs_page')
        );

        add_submenu_page(
            'lisun-ai-writer', __('设置', 'lisun-ai-writer'),
            __('设置', 'lisun-ai-writer'),
            'manage_options', 'lisun-ai-writer-settings',
            array($this->pages, 'render_settings_page')
        );
    }

    /**
     * 加载资源（只要是 AI Writer 后台页面就加载）
     */
    public function enqueue_assets($hook) {
        // 宽松匹配：hook 名包含 lisun-ai-writer 就加载
        if (strpos($hook, 'lisun-ai-writer') === false) return;

        wp_enqueue_style('lisun-ai-writer-admin',
            LISUN_AI_WRITER_URL . 'assets/css/admin.css',
            array(), filemtime(LISUN_AI_WRITER_DIR . 'assets/css/admin.css'));

        wp_enqueue_script('lisun-ai-writer-admin',
            LISUN_AI_WRITER_URL . 'assets/js/admin.js',
            array('jquery'), filemtime(LISUN_AI_WRITER_DIR . 'assets/js/admin.js'), true);

        wp_localize_script('lisun-ai-writer-admin', 'LISUN_AI_Writer', array(
            'publish' => (new LISUN_AI_Writer_Settings())->get_default_status() === 'publish',
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('lisun_ai_writer_nonce'),
            'i18n'     => array(
                'generating'       => __('正在生成...', 'lisun-ai-writer'),
                'success'          => __('生成成功！', 'lisun-ai-writer'),
                'error'            => __('失败: ', 'lisun-ai-writer'),
                'existing_keyword' => __('该产品已有进行中的任务，本次关键词未生效。', 'lisun-ai-writer'),
                'confirm_resume_publish' => __('此组已授权自动发布，恢复计划后将按已保存的流程直接公开发布。确认恢复？', 'lisun-ai-writer'),
                'confirm_generate' => __('确认为该产品生成文章吗？', 'lisun-ai-writer'),
            'confirm_regenerate' => __('该产品此语言已经生成过文章。仍要再生成一篇吗？', 'lisun-ai-writer'),
                'queued'           => __('已加入队列，等待生成…', 'lisun-ai-writer'),
                'retrying'         => __('等待自动重试…', 'lisun-ai-writer'),
                'job_missing'      => __('缺少任务 ID。', 'lisun-ai-writer'),
                'confirm_cancel_job' => __('确定取消这个任务吗？', 'lisun-ai-writer'),
                'confirm_restart_cycle' => __('确定开始这个分组的下一轮吗？', 'lisun-ai-writer'),
                'confirm_run_group_now' => __('确定立即生成下一篇？将消耗 AI 额度；已授权自动发布时会直接公开。', 'lisun-ai-writer'),
                'running'          => __('正在入队…', 'lisun-ai-writer'),
                'confirm_delete'   => __('确认删除？此操作不可恢复。', 'lisun-ai-writer'),
                'view_article'     => __('查看', 'lisun-ai-writer'),
                'edit_article'     => __('编辑', 'lisun-ai-writer'),
                'test_success'     => __('API 连接成功！', 'lisun-ai-writer'),
                'test_fail'        => __('API 连接失败: ', 'lisun-ai-writer'),
                'cron_triggered'   => __('已触发一次生成。', 'lisun-ai-writer'),
                'cron_no_product'  => __('没有待处理产品。', 'lisun-ai-writer'),
                'group_created'    => __('分组已创建。', 'lisun-ai-writer'),
                'group_deleted'    => __('分组已删除。', 'lisun-ai-writer'),
                'logs_cleared'     => __('Debug 日志已清理。', 'lisun-ai-writer'),
                'search_placeholder' => __('搜产品名称 / 型号 / ID...', 'lisun-ai-writer'),
                'search_no_results'  => __('未找到产品', 'lisun-ai-writer'),
                'search_error'       => __('搜索失败', 'lisun-ai-writer'),
                'add_to_group_btn'   => __('加入分组', 'lisun-ai-writer'),
                'adding'             => __('添加中...', 'lisun-ai-writer'),
                'save'               => __('保存', 'lisun-ai-writer'),
                'saved'              => __('已保存', 'lisun-ai-writer'),
                'save_keywords'      => __('保存', 'lisun-ai-writer'),
                'saving'             => __('保存中...', 'lisun-ai-writer'),
                'save_schedule'      => __('保存', 'lisun-ai-writer'),
                'loading'            => __('加载中...', 'lisun-ai-writer'),
                'load_failed'        => __('加载失败', 'lisun-ai-writer'),
                'no_products'        => __('暂无产品，请搜索添加', 'lisun-ai-writer'),
                'products_count'     => __('个产品', 'lisun-ai-writer'),
                'total_prefix'       => __('共', 'lisun-ai-writer'),
                'total_suffix'       => __('个', 'lisun-ai-writer'),
                'no_articles'        => __('暂无生成文章', 'lisun-ai-writer'),
                'articles_count'     => __('篇', 'lisun-ai-writer'),
                'network_error'      => __('网络错误，请重试', 'lisun-ai-writer'),
                'confirm_remove'     => __('确定将此产品移出分组？', 'lisun-ai-writer'),
                'import_success'     => __('导入成功', 'lisun-ai-writer'),
                'import_fail'        => __('导入失败', 'lisun-ai-writer'),
                'add_success'        => __('已添加', 'lisun-ai-writer'),
                'schedule_enabled'   => __('已启用', 'lisun-ai-writer'),
                'schedule_paused'    => __('已暂停', 'lisun-ai-writer'),
            ),
        ));
    }
}
