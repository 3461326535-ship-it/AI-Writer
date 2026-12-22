<?php
if (!defined('ABSPATH')) exit;

$period_labels = array('today' => __('今日', 'lisun-ai-writer'), 'week' => __('本周', 'lisun-ai-writer'), 'month' => __('本月', 'lisun-ai-writer'));
$period_ranges = array(
    'today' => wp_date('Y年n月j日', $insights['now_ts']),
    'week' => wp_date('n月j日', $insights['week_ts']) . '–' . wp_date('n月j日', $insights['now_ts']),
    'month' => wp_date('Y年n月', $insights['now_ts']),
);
$period_ranges['week'] .= ' · ' . __('周一至今', 'lisun-ai-writer');
$weekday_labels = array(1 => __('周一', 'lisun-ai-writer'), 2 => __('周二', 'lisun-ai-writer'), 3 => __('周三', 'lisun-ai-writer'), 4 => __('周四', 'lisun-ai-writer'), 5 => __('周五', 'lisun-ai-writer'), 6 => __('周六', 'lisun-ai-writer'), 7 => __('周日', 'lisun-ai-writer'));
$content_plan = LISUN_AI_Writer_Inventory_Planner::plan();
$inventory_summary = LISUN_AI_Writer_Inventory_Planner::summary($content_plan);
$next_plan_slots = LISUN_AI_Writer_Inventory_Planner::upcoming(1);
?>
<div class="wrap lisun-ai-writer-wrap aiw-home">
    <div class="aiw-dashboard-head">
        <div>
            <h1>LISUN AI Writer <small> / <?php esc_html_e('工作台', 'lisun-ai-writer'); ?></small></h1>
        </div>
        <div class="aiw-dashboard-actions">
            <?php if (current_user_can(LISUN_AI_Writer_Capabilities::GENERATE)): ?>
                <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-products')); ?>"><?php echo LISUN_AI_Writer_Admin_Pages::icon('edit'); ?><?php esc_html_e('生成文章', 'lisun-ai-writer'); ?></a>
            <?php endif; ?>
            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-topics')); ?>"><?php echo LISUN_AI_Writer_Admin_Pages::icon('search'); ?><?php esc_html_e('研究选题', 'lisun-ai-writer'); ?></a>
            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-logs&view=usage')); ?>"><?php esc_html_e('用量明细', 'lisun-ai-writer'); ?></a>
        </div>
    </div>

    <section class="aiw-periods" aria-label="<?php esc_attr_e('产出与费用周期概览', 'lisun-ai-writer'); ?>">
        <?php foreach ($period_labels as $key => $label): $period = $insights['periods'][$key]; ?>
            <article class="aiw-panel aiw-period-card aiw-period-<?php echo esc_attr($key); ?>">
                <div class="aiw-period-top"><span class="aiw-period-name"><?php echo esc_html($label); ?></span><span class="aiw-period-range"><?php echo esc_html($period_ranges[$key]); ?></span></div>
                <div class="aiw-period-output"><strong><?php echo (int) $period['made']; ?></strong><span><?php esc_html_e('篇', 'lisun-ai-writer'); ?></span></div>
                <div class="aiw-period-breakdown"><?php echo esc_html(sprintf(__('已发布 %1$d 篇 · 草稿/待处理 %2$d 篇', 'lisun-ai-writer'), $period['published'], $period['draft'])); ?></div>
                <div class="aiw-period-cost"><span><?php esc_html_e('预估费用', 'lisun-ai-writer'); ?></span><strong>¥<?php echo esc_html(number_format($period['cost'], 2)); ?></strong></div>
                <div class="aiw-period-api"><?php echo esc_html(sprintf(__('API %1$d 次 · 失败/重试 %2$d · %3$s tokens', 'lisun-ai-writer'), $period['calls'], $period['failed'], number_format_i18n($period['tokens']))); ?></div>
                <?php if ($period['budget'] > 0 && $period['budget_pct'] !== null): $over = $period['cost'] > $period['budget']; ?>
                    <div class="aiw-budget <?php echo $over ? 'is-over' : ''; ?>">
                        <div class="aiw-budget-label"><span><?php echo esc_html(sprintf(__('预算 ¥%s', 'lisun-ai-writer'), number_format($period['budget'], 2))); ?></span><strong><?php echo esc_html(sprintf(__('已用 %s%%', 'lisun-ai-writer'), number_format($period['budget_pct'], 1))); ?></strong></div>
                        <div class="aiw-budget-track"><span style="width:<?php echo esc_attr(min(100, max(0, $period['budget_pct']))); ?>%"></span></div>
                    </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>

    <section class="aiw-panel aiw-trend-panel">
        <div class="aiw-trend-head">
            <div><h2><?php esc_html_e('近14天每日产出', 'lisun-ai-writer'); ?></h2></div>
            <div class="aiw-trend-total"><strong><?php echo (int) $insights['total14']; ?></strong><span><?php esc_html_e('篇 / 14天', 'lisun-ai-writer'); ?></span><small><?php echo esc_html(sprintf(__('日均 %s 篇', 'lisun-ai-writer'), $insights['avg14'])); ?></small></div>
        </div>
        <div class="aiw-chart" role="img" aria-label="<?php echo esc_attr(sprintf(__('近14天每日产出，共%d篇，最高一天%d篇', 'lisun-ai-writer'), $insights['total14'], $insights['max'])); ?>">
            <?php foreach ($insights['days'] as $day): $is_today = $day['date'] === wp_date('Y-m-d', $insights['now_ts']); $height = $insights['max'] > 0 ? round($day['total'] / $insights['max'] * 100) : 0; $tip = sprintf(__('%1$s：生成 %2$d 篇（已发布 %3$d，草稿 %4$d）；API %5$d 次，估算费用 ¥%6$s'), $day['date'], $day['total'], $day['published'], $day['draft'], $day['calls'], number_format($day['cost'], 2)); ?>
                <div class="aiw-chart-col<?php echo $is_today ? ' is-today' : ''; ?>" title="<?php echo esc_attr($tip); ?>">
                    <span class="aiw-chart-value"><?php echo (int) $day['total']; ?></span>
                    <div class="aiw-chart-track"><div class="aiw-chart-bar<?php echo $day['total'] === 0 ? ' is-zero' : ''; ?>" style="height:<?php echo esc_attr($height); ?>%"></div></div>
                    <span class="aiw-chart-date"><?php echo esc_html($day['label']); ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <div class="aiw-columns">
        <section class="aiw-panel">
            <a class="aiw-more" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-jobs')); ?>"><?php esc_html_e('全部任务 →', 'lisun-ai-writer'); ?></a>
            <h2><?php esc_html_e('最近任务', 'lisun-ai-writer'); ?></h2>
            <?php if (!$jobs): ?><p><?php esc_html_e('暂无任务', 'lisun-ai-writer'); ?></p><?php endif; ?>
            <?php foreach ($jobs as $job): ?>
                <div class="aiw-line"><div><strong><?php echo esc_html($job->product_title ?: '#' . $job->product_id); ?></strong><small><?php echo esc_html(get_date_from_gmt($job->created_at_utc, 'm-d H:i') . ' · ' . strtoupper($job->language)); ?></small></div><span class="lisun-job-status lisun-job-<?php echo esc_attr($job->status); ?>"><?php echo esc_html($labels[$job->status] ?? $job->status); ?></span></div>
            <?php endforeach; ?>
        </section>
        <div>
            <section class="aiw-panel">
                <a class="aiw-more" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-plan')); ?>"><?php esc_html_e('管理 →', 'lisun-ai-writer'); ?></a>
                <h2><?php esc_html_e('内容计划', 'lisun-ai-writer'); ?></h2>
                <div class="aiw-line"><span><?php esc_html_e('状态', 'lisun-ai-writer'); ?></span><strong><?php echo $content_plan['enabled'] ? esc_html__('自动运行已开启', 'lisun-ai-writer') : esc_html__('自动运行已暂停', 'lisun-ai-writer'); ?></strong></div>
                <div class="aiw-line"><span><?php esc_html_e('每天', 'lisun-ai-writer'); ?></span><strong><?php echo esc_html(sprintf(__('%1$d篇 · %2$s', 'lisun-ai-writer'), (int) $inventory_summary['daily'], implode(' / ', $content_plan['slots']))); ?></strong></div>
                <div class="aiw-line"><span><?php esc_html_e('下次', 'lisun-ai-writer'); ?></span><strong><?php echo $next_plan_slots ? esc_html($next_plan_slots[0]['label']) : '—'; ?></strong></div>
                <div class="aiw-line"><span><?php esc_html_e('库存', 'lisun-ai-writer'); ?></span><strong><?php echo esc_html(sprintf(__('%1$d条 · 约%2$d天', 'lisun-ai-writer'), (int) $inventory_summary['available'], (int) $inventory_summary['days'])); ?></strong></div>
                <?php if ($content_plan['enabled'] && $inventory_summary['low']): $low_names = array(); foreach (array_slice($inventory_summary['low'], 0, 3) as $low_row) $low_names[] = ($low_row['model'] ?: $low_row['title']) . ' ' . $low_row['available'] . '/' . $low_row['total']; ?>
                    <div class="notice notice-warning inline" style="margin:10px 0 0"><p><?php echo esc_html__('库存偏低：', 'lisun-ai-writer') . esc_html(implode('、', $low_names)); ?></p></div>
                <?php endif; ?>
                <?php if ($content_plan['enabled'] && $inventory_summary['available'] < $inventory_summary['daily']): ?>
                    <div class="notice notice-error inline" style="margin:10px 0 0"><p><?php echo esc_html(sprintf(__('可用关键词不足：%d条 / 每日%d篇', 'lisun-ai-writer'), (int) $inventory_summary['available'], (int) $inventory_summary['daily'])); ?></p></div>
                <?php endif; ?>
            </section>
            <details class="aiw-panel aiw-history">
                <summary><?php esc_html_e('历史累计', 'lisun-ai-writer'); ?></summary>
                <div class="aiw-history-row"><span><?php esc_html_e('累计文章', 'lisun-ai-writer'); ?></span><strong><?php echo esc_html(number_format_i18n($generated_articles)); ?> <?php esc_html_e('篇', 'lisun-ai-writer'); ?></strong></div>
                <div class="aiw-history-row"><span><?php esc_html_e('累计预估费用', 'lisun-ai-writer'); ?></span><strong>¥<?php echo esc_html(number_format($stats['estimated_cost'] ?? 0, 2)); ?></strong></div>
                <div class="aiw-history-row"><span><?php esc_html_e('API 调用 / Token', 'lisun-ai-writer'); ?></span><strong><?php echo esc_html(number_format_i18n((int) $stats['total_calls']) . ' / ' . number_format_i18n((int) $stats['total_tokens'])); ?></strong></div>
                <div class="aiw-history-row"><span><?php esc_html_e('产品数', 'lisun-ai-writer'); ?></span><strong><?php echo esc_html(number_format_i18n($total_products)); ?></strong></div>
                <div class="aiw-history-row"><span><?php esc_html_e('同型号冷却', 'lisun-ai-writer'); ?></span><strong><?php echo esc_html(sprintf(__('%d天', 'lisun-ai-writer'), (int) $content_plan['cooldown_days'])); ?></strong></div>
                <div class="aiw-history-row"><span><?php esc_html_e('默认模型', 'lisun-ai-writer'); ?></span><strong><?php echo esc_html($provider_label); ?></strong></div>
                <div class="aiw-history-row"><span><?php esc_html_e('默认语言 / 字数', 'lisun-ai-writer'); ?></span><strong><?php echo $settings->get_default_language() === 'en' ? esc_html__('英文', 'lisun-ai-writer') : esc_html__('中文', 'lisun-ai-writer'); ?> · <?php echo (int) $range['min']; ?>–<?php echo (int) $range['max']; ?></strong></div>
            </details>
        </div>
    </div>
</div>
