<?php
/**
 * LISUN AI Writer — 卸载清理
 *
 * 删除插件创建的自定义数据库表
 * 在 WordPress 插件管理页点击 "删除" 时自动执行
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

$tables = array(
    $wpdb->prefix . 'lisun_ai_writer_groups',
    $wpdb->prefix . 'lisun_ai_writer_group_products',
    $wpdb->prefix . 'lisun_ai_writer_logs',
    $wpdb->prefix . 'lisun_ai_writer_jobs',
    $wpdb->prefix . 'lisun_ai_writer_api_calls',
);

foreach ($tables as $table) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
    $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
}

// 清理选项
delete_option('lisun_ai_writer_settings');
delete_option('lisun_ai_writer_db_version');
delete_option('lisun_ai_writer_last_processed_id');
delete_option('lisun_aiw_topic_quota');
delete_option('lisun_aiw_scheduled_workflows');

// 清理插件添加的 postmeta（产品级 + 文章级）
$plugin_meta_keys = array(
    '_lisun_product_id',
    '_lisun_language',
    '_lisun_generated_at',
    '_lisun_api_usage',
    '_lisun_generated_by',
    '_lisun_ai_keywords',
    '_lisun_external_link',
    '_lisun_fallback_video',
    '_lisun_meta_title',
    '_lisun_meta_description',
    '_lisun_focus_keyword',
    '_lisun_job_id',
    '_lisun_group_id',
    '_lisun_cycle_no',
    '_lisun_review_status',
    '_lisun_generated_title_hash',
    '_lisun_generated_content_hash',
    '_lisun_target_keyword',
    '_lisun_topic_research',
    '_lisun_auto_publish_job_id',
    '_lisun_claims',
    '_lisun_used_evidence_ids',
    '_lisun_word_count',
    '_lisun_provider',
    '_lisun_model',
    '_lisun_seo_status',
    '_lisun_ai_reference_notes',
);
$placeholders = implode(',', array_fill(0, count($plugin_meta_keys), '%s'));
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ({$placeholders})",
        $plugin_meta_keys
    )
);

// 清理 Cron 定时任务
wp_clear_scheduled_hook('lisun_ai_writer_cron');
wp_clear_scheduled_hook('lisun_ai_writer_run_next_job');
foreach (wp_roles()->roles as $role_name => $unused_role) {
    $role = get_role($role_name);
    if ($role) {
        $role->remove_cap('manage_lisun_ai_writer');
        $role->remove_cap('generate_lisun_ai_articles');
    }
}

// 清理 Transient 缓存
delete_transient('lisun_ai_writer_tables_ok');
