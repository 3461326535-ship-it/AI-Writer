/**
 * LISUN AI Writer — 后台交互
 *
 * 使用 ajaxurl 全局变量（WordPress 后台始终可用），
 * 降级到 wp_localize_script 注入的 LISUN_AI_Writer。
 */
jQuery(document).ready(function ($) {

    // 安全获取 ajax URL 和 nonce
    var ajaxUrl = (typeof ajaxurl !== 'undefined') ? ajaxurl : (window.LISUN_AI_Writer && window.LISUN_AI_Writer.ajax_url) || '';
    var ajaxNonce = (window.LISUN_AI_Writer && window.LISUN_AI_Writer.nonce) || '';
    var i18n = window.LISUN_AI_Writer && window.LISUN_AI_Writer.i18n ? window.LISUN_AI_Writer.i18n : {};

    $('.aiw-workflow select').on('change', function () {
        var publishing = this.value === 'web_publish';
        $(this).closest('form').find('.aiw-confirm').toggle(publishing)
            .find('input').prop('required', publishing).prop('checked', false);
    }).trigger('change');

    $('.lisun-toolbar .lisun-filter-form select[name=lang]').on('change', function () {
        this.form.submit();
    });

    $('.aiw-write').on('click', function () {
        var panel = document.getElementById(this.getAttribute('aria-controls'));
        panel.hidden = !panel.hidden;
        this.setAttribute('aria-expanded', String(!panel.hidden));
        if (!panel.hidden) $(panel).find('.aiw-keyword').trigger('focus');
    });

    $('.aiw-research').on('click', function () {
        var $button = $(this).prop('disabled', true);
        var $box = $button.siblings('.aiw-candidates').text('正在检索…');
        $.post(ajaxUrl, {
            action: 'lisun_inline_topics', nonce: ajaxNonce, product_id: $button.data('id'),
            language: $button.closest('.aiw-compose').find('.lisun-generate-btn').data('language')
        }).done(function (response) {
            if (response.success) $box.html(response.data.html);
            else $box.text(response.data.message || '选题失败，请重试');
        }).fail(function (xhr) {
            var data = xhr.responseJSON && xhr.responseJSON.data;
            $box.text((data && data.message) || '选题失败，请刷新后重试');
        }).always(function () { $button.prop('disabled', false); });
    });

    $(document).on('click', '.aiw-adopt', function () {
        $(this).closest('.aiw-compose').find('.aiw-keyword').val($(this).attr('data-keyword')).trigger('focus');
    });

    // ==================== 生成文章 ====================
    $('.lisun-generate-btn').on('click', function () {
        var $btn = $(this);
        var productId = $btn.data('product-id');
        var language = $btn.data('language');
        var $result = $btn.siblings('.lisun-result');
        var keyword = $btn.attr('data-keyword') || $btn.siblings('.aiw-keyword').val() || '';
        var processed = (window.LISUN_PROCESSED_IDS || []).map(Number);
        var already = language === $btn.data('language') && processed.indexOf(Number(productId)) !== -1;
        var force = false;

        if (already) {
            if (!confirm(i18n.confirm_regenerate || '该产品此语言已经生成过文章。仍要新建一篇草稿吗？')) return;
            force = true;
        } else if (!confirm(i18n.confirm_generate || 'Generate article?')) {
            return;
        }

        function sendGenerate(sendForce) {
            $btn.addClass('generating').find('.dashicons').addClass('spin');
            $btn.prop('disabled', true);
            $result.removeClass('success error').html('<em>' + (i18n.queued || 'Queued...') + '</em>');

            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'lisun_generate_article',
                    nonce: ajaxNonce,
                    product_id: productId, language: language, keyword: keyword, force: sendForce ? 1 : 0
                },
                success: function (resp) {
                    if (resp.success && resp.data.existing && keyword) {
                        $result.addClass('error').text(i18n.existing_keyword);
                        $btn.removeClass('generating').prop('disabled', false).find('.dashicons').removeClass('spin');
                        return;
                    }
                    if (resp.success) {
                        $result.removeClass('success error').html('<em>' + (i18n.queued || 'Queued...') + '</em>');
                        pollJob(resp.data.job_id, productId, $result, $btn, 0, language);
                    } else {
                        $result.addClass('error').text((i18n.error || 'Error: ') + (resp.data && resp.data.message || ''));
                        $btn.removeClass('generating').find('.dashicons').removeClass('spin');
                        $btn.prop('disabled', false);
                    }
                },
                error: function (xhr) {
                    var payload = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : {};
                    if (payload.code === 'already_generated' && !sendForce) {
                        if (confirm(i18n.confirm_regenerate || '该产品此语言已经生成过文章。仍要新建一篇草稿吗？')) {
                            sendGenerate(true);
                            return;
                        }
                    }
                    var msg = payload.message ? payload.message : (i18n.network_error || 'Network error');
                    $result.addClass('error').text((i18n.error || 'Error: ') + msg);
                    $btn.removeClass('generating').find('.dashicons').removeClass('spin');
                    $btn.prop('disabled', false);
                }
            });
        }

        sendGenerate(force);
    });

    function pollJob(jobId, productId, $result, $btn, attempts, language) {
        if (!jobId) {
            $result.addClass('error').text(i18n.job_missing || 'Missing job id');
            $btn.removeClass('generating').find('.dashicons').removeClass('spin');
            $btn.prop('disabled', false);
            return;
        }
        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: { action: 'lisun_job_status', nonce: ajaxNonce, job_id: jobId },
            success: function (resp) {
                if (!resp.success) {
                    $result.addClass('error').text((resp.data && resp.data.message) || (i18n.error || 'Error'));
                    $btn.removeClass('generating').find('.dashicons').removeClass('spin');
                    $btn.prop('disabled', false);
                    return;
                }
                var d = resp.data;
                if (d.status === 'succeeded') {
                    $result.addClass('success').html(
                        (i18n.success || 'Success!') + ' ' +
                        '<a href="' + d.edit_url + '" target="_blank" class="button button-small">' + (i18n.edit_article || 'Edit') + '</a>' +
                        '<a href="' + d.view_url + '" target="_blank" class="button button-small">' + (i18n.view_article || 'View') + '</a>'
                    );
                    if ($btn.data('language') === language) {
                        var $row = $('#product-row-' + productId);
                        $row.find('.aiw-count').text(function (_, count) { return Number(count) + 1; });
                        $row.find('.aiw-latest').text('刚刚');
                        $row.find('.aiw-generated').text('已生成');
                        if (window.LISUN_PROCESSED_IDS && window.LISUN_PROCESSED_IDS.map(Number).indexOf(Number(productId)) === -1) {
                            window.LISUN_PROCESSED_IDS.push(Number(productId));
                        }
                    }
                    $btn.removeClass('generating').find('.dashicons').removeClass('spin');
                    $btn.prop('disabled', false);
                } else if (d.status === 'failed' || d.status === 'cancelled') {
                    $result.addClass('error').text((i18n.error || 'Error: ') + (d.last_error || d.status));
                    $btn.removeClass('generating').find('.dashicons').removeClass('spin');
                    $btn.prop('disabled', false);
                } else {
                    var label = d.status === 'retry_wait' ? (i18n.retrying || 'Retry scheduled...') : d.status === 'running' ? i18n.generating : (i18n.queued || 'Queued...');
                    $result.removeClass('success error').text(label);
                    if (window.LISUN_AI_Writer.jobs_url) {
                        $result.append(' · 可以离开此页 ', $('<a>', { href: window.LISUN_AI_Writer.jobs_url, text: '查看任务' }));
                    }
                    setTimeout(function () { pollJob(jobId, productId, $result, $btn, attempts + 1, language); }, 2500);
                }
            },
            error: function () {
                if (attempts < 120) {
                    setTimeout(function () { pollJob(jobId, productId, $result, $btn, attempts + 1, language); }, 4000);
                } else {
                    $result.addClass('error').text(i18n.network_error || 'Network error');
                    $btn.removeClass('generating').find('.dashicons').removeClass('spin');
                    $btn.prop('disabled', false);
                }
            }
        });
    }

    // ==================== 测试 API（多提供商） ====================
    $(document).on('click', '.lisun-test-provider', function () {
        var $btn   = $(this);
        var prov   = $btn.data('provider');
        var $res   = $('#test-result-' + prov);
        var $keyInput = $('input[name="' + prov + '_api_key"]');
        var key = $keyInput.length ? $keyInput.val() : '';

        $btn.prop('disabled',true).text('Testing...');

        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action:'lisun_test_api', nonce: ajaxNonce, provider: prov, api_key: key },
            success: function (resp) {
                $res.css('color', resp.success ? '#1a7d2c' : '#d63638')
                    .text(resp.success ? '✓ ' + (resp.data && resp.data.message || 'Connected') : '✗ ' + (resp.data && resp.data.message || ''));
            },
            error: function () { $res.css('color','#d63638').text('✗ Network error'); },
            complete: function () { $btn.prop('disabled',false).text('Test'); }
        });
    });

    // 向后兼容：旧版 #lisun-test-api 按钮
    $('#lisun-test-api').on('click', function () {
        var $btn = $(this), $res = $('#lisun-test-result'), key = $('#api_key').val() || $('input[name="deepseek_api_key"]').val();
        $btn.prop('disabled',true).text('Testing...');
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action:'lisun_test_api', nonce: ajaxNonce, provider: 'deepseek', api_key: key },
            success: function (resp) {
                $res.css('color', resp.success ? '#1a7d2c' : '#d63638')
                    .text(resp.success ? '✓ ' + (resp.data && resp.data.message || 'Connected') : '✗ ' + (resp.data && resp.data.message || ''));
            },
            error: function () { $res.css('color','#d63638').text('✗ Network error'); },
            complete: function () { $btn.prop('disabled',false).text('Test'); }
        });
    });

    // ==================== 手动 Cron ====================
    $('#lisun-cron-trigger').on('click', function () {
        var $btn = $(this), $res = $('#lisun-cron-result');
        $btn.prop('disabled',true).text('Running...');
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action:'lisun_cron_trigger', nonce: ajaxNonce },
            success: function (resp) {
                if (resp.success) {
                    $res.css('color', resp.data.completed ? '#646970' : '#1a7d2c')
                        .text(resp.data.completed ? (resp.data.message || i18n.cron_no_product || 'No pending products') : '✓ ' + (resp.data.message || i18n.cron_triggered || 'Queued'));
                } else {
                    $res.css('color','#d63638').text('✗ ' + (resp.data && resp.data.message || ''));
                }
            },
            error: function () { $res.css('color','#d63638').text('✗ Network error'); },
            complete: function () { $btn.prop('disabled',false).text('Run Now'); }
        });
    });

    // ==================== 日志详情展开 ====================
    $('.lisun-toggle-context').on('click', function () {
        $(this).next('.lisun-log-context').slideToggle();
    });

    // ==================== 产品级关键词 ====================
    $(document).on('click', '.lisun-toggle-kw', function () {
        var pid = $(this).data('product-id');
        var $panel = $('#kw-panel-' + pid);
        var $input = $('#kw-input-' + pid);

        if ($panel.is(':visible')) {
            $panel.hide();
        } else {
            $('.lisun-ext-panel,.lisun-fv-panel,.lisun-kw-panel').not($panel).hide();
            if (!$input.data('loaded')) {
                $.ajax({
                    url: ajaxUrl, type: 'POST', dataType: 'json',
                    data: { action: 'lisun_get_product_keywords', nonce: ajaxNonce, product_id: pid },
                    success: function (resp) { if (resp.success) $input.val(resp.data.keywords); }
                });
                $input.data('loaded', true);
            }
            $panel.show();
        }
    });

    // 保存产品关键词
    $('.lisun-save-product-kw').on('click', function () {
        var $btn = $(this), pid = $btn.data('product-id');
        var kw = $('#kw-input-' + pid).val();
        var $res = $('#pkw-result-' + pid);
        $btn.prop('disabled', true).text('Saving...');
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_save_product_keywords', nonce: ajaxNonce, product_id: pid, keywords: kw },
            success: function (resp) {
                $res.css('color', resp.success ? '#1a7d2c' : '#d63638')
                    .text(resp.success ? '✓' : '✗').fadeIn().delay(1500).fadeOut();
            },
            error: function () { $res.css('color', '#d63638').text('✗ Network error').fadeIn().delay(1500).fadeOut(); },
            complete: function () { $btn.prop('disabled', false).text(i18n.save || '保存'); }
        });
    });

    // ==================== 产品外站链接 ====================
    $(document).on('click', '.lisun-toggle-ext', function () {
        var pid = $(this).data('product-id');
        var $panel = $('#ext-panel-' + pid);
        var $input = $('#ext-input-' + pid);

        if ($panel.is(':visible')) {
            $panel.hide();
        } else {
            $('.lisun-ext-panel,.lisun-fv-panel,.lisun-kw-panel').not($panel).hide();
            if (!$input.data('loaded')) {
                $.ajax({
                    url: ajaxUrl, type: 'POST', dataType: 'json',
                    data: { action: 'lisun_get_external_link', nonce: ajaxNonce, product_id: pid },
                    success: function (resp) { if (resp.success) $input.val(resp.data.external_link); }
                });
                $input.data('loaded', true);
            }
            $panel.show();
        }
    });

    // 保存产品外站链接
    $('.lisun-save-ext').on('click', function () {
        var $btn = $(this), pid = $btn.data('product-id');
        var url = $('#ext-input-' + pid).val().trim();
        var $res = $('#ext-result-' + pid);
        $btn.prop('disabled', true).text(i18n.saving || '保存中...');
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_save_external_link', nonce: ajaxNonce, product_id: pid, external_link: url },
            success: function (resp) {
                $res.css('color', resp.success ? '#1a7d2c' : '#d63638')
                    .text(resp.success ? '✓' : '✗').fadeIn().delay(1500).fadeOut();
            },
            error: function () { $res.css('color', '#d63638').text('✗ Network error').fadeIn().delay(1500).fadeOut(); },
            complete: function () { $btn.prop('disabled', false).text(i18n.save || '保存'); }
        });
    });

    // 备用视频面板由模板内行内脚本处理（避免外部 JS 缓存 + 双绑冲突）

    // ==================== 保存分组关键词 ====================
    $('.lisun-save-kw').on('click', function () {
        var $btn = $(this), gid = $btn.data('group-id');
        var kw = $btn.siblings('.lisun-kw-input').val();
        var $res = $('#kw-result-' + gid);
        $btn.prop('disabled', true).text('Saving...');
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_save_keywords', nonce: ajaxNonce, group_id: gid, keywords: kw },
            success: function (resp) {
                $res.css('color', resp.success ? '#1a7d2c' : '#d63638')
                    .text(resp.success ? '✓ ' + (i18n.saved || '已保存') : '✗ ' + (i18n.save_failed || '失败')).fadeIn().delay(1500).fadeOut();
            },
            error: function () { $res.css('color', '#d63638').text('✗ ' + (i18n.network_error || 'Network error')).fadeIn().delay(1500).fadeOut(); },
            complete: function () { $btn.prop('disabled', false).text(i18n.save_keywords || '保存关键词'); }
        });
    });

    // ==================== 清理 Debug 日志 ====================
    $('.lisun-clear-debug').on('click', function () {
        if (!confirm('Clear all debug logs?')) return;
        var $btn = $(this);
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action:'lisun_clear_debug_logs', nonce: ajaxNonce },
            success: function (resp) {
                if (resp.success) alert((i18n.logs_cleared || 'Cleared') + ' (' + resp.data.count + ' entries)');
                location.reload();
            },
            error: function () { alert('Network error. Please try again.'); }
        });
    });

    // ==================== 分组管理（分组页面初始化） ====================
    function openLinkedPlan() {
        if (!/^#group-card-\d+$/.test(location.hash)) return;
        $(location.hash).find('.aiw-plan').prop('open', true);
    }
    $('.aiw-plan').on('toggle', function () {
        if (this.open && !$(this).data('loaded')) {
            $(this).data('loaded', true);
            loadGroupProducts($(this).find('.lisun-cron-toggle').data('group-id'));
        }
    });
    openLinkedPlan();
    $(window).on('hashchange', openLinkedPlan);
    $('.aiw-plan[open]').trigger('toggle');

    function loadGroupProducts(gid) {
        var $list = $('#product-list-' + gid);
        $list.html('<div class="lisun-loading">⏳ ' + (i18n.loading || '加载中...') + '</div>');
        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_get_group_products',
                nonce: ajaxNonce,
                group_id: gid
            },
            success: function(resp) {
                if (!resp.success || !resp.data) {
                    $list.html('<div class="lisun-empty-products">' + (resp.data && resp.data.message || (i18n.load_failed || '加载失败')) + '</div>');
                    return;
                }
                renderProductTable(gid, resp.data.products || []);
            },
            error: function(jqXHR, textStatus) {
                $list.html('<div class="lisun-empty-products">' + (i18n.load_failed || '加载失败') + ' (HTTP ' + jqXHR.status + ')</div>');
            }
        });
    }

    /**
     * 渲染分组产品表格
     */
    function renderProductTable(gid, products) {
        var $list = $('#product-list-' + gid);
        var $countLabel = $('#product-count-label-' + gid);
        var $countBadge = $('#group-count-' + gid);

        if (!products.length) {
            $list.html('<div class="lisun-empty-products">📭 ' + (i18n.no_products || '暂无产品，请搜索添加') + '</div>');
            $countLabel.text('');
            $countBadge.text('📦 0 ' + (i18n.products_count || '个产品'));
            return;
        }

        var html = '<table class="lisun-product-mini-table"><thead><tr>' +
            '<th class="col-id">ID</th>' +
            '<th class="col-title">产品名称</th>' +
            '<th class="col-model">型号</th>' +
            '<th class="col-actions">操作</th>' +
            '</tr></thead><tbody>';

        $.each(products, function(i, p) {
            html += '<tr id="group-product-row-' + gid + '-' + p.id + '">';
            html += '<td class="col-id">#' + p.id + '</td>';
            html += '<td class="col-title"><a href="' + (p.edit_url || '#') + '" target="_blank">' + $('<span>').text(p.title).html() + '</a></td>';
            html += '<td class="col-model">' + (p.model ? '<code>' + $('<span>').text(p.model).html() + '</code>' : '<span style="color:#adb5bd">—</span>') + '</td>';
            html += '<td class="col-actions">' +
                '<a href="' + (p.view_url || '#') + '" target="_blank" class="button button-small" title="查看">👁️</a> ' +
                '<a href="' + (p.edit_url || '#') + '" target="_blank" class="button button-small" title="编辑">✏️</a> ' +
                '<button class="button button-small lisun-action-remove lisun-remove-product" data-gid="' + gid + '" data-pid="' + p.id + '" title="移出分组">✕</button>' +
                '</td>';
            html += '</tr>';
        });

        html += '</tbody></table>';
        $list.html(html);

        var count = products.length;
        $countLabel.text('(' + (i18n.total_prefix || '共') + ' ' + count + ' ' + (i18n.total_suffix || '个') + ')');
        $countBadge.text('📦 ' + count + ' ' + (i18n.products_count || '个产品'));
    }

    // ==================== 分组产品搜索 ====================
    var searchTimeout;
    $('.lisun-product-search').on('input', function() {
        var $input = $(this);
        var gid = $input.data('group-id');
        var $results = $('#lisun_results_' + gid);
        var $selected = $('#lisun_selected_' + gid);
        var $addBtn = $('#lisun_add_btn_' + gid);
        var query = $input.val().trim();

        clearTimeout(searchTimeout);
        if (query.length < 2) {
            $results.hide().empty();
            return;
        }

        searchTimeout = setTimeout(function() {
            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'lisun_ai_search_products',
                    nonce: ajaxNonce,
                    search: query
                },
                success: function(resp) {
                    $results.empty();
                    if (!resp.success || !resp.data || !resp.data.products || !resp.data.products.length) {
                        $results.append('<div class="lisun-search-no-results">未找到匹配的产品</div>');
                        $results.show();
                        return;
                    }
                    $.each(resp.data.products, function(i, p) {
                        var $item = $('<div>')
                            .addClass('lisun-search-result-item')
                            .html(
                                '<div class="lisun-sr-title">' + $('<span>').text(p.title).html() + '</div>' +
                                '<div class="lisun-sr-meta">' + '<span class="lisun-sr-id">ID: ' + p.id + '</span>' + (p.model ? ' | 型号: ' + $('<span>').text(p.model).html() : '') + '</div>'
                            )
                            .on('click', function() {
                                $selected.val(p.id);
                                $addBtn.prop('disabled', false);
                                $input.val(p.title + ' (ID: ' + p.id + ')');
                                $results.hide().empty();
                            });
                        $results.append($item);
                    });
                    $results.show();
                },
                error: function() {
                    $results.empty()
                        .append('<div class="lisun-search-no-results" style="color:#e74c3c">' + (i18n.search_error || '搜索失败，请重试') + '</div>')
                        .show();
                }
            });
        }, 250);
    });

    // 关闭搜索结果
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.lisun-product-search, .lisun-search-results').length) {
            $('.lisun-search-results').hide().empty();
        }
    });

    // ==================== 添加产品到分组 ====================
    $('.lisun-add-btn').on('click', function() {
        var $btn = $(this), gid = $btn.data('group-id');
        var $input = $('#lisun_search_' + gid);
        var $selected = $('#lisun_selected_' + gid);
        var pid = parseInt($selected.val());
        if (!pid) return;

        $btn.prop('disabled', true).text(i18n.adding || '添加中...');
        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_add_to_group',
                nonce: ajaxNonce,
                group_id: gid,
                product_ids: [pid]
            },
            success: function(resp) {
                if (resp.success) {
                    $selected.val('');
                    $input.val('');
                    $btn.prop('disabled', true).text((i18n.add_success || '已添加') + ' ✓');
                    loadGroupProducts(gid);
                    setTimeout(function() {
                        $btn.prop('disabled', true).text('➕ ' + (i18n.add_to_group_btn || '加入分组'));
                    }, 1500);
                } else {
                    alert((i18n.error || '错误') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                    $btn.prop('disabled', false).text('➕ ' + (i18n.add_to_group_btn || '加入分组'));
                }
            },
            error: function() {
                alert(i18n.network_error || '网络错误，请重试');
                $btn.prop('disabled', false).text('➕ ' + (i18n.add_to_group_btn || '加入分组'));
            }
        });
    });

    // ==================== 从分组移除产品 ====================
    $(document).on('click', '.lisun-remove-product', function() {
        var $btn = $(this), gid = $btn.data('gid'), pid = $btn.data('pid');
        if (!confirm(i18n.confirm_remove || '确定将此产品移出分组？')) return;
        $btn.prop('disabled', true).text('...');
        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_remove_from_group',
                nonce: ajaxNonce,
                group_id: gid,
                product_id: pid
            },
            success: function(resp) {
                if (resp.success) {
                    $('#group-product-row-' + gid + '-' + pid).fadeOut(300, function() {
                        $(this).remove();
                        var $list = $('#product-list-' + gid);
                        var remaining = $list.find('tbody tr').length;
                        if (remaining === 0) {
                            $list.html('<div class="lisun-empty-products">📭 ' + (i18n.no_products || '暂无产品，请搜索添加') + '</div>');
                        }
                        $('#product-count-label-' + gid).text(remaining ? '(' + (i18n.total_prefix || '共') + ' ' + remaining + ' ' + (i18n.total_suffix || '个') + ')' : '');
                        $('#group-count-' + gid).text('📦 ' + remaining + ' ' + (i18n.products_count || '个产品'));
                    });
                } else {
                    alert((i18n.error || '错误') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                    $btn.prop('disabled', false).text('✕');
                }
            },
            error: function() {
                alert(i18n.network_error || '网络错误，请重试');
                $btn.prop('disabled', false).text('✕');
            }
        });
    });

    // ==================== 分组调度管理 ====================
    $('.lisun-schedule-section').on('input change', 'input, select', function () {
        $(this).closest('.lisun-schedule-section').addClass('aiw-dirty')
            .find('.lisun-schedule-status').css('color', '#925200').text('尚未保存，原调度仍生效');
    });
    $(window).on('beforeunload', function (event) {
        if ($('.aiw-dirty').length) {
            event.preventDefault();
            event.originalEvent.returnValue = true;
        }
    });

    $(document).on('click', '.lisun-save-schedule', function() {
        saveSchedule($(this).data('group-id'), true);
    });

    // ==================== 删除分组 ====================
    $(document).on('click', '.lisun-delete-group', function() {
        if (!confirm(i18n.confirm_delete || '确认删除？此操作不可恢复。')) return;
        var $btn = $(this), gid = $btn.data('group-id');
        $btn.prop('disabled', true).text(i18n.deleting || '删除中...');
        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_delete_group',
                nonce: ajaxNonce,
                group_id: gid
            },
            success: function(resp) {
                if (resp.success) {
                    $('#group-card-' + gid).fadeOut(400, function() { $(this).remove(); });
                } else {
                    alert((i18n.error || '错误') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                    $btn.prop('disabled', false).text('🗑️ ' + (i18n.delete_btn || '删除'));
                }
            },
            error: function() {
                alert(i18n.network_error || '网络错误，请重试');
                $btn.prop('disabled', false).text('🗑️ ' + (i18n.delete_btn || '删除'));
            }
        });
    });

    // ==================== AI Model 联动 ====================
    $(document).on('change', '.lisun-ai-provider', function() {
        var gid = $(this).data('group-id');
        var provider = $(this).val() || '';
        var $section = $('#schedule-section-' + gid);
        var $model = $section.find('.lisun-ai-model');
        if (provider === '') {
            $model.val('');
        } else {
            var $first = $model.find('option[data-provider="' + provider + '"]').first();
            $model.val($first.length ? $first.val() : '');
        }
    });

    $(document).on('change', '.lisun-ai-model', function() {
        var gid = $(this).data('group-id');
        var provider = $(this).find('option:selected').data('provider') || '';
        if (provider) {
            $('#schedule-section-' + gid + ' .lisun-ai-provider').val(provider);
        }
    });

    function saveSchedule(gid, showAlert) {
        var $section = $('#schedule-section-' + gid);
        var enabled  = $section.find('.lisun-cron-toggle').is(':checked') ? 1 : 0;
        var interval = $section.find('.lisun-cron-interval').val();
        var maxPosts = parseInt($section.find('.lisun-cron-max-posts').val()) || 0;
        var aiTemp   = $section.find('.lisun-ai-temp').val();
        var aiTopP   = $section.find('.lisun-ai-topp').val();
        var aiModel  = $('.lisun-ai-model[data-group-id="' + gid + '"]').val() || '';
        var aiProvider = $('.lisun-ai-provider[data-group-id="' + gid + '"]').val() || '';
        var $status  = $('#schedule-status-' + gid);
        var $btn     = $section.find('.lisun-save-schedule');

        var $card = $section.closest('.lisun-group-card');
        var $mode = $card.find('.aiw-workflow option[selected]');
        if (enabled && $mode.val() !== $card.find('.aiw-workflow select').val()) {
            $status.text('请先保存选题与发布流程，再启用调度。');
            return;
        }
        if (enabled) {
            var summary = $card.find('.lisun-group-name').text() + ' · ' + $mode.text().trim()
                + ' · ' + $section.find('.lisun-cron-interval option:selected').text().trim()
                + ' · 上限 ' + (maxPosts || '不限');
            if (!confirm(summary + '\n' + ($mode.val() === 'web_publish' ? i18n.confirm_resume_publish : '确认按已保存的流程启用调度？'))) return;
        }
        var $fields = $section.find('input:enabled, select:enabled').prop('disabled', true);
        $btn.prop('disabled', true).text(i18n.saving || '保存中...');

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_save_group_schedule',
                nonce: ajaxNonce,
                group_id: gid,
                cron_enabled: enabled,
                cron_interval: interval,
                cron_max_posts: maxPosts,
                ai_temperature: aiTemp || '',
                ai_top_p: aiTopP || '',
                ai_model: aiModel,
                ai_provider: aiProvider
            },
            complete: function () { $fields.prop('disabled', false); },
            success: function(resp) {
                if (resp.success) {
                    $btn.prop('disabled', false).text('💾 ' + (i18n.save_schedule || '保存调度'));
                    $section.removeClass('aiw-dirty');
                    $card.toggleClass('lisun-group-active', !!enabled).toggleClass('lisun-group-inactive', !enabled);
                    $card.find('.lisun-group-status-dot').toggleClass('active', !!enabled).attr('title', enabled ? '已启用' : '已暂停');
                    $('.aiw-enabled-count').text($('.lisun-group-card.lisun-group-active').length);
                    $card.find('.lisun-group-schedule-badge').hide();
                    if (!$card.find('.lisun-restart-cycle').length) {
                        $card.find('.lisun-group-cycle-badge').text(function (_, text) {
                            return text.split('·')[0] + (enabled ? '· 进行中' : '· 已暂停');
                        });
                    }
                    $status.css('color', '#40c057');
                    if (enabled) {
                        $status.text('✅ ' + (i18n.saved || '已保存') + (resp.data && resp.data.msg ? ' — ' + resp.data.msg : ''));
                    } else {
                        $status.text(i18n.schedule_paused || '已暂停');
                        $status.css('color', '#868e96');
                    }
                } else {
                    $btn.prop('disabled', false).text('💾 ' + (i18n.save_schedule || '保存调度'));
                    $status.css('color', '#e74c3c').text(i18n.save_failed || '保存失败');
                    if (showAlert) alert((i18n.save_failed || '保存失败') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('💾 ' + (i18n.save_schedule || '保存调度'));
                $status.css('color', '#e74c3c').text(i18n.network_error || '网络错误');
                if (showAlert) alert(i18n.network_error || '网络错误，请重试');
            }
        });
    }

    // ==================== 已生成文章列表 ====================
    $(document).on('click', '.lisun-load-articles', function() {
        var gid = $(this).data('group-id');
        loadGroupArticles(gid);
    });

    function loadGroupArticles(gid) {
        var $list = $('#article-list-' + gid);
        var $countLabel = $('#article-count-label-' + gid);
        $list.html('<div style="text-align:center;padding:12px;color:#868e96">⏳ ' + (i18n.loading || '加载中...') + '</div>');

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_get_group_articles',
                nonce: ajaxNonce,
                group_id: gid
            },
            success: function(resp) {
                if (!resp.success || !resp.data) {
                    $list.html('<div style="text-align:center;padding:8px;color:#999">' + (i18n.load_failed || '加载失败') + '</div>');
                    return;
                }
                var articles = resp.data.articles || [];
                $countLabel.text('(' + (i18n.total_prefix || '共') + ' ' + articles.length + ' ' + (i18n.articles_count || '篇') + ')');

                if (!articles.length) {
                    $list.html('<div style="text-align:center;padding:8px;color:#adb5bd">📭 ' + (i18n.no_articles || '暂无生成文章') + '</div>');
                    return;
                }

                var html = '<table class="lisun-product-mini-table"><thead><tr>' +
                    '<th class="col-id">ID</th><th>标题</th><th class="col-model">语言</th><th class="col-actions">操作</th></tr></thead><tbody>';

                $.each(articles, function(i, a) {
                    var langLabel = a.language === 'en' ? '🇺🇸 EN' : '🇨🇳 中文';
                    html += '<tr>';
                    html += '<td class="col-id">#' + a.id + '</td>';
                    html += '<td>' + $('<span>').text(a.title).html() + '</td>';
                    html += '<td class="col-model">' + langLabel + '</td>';
                    html += '<td class="col-actions">';
                    if (a.edit_url) html += '<a href="' + a.edit_url + '" target="_blank" class="button button-small">✏️</a> ';
                    if (a.view_url) html += '<a href="' + a.view_url + '" target="_blank" class="button button-small">👁️</a>';
                    html += '</td></tr>';
                });

                html += '</tbody></table>';
                $list.html(html);
            },
            error: function() {
                $list.html('<div style="text-align:center;padding:8px;color:#d63638">' + (i18n.load_failed || '加载失败') + '</div>');
            }
        });
    }

    // ==================== 分组导出 ====================
    $(document).on('click', '.lisun-export-group', function() {
        var gid = $(this).data('group-id');
        var $btn = $(this);
        $btn.prop('disabled', true);

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_export_group',
                nonce: ajaxNonce,
                group_id: gid
            },
            success: function(resp) {
                if (resp.success && resp.data) {
                    var jsonStr = JSON.stringify(resp.data, null, 2);
                    var blob = new Blob([jsonStr], {type: 'application/json'});
                    var url = URL.createObjectURL(blob);
                    var a = document.createElement('a');
                    a.href = url;
                    a.download = 'lisun-group-' + gid + '.json';
                    a.click();
                    URL.revokeObjectURL(url);
                } else {
                    alert((i18n.export_fail || '导出失败') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                }
                $btn.prop('disabled', false);
            },
            error: function() {
                alert(i18n.network_error || '网络错误，请重试');
                $btn.prop('disabled', false);
            }
        });
    });

    // ==================== 分组导入 ====================
    $('#lisun-toggle-import-btn').on('click', function() {
        $('#lisun-import-card').slideToggle(200);
    });
    $('#lisun-import-close').on('click', function() {
        $('#lisun-import-card').slideUp(200);
    });

    $('#lisun-import-submit').on('click', function() {
        var $btn = $(this), $res = $('#lisun-import-result');
        var json = $('#lisun-import-json').val().trim();
        if (!json) { $res.css('color','#d63638').text(i18n.paste_json || '请粘贴 JSON 数据'); return; }

        $btn.prop('disabled', true).text(i18n.importing || '导入中...');
        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lisun_import_group',
                nonce: ajaxNonce,
                json: json
            },
            success: function(resp) {
                if (resp.success) {
                    $res.css('color', '#1a7d2c').text('✓ ' + resp.data.message);
                    $('#lisun-import-json').val('');
                    setTimeout(function() { location.reload(); }, 1500);
                } else {
                    $res.css('color', '#d63638').text('✗ ' + (resp.data && resp.data.message || (i18n.import_fail || '失败')));
                }
                $btn.prop('disabled', false).text('✅ ' + (i18n.import_btn || '导入'));
            },
            error: function() {
                $res.css('color', '#d63638').text('✗ ' + (i18n.network_error || '网络错误'));
                $btn.prop('disabled', false).text('✅ ' + (i18n.import_btn || '导入'));
            }
        });
    });

    // ==================== 生成任务页 ====================
    $(document).on('click', '.lisun-restart-cycle', function() {
        if (!confirm(i18n.confirm_restart_cycle || '确定开始这个分组的下一轮吗？')) return;
        var $btn = $(this), gid = $btn.data('group-id');
        $btn.prop('disabled', true);
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_restart_group_cycle', nonce: ajaxNonce, group_id: gid },
            success: function(resp) {
                if (resp.success) {
                    alert(resp.data.message || 'OK');
                    window.location.reload();
                } else {
                    alert((resp.data && resp.data.message) || i18n.error || 'Error');
                    $btn.prop('disabled', false);
                }
            },
            error: function(xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || i18n.network_error || '网络错误';
                alert(msg);
                $btn.prop('disabled', false);
            }
        });
    });

    $(document).on('click', '.lisun-retry-job', function() {
        var $btn = $(this), jobId = $btn.data('job-id');
        $btn.prop('disabled', true);
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_retry_job', nonce: ajaxNonce, job_id: jobId },
            success: function(resp) { window.location.reload(); },
            error: function() { alert(i18n.network_error || '网络错误'); $btn.prop('disabled', false); }
        });
    });

    $(document).on('click', '.lisun-cancel-job', function() {
        if (!confirm(i18n.confirm_cancel_job || '确定取消这个任务吗？')) return;
        var $btn = $(this), jobId = $btn.data('job-id');
        $btn.prop('disabled', true);
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_cancel_job', nonce: ajaxNonce, job_id: jobId },
            success: function(resp) { window.location.reload(); },
            error: function() { alert(i18n.network_error || '网络错误'); $btn.prop('disabled', false); }
        });
    });

    // ==================== 占位符助手（设置页） ====================
    $('#lisun-generate-cron-token').on('click', function() {
        var bytes = new Uint8Array(32);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
        }
        var token = Array.prototype.map.call(bytes, function(b) { return ('0' + b.toString(16)).slice(-2); }).join('');
        $('input[name="external_cron_token"]').val(token).focus();
    });

    // 折叠/展开
    $('#lisun-ph-toggle').on('click', function() {
        $('#lisun-ph-body').slideToggle(200);
        $('#lisun-ph-arrow').text($('#lisun-ph-body').is(':visible') ? '▲' : '▼');
    });

    // 一键插入：将占位符插入到 textarea 的光标位置
    $(document).on('click', '.lisun-insert-ph', function() {
        var ph = $(this).data('placeholder');
        var $ta = $('#custom_prompt_template');
        if (!$ta.length) return;

        var start = $ta[0].selectionStart;
        var end   = $ta[0].selectionEnd;
        var text  = $ta.val();

        // 在光标处插入，光标移到占位符之后
        $ta.val(text.substring(0, start) + ph + text.substring(end));
        $ta[0].selectionStart = $ta[0].selectionEnd = start + ph.length;
        $ta.focus();

        // 轻反馈：按钮短暂变色
        var $btn = $(this);
        $btn.text('✓').css({backgroundColor:'#d3f9d8', borderColor:'#51cf66'});
        setTimeout(function() {
            $btn.text('➕').css({backgroundColor:'', borderColor:''});
        }, 600);
    });

});
