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
 * @var array  $members
 * @var string $stock
 */
if (!defined('ABSPATH')) exit;

$lang   = $lang   ?? $current_lang   ?? 'zh';
$status = $status ?? $current_status ?? 'draft';
$playlist_mode = (bool) (new LISUN_AI_Writer_Settings())->get('youtube_rotation_enabled', false);
?>

<div class="wrap lisun-ai-writer-wrap">
    <h1><?php esc_html_e('产品与创作', 'lisun-ai-writer'); ?></h1>
    <?php LISUN_AI_Writer_Admin_Pages::creation_tabs('products'); ?>

    <!-- 筛选栏 -->
    <div class="lisun-toolbar">
        <form method="get" class="lisun-filter-form">
            <input type="hidden" name="page" value="lisun-ai-writer-products">
            <input type="text" name="s" value="<?php echo esc_attr($search); ?>"
                   placeholder="<?php esc_attr_e('搜索产品...', 'lisun-ai-writer'); ?>" class="lisun-search-input">
            <?php if ($manage): ?>
                <select name="stock" aria-label="计划范围">
                    <option value="">所有产品</option>
                    <option value="plan" <?php selected($stock, 'plan'); ?>>计划内产品</option>
                    <?php if ($lang === $plan['language']): ?><option value="low" <?php selected($stock, 'low'); ?>>库存偏低或耗尽</option><?php endif; ?>
                </select>
            <?php endif; ?>
            <select name="lang">
                <option value="zh" <?php selected($lang, 'zh'); ?>><?php esc_html_e('中文', 'lisun-ai-writer'); ?></option>
                <option value="en" <?php selected($lang, 'en'); ?>><?php esc_html_e('英文', 'lisun-ai-writer'); ?></option>
            </select>
            <button type="submit" class="button"><?php esc_html_e('筛选', 'lisun-ai-writer'); ?></button>
        </form>
        <div class="lisun-stats">
            <?php printf(esc_html__('%d 个产品', 'lisun-ai-writer'), $total); ?>
        </div>
    </div>

    <?php LISUN_AI_Writer_Inventory_Admin::imports($plan, $lang, $search, $stock, $page); ?>
    <!-- 产品表格 -->
    <div class="lisun-product-table-wrap">
    <table class="widefat striped lisun-product-table" style="table-layout:auto">
        <thead>
            <tr>
                <th><?php if ($manage): ?><input type="checkbox" id="aiw-all" aria-label="全选本页"><?php endif; ?> ID</th>
                <th>产品名称</th><th>型号</th><th>可用关键词</th><th>文章</th><th>计划状态</th><th>操作</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($products)): ?>
                <tr><td colspan="7"><?php esc_html_e('没有找到产品。', 'lisun-ai-writer'); ?></td></tr>
            <?php else: ?>
                <?php foreach ($products as $product):
                    $pid = (int) $product['id'];
                    $included = isset($members[$pid]);
                    $words = $product_keywords[$pid] ?? array();
                    $qty = (int) ($counts[$pid]->qty ?? 0);
                    ?>
                    <tr id="product-row-<?php echo esc_attr($product['id']); ?>">
                        <td><?php if ($manage): ?><input type="checkbox" form="aiw-bulk" class="aiw-select" name="ids[]" value="<?php echo $pid; ?>" aria-label="选择产品 <?php echo $pid; ?>"><?php endif; ?> <?php echo $pid; ?></td>
                        <td>
                            <strong><?php echo esc_html($product['title']); ?></strong>
                            <div class="row-actions">
                                <a href="<?php echo esc_url($product['url']); ?>" target="_blank"><?php esc_html_e('查看', 'lisun-ai-writer'); ?></a>
                                | <a href="<?php echo esc_url(get_edit_post_link($product['id'])); ?>" target="_blank"><?php esc_html_e('编辑', 'lisun-ai-writer'); ?></a>
                            </div>
                        </td>
                        <td><code><?php echo esc_html($product['model'] ?? '—'); ?></code></td>
                        <td>
                            <button class="button-link aiw-write" aria-controls="compose-<?php echo $pid; ?>" aria-expanded="false">
                                <?php echo $manage ? $qty . ' 条' : '查看'; ?>
                            </button>
                            <?php if ($manage): ?><button class="button-link aiw-fill" data-id="<?php echo $pid; ?>">补充</button><?php endif; ?>
                        </td>
                        <td><?php if (current_user_can(LISUN_AI_Writer_Capabilities::MANAGE)): ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-articles&product_id=' . $pid)); ?>"><span class="aiw-count"><?php echo (int) ($history[$pid]->articles ?? 0); ?></span> 篇</a>
                            <?php else: ?><span class="aiw-generated"><?php echo in_array($pid, $processed_ids) ? '已生成' : '未生成'; ?></span><?php endif; ?>
                        </td>
                        <td>
                            <?php if ($manage): ?>
                                <span class="aiw-plan-badge <?php echo $included ? 'is-joined' : 'is-unjoined'; ?>"><?php echo $included ? '已加入' : '未加入'; ?></span>
                                <?php if ($lang === $plan['language']): ?>
                                    <button type="button" class="button button-small aiw-member<?php echo $included ? ' is-remove' : ''; ?>" data-id="<?php echo $pid; ?>" data-op="<?php echo $included ? 'remove_selected' : 'add_selected'; ?>"><?php echo $included ? '移出计划' : '加入计划'; ?></button>
                                <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td>
                            <button class="button button-primary aiw-write" aria-controls="compose-<?php echo $pid; ?>" aria-expanded="false">写文章</button>
                            <details class="aiw-material"><summary>产品资料</summary>
                            <button class="button lisun-icon-btn lisun-toggle-ext" data-product-id="<?php echo esc_attr($product['id']); ?>" title="<?php esc_attr_e('外站链接', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('外站链接', 'lisun-ai-writer'); ?>"><?php echo LISUN_AI_Writer_Admin_Pages::icon('link'); ?></button>
                            <button class="button lisun-icon-btn lisun-toggle-fv" data-product-id="<?php echo esc_attr($product['id']); ?>" title="<?php esc_attr_e('备用视频', 'lisun-ai-writer'); ?>" aria-label="<?php esc_attr_e('备用视频', 'lisun-ai-writer'); ?>"><?php echo LISUN_AI_Writer_Admin_Pages::icon('video'); ?></button>
                            </details>
                        </td>
                    </tr>
                    <tr id="compose-<?php echo $pid; ?>" hidden>
                        <td colspan="7">
                            <div class="aiw-compose">
                                <section>
                                    <h3><?php echo esc_html($product['title']); ?></h3>
                                    <?php if (current_user_can(LISUN_AI_Writer_Capabilities::MANAGE) && current_user_can('edit_post', $pid)): ?>
                                        <button class="button aiw-research" data-id="<?php echo $pid; ?>">AI 推荐选题</button>
                                        <p>DeepSeek 联网搜索可能产生费用，每站每天最多 10 次。</p>
                                        <div class="aiw-candidates" aria-live="polite"></div>
                                    <?php endif; ?>
                                </section>
                                <section>
                                    <h3><?php echo $lang === 'zh' ? '中文' : '英文'; ?> · 一篇文章</h3>
                                    <select class="aiw-choose" aria-label="选择关键词">
                                        <option value="">自动选择或手动输入</option>
                                        <?php foreach ($words as $word): ?>
                                            <option value="<?php echo esc_attr($word); ?>"><?php echo esc_html($word); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input class="aiw-keyword" type="text" maxlength="240" placeholder="本次关键词，留空自动选择" aria-label="本次关键词">
                                    <p>手动生成不扣减计划库存。<?php if (!$qty && $words && $manage) echo '当前显示产品原有关键词。'; ?></p>
                                    <button class="button button-primary lisun-generate-btn" data-product-id="<?php echo $pid; ?>" data-language="<?php echo esc_attr($lang); ?>"><?php echo $status === 'publish' ? '生成并发布' : '生成草稿'; ?></button>
                                    <?php if ($manage): ?><button class="button aiw-fill" data-id="<?php echo $pid; ?>">保存关键词到库存</button><?php endif; ?>
                                    <span class="lisun-result" aria-live="polite"></span>
                                </section>
                            </div>
                        </td>
                    </tr>
                    <!-- 外站链接面板行 -->
                    <tr class="lisun-ext-panel" id="ext-panel-<?php echo esc_attr($product['id']); ?>" style="display:none">
                        <td colspan="7" style="background:#fef9e7;border-bottom:2px solid #f0d070;padding:10px 14px">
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

                    <!-- 产品视频配置：按全站视频模式只显示一种 -->
                    <tr class="lisun-fv-panel lisun-panel-row" id="fv-panel-<?php echo esc_attr($product['id']); ?>" style="display:none">
                        <td colspan="7" style="background:#f0f4ff;border-bottom:2px solid #b0c4f0;padding:10px 14px">
                        <?php if (!$playlist_mode): ?>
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
                        <?php else: ?>
                            <label style="display:block;font-size:12px;font-weight:600;color:#2f4ac2;margin-bottom:4px"><?php esc_html_e('YouTube 播放列表', 'lisun-ai-writer'); ?></label>
                            <input type="text" class="lisun-product-playlist large-text" id="playlist-input-<?php echo esc_attr($product['id']); ?>" data-product-id="<?php echo esc_attr($product['id']); ?>" placeholder="https://www.youtube.com/playlist?list=..." style="display:block;width:100%;max-width:600px;box-sizing:border-box;border:1px solid #a0b8e8;border-radius:4px;padding:6px 10px;font-size:13px">
                            <div style="display:flex;align-items:center;gap:8px;margin-top:6px">
                                <button type="button" class="button button-small lisun-save-playlist" data-product-id="<?php echo esc_attr($product['id']); ?>"><?php esc_html_e('保存播放列表', 'lisun-ai-writer'); ?></button>
                                <span class="lisun-playlist-result" id="playlist-result-<?php echo esc_attr($product['id']); ?>" style="font-size:12px"></span>
                            </div>
                        <?php endif; ?>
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
                    array('page' => 'lisun-ai-writer-products', 'lang' => $lang, 'status' => $status, 's' => $search, 'stock' => $stock),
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
                if ($inp.length && !$inp.data('loaded')) {
                    $.ajax({
                        url: AJAX, type: 'POST', dataType: 'json',
                        data: {action:'lisun_get_fallback_video',nonce:NONCE,product_id:pid},
                        success: function(r){ if(r.success) $inp.val(r.data.fallback_video); }
                    });
                    $inp.data('loaded', true);
                }
                var $pl = $('#playlist-input-'+pid);
                if ($pl.length && !$pl.data('loaded')) {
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
