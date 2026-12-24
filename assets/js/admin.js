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
    var AIW_UI_ICONS = {
        view: '<svg class="lisun-ui-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12Z"/><circle cx="12" cy="12" r="3"/></svg>',
        edit: '<svg class="lisun-ui-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/></svg>',
        close: '<svg class="lisun-ui-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><line x1="6" y1="6" x2="18" y2="18"/><line x1="18" y1="6" x2="6" y2="18"/></svg>',
        plus: '<svg class="lisun-ui-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>',
        check: '<svg class="lisun-ui-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><polyline points="20 6 9 17 4 12"/></svg>'
    };
    function aiwIcon(name) { return AIW_UI_ICONS[name] || ''; }
    var publishing = !!(window.LISUN_AI_Writer && window.LISUN_AI_Writer.publish);
    var outcome = publishing ? '校验通过后将直接公开发布。' : '本次生成待审草稿。';
    $('.aiw-run-now').on('submit', function () {
        return confirm('从计划库存立即生成一篇，将消耗模型额度。' + outcome);
    });
    $('.aiw-choose').on('change', function () {
        $(this).siblings('.aiw-keyword').val(this.value).trigger('focus');
    });
    $('.aiw-keyword').on('input', function () {
        $(this).siblings('.aiw-choose').val('');
    });
    $('#aiw-all').on('change', function () {
        $('.aiw-select').prop('checked', this.checked);
    });
    $('.aiw-member').on('click', function () {
        var removing = this.dataset.op === 'remove_selected';
        if (removing && !confirm('移出此产品？已导入的关键词将保留。')) return;
        var form = $('#aiw-bulk').clone().removeAttr('id').hide().appendTo('body');
        $('<input type="hidden" name="ids[]">').val(this.dataset.id).appendTo(form);
        $('<input type="hidden" name="aiw_action">').val(this.dataset.op).appendTo(form);
        form[0].submit();
    });
    $('#aiw-bulk').on('submit', function (event) {
        var count = $('.aiw-select:checked').length;
        if (!count) {
            alert('请先勾选产品。');
            return false;
        }
        return event.originalEvent.submitter.value !== 'remove_selected'
            || confirm('从计划移出 ' + count + ' 个产品？已导入的关键词将保留。');
    });

    var dialog = document.getElementById('aiw-import');
    if (dialog) {
        var importTemplates = {};
        var templateNode = document.getElementById('aiw-import-templates');
        if (templateNode) {
            try { importTemplates = JSON.parse(templateNode.textContent || '{}'); } catch (e) { importTemplates = {}; }
        }
        $('#aiw-bulk, #aiw-import form').each(function () {
            this.appendChild(document.getElementById('aiw-context').content.cloneNode(true));
        });
        // Editing a new upload invalidates the displayed confirmation for the old file.
        $(dialog).on('input change', 'textarea, input[type=file]', function () {
            $(this).closest('[data-part]').find('form').has('[name=preview_token], [name=models_token], [name=media_token]').remove();
            $(this).closest('[data-part]').find('.aiw-model-preview, .aiw-keyword-preview').remove();
        });
        function openImport(kind) {
            var part = kind === 'models' || kind === 'keywords' ? kind : 'media';
            $(dialog).find('[data-part]').each(function () { this.hidden = this.dataset.part !== part; });
            $(dialog).find('[data-preview]').each(function () { this.hidden = this.dataset.preview !== kind; });
            $('#aiw-kind').text($('#aiw-import-type option[value="' + kind + '"]').text());
            var field = $(dialog).find('[name=kind]');
            if (field.val() !== kind) {
                $(dialog).find('[name=media_csv], [name=media_file]').val('');
                if (field.val()) $(dialog).find('[data-preview]').remove();
                field.val(kind);
            }
            $('#aiw-example').attr({
                href: 'data:text/csv;charset=utf-8,' + encodeURIComponent('\uFEFF' + (importTemplates[kind] || '')),
                download: 'import-' + kind + '.csv'
            });
            dialog.showModal();
        }
        $('#aiw-import-type').on('change', function () {
            if (this.value) openImport(this.value);
            this.value = '';
        });
        $('.aiw-close').on('click', function () { dialog.close(); });
        $('.aiw-fill').on('click', function () {
            var word = $(this).siblings('.aiw-keyword').val() || '';
            $(dialog).find('[name=inventory_file]').val('').trigger('change');
            $(dialog).find('[name=inventory_csv]').val(this.dataset.id + ',"' + word.replace(/"/g, '""') + '"');
            openImport('keywords');
            var area = $(dialog).find('[name=inventory_csv]')[0];
            area.focus();
            area.setSelectionRange(area.value.length - 1, area.value.length - 1);
        });
        if (dialog.dataset.active) {
            var active = dialog.dataset.active === 'media' ? dialog.querySelector('[data-preview]').dataset.preview : dialog.dataset.active;
            openImport(active);
            var summary = dialog.querySelector('.aiw-keyword-preview, .aiw-model-preview, [data-preview]');
            if (summary) summary.scrollIntoView({block: 'start'});
        }
    }

    $('.lisun-toolbar .lisun-filter-form select[name=lang]').on('change', function () {
        this.form.submit();
    });

    $('.aiw-write').on('click', function () {
        var panel = document.getElementById(this.getAttribute('aria-controls'));
        panel.hidden = !panel.hidden;
        $('[aria-controls="' + panel.id + '"]').attr('aria-expanded', String(!panel.hidden));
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
        $(this).closest('.aiw-compose').find('.aiw-keyword').val($(this).attr('data-keyword')).trigger('input').trigger('focus');
    });

    $('.aiw-workflow select').on('change', function () {
        var publishing = this.value === 'web_publish';
        $(this).closest('form').find('.aiw-confirm').toggle(publishing)
            .find('input').prop('required', publishing).prop('checked', false);
    }).trigger('change');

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
            if (!confirm(i18n.confirm_regenerate + ' ' + outcome)) return;
            force = true;
        } else if (!confirm(i18n.confirm_generate + ' ' + outcome)) {
            return;
        }

        function sendGenerate(sendForce) {
            $btn.addClass('generating').find('.lisun-gen-icon').addClass('spin');
            $btn.prop('disabled', true);
            $result.removeClass('success error').html('<em>' + (i18n.queued || 'Queued...') + '</em>');

            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'lisun_generate_article',
                    nonce: ajaxNonce,
                    product_id: productId, language: language, keyword: keyword, expected_status: publishing ? 'publish' : 'draft', force: sendForce ? 1 : 0
                },
                success: function (resp) {
                    if (resp.success && resp.data.existing && keyword) {
                        $result.addClass('error').text(i18n.existing_keyword);
                        $btn.removeClass('generating').prop('disabled', false).find('.lisun-gen-icon').removeClass('spin');
                        return;
                    }
                    if (resp.success) {
                        $result.removeClass('success error').html('<em>' + (i18n.queued || 'Queued...') + '</em>');
                        pollJob(resp.data.job_id, productId, $result, $btn, 0, language);
                    } else {
                        $result.addClass('error').text((i18n.error || 'Error: ') + (resp.data && resp.data.message || ''));
                        $btn.removeClass('generating').find('.lisun-gen-icon').removeClass('spin');
                        $btn.prop('disabled', false);
                    }
                },
                error: function (xhr) {
                    var payload = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : {};
                    if (payload.code === 'already_generated' && !sendForce) {
                if (confirm(i18n.confirm_regenerate + ' ' + outcome)) {
                            sendGenerate(true);
                            return;
                        }
                    }
                    var msg = payload.message ? payload.message : (i18n.network_error || 'Network error');
                    $result.addClass('error').text((i18n.error || 'Error: ') + msg);
                    $btn.removeClass('generating').find('.lisun-gen-icon').removeClass('spin');
                    $btn.prop('disabled', false);
                }
            });
        }

        sendGenerate(force);
    });

    function pollJob(jobId, productId, $result, $btn, attempts, language) {
        if (!jobId) {
            $result.addClass('error').text(i18n.job_missing || 'Missing job id');
            $btn.removeClass('generating').find('.lisun-gen-icon').removeClass('spin');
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
                    $btn.removeClass('generating').find('.lisun-gen-icon').removeClass('spin');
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
                        $row.find('.aiw-generated').text('已生成');
                        if (window.LISUN_PROCESSED_IDS && window.LISUN_PROCESSED_IDS.map(Number).indexOf(Number(productId)) === -1) {
                            window.LISUN_PROCESSED_IDS.push(Number(productId));
                        }
                    }
                    $btn.removeClass('generating').find('.lisun-gen-icon').removeClass('spin');
                    $btn.prop('disabled', false);
                } else if (d.status === 'failed' || d.status === 'cancelled') {
                    $result.addClass('error').text((i18n.error || 'Error: ') + (d.last_error || d.status));
                    $btn.removeClass('generating').find('.lisun-gen-icon').removeClass('spin');
                    $btn.prop('disabled', false);
                } else {
                    var label = d.status === 'retry_wait' ? (i18n.retrying || 'Retry scheduled...') : d.status === 'running' ? i18n.generating : (i18n.queued || 'Queued...');
                    $result.removeClass('success error').html('<em>' + label + '</em>');
                    setTimeout(function () { pollJob(jobId, productId, $result, $btn, attempts + 1, language); }, 2500);
                }
            },
            error: function () {
                if (attempts < 120) {
                    setTimeout(function () { pollJob(jobId, productId, $result, $btn, attempts + 1, language); }, 4000);
                } else {
                    $result.addClass('error').text(i18n.network_error || 'Network error');
                    $btn.removeClass('generating').find('.lisun-gen-icon').removeClass('spin');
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
        var originalText = $btn.text();
        $btn.prop('disabled',true).text('检查中...');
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
            complete: function () { $btn.prop('disabled',false).text(originalText); }
        });
    });

    // ==================== 日志详情展开 ====================
    $('.lisun-toggle-context').on('click', function () {
        $(this).next('.lisun-log-context').slideToggle();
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
        $btn.prop('disabled', true).addClass('is-loading');
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_save_keywords', nonce: ajaxNonce, group_id: gid, keywords: kw },
            success: function (resp) {
                $res.css('color', resp.success ? '#1a7d2c' : '#d63638')
                    .text(resp.success ? '✓ ' + (i18n.saved || '已保存') : '✗ ' + (i18n.save_failed || '失败')).fadeIn().delay(1500).fadeOut();
            },
            error: function () { $res.css('color', '#d63638').text('✗ ' + (i18n.network_error || 'Network error')).fadeIn().delay(1500).fadeOut(); },
            complete: function () { $btn.prop('disabled', false).removeClass('is-loading'); }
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
    var articleStates = {};
    var ARTICLE_POLL_MS = 15000;
    var AIW_OPEN_GROUP_KEY = 'lisun_aiw_open_group';
    var currentOpenGroupId = null;
    function rememberOpenGroup(gid) {
        try {
            if (gid) window.localStorage.setItem(AIW_OPEN_GROUP_KEY, String(gid));
            else window.localStorage.removeItem(AIW_OPEN_GROUP_KEY);
        } catch (e) {}
    }
    function setGroupAccordion(gid, open, persist) {
        $('.lisun-group-toggle').each(function() {
            var other = parseInt($(this).data('group-id'), 10);
            var shouldOpen = open && other === parseInt(gid, 10);
            $(this).attr('aria-expanded', shouldOpen ? 'true' : 'false');
            $('#group-body-' + other).prop('hidden', !shouldOpen);
        });
        currentOpenGroupId = open ? parseInt(gid, 10) : null;
        if (persist !== false) rememberOpenGroup(currentOpenGroupId);
        if (open && currentOpenGroupId) loadGroupArticles(currentOpenGroupId, {silent: true, onOpen: true});
    }
    $(document).on('click', '.lisun-group-toggle', function() {
        var gid = parseInt($(this).data('group-id'), 10);
        var isOpen = $(this).attr('aria-expanded') === 'true';
        setGroupAccordion(gid, !isOpen, true);
    });
    var savedOpen = null;
    try { savedOpen = window.localStorage.getItem(AIW_OPEN_GROUP_KEY); } catch (e) {}
    var hashMatch = window.location.hash.match(/^#group-card-(\d+)$/);
    var wantedOpen = hashMatch ? hashMatch[1] : savedOpen;
    if (wantedOpen && $('.lisun-group-toggle[data-group-id="' + wantedOpen + '"]').length) {
        setGroupAccordion(wantedOpen, true, true);
    }

    if (window.LISUN_GROUP_IDS && window.LISUN_GROUP_IDS.length) {
        window.LISUN_GROUP_IDS.forEach(function(gid) {
            loadGroupProducts(gid);
            loadGroupArticles(gid, {initial: true});
        });
    }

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
            $countBadge.text('0 ' + (i18n.products_count || '个产品'));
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
                '<span class="lisun-row-actions">' +
                '<a href="' + (p.view_url || '#') + '" target="_blank" class="button button-small lisun-icon-btn" title="查看" aria-label="查看">' + aiwIcon('view') + '</a>' +
                '<a href="' + (p.edit_url || '#') + '" target="_blank" class="button button-small lisun-icon-btn" title="编辑" aria-label="编辑">' + aiwIcon('edit') + '</a>' +
                '<button type="button" class="button button-small lisun-icon-btn lisun-action-remove lisun-remove-product" data-gid="' + gid + '" data-pid="' + p.id + '" title="移出分组" aria-label="移出分组">' + aiwIcon('close') + '</button>' +
                '</span>' +
                '</td>';
            html += '</tr>';
        });

        html += '</tbody></table>';
        $list.html(html);

        var count = products.length;
        $countLabel.text('(' + (i18n.total_prefix || '共') + ' ' + count + ' ' + (i18n.total_suffix || '个') + ')');
        $countBadge.text(count + ' ' + (i18n.products_count || '个产品'));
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

    // 产品资料文件拖放
    $(document).on('change', '.aiw-file-input', function() {
        var name = this.files && this.files[0] ? this.files[0].name : '';
        $(this).closest('.aiw-file-drop').find('.aiw-file-filename').text(name || (i18n.no_file_selected || '未选择文件'));
    });
    $(document).on('dragenter dragover', '.aiw-file-drop', function(e) {
        e.preventDefault(); e.stopPropagation(); $(this).addClass('is-dragover');
    });
    $(document).on('dragleave', '.aiw-file-drop', function(e) {
        e.preventDefault(); e.stopPropagation(); $(this).removeClass('is-dragover');
    });
    $(document).on('drop', '.aiw-file-drop', function(e) {
        e.preventDefault(); e.stopPropagation(); $(this).removeClass('is-dragover');
        var files = e.originalEvent && e.originalEvent.dataTransfer ? e.originalEvent.dataTransfer.files : null;
        if (!files || !files.length) return;
        var input = this.querySelector('.aiw-file-input');
        if (!input) return;
        input.files = files;
        $(input).trigger('change');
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
                    $btn.prop('disabled', true).html(aiwIcon('check') + (i18n.add_success || '已添加'));
                    loadGroupProducts(gid);
                    setTimeout(function() {
                        $btn.prop('disabled', true).html(aiwIcon('plus') + (i18n.add_to_group_btn || '加入分组'));
                    }, 1500);
                } else {
                    alert((i18n.error || '错误') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                    $btn.prop('disabled', false).html(aiwIcon('plus') + (i18n.add_to_group_btn || '加入分组'));
                }
            },
            error: function() {
                alert(i18n.network_error || '网络错误，请重试');
                $btn.prop('disabled', false).html(aiwIcon('plus') + (i18n.add_to_group_btn || '加入分组'));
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
    $(document).on('change', '.lisun-cron-toggle', function() {
        var gid = $(this).data('group-id');
        var checked = $(this).is(':checked');
        var savedMode = $(this).closest('.lisun-group-card').find('.aiw-workflow option[selected]').val();
        if (checked && savedMode === 'web_publish' && !confirm(i18n.confirm_resume_publish)) {
            this.checked = false;
            return;
        }
        $('#schedule-section-' + gid + ' .lisun-schedule-options').toggle(checked);
        autoSaveSchedule(gid);
    });

    $(document).on('change', '.lisun-cron-max-posts, .lisun-schedule-time, .lisun-schedule-weekday', function() {
        autoSaveSchedule($(this).data('group-id'));
    });
    $(document).on('change', '.lisun-cron-interval', function() {
        var gid = $(this).data('group-id');
        $('#schedule-section-' + gid + ' .lisun-schedule-weekday-field').toggle($(this).val() === 'weekly');
        autoSaveSchedule(gid);
    });

    $(document).on('change', '.lisun-group-youtube-playlist', function() {
        autoSaveSchedule($(this).data('group-id'));
    });

    $(document).on('change', '.lisun-group-image-mode, .lisun-group-image-fallback', function() {
        autoSaveSchedule($(this).data('group-id'));
    });

    $(document).on('click', '.lisun-save-schedule', function() {
        saveSchedule($(this).data('group-id'), true);
    });

    function autoSaveSchedule(gid) {
        saveSchedule(gid, false);
    }

    // ==================== 删除分组 ====================
    $(document).on('click', '.lisun-delete-group', function() {
        if (!confirm(i18n.confirm_delete || '确认删除？此操作不可恢复。')) return;
        var $btn = $(this), gid = $btn.data('group-id'), originalIcon = $btn.html();
        $btn.prop('disabled', true).addClass('is-loading').attr('aria-busy', 'true');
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
                    if (currentOpenGroupId === parseInt(gid, 10)) { currentOpenGroupId = null; rememberOpenGroup(null); }
                    $('#group-card-' + gid).fadeOut(400, function() { $(this).remove(); });
                } else {
                    alert((i18n.error || '错误') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                    $btn.prop('disabled', false).removeClass('is-loading').removeAttr('aria-busy').html(originalIcon);
                }
            },
            error: function() {
                alert(i18n.network_error || '网络错误，请重试');
                $btn.prop('disabled', false).removeClass('is-loading').removeAttr('aria-busy').html(originalIcon);
            }
        });
    });

    // ==================== AI Model 自动保存 ====================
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
        autoSaveSchedule(gid);
    });

    $(document).on('change', '.lisun-ai-model', function() {
        var gid = $(this).data('group-id');
        var provider = $(this).find('option:selected').data('provider') || '';
        if (provider) {
            $('#schedule-section-' + gid + ' .lisun-ai-provider').val(provider);
        }
        autoSaveSchedule(gid);
    });

    function saveSchedule(gid, showAlert) {
        var $section = $('#schedule-section-' + gid);
        var enabled  = $section.find('.lisun-cron-toggle').is(':checked') ? 1 : 0;
        var interval = $section.find('.lisun-cron-interval').val();
        var maxPosts = parseInt($section.find('.lisun-cron-max-posts').val()) || 0;
        var scheduleTime = $section.find('.lisun-schedule-time').val() || '09:00';
        var scheduleWeekday = parseInt($section.find('.lisun-schedule-weekday').val()) || 1;
        var aiTemp   = $section.find('.lisun-ai-temp').val();
        var aiTopP   = $section.find('.lisun-ai-topp').val();
        var aiModel  = $('.lisun-ai-model[data-group-id="' + gid + '"]').val() || '';
        var aiProvider = $('.lisun-ai-provider[data-group-id="' + gid + '"]').val() || '';
        var youtubePlaylist = $('.lisun-group-youtube-playlist[data-group-id="' + gid + '"]').val() || '';
        var imageMode = $('.lisun-group-image-mode[data-group-id="' + gid + '"]').val() || 'product';
        var imageFallback = $('.lisun-group-image-fallback[data-group-id="' + gid + '"]').is(':checked') ? 1 : 0;
        var $status  = $('#schedule-status-' + gid);
        var $youtubeStatus = $('#youtube-playlist-status-' + gid);
        var $btn     = $section.find('.lisun-save-schedule');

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
                schedule_time: scheduleTime,
                schedule_weekday: scheduleWeekday,
                ai_temperature: aiTemp || '',
                ai_top_p: aiTopP || '',
                ai_model: aiModel,
                ai_provider: aiProvider,
                youtube_playlist: youtubePlaylist,
                image_source_mode: imageMode,
                image_folder_fallback: imageFallback
            },
            success: function(resp) {
                if (resp.success) {
                    $btn.prop('disabled', false).text(i18n.save_schedule || '保存');
                    $status.css('color', '#40c057');
                    if ($youtubeStatus.length) $youtubeStatus.text(i18n.saved || 'Saved');
                    if (enabled) {
                        $status.text('✅ ' + (i18n.auto_run_enabled || '自动运行已开启') + (resp.data && resp.data.msg ? ' — ' + resp.data.msg : ''));
                    } else {
                        $status.text(i18n.auto_run_paused || '自动运行已暂停');
                        $status.css('color', '#868e96');
                    }
                } else {
                    $btn.prop('disabled', false).text(i18n.save_schedule || '保存');
                    $status.css('color', '#e74c3c').text(i18n.save_failed || '保存失败');
                    if (showAlert) alert((i18n.save_failed || '保存失败') + ': ' + (resp.data && resp.data.message || (i18n.unknown_error || '未知错误')));
                }
            },
            error: function() {
                $btn.prop('disabled', false).text(i18n.save_schedule || '保存');
                $status.css('color', '#e74c3c').text(i18n.network_error || '网络错误');
                if (showAlert) alert(i18n.network_error || '网络错误，请重试');
            }
        });
    }

    // ==================== 已生成文章列表 ====================
    $(document).on('click', '.lisun-load-articles', function() {
        var gid = $(this).data('group-id');
        loadGroupArticles(gid, {force: true, manual: true});
    });

    function articleClock() {
        var d = new Date();
        return [d.getHours(), d.getMinutes(), d.getSeconds()].map(function(v) { return v < 10 ? '0' + v : '' + v; }).join(':');
    }

    function loadGroupArticles(gid, options) {
        options = options || {};
        gid = parseInt(gid, 10);
        var state = articleStates[gid] || (articleStates[gid] = {loading: false, loaded: false, lastAt: 0});
        if (state.loading) return;
        if (!options.force && state.lastAt && Date.now() - state.lastAt < 1500) return;
        var $list = $('#article-list-' + gid);
        var $countLabel = $('#article-count-label-' + gid);
        var $status = $('#article-refresh-status-' + gid);
        var $btn = $('.lisun-load-articles[data-group-id="' + gid + '"]');
        state.loading = true;
        $btn.prop('disabled', true).addClass('is-loading');
        $status.removeClass('is-error').text(options.silent ? '正在自动检查…' : '正在刷新…');
        if (!state.loaded) $list.html('<div class="lisun-loading">⏳ ' + (i18n.loading || '加载中...') + '</div>');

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
                    $status.addClass('is-error').text('刷新失败 · 将自动重试');
                    if (!state.loaded) $list.html('<div class="lisun-loading">' + (resp.data && resp.data.message || (i18n.load_failed || '加载失败')) + '</div>');
                    return;
                }
                var articles = resp.data.articles || [];
                $countLabel.text('(' + (i18n.total_prefix || '共') + ' ' + articles.length + ' ' + (i18n.articles_count || '篇') + ')');
                state.loaded = true;
                state.lastAt = Date.now();
                $status.removeClass('is-error').text('已自动更新 ' + articleClock() + ' · 每15秒检查');

                if (!articles.length) {
                    $list.html('<div class="lisun-loading">' + (i18n.no_articles || '暂无生成文章') + '</div>');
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
                    html += '<span class="lisun-row-actions">';
                    if (a.edit_url) html += '<a href="' + a.edit_url + '" target="_blank" class="button button-small lisun-icon-btn" title="编辑" aria-label="编辑">' + aiwIcon('edit') + '</a>';
                    if (a.view_url) html += '<a href="' + a.view_url + '" target="_blank" class="button button-small lisun-icon-btn" title="查看" aria-label="查看">' + aiwIcon('view') + '</a>';
                    html += '</span>';
                    html += '</td></tr>';
                });

                html += '</tbody></table>';
                $list.html(html);
            },
            error: function() {
                $status.addClass('is-error').text('刷新失败 · 将自动重试');
                if (!state.loaded) $list.html('<div class="lisun-loading">' + (i18n.load_failed || '加载失败') + '</div>');
            },
            complete: function() {
                state.loading = false;
                $btn.prop('disabled', false).removeClass('is-loading');
            }
        });
    }

    // Only the expanded group is polled; hidden browser tabs pause all checks.
    window.setInterval(function() {
        if (document.hidden || !currentOpenGroupId) return;
        loadGroupArticles(currentOpenGroupId, {silent: true});
    }, ARTICLE_POLL_MS);
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden && currentOpenGroupId) loadGroupArticles(currentOpenGroupId, {silent: true});
    });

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

        $btn.prop('disabled', true).addClass('is-loading');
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
                $btn.prop('disabled', false).removeClass('is-loading');
            },
            error: function() {
                $res.css('color', '#d63638').text('✗ ' + (i18n.network_error || '网络错误'));
            $btn.prop('disabled', false).removeClass('is-loading');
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

    $(document).on('click', '.lisun-run-group-now', function() {
        if (!confirm(i18n.confirm_run_group_now || 'Run this group once now?')) return;
        var $btn = $(this), gid = $btn.data('group-id');
        var original = $btn.html();
        $btn.prop('disabled', true).text(i18n.running || 'Running...');
        $.ajax({
            url: ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'lisun_run_group_now', nonce: ajaxNonce, group_id: gid },
            success: function(resp) {
                if (resp.success) {
                    alert(resp.data.message || 'Queued');
                    window.location.reload();
                } else {
                    alert((resp.data && resp.data.message) || i18n.error || 'Error');
                    $btn.prop('disabled', false).html(original);
                }
            },
            error: function(xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || i18n.network_error || 'Network error';
                alert(msg);
                $btn.prop('disabled', false).html(original);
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
        var $btn = $(this), originalMarkup = $btn.html();
        $btn.html('✓').css({backgroundColor:'#d3f9d8', borderColor:'#51cf66'});
        setTimeout(function() {
            $btn.html(originalMarkup).css({backgroundColor:'', borderColor:''});
        }, 600);
    });

});
