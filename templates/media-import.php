<?php if (!defined('ABSPATH')) exit; ?>
<div data-part="media" hidden>
    <h2 id="aiw-kind"></h2>
    <p>下载的模板已列出全部产品（产品ID、型号、名称），只需在对应行的最后一列填写新值。确认后覆盖对应字段，重复、无效或未变化的行会跳过；兼容旧的两列格式。</p>
    <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" enctype="multipart/form-data">
        <?php wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce'); ?>
        <input type="hidden" name="action" value="lisun_aiw_inventory_action">
        <input type="hidden" name="aiw_action" value="media_preview">
        <input type="hidden" name="kind" value="">
        <textarea class="large-text" name="media_csv" rows="6" aria-label="产品资料"></textarea>
        <input type="file" name="media_file" accept=".csv,.tsv,.txt">
        <button class="button">预览导入</button>
    </form>
    <?php if ($media): ?>
        <form method="post" data-preview="<?php echo esc_attr($media['type']); ?>" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('lisun_aiw_inventory_action', 'lisun_aiw_inventory_nonce'); ?>
            <input type="hidden" name="action" value="lisun_aiw_inventory_action">
            <input type="hidden" name="aiw_action" value="media_commit">
            <input type="hidden" name="media_token" value="<?php echo esc_attr($_GET['media_token']); ?>">
            <table class="widefat striped">
                <thead><tr><th>产品 ID</th><th>产品</th><th>原值</th><th>新值</th><th>操作</th></tr></thead>
                <?php $count = 0; foreach ($media['rows'] as $row): $count += (int) $row['valid']; ?>
                    <tr><td><?php echo $row['id']; ?></td><td><?php echo esc_html($row['title'] ?? ''); ?></td><td><?php echo esc_html($row['old']); ?></td>
                    <td><?php echo esc_html($row['value']); ?></td><td><?php echo $row['valid'] ? '更新' : '跳过'; ?></td></tr>
                <?php endforeach; ?>
            </table>
            <button class="button button-primary" <?php disabled($count, 0); ?>>确认更新 <?php echo $count; ?> 条</button>
        </form>
    <?php endif; ?>
</div>
