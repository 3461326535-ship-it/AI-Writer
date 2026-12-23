<?php
if (!defined('ABSPATH')) exit;

$metrics = array(
    array('archive', __('产品总数', 'lisun-ai-writer'), number_format_i18n($total_products)),
    array('media-document', __('已生成文章', 'lisun-ai-writer'), number_format_i18n($generated_articles)),
    array('clock', __('已启用计划', 'lisun-ai-writer'), $enabled_groups . ' / ' . count($groups)),
    array('chart-bar', __('预估费用', 'lisun-ai-writer'), '¥' . number_format($stats['estimated_cost'] ?? 0, 2)),
);
$intervals = LISUN_AI_Writer_Settings::get_cron_intervals();
?>
<div class="wrap lisun-ai-writer-wrap aiw-home">
    <h1>LISUN AI Writer <small> / <?php esc_html_e('工作台', 'lisun-ai-writer'); ?></small></h1>
    <section class="aiw-hero">
        <h2><?php esc_html_e('从一个产品开始写作', 'lisun-ai-writer'); ?></h2>
        <p><?php esc_html_e('已有关键词可直接生成草稿，也可以先让 AI 推荐选题。', 'lisun-ai-writer'); ?></p>
        <?php if (current_user_can(LISUN_AI_Writer_Capabilities::GENERATE)): ?>
            <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-products')); ?>">
                <span class="dashicons dashicons-edit"></span> <?php esc_html_e('写文章', 'lisun-ai-writer'); ?>
            </a>
        <?php endif; ?>
        <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-groups')); ?>">
            <span class="dashicons dashicons-clock"></span> <?php esc_html_e('自动写作', 'lisun-ai-writer'); ?>
        </a>
    </section>
    <section class="aiw-panel aiw-todos">
        <h2>待处理</h2>
        <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-articles&state=review')); ?>">审核草稿及待审文章 (<?php echo (int) $review->found_posts; ?>)</a>
        <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-jobs&job_status=failed')); ?>">查看失败任务 (<?php echo (int) $failed; ?>)</a>
        <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-groups&completed=1')); ?>">查看已完成轮次的计划 (<?php echo (int) $completed; ?>)</a>
    </section>
    <div class="aiw-metrics">
        <?php foreach ($metrics as list($icon, $label, $value)): ?>
            <section class="aiw-panel">
                <span class="dashicons dashicons-<?php echo esc_attr($icon); ?>"></span>
                <?php echo esc_html($label); ?>
                <strong><?php echo esc_html($value); ?></strong>
            </section>
        <?php endforeach; ?>
    </div>
    <div class="aiw-columns">
        <section class="aiw-panel">
            <a class="aiw-more" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-jobs')); ?>"><?php esc_html_e('全部任务 →', 'lisun-ai-writer'); ?></a>
            <h2><?php esc_html_e('最近任务', 'lisun-ai-writer'); ?></h2>
            <?php if (!$jobs): ?>
                <p><?php esc_html_e('还没有生成任务。选择产品生成第一篇草稿后，可在这里查看进度。', 'lisun-ai-writer'); ?></p>
            <?php endif; ?>
            <?php foreach ($jobs as $job): ?>
                <div class="aiw-line">
                    <div>
                        <strong><?php echo esc_html($job->product_title ?: '#' . $job->product_id); ?></strong>
                        <small><?php echo esc_html(get_date_from_gmt($job->created_at_utc, 'm-d H:i') . ' · ' . strtoupper($job->language)); ?></small>
                    </div>
                    <span class="lisun-job-status lisun-job-<?php echo esc_attr($job->status); ?>"><?php echo esc_html($labels[$job->status] ?? $job->status); ?></span>
                </div>
            <?php endforeach; ?>
        </section>
        <div>
            <section class="aiw-panel">
                <a class="aiw-more" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-groups')); ?>"><?php esc_html_e('管理 →', 'lisun-ai-writer'); ?></a>
                <h2><?php esc_html_e('定时计划', 'lisun-ai-writer'); ?></h2>
                <?php if (!$groups): ?>
                    <p><?php esc_html_e('新建计划后即可设置生成频率。', 'lisun-ai-writer'); ?></p>
                <?php endif; ?>
                <?php foreach (array_slice($groups, 0, 3) as $group): ?>
                    <div class="aiw-line">
                        <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-groups#group-card-' . (int) $group['id'])); ?>"><?php echo esc_html($group['name']); ?></a>
                        <span><?php echo empty($group['cron_enabled']) ? esc_html__('已暂停', 'lisun-ai-writer') : esc_html($intervals[$group['cron_interval']]['label'] ?? $group['cron_interval']); ?></span>
                    </div>
                <?php endforeach; ?>
            </section>
            <section class="aiw-panel">
                <?php if (current_user_can('manage_options')): ?>
                    <a class="aiw-more" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-settings')); ?>"><?php esc_html_e('修改 →', 'lisun-ai-writer'); ?></a>
                <?php endif; ?>
                <h2><?php esc_html_e('写作默认值', 'lisun-ai-writer'); ?></h2>
                <div class="aiw-line">AI <strong><?php echo esc_html($provider_label); ?></strong></div>
                <div class="aiw-line"><?php esc_html_e('文章语言', 'lisun-ai-writer'); ?><strong><?php echo $settings->get_default_language() === 'en' ? esc_html__('英文', 'lisun-ai-writer') : esc_html__('中文', 'lisun-ai-writer'); ?></strong></div>
                <div class="aiw-line"><?php esc_html_e('目标字数', 'lisun-ai-writer'); ?><strong><?php echo (int) $range['min']; ?> – <?php echo (int) $range['max']; ?></strong></div>
            </section>
        </div>
    </div>
</div>
