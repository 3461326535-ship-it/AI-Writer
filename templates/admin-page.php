<?php
/**
 * 管理页面模板 — 产品列表 + 生成文章
 *
 * @var array  $products
 * @var int    $total
 * @var int    $pages
 * @var int    $page
 * @var array  $processed_ids
 * @var string $current_lang
 * @var string $current_status
 * @var string $search
 * @var array  $groups
 * @var string $group_id
 */
if (!defined('ABSPATH')) exit;

$lang   = $lang   ?? $current_lang   ?? 'zh';
$status = $status ?? $current_status ?? 'draft';
?>

<div class="wrap lisun-ai-writer-wrap">
    <h1><?php esc_html_e('文章创作', 'lisun-ai-writer'); ?></h1>
    <?php LISUN_AI_Writer_Admin_Pages::creation_tabs('products'); ?>

    <!-- 筛选栏 -->
    <div class="lisun-toolbar">
        <form method="get" class="lisun-filter-form">
            <input type="hidden" name="page" value="lisun-ai-writer-products">
            <input type="text" name="s" value="<?php echo esc_attr($search); ?>"
                   placeholder="<?php esc_attr_e('搜索产品...', 'lisun-ai-writer'); ?>" class="lisun-search-input">
            <select name="group_id">
                <option value=""><?php esc_html_e('所有产品', 'lisun-ai-writer'); ?></option>
                <?php foreach ($groups as $g): ?>
                    <option value="<?php echo esc_attr($g['id']); ?>" <?php selected($group_id, $g['id']); ?>>
                        <?php echo esc_html("{$g['name']} ({$g['product_count']})"); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <select name="lang">
                <option value="zh" <?php selected($lang, 'zh'); ?>><?php esc_html_e('中文', 'lisun-ai-writer'); ?></option>
                <option value="en" <?php selected($lang, 'en'); ?>><?php esc_html_e('英文', 'lisun-ai-writer'); ?></option>
            </select>
            <label class="lisun-plan-only-filter" style="display:inline-flex;align-items:center;gap:5px;white-space:nowrap"><input type="checkbox" name="in_plan" value="1" <?php checked(!empty($in_plan)); ?>><?php echo esc_html(sprintf(__('计划产品 (%d)', 'lisun-ai-writer'), count($plan_product_ids ?? array()))); ?></label>
            <span class="description"><?php esc_html_e('手动生成仅保存草稿，可填写本次关键词', 'lisun-ai-writer'); ?></span>
            <button type="submit" class="button"><?php esc_html_e('筛选', 'lisun-ai-writer'); ?></button>
        </form>
        <div class="lisun-stats">
            <?php printf(esc_html__('%d 个产品 / %d 已生成', 'lisun-ai-writer'), $total, count($processed_ids)); ?>
        </div>
    </div>

    <!-- 产品表格 -->
    <div class="lisun-product-table-wrap">
    <table class="wp-list-table widefat striped lisun-product-table" style="table-layout:auto">
        <thead>
            <tr>
                <th style="width:50px">ID</th>
                <th><?php esc_html_e('产品名称', 'lisun-ai-writer'); ?></th>
                <th style="width:110px"><?php esc_html_e('型号', 'lisun-ai-writer'); ?></th>
                <th style="width:90px"><?php esc_html_e('状态', 'lisun-ai-writer'); ?></th>
                <th style="width:235px"><?php esc_html_e('操作', 'lisun-ai-writer'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($products)): ?>
                <tr><td colspan="5"><?php esc_html_e('没有找到产品。', 'lisun-ai-writer'); ?></td></tr>
            <?php else: ?>
                <?php foreach ($products as $product): ?>
                    <tr id="product-row-<?php echo esc_attr($product['id']); ?>">
                        <td><?php echo esc_html($product['id']); ?></td>
                        <td>
                            <strong><?php echo esc_html($product['title']); ?></strong>
                            <div class="row-actions">
                                <a href="<?php echo esc_url($product['url']); ?>" target="_blank"><?php esc_html_e('查看', 'lisun-ai-writer'); ?></a>
                                | <a href="<?php echo esc_url(get_edit_post_link($product['id'])); ?>" target="_blank"><?php esc_html_e('编辑', 'lisun-ai-writer'); ?></a>
                            </div>
                        </td>
                        <td><code><?php echo esc_html($product['model'] ?? '—'); ?></code></td>
                        <td>
                            <?php if (in_array($product['id'], $processed_ids)): ?>
                                <span class="lisun-badge lisun-badge-done">↻ <?php esc_html_e('已生成', 'lisun-ai-writer'); ?></span>
                            <?php else: ?>
                                <span class="lisun-badge lisun-badge-pending"><?php esc_html_e('未生成', 'lisun-ai-writer'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <input class="aiw-keyword" type="text" maxlength="100"
                                   aria-label="<?php esc_attr_e('本次生成使用的关键词', 'lisun-ai-writer'); ?>"
                                   placeholder="<?php esc_attr_e('关键词（可选）', 'lisun-ai-writer'); ?>">
                            <button class="button button-primary lisun-generate-btn"
                                    data-product-id="<?php echo esc_attr($product['id']); ?>"
                                    data-language="<?php echo esc_attr($lang); ?>"
                                    data-status="draft">
                                <svg class="lisun-gen-icon" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path fill="currentColor" d="M17.65 6.35A7.95 7.95 0 0 0 12 4a8 8 0 1 0 7.75 10h-2.1A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35Z"/></svg>
                                <?php esc_html_e('生成', 'lisun-ai-writer'); ?>
                            </button>
                            <span class="lisun-result" id="result-<?php echo esc_attr($product['id']); ?>"></span>
                        </td>
                        <td style="white-space:nowrap">
                            <button class="button lisun-icon-btn lisun-toggle-ext" data-product-id="<?php echo esc_attr($product['id']); ?>" title="<?php esc_attr_e('外站链接', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('外站链接', 'lisun-ai-writer'); ?>"><?php echo LISUN_AI_Writer_Admin_Pages::icon('link'); ?></button>
                            <button class="button lisun-icon-btn lisun-toggle-fv" data-product-id="<?php echo esc_attr($product['id']); ?>" title="<?php esc_attr_e('备用视频', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('备用视频', 'lisun-ai-writer'); ?>"><?php echo LISUN_AI_Writer_Admin_Pages::icon('video'); ?></button>
                        </td>
                    </tr>

                    <!-- 外站链接面板行 -->
                    <tr class="lisun-ext-panel" id="ext-panel-<?php echo esc_attr($product['id']); ?>" style="display:none">
                        <td colspan="5" style="background:#fef9e7;border-bottom:2px solid #f0d070;padding:10px 14px">
                            <label style="display:block;font-size:12px;font-weight:600;color:#856404;margin-bottom:4px">🔗 <?php esc_html_e('产品外站链接', 'lisun-ai-writer'); ?></label>
                            <input type="url" class="lisun-product-ext large-text" id="ext-input-<?php echo esc_attr($product['id']); ?>"
                                   data-product-id="<?php echo esc_attr($product['id']); ?>"
                                   placeholder="<?php esc_attr_e('https://other-site.com/product/xxx', 'lisun-ai-writer'); ?>"
                                   style="display:block;width:100%;max-width:600px;box-sizing:border-box;border:1px solid #e0c060;border-radius:4px;padding:6px 10px;font-size:13px">
                            <div style="display:flex;align-items:center;gap:8px;margin-top:6px">
                                <button class="button button-small lisun-save-ext" data-product-id="<?php echo esc_attr($product['id']); ?>"><?php esc_html_e('保存', 'lisun-ai-writer'); ?></button>
                                <span class="lisun-ext-result" id="ext-result-<?php echo esc_attr($product['id']); ?>" style="font-size:12px"></span>
                            </div>
                        </td>
                    </tr>

                    <!-- 备用视频面板行 -->
                    <tr class="lisun-fv-panel lisun-panel-row" id="fv-panel-<?php echo esc_attr($product['id']); ?>" style="display:none">
                        <td colspan="5" style="background:#f0f4ff;border-bottom:2px solid #b0c4f0;padding:10px 14px">
                            <label style="display:block;font-size:12px;font-weight:600;color:#2f4ac2;margin-bottom:4px">🎬 <?php esc_html_e('产品备用视频 ID', 'lisun-ai-writer'); ?></label>
                            <input type="text" class="lisun-product-fv large-text" id="fv-input-<?php echo esc_attr($product['id']); ?>"
                                   data-product-id="<?php echo esc_attr($product['id']); ?>"
                                   placeholder="<?php esc_attr_e('YouTube ID 或 Bilibili aid', 'lisun-ai-writer'); ?>"
                                   style="display:block;width:100%;max-width:600px;box-sizing:border-box;border:1px solid #a0b8e8;border-radius:4px;padding:6px 10px;font-size:13px">
                            <div style="display:flex;align-items:center;gap:8px;margin-top:6px">
                                <button class="button button-small lisun-save-fv" data-product-id="<?php echo esc_attr($product['id']); ?>"><?php esc_html_e('保存', 'lisun-ai-writer'); ?></button>
                                <span class="lisun-fv-result" id="fv-result-<?php echo esc_attr($product['id']); ?>" style="font-size:12px"></span>
                            </div>
                            <p style="margin:6px 0 0;font-size:11px;color:#6b7db3"><?php esc_html_e('产品自身无视频时使用此 ID。', 'lisun-ai-writer'); ?></p>
                            <div style="height:1px;background:#cbd8f5;margin:10px 0"></div>
                            <label style="display:block;font-size:12px;font-weight:600;color:#2f4ac2;margin-bottom:4px"><?php esc_html_e('YouTube 播放列表', 'lisun-ai-writer'); ?></label>
                            <input type="text" class="lisun-product-playlist large-text" id="playlist-input-<?php echo esc_attr($product['id']); ?>" data-product-id="<?php echo esc_attr($product['id']); ?>" placeholder="https://www.youtube.com/playlist?list=..." style="display:block;width:100%;max-width:600px;box-sizing:border-box;border:1px solid #a0b8e8;border-radius:4px;padding:6px 10px;font-size:13px">
                            <div style="display:flex;align-items:center;gap:8px;margin-top:6px">
                                <button type="button" class="button button-small lisun-save-playlist" data-product-id="<?php echo esc_attr($product['id']); ?>"><?php esc_html_e('保存播放列表', 'lisun-ai-writer'); ?></button>
                                <span class="lisun-playlist-result" id="playlist-result-<?php echo esc_attr($product['id']); ?>" style="font-size:12px"></span>
                            </div>
                        </td>
                    </tr>

                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
    </div>

    <?php if ($pages > 1): ?>
        <div class="tablenav"><div class="tablenav-pages">
            <?php
            $base_url = add_query_arg(
                    array('page' => 'lisun-ai-writer-products', 'lang' => $lang, 'status' => $status, 's' => $search, 'group_id' => $group_id, 'in_plan' => !empty($in_plan) ? 1 : 0),
                admin_url('admin.php')
            );
            for ($i = 1; $i <= $pages; $i++) {
                printf('<a href="%s&paged=%d" class="%s" style="margin:0 2px">%d</a>',
                    esc_url($base_url), $i,
                    ($i === $page) ? 'current button' : 'button', $i);
            }
            ?>
        </div></div>
    <?php endif; ?>
</div>

<script>
window.LISUN_PROCESSED_IDS = <?php echo json_encode($processed_ids); ?>;
// fv 面板 — 行内版本，setTimeout(0) 确保在 admin.js 之后执行，避免双绑
jQuery(document).ready(function($){
    var AJAX = ajaxurl || (window.LISUN_AI_Writer && window.LISUN_AI_Writer.ajax_url);
    var NONCE = (window.LISUN_AI_Writer && window.LISUN_AI_Writer.nonce);

    setTimeout(function(){
        // 展开/收起
        $(document).off('click', '.lisun-toggle-fv').on('click', '.lisun-toggle-fv', function(){
            var pid = $(this).data('product-id');
            var $p = $('#fv-panel-'+pid);
            if ($p.hasClass('fv-open')) {
                $p.removeClass('fv-open').hide();
            } else {
                $('.lisun-ext-panel,.lisun-fv-panel,.lisun-kw-panel').not($p).removeClass('fv-open').hide();
                var $inp = $('#fv-input-'+pid);
                if (!$inp.data('loaded')) {
                    $.ajax({
                        url: AJAX, type: 'POST', dataType: 'json',
                        data: {action:'lisun_get_fallback_video',nonce:NONCE,product_id:pid},
                        success: function(r){ if(r.success) $inp.val(r.data.fallback_video); }
                    });
                    $inp.data('loaded', true);
                }
                var $pl = $('#playlist-input-'+pid);
                if (!$pl.data('loaded')) {
                    $.ajax({
                        url: AJAX, type: 'POST', dataType: 'json',
                        data: {action:'lisun_get_product_youtube_playlist',nonce:NONCE,product_id:pid},
                        success: function(r){ if(r.success) $pl.val(r.data.youtube_playlist || ''); }
                    });
                    $pl.data('loaded', true);
                }
                $p.addClass('fv-open')[0].style.setProperty('display','table-row','important');
            }
        });

        // 保存
        $(document).off('click', '.lisun-save-fv').on('click', '.lisun-save-fv', function(){
            var pid = $(this).data('product-id');
            var vid = $('#fv-input-'+pid).val().trim();
            var $btn = $(this), $res = $('#fv-result-'+pid);
            $btn.prop('disabled',true).text('...');
            $.ajax({
                url: AJAX, type: 'POST', dataType: 'json',
                data: {action:'lisun_save_fallback_video',nonce:NONCE,product_id:pid,fallback_video:vid},
                success: function(r){
                    $res.css('color',r.success?'#1a7d2c':'#d63638').text(r.success?'✓':'✗').fadeIn().delay(1500).fadeOut();
                },
                error: function(){ $res.css('color','#d63638').text('✗').fadeIn().delay(1500).fadeOut(); },
                complete: function(){ $btn.prop('disabled',false).text('保存'); }
            });
        });
        $(document).off('click', '.lisun-save-playlist').on('click', '.lisun-save-playlist', function(){
            var pid = $(this).data('product-id');
            var playlist = $('#playlist-input-'+pid).val().trim();
            var $btn = $(this), $res = $('#playlist-result-'+pid);
            $btn.prop('disabled',true).text('...');
            $.ajax({
                url: AJAX, type: 'POST', dataType: 'json',
                data: {action:'lisun_save_product_youtube_playlist',nonce:NONCE,product_id:pid,youtube_playlist:playlist},
                success: function(r){
                    $res.css('color',r.success?'#1a7d2c':'#d63638').text(r.success?'✓':((r.data&&r.data.message)||'✗')).fadeIn().delay(1500).fadeOut();
                },
                error: function(xhr){ var msg=xhr.responseJSON&&xhr.responseJSON.data&&xhr.responseJSON.data.message; $res.css('color','#d63638').text(msg||'✗').fadeIn().delay(1500).fadeOut(); },
                complete: function(){ $btn.prop('disabled',false).text('保存播放列表'); }
            });
        });
    }, 0);
});
</script>
