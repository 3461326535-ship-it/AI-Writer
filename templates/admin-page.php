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
    <h1><?php esc_html_e('写文章', 'lisun-ai-writer'); ?></h1>
    <p>选择产品后点击「写文章」，可使用默认关键词、输入本次关键词或让 AI 推荐选题。</p>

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
            <span class="description"><?php esc_html_e('手动生成仅保存草稿', 'lisun-ai-writer'); ?></span>
            <button type="submit" class="button"><?php esc_html_e('筛选', 'lisun-ai-writer'); ?></button>
        </form>
        <div class="lisun-stats">
            <?php printf(esc_html__('%d 个产品', 'lisun-ai-writer'), $total); ?>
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
                <th style="width:90px"><?php esc_html_e('文章 / 最近生成', 'lisun-ai-writer'); ?></th>
                <th style="width:235px"><?php esc_html_e('操作', 'lisun-ai-writer'); ?></th>
                <th style="width:44px"></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($products)): ?>
                <tr><td colspan="6"><?php esc_html_e('没有找到产品。', 'lisun-ai-writer'); ?></td></tr>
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
                            <?php $pid = (int) $product['id']; $item = $history[$pid] ?? null; ?>
                            <?php if (current_user_can(LISUN_AI_Writer_Capabilities::MANAGE)): ?>
                            <span class="aiw-count"><?php echo (int) ($item->articles ?? 0); ?></span> 篇
                            <small class="aiw-latest"><?php echo esc_html(substr($item->latest ?? '', 0, 10)); ?></small>
                            <?php else: ?>
                                <span class="aiw-generated"><?php echo in_array($pid, $processed_ids) ? '已生成' : '未生成'; ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button type="button" class="button button-primary aiw-write" aria-expanded="false" aria-controls="compose-<?php echo $pid; ?>">写文章</button>
                            <?php if (current_user_can(LISUN_AI_Writer_Capabilities::MANAGE)): ?>
                                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=lisun-ai-writer-articles&product_id=' . $pid)); ?>">查看文章</a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <details class="aiw-material"><summary>产品资料</summary>
                            <button class="button lisun-toggle-ext" data-product-id="<?php echo esc_attr($product['id']); ?>" title="<?php esc_attr_e('外站链接', 'lisun-ai-writer'); ?>">外站链接</button>
                            <button class="button lisun-toggle-fv" data-product-id="<?php echo esc_attr($product['id']); ?>" title="<?php esc_attr_e('备用视频', 'lisun-ai-writer'); ?>">备用视频</button>
                            <button class="button lisun-toggle-kw" data-product-id="<?php echo esc_attr($product['id']); ?>" title="<?php esc_attr_e('SEO 关键词', 'lisun-ai-writer'); ?>">默认关键词</button>
                            </details>
                        </td>
                    </tr>
                    <tr id="compose-<?php echo $pid; ?>" hidden>
                        <td colspan="6">
                            <div class="aiw-compose">
                                <section>
                                    <h3>本次写作主题</h3>
                                    <?php if (current_user_can(LISUN_AI_Writer_Capabilities::MANAGE) && current_user_can('edit_post', $pid)): ?>
                                        <button type="button" class="button aiw-research" data-id="<?php echo $pid; ?>">AI 推荐选题</button>
                                        <p class="description">DeepSeek 联网搜索可能产生费用，每站每天最多 10 次，相同输入 24 小时内复用。</p>
                                        <div class="aiw-candidates" aria-live="polite"></div>
                                    <?php endif; ?>
                                </section>
                                <section>
                                    <h3>生成待审草稿</h3>
                                    <p><?php echo esc_html(strtoupper($lang) . ' · ' . $settings->get_default_provider() . ' · ' . $range['min'] . '–' . $range['max'] . ' 字'); ?></p>
                                    <label for="keyword-<?php echo $pid; ?>">仅本次使用的关键词</label>
                                    <input class="aiw-keyword" id="keyword-<?php echo $pid; ?>" type="text" maxlength="100"
                                           aria-label="<?php esc_attr_e('仅本次使用的关键词', 'lisun-ai-writer'); ?>"
                                           placeholder="<?php esc_attr_e('留空沿用已有关键词', 'lisun-ai-writer'); ?>">
                                    <button class="button button-primary lisun-generate-btn"
                                            data-product-id="<?php echo esc_attr($product['id']); ?>"
                                            data-language="<?php echo esc_attr($lang); ?>"
                                            data-status="draft">
                                        <span class="dashicons dashicons-update"></span>
                                        <?php esc_html_e('生成草稿', 'lisun-ai-writer'); ?>
                                    </button>
                                    <span class="lisun-result" aria-live="polite" id="result-<?php echo esc_attr($product['id']); ?>"></span>
                                </section>
                            </div>
                        </td>
                    </tr>

                    <!-- 外站链接面板行 -->
                    <tr class="lisun-ext-panel" id="ext-panel-<?php echo esc_attr($product['id']); ?>" style="display:none">
                        <td colspan="6" style="background:#fef9e7;border-bottom:2px solid #f0d070;padding:10px 14px">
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
                        <td colspan="6" style="background:#f0f4ff;border-bottom:2px solid #b0c4f0;padding:10px 14px">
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
                        </td>
                    </tr>

                    <!-- 关键词面板行 -->
                    <tr class="lisun-kw-panel" id="kw-panel-<?php echo esc_attr($product['id']); ?>" style="display:none">
                        <td colspan="6" style="background:var(--lisun-gray-50);border-bottom:2px solid var(--lisun-gray-200);padding:10px 14px">
                            <input type="text" class="lisun-product-kw large-text" id="kw-input-<?php echo esc_attr($product['id']); ?>"
                                   data-product-id="<?php echo esc_attr($product['id']); ?>"
                                   placeholder="<?php esc_attr_e('产品 SEO 关键词，逗号分隔', 'lisun-ai-writer'); ?>"
                                   style="display:block;width:100%;max-width:600px;box-sizing:border-box;border:1px solid var(--lisun-gray-400);border-radius:4px;padding:6px 10px;font-size:13px">
                            <div style="display:flex;align-items:center;gap:8px;margin-top:6px">
                                <button class="button button-small lisun-save-product-kw" data-product-id="<?php echo esc_attr($product['id']); ?>"><?php esc_html_e('保存', 'lisun-ai-writer'); ?></button>
                                <span class="lisun-kw-result" id="pkw-result-<?php echo esc_attr($product['id']); ?>" style="font-size:12px"></span>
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
                array('page' => 'lisun-ai-writer-products', 'lang' => $lang, 'status' => $status, 's' => $search, 'group_id' => $group_id),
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
    }, 0);
});
</script>
