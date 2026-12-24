<?php
/**
 * Dependency-free unit checks. Run: php tests/run.php
 */

require __DIR__ . '/bootstrap.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-content-validator.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-rankmath-aligner.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-media-pool.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-media.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-prompt-builder.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-ai-provider.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-post-type.php';
require_once LISUN_AI_WRITER_DIR . 'includes/class-article-generator.php';
if (!function_exists('home_url')) {
    function home_url($path = '') { return 'https://demo1.lisungroup.com' . $path; }
}

$tests = 0;
$failed = 0;
function assert_true($condition, $name) {
    global $tests, $failed;
    $tests++;
    if (!$condition) {
        $failed++;
        echo "FAIL: {$name}\n";
    } else {
        echo "ok: {$name}\n";
    }
}
function assert_same($expected, $actual, $name) {
    assert_true($expected === $actual, $name . ($expected === $actual ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'));
}

// ---------- Structured response and quality gate ----------
$good_html = '<h2>Abstract</h2><p>Widget testing matters for labs.</p>'
    . '<h2>1. Introduction</h2><p>A Widget needs a careful procedure for reliable measurements in daily laboratory work.</p>'
    . '<h2>2. Method</h2><p>Record each setting and verify calibration before comparing results in the lab.</p>'
    . '<h2>3. Conclusion</h2><p>The Widget test becomes repeatable when teams follow a documented method.</p>';
$raw = json_encode(array(
    'title' => 'A Practical Guide to Widget Testing',
    'html' => $good_html,
    'claims' => array(array('text' => 'Widget is used in labs', 'evidence_ids' => array('E1'))),
    'used_evidence_ids' => array('E1'),
));
$parsed = LISUN_AI_Writer_Content_Validator::parse_article_response("```json\n" . $raw . "\n```");
assert_true(!is_wp_error($parsed), 'structured JSON inside code fence parses');
assert_same('A Practical Guide to Widget Testing', $parsed['title'], 'JSON title extracted');
$context = array('language' => 'en', 'word_min' => 10, 'target_keyword' => 'Widget', 'evidence_ids' => array('E1'));
$validated = LISUN_AI_Writer_Content_Validator::validate_draft($parsed, $context);
assert_true(!is_wp_error($validated), 'well-formed grounded draft passes');
assert_true(strpos($validated['html'], '<script') === false, 'validated HTML is sanitized');

$with_concentration = $parsed;
$with_concentration['html'] = $good_html . '<p>The Widget concentration = 10 ppm in this test.</p>';
assert_true(!is_wp_error(LISUN_AI_Writer_Content_Validator::validate_draft($with_concentration, $context)), 'prose containing "concentration =" is not mistaken for an event handler');

$with_handler = $parsed;
$with_handler['html'] = $good_html . '<img src="x" onerror = "alert(1)">';
assert_same('unsafe_html', LISUN_AI_Writer_Content_Validator::validate_draft($with_handler, $context)->get_error_code(), 'real event-handler attribute is still rejected');

$with_url_attr = $parsed;
$with_url_attr['html'] = $good_html . '<p>Widget reference: <a href="https://example.test/docs/online=1">Reference docs</a></p>';
assert_true(!is_wp_error(LISUN_AI_Writer_Content_Validator::validate_draft($with_url_attr, $context)), 'URL attribute containing /online= is not mistaken for an event handler');

$with_js_url = $parsed;
$with_js_url['html'] = $good_html . '<a href="javascript:alert(1)">bad</a>';
assert_same('unsafe_html', LISUN_AI_Writer_Content_Validator::validate_draft($with_js_url, $context)->get_error_code(), 'javascript URL in a tag is still rejected');

$bad_script = $parsed;
$bad_script['html'] = $good_html . '<script>alert(1)</script>';
assert_same('unsafe_html', LISUN_AI_Writer_Content_Validator::validate_draft($bad_script, $context)->get_error_code(), 'executable HTML rejected');

$bad_keyword = $parsed;
$bad_keyword['title'] = 'A Practical Guide to Testing';
assert_same('keyword_missing_title', LISUN_AI_Writer_Content_Validator::validate_draft($bad_keyword, $context)->get_error_code(), 'missing title keyword rejected');
$research_context = $context;
$research_context['require_keyword_in_title'] = false;
assert_true(!is_wp_error(LISUN_AI_Writer_Content_Validator::validate_draft($bad_keyword, $research_context)), 'research brief may use a natural editorial headline while the primary keyword remains required in the body');

$placement_good = LISUN_AI_Writer_Content_Validator::keyword_placement_state($good_html, 'Widget');
assert_true($placement_good['count'] === 3 && $placement_good['paragraphs'] === 4 && $placement_good['first'] && $placement_good['last'] && $placement_good['distinct'], 'keyword placement state counts linkable paragraph occurrences and detects both front and back paragraphs');
$single_draft = $parsed;
$single_draft['html'] = '<h2>Abstract</h2><p>A Widget appears only here.</p><h2>1. Introduction</h2><p>The method matters.</p><h2>2. Method</h2><p>Calibration matters.</p><h2>3. Conclusion</h2><p>The procedure is repeatable.</p>';
$single_result = LISUN_AI_Writer_Content_Validator::validate_draft($single_draft, $context);
assert_true(is_wp_error($single_result) && $single_result->get_error_code() === 'keyword_frequency_invalid' && !empty($single_result->get_error_data()['retryable']), 'a draft with only one visible-body keyword occurrence is rejected and marked retryable');
$back_only = $single_draft;
$back_only['html'] = '<h2>Abstract</h2><p>Opening paragraph has no target phrase.</p><h2>1. Introduction</h2><p>The method matters.</p><h2>2. Method</h2><p>Calibration matters.</p><h2>3. Conclusion</h2><p>A Widget appears here first.</p><p>A Widget appears again in the last paragraph.</p>';
$back_result = LISUN_AI_Writer_Content_Validator::validate_draft($back_only, $context);
assert_true(is_wp_error($back_result) && $back_result->get_error_code() === 'keyword_placement_invalid' && !empty($back_result->get_error_data()['retryable']), 'two occurrences both at the end are rejected because the opening paragraph lacks the keyword');
$front_only = $single_draft;
$front_only['html'] = '<h2>Abstract</h2><p>A Widget appears in the opening.</p><h2>1. Introduction</h2><p>A Widget appears again in the middle.</p><h2>2. Method</h2><p>Calibration matters.</p><h2>3. Conclusion</h2><p>The final procedure is repeatable.</p>';
$front_result = LISUN_AI_Writer_Content_Validator::validate_draft($front_only, $context);
assert_true(is_wp_error($front_result) && $front_result->get_error_code() === 'keyword_placement_invalid', 'two occurrences only in the front/middle are rejected because the final substantive paragraph lacks the keyword');

$bad_evidence = $parsed;
$bad_evidence['claims'][0]['evidence_ids'] = array('E999');
assert_same('unknown_claim_evidence', LISUN_AI_Writer_Content_Validator::validate_draft($bad_evidence, $context)->get_error_code(), 'invented evidence ID rejected');

$short = array('title' => 'Widget', 'html' => '<h2>A</h2><h2>B</h2><h2>C</h2><p>short</p>', 'claims' => array(), 'used_evidence_ids' => array());
$short_ctx = array('language' => 'en', 'word_min' => 80, 'target_keyword' => 'Widget', 'evidence_ids' => array());
assert_same('content_too_short', LISUN_AI_Writer_Content_Validator::validate_draft($short, $short_ctx)->get_error_code(), 'too-short draft rejected');
assert_same(6, LISUN_AI_Writer_Content_Validator::count_words('湿热循环 test words', 'zh'), 'Chinese length counts Han characters plus English words, matching the user-facing 字 range');
$zh_len_short = array('title' => '测试', 'html' => '<h2>摘要</h2><h2>正文</h2><h2>结论</h2><p>' . str_repeat('质', 2900) . '</p>', 'claims' => array(), 'used_evidence_ids' => array());
$zh_len_ctx = array('language' => 'zh', 'word_min' => 3000, 'word_max' => 3500, 'target_keyword' => '', 'evidence_ids' => array());
assert_same('content_too_short', LISUN_AI_Writer_Content_Validator::validate_draft($zh_len_short, $zh_len_ctx)->get_error_code(), 'a Chinese draft materially below the 2940-unit tolerance floor is rejected, never accepted at the old 80% discount');
$zh_len_ok = $zh_len_short;
$zh_len_ok['html'] = '<h2>摘要</h2><h2>正文</h2><h2>结论</h2><p>' . str_repeat('质', 2985) . '</p>';
assert_true(!is_wp_error(LISUN_AI_Writer_Content_Validator::validate_draft($zh_len_ok, $zh_len_ctx)), 'a Chinese draft within the small 2% variance tolerance of the configured 3000-character minimum passes instead of being failed for a few characters');
assert_same('<h3 class="lisun-ai-heading">铜块位置与测温升</h3><h3>热风影响</h3>', LISUN_AI_Writer_Content_Validator::strip_h3_numbering('<h3 class="lisun-ai-heading">1. 铜块位置与测温升</h3><h3>2、热风影响</h3>'), 'model-written H3 numbering is normalized so it cannot block an otherwise valid long article');

$missing = LISUN_AI_Writer_Content_Validator::parse_article_response('not json');
assert_true(is_wp_error($missing), 'non-JSON article response rejected');

// ---------- Evidence minimisation ----------
$product = array(
    'title' => 'Test Widget', 'model' => 'TW-1', 'categories' => array('Lab'),
    'description' => 'A widget for lab use.', 'url' => 'https://example.test/widget',
    'meta' => array('private_admin_note' => 'SECRET_SENTINEL_SHOULD_NOT_LEAVE'),
);
$builder = new LISUN_AI_Writer_Prompt_Builder();
$pack = $builder->build_evidence_pack($product, array('reference_notes' => 'Standard X applies.'));
$prompt = $builder->build_user_prompt($product, 'en', array(
    'word_min' => 500, 'word_max' => 900, 'keywords' => 'test widget', 'evidence' => $pack,
));
assert_true(strpos($prompt, '[E1]') !== false, 'evidence IDs are present in user prompt');
assert_true(strpos($prompt, 'SECRET_SENTINEL_SHOULD_NOT_LEAVE') === false, 'unapproved arbitrary postmeta is not sent');
assert_true(strpos($prompt, 'Standard X applies.') !== false, 'approved reference note is included');
assert_true(strpos($builder->build_system_prompt('en'), 'used_evidence_ids') !== false, 'system prompt requests structured evidence fields');
assert_true(strpos($builder->build_system_prompt('en'), 'keyword stuffing') !== false, 'prompt no longer asks for fixed keyword density');
assert_true(strpos($builder->build_system_prompt('en'), 'compact academic mini-paper') !== false && strpos($builder->build_system_prompt('en'), 'Never output bare heading tags') !== false, 'writer prompt requires academic mini-paper structure and scoped heading classes');
assert_true(LISUN_AI_Writer_Article_Generator::completion_budget(2000) === 7000 && LISUN_AI_Writer_Article_Generator::completion_budget(1000) === 6000 && LISUN_AI_Writer_Article_Generator::completion_budget(2500) === 8750, 'article word range alone determines the completion budget instead of a manual or legacy max-token value');
$admin_pages_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-admin-pages.php');
$admin_js_src = file_get_contents(LISUN_AI_WRITER_DIR . 'assets/js/admin.js');
$job_service_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-job-service.php');
$settings_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-settings.php');
assert_true(strpos($admin_pages_src, 'name="default_max_tokens"') === false && strpos($admin_pages_src, 'lisun-ai-maxtk') === false && strpos($admin_js_src, 'ai_max_tokens') === false && strpos($admin_js_src, 'aiMaxTk') === false, 'global and group settings no longer render or submit manual max-token controls');
assert_true(strpos($job_service_src, "'max_tokens'") === false && strpos($job_service_src, 'ai_max_tokens') === false && strpos($settings_src, 'default_max_tokens') === false, 'new job configs and settings do not carry a manual max-token override');
assert_true(strpos($admin_pages_src, "'media' => __('媒体来源'") !== false && strpos($admin_pages_src, "render_secret_input('youtube_api_key'") !== false && strpos($admin_pages_src, 'name="youtube_rotation_enabled"') !== false && strpos($settings_src, 'youtube_playlist_map') === false && strpos($settings_src, 'image_source_mode') === false && strpos($admin_pages_src, 'name="image_source_mode"') === false && strpos($admin_pages_src, 'name="image_folder_fallback"') === false, 'global media settings keep only shared YouTube credentials/switches; image pools and playlists are not global');
$admin_ajax_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-admin-ajax.php');
$product_group_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-product-group.php');
$db_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-db.php');
assert_true(strpos($admin_pages_src, 'class="large-text lisun-group-youtube-playlist"') !== false && strpos($admin_js_src, 'youtube_playlist: youtubePlaylist') !== false && strpos($admin_ajax_src, "'youtube_playlist' => \$youtube_playlist") !== false && strpos($product_group_src, "\$update_data['youtube_playlist']") !== false, 'each group renders and auto-saves its own YouTube playlist through the group AJAX path');
assert_true(strpos($admin_pages_src, 'class="lisun-group-image-mode"') !== false && strpos($admin_pages_src, 'class="lisun-group-image-fallback"') !== false && strpos($admin_js_src, 'image_source_mode: imageMode') !== false && strpos($admin_js_src, 'image_folder_fallback: imageFallback') !== false && strpos($admin_ajax_src, "'image_source_mode' => \$image_mode") !== false && strpos($product_group_src, "\$update_data['image_source_mode']") !== false, 'each group renders and auto-saves its own image source mode and folder fallback');
assert_true(strpos($db_src, "const DB_VERSION = '2.15.0'") !== false && strpos($db_src, 'youtube_playlist VARCHAR(500)') !== false && strpos($db_src, 'image_source_mode VARCHAR(20)') !== false && strpos($db_src, 'image_folder_fallback TINYINT(1)') !== false && strpos($db_src, "schedule_time VARCHAR(5) NOT NULL DEFAULT '09:00'") !== false && strpos($db_src, 'schedule_weekday TINYINT UNSIGNED NOT NULL DEFAULT 1') !== false && strpos($db_src, "version_compare(\$from_version, '2.10.0', '<')") !== false, 'group playlist/image-pool columns and fixed schedule time/weekday columns are persisted by schema upgrades');
$topic_admin_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-topic-admin.php');
assert_true(strpos($admin_pages_src, 'lisun-run-group-now') !== false && strpos($admin_js_src, "action: 'lisun_run_group_now'") !== false && strpos($admin_ajax_src, 'function ajax_run_group_now') !== false && strpos($job_service_src, 'function run_group_once') !== false && strpos($job_service_src, '$ignore_schedule = false') !== false, 'each group exposes an authorized run-once action backed by the scheduler queue and bypassing only due-date/paused-schedule gates');
assert_true(strpos($admin_pages_src, 'name="lisun_group_action" value="update"') !== false && strpos($admin_pages_src, "\$action === 'update'") !== false && strpos($admin_pages_src, '分组资料已更新') !== false, 'existing groups expose and persist an edit form for name, description and keywords');
assert_true(strpos($topic_admin_src, '$authorized_publish') !== false && strpos($topic_admin_src, 'aiw-publish-authorized') !== false && strpos($topic_admin_src, '<?php else: ?>') !== false, 'workflow form replaces the unchecked confirmation opt-in with an authorized status after saving confirmation');
$bare_paper = '<h2>Abstract</h2><p>Summary of Widget Testing.</p><h2>1. Introduction</h2><p>Context.</p><h2>2. Measurement Principle</h2><p>Principle.</p><h3>Supply stability</h3><p>Detail.</p><h2>3. Experimental Configuration and Results</h2><p>Evidence.</p><h2>4. Conclusion</h2><p>The Widget Testing method is repeatable.</p><h2>References</h2><p>Researcher, A. Sustainability, 2024, Example study.</p>';
$paper_html = LISUN_AI_Writer_Post_Type::add_generated_heading_classes($bare_paper);
assert_true(strpos($paper_html, '<h2 class="lisun-ai-heading">Abstract</h2>') !== false && strpos($paper_html, '<h3 class="lisun-ai-heading">Supply stability</h3>') !== false, 'generated headings always receive the explicit lisun-ai-heading class');
assert_true(!empty(LISUN_AI_Writer_Content_Validator::allowed_html()['h2']['class']) && !empty(LISUN_AI_Writer_Content_Validator::allowed_html()['h3']['class']), 'HTML sanitizer preserves the scoped heading class on h2/h3');
assert_true(!empty(LISUN_AI_Writer_Content_Validator::allowed_html()['p']['class']) && !empty(LISUN_AI_Writer_Content_Validator::allowed_html()['span']['style']), 'HTML sanitizer preserves caption class and explicit red caption style');
assert_true(LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $paper_html), true, 'Widget Testing') === true, 'structured academic paper with abstract, introduction, body, conclusion, references and terminal keyword passes');
$no_refs = preg_replace('/<h2 class="lisun-ai-heading">References<\/h2>.*$/s', '', $paper_html);
assert_same('academic_structure_invalid', LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $no_refs), true)->get_error_code(), 'third-party citation paper without References is rejected');
assert_same('academic_structure_invalid', LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $bare_paper), false)->get_error_code(), 'bare heading tags fail academic paper validation');
$numbered_h3 = str_replace('<h3 class="lisun-ai-heading">Supply stability</h3>', '<h3 class="lisun-ai-heading">2.1 Supply stability</h3>', $paper_html);
assert_same('academic_structure_invalid', LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $numbered_h3), true)->get_error_code(), 'numbered h3 headings are rejected because the theme adds TOC numbering');
assert_same('academic_structure_invalid', LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $paper_html), true, 'Missing Phrase')->get_error_code(), 'keyword absent from the final substantive paragraph is rejected so the second link cannot land in the first two paragraphs');
$external_paper = str_replace('Researcher, A. Sustainability, 2024, Example study.', '<a href="https://doi.org/10.3390/su16125113">Researcher, A. Sustainability, 2024, Example study.</a>', $paper_html);
assert_same('external_links_not_allowed', LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $external_paper), true)->get_error_code(), 'external citation hyperlink is rejected from generated article HTML');
$protocol_paper = str_replace('The Widget Testing method is repeatable.', 'The Widget Testing method is repeatable. <a href="//example.org/paper">Source</a>', $paper_html);
assert_same('external_links_not_allowed', LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $protocol_paper), true, 'Widget Testing')->get_error_code(), 'protocol-relative external hyperlink is rejected by academic validation');
$protocol_internal_paper = str_replace('The Widget Testing method is repeatable.', 'The Widget Testing method is repeatable. <a href="//demo1.lisungroup.com/products/item/">LISUN product</a>', $paper_html);
assert_true(LISUN_AI_Writer_Content_Validator::validate_academic_paper(array('html' => $protocol_internal_paper), true, 'Widget Testing') === true, 'protocol-relative same-host product link is accepted as internal');
$dirty_links = '<p>See <a href="https://example.org/paper">the cited paper</a> and <a href="//example.org/protocol-paper">protocol-relative source</a> at https://doi.org/10.3390/su16125113. DOI: 10.3390/su16125113.</p><p><a href="https://demo1.lisungroup.com/products/item/">Internal product link</a> <a href="/internal-path">kept relative</a> <a href="//demo1.lisungroup.com/products/protocol-item/">Internal protocol-relative link</a></p>';
$clean_links = LISUN_AI_Writer_Content_Validator::remove_external_urls($dirty_links);
assert_true(strpos($clean_links, 'the cited paper') !== false && strpos($clean_links, 'example.org') === false && strpos($clean_links, 'doi.org') === false && strpos($clean_links, '10.3390') === false, 'external citation anchors are unwrapped and visible URL/DOI strings removed');
assert_true(strpos($clean_links, 'protocol-relative source') !== false && strpos($clean_links, 'href="//example.org') === false, 'protocol-relative external anchor is unwrapped while its descriptive text is kept');
assert_true(strpos($clean_links, 'href="https://demo1.lisungroup.com/products/item/"') !== false && strpos($clean_links, 'href="/internal-path"') !== false && strpos($clean_links, 'href="//demo1.lisungroup.com/products/protocol-item/"') !== false, 'internal product links, root-relative paths and same-host protocol-relative links are preserved');
$chinese_bare_url = '<p>仪器说明参见https://example.org/manual。测试电压为230V，频率为50Hz。</p>';
$clean_chinese_url = LISUN_AI_Writer_Content_Validator::remove_external_urls($chinese_bare_url);
assert_true(strpos($clean_chinese_url, '仪器说明参见') !== false && strpos($clean_chinese_url, '测试电压为230V，频率为50Hz。') !== false && strpos($clean_chinese_url, 'example.org') === false, 'bare URL removal stops at full-width sentence punctuation and preserves all following Chinese technical prose');
$chinese_bare_doi = '<p>论文见DOI: 10.3390/su16125113。测试频率为50Hz，保持恒定温度。</p>';
$clean_chinese_doi = LISUN_AI_Writer_Content_Validator::remove_external_urls($chinese_bare_doi);
assert_true(strpos($clean_chinese_doi, '论文见') !== false && strpos($clean_chinese_doi, '测试频率为50Hz，保持恒定温度。') !== false && strpos($clean_chinese_doi, '10.3390') === false, 'bare DOI removal also stops at Chinese sentence punctuation without deleting following prose');
$ascii_sentence_url = LISUN_AI_Writer_Content_Validator::remove_external_urls('<p>See https://example.org/manual. The next sentence remains.</p>');
assert_true(strpos($ascii_sentence_url, 'The next sentence remains.') !== false && strpos($ascii_sentence_url, 'example.org') === false, 'ASCII sentence punctuation after a URL is restored while following English prose remains');

// ---------- DOM internal linking ----------
$anchored_html = '<div class="lisun-ai-article"><p>Test widget is useful. <a href="/old">test widget</a> More about test widget for labs.</p><h2>test widget</h2><p>Middle mention test widget stays unlinked.</p><p>Final test widget confirms the method.</p></div>';
$anchored_out = LISUN_AI_Writer_Post_Type::add_internal_links($anchored_html, 'test widget', 'https://example.test/product');
assert_same(2, substr_count($anchored_out, 'lisun-ai-product-link'), 'exactly two contextual internal links inserted at the front and back paragraphs');
assert_same(3, substr_count($anchored_out, '<a '), 'existing anchor preserved and exactly two new links added');
assert_true(strpos($anchored_out, '<a href="https://example.test/old"><a') === false && strpos($anchored_out, 'lisun-ai-product-link"><a') === false, 'no nested anchors');
assert_true(strpos($anchored_out, '<h2>test widget</h2>') !== false, 'heading left untouched');
assert_true(strpos($anchored_out, 'lisun-ai-product-link">Test widget</a> is useful.') !== false && strpos($anchored_out, 'More about test widget for labs.') !== false, 'front link uses the first eligible occurrence in the opening paragraph, not the later occurrence or existing anchor');
assert_true(strpos($anchored_out, 'Middle mention test widget stays unlinked.') !== false && strpos($anchored_out, 'Final <a href="https://example.test/product" class="lisun-ai-product-link">test widget</a> confirms the method.') !== false, 'middle occurrences remain unlinked and the back link is anchored in the final paragraph');
$incomplete_html = '<p>Test widget is useful.</p><h2>test widget</h2><p>More detail.</p>';
assert_same($incomplete_html, LISUN_AI_Writer_Post_Type::add_internal_links($incomplete_html, 'test widget', 'https://example.test/product'), 'missing back-paragraph occurrence inserts no partial keyword links');
$end_only_html = '<div><p>Opening has no target.</p><p>Middle is also neutral.</p><p>Widget test appears here first.</p><p>Widget test appears again at the end.</p></div>';
assert_same($end_only_html, LISUN_AI_Writer_Post_Type::add_internal_links($end_only_html, 'widget test', 'https://example.test/product'), 'keyword clustered only at the end is never mistaken for a valid front-and-back placement');
$single_para_html = '<p>Widget test appears once. Widget test appears twice in the same paragraph.</p>';
assert_same($single_para_html, LISUN_AI_Writer_Post_Type::add_internal_links($single_para_html, 'widget test', 'https://example.test/product'), 'two occurrences in one paragraph are not used as two different front/back targets');
$two_html = '<div class="lisun-ai-article"><p>Widget Test is repeatable. A second widget test confirms the setup.</p><p>A third widget test stays unlinked.</p></div>';
$two_out = LISUN_AI_Writer_Post_Type::add_internal_links($two_html, 'widget test', 'https://example.test/product');
assert_same(2, substr_count($two_out, 'lisun-ai-product-link'), 'keyword gets exactly two contextual links when enough occurrences exist');
assert_same(2, substr_count($two_out, '>Widget Test</a>') + substr_count($two_out, '>widget test</a>'), 'both contextual links preserve the original matched casing');
assert_same(strip_tags($two_html), strip_tags($two_out), 'inserting two links does not alter article text');
assert_same($two_out, LISUN_AI_Writer_Post_Type::add_internal_links($two_out, 'widget test', 'https://example.test/product'), 'second pass is idempotent and does not add a third contextual link');
assert_true(strpos($two_out, 'A third <a href="https://example.test/product" class="lisun-ai-product-link">widget test</a> stays unlinked.') !== false, 'for two links the second goes to the last eligible occurrence near the article end');
assert_true(strpos($two_out, 'A second widget test confirms') !== false, 'extra occurrence in the first paragraph stays unlinked; only its first occurrence is the front anchor');
$spaced_html = '<div class="lisun-ai-article"><h2>便携式X射线光谱仪标题</h2><p>这款便携式 X 射线光谱仪适用于现场检测。</p><div class="wp-caption"><p class="wp-caption-text">便携式X射线光谱仪说明</p></div><p>校准也使用便携式X射线光谱仪。</p></div>';
$spaced_out = LISUN_AI_Writer_Post_Type::add_internal_links($spaced_html, '便携式X射线光谱仪', 'https://example.test/product-cn');
assert_same(2, substr_count($spaced_out, 'lisun-ai-product-link'), 'whitespace-tolerant front match and normal back match insert exactly two contextual links');
assert_true(strpos($spaced_out, '<a href="https://example.test/product-cn" class="lisun-ai-product-link">便携式 X 射线光谱仪</a>') !== false, 'inserted Chinese link preserves the visible spacing from the article text');
assert_true(strpos($spaced_out, '<h2>便携式X射线光谱仪标题</h2>') !== false, 'whitespace fallback still leaves headings untouched');
assert_true(strpos($spaced_out, '<p class="wp-caption-text">便携式X射线光谱仪说明</p>') !== false, 'media caption text is not turned into an inline keyword link');

// ---------- Provider key rotation ----------
class Test_AI_Provider extends LISUN_AI_Writer_AI_Provider {
    public function __construct($key) { $this->api_key = $key; }
    public static function get_provider_key() { return 'openai'; }
    public static function get_display_name() { return 'Test'; }
    public function get_models() { return array('test-model' => 'Test'); }
    public function generate($messages, $options = array()) { return array(); }
    public function test_connection() { return true; }
    public function do_post($args, $retryable = 0, $keys = array()) {
        return $this->make_http_request('https://provider.test/endpoint', $args, $retryable, 5, $keys);
    }
    public function key_apply($args, $key) { return $this->apply_api_key($args, $key); }
}

add_filter('lisun_ai_writer_retry_delay', function () { return 0; });
$provider = new Test_AI_Provider('key1, key2,key3');
$args = array('headers' => array('Authorization' => 'Bearer SHOULD-BE-REPLACED'), 'body' => '{}');
test_reset_http(array(test_http_response(401), test_http_response(200, '{"ok":true}')));
$resp = $provider->do_post($args);
assert_true(!is_wp_error($resp), '401 switches key and succeeds');
assert_same('Bearer key1', $GLOBALS['test_http_requests'][0]['args']['headers']['Authorization'], 'first request uses first key only');
assert_same('Bearer key2', $GLOBALS['test_http_requests'][1]['args']['headers']['Authorization'], '401 switches to second key');

test_reset_http(array(test_http_response(429, '{}', array('Retry-After' => '1')), test_http_response(200)));
$resp = $provider->do_post($args);
assert_true(!is_wp_error($resp), '429 switches key and succeeds');
assert_same('Bearer key2', $GLOBALS['test_http_requests'][1]['args']['headers']['Authorization'], '429 switches to next key');

$applied = $provider->key_apply(array('headers' => array('x-goog-api-key' => 'old')), 'new-google-key');
assert_same('new-google-key', $applied['headers']['x-goog-api-key'], 'Gemini header key can be rotated in-place');

$single = new Test_AI_Provider('only-key');
test_reset_http(array(test_http_response(401)));
$resp = $single->do_post($args);
assert_same('auth_failed', $resp->get_error_code(), 'exhausted single key returns auth_failed');
assert_same(401, $resp->get_error_data()['http_status'], 'HTTP status preserved for ledger/retry policy');

test_reset_http(array(test_http_response(500), test_http_response(200)));
$resp = $single->do_post($args, 2);
assert_true(!is_wp_error($resp), '500 retries and succeeds');
assert_same('Bearer only-key', $GLOBALS['test_http_requests'][0]['args']['headers']['Authorization'], 'single key header stays clean');

// ---------- Static regression guards ----------
$gemini = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-gemini-api.php');
assert_true(strpos($gemini, "add_query_arg('key'") === false, 'Gemini key is not put in URL query');
assert_true(strpos($gemini, "x-goog-api-key") !== false, 'Gemini uses header authentication');
$admin_js = file_get_contents(LISUN_AI_WRITER_DIR . 'assets/js/admin.js');
assert_true(strpos($admin_js, "ai_provider: aiProvider") !== false, 'schedule save sends provider with model');
assert_true(strpos($admin_js, "action: 'lisun_job_status'") !== false, 'generation waits through job status endpoint');
assert_true(strpos($admin_js, "payload.code === 'already_generated'") !== false, 'AJAX 409 already_generated also offers explicit regeneration');
$scheduler = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-group-scheduler.php');
$due_scheduler_part = substr($scheduler, 0, strpos($scheduler, 'restart_completed_group') ?: strlen($scheduler));
assert_true(strpos($due_scheduler_part, '$group->') === false, 'due-date scheduler no longer reads arrays as objects');
assert_true(strpos($scheduler, 'get_transient') === false, 'scheduler no longer uses racy transient locks');
assert_true(strpos($scheduler, 'restart_completed_group') !== false, 'completed group exposes explicit next-cycle restart');
$admin_pages = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-admin-pages.php');
assert_true(strpos($admin_pages, 'name="job_status"') !== false && strpos($admin_pages, 'name="job_search"') !== false && strpos($admin_pages, 'job_page') !== false, 'task page has status filter, product search, and paginated links');
assert_true(strpos($admin_js, "action: 'lisun_restart_group_cycle'") !== false, 'group next-cycle button is wired to AJAX');
$job_service = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-job-service.php');
assert_true(substr_count($job_service, 'LISUN_AI_Writer_Admission_Lock::acquire') === 2 && substr_count($job_service, 'LISUN_AI_Writer_Admission_Lock::release') === 2, 'manual and scheduled admission both run under database lock');
$post_type = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-post-type.php');
assert_true(strpos($post_type, '_lisun_generated_title_hash') !== false && strpos($post_type, '_lisun_generated_content_hash') !== false, 'generated drafts checkpoint title/body fingerprints for edit detection');
assert_true(strpos($post_type, '$existing_post_id') === false && strpos($post_type, 'article_checkpoint_exists') !== false, 'create_article no longer overwrites an existing job-linked draft');
assert_true(strpos($post_type, 'owns_lease($job_id, $lease_owner)') !== false, 'create_article checks lease ownership before writing');
$job_repo = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-job-repository.php');
assert_true(strpos($job_repo, 'function owns_lease') !== false && strpos($job_repo, 'function claim_next_unlocked') !== false, 'lease ownership is fenced and claim_next shares the write lock');
$admin_ajax = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-admin-ajax.php');
$restart_start = strpos($admin_ajax, 'function ajax_restart_group_cycle');
$restart_end = strpos($admin_ajax, 'function ajax_retry_job');
$restart_handler = ($restart_start !== false && $restart_end !== false) ? substr($admin_ajax, $restart_start, $restart_end - $restart_start) : '';
assert_true(strpos($restart_handler, 'restart_group_cycle') !== false && strpos($restart_handler, 'trigger_now') === false, 'restart handler enqueues only the selected group, not a global cron tick');
$fetcher = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-product-fetcher.php');
assert_true(strpos($fetcher, "j.language = %s AND j.group_id = %d AND j.cycle_no = %d AND j.status = 'succeeded'") !== false, 'succeeded-cycle dedupe is scoped to the scheduled group');
assert_true(strpos($fetcher, "j.language = %s AND j.active_key IS NOT NULL") !== false, 'active-job dedupe remains cross-group');

// ---------- Theme ACF field synchronization ----------
if (!function_exists('acf_get_field_groups')) {
    function acf_get_field_groups($args) { return $GLOBALS['test_acf_field_groups'] ?? array(); }
    function acf_get_fields($group_key) { return $GLOBALS['test_acf_field_defs'][$group_key] ?? array(); }
    function update_field($key, $value, $post_id) {
        $GLOBALS['test_acf_updates'][] = array('key' => $key, 'value' => $value, 'post_id' => $post_id);
        return true;
    }
}
$GLOBALS['test_acf_field_groups'] = array(array('key' => 'group_theme_article'), array('key' => 'group_theme_seo'));
$GLOBALS['test_acf_field_defs'] = array(
    'group_theme_article' => array(
        array('key' => 'field_theme_articles_text', 'name' => 'articles-text'),
        array('key' => 'field_theme_articles_image', 'name' => 'articles-image'),
    ),
    'group_theme_seo' => array(
        array('key' => 'field_theme_seo_title', 'name' => 'title'),
        array('key' => 'field_theme_seo_keywords', 'name' => 'keywords'),
        array('key' => 'field_theme_seo_description', 'name' => 'description'),
    ),
);
$GLOBALS['test_acf_updates'] = array();
LISUN_AI_Writer_Post_Type::sync_theme_acf_seo_fields(4242, array(
    'meta_title' => 'Theme SEO title', 'focus_keyword' => 'Theme keyword', 'meta_description' => 'Theme SEO description',
));
$acf_updates = $GLOBALS['test_acf_updates'];
assert_same(3, count($acf_updates), 'theme ACF SEO sync writes title, keywords, description when fields exist');
assert_same('Theme SEO title', $acf_updates[0]['value'] ?? null, 'theme ACF title receives generated meta title');
assert_same('Theme keyword', $acf_updates[1]['value'] ?? null, 'theme ACF keywords receives generated focus keyword');
assert_same('Theme SEO description', $acf_updates[2]['value'] ?? null, 'theme ACF description receives generated meta description');
assert_same('field_theme_seo_title', $acf_updates[0]['key'] ?? null, 'theme ACF field is updated by its registered field key');
assert_same(4242, $acf_updates[0]['post_id'] ?? null, 'theme ACF sync targets the generated post');
assert_true(strpos($post_type, "update_theme_acf_field('articles-text', \$content, \$post_id)") !== false, 'standard post content is mirrored to the theme articles-text ACF field when present');
assert_true(strpos($post_type, "update_theme_acf_field('articles-image', (int) \$image_id, \$post_id)") !== false, 'standard post cover is mirrored to the theme articles-image ACF field when present');
assert_true(strpos($post_type, 'class="lisun-ai-article"') !== false, 'generated article HTML is wrapped in its isolated presentation scope');
$media_php = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-media.php');
assert_true(strpos($media_php, "wp_get_attachment_image(\$attachment_id, 'medium'") !== false, 'generated product image uses the theme archive medium size');
assert_true(strpos($media_php, "class=\"wp-caption aligncenter\"") !== false && strpos($media_php, 'style="width: 410px"') !== false, 'generated image uses legacy centered caption geometry');
assert_true(strpos($media_php, "\$model . ' ' . \$title") !== false && strpos($media_php, 'color: #ff0000') !== false, 'image alt and red caption use model plus product name');
assert_true(strpos($media_php, "class=\"video\" data-url=") !== false && strpos($media_php, 'sddefault.jpg') !== false, 'YouTube video renders the theme click-to-play thumbnail contract');
$article_video_js = file_get_contents(LISUN_AI_WRITER_DIR . 'assets/js/article-video.js');
assert_true(strpos($article_video_js, '.lisun-ai-article .video[data-url]') !== false && strpos($article_video_js, "closest('.news_detail_tabs')") !== false, 'fallback click-to-play script skips the LISUN theme container it must not double-bind');
$article_css = file_get_contents(LISUN_AI_WRITER_DIR . 'assets/css/article.css');
assert_true(strpos($article_css, 'all: revert !important') !== false, 'generated heading styles are isolated with an all-revert reset');
assert_true(strpos($article_css, '.lisun-ai-article ul {') !== false && strpos($article_css, 'list-style-type: disc !important;') !== false, 'top-level generated unordered lists explicitly use disc markers');
assert_true(strpos($article_css, '.lisun-ai-article ul ul {') !== false && strpos($article_css, 'list-style-type: circle !important;') !== false, 'nested generated unordered lists explicitly use circle markers');
assert_true(strpos($article_css, '.lisun-ai-article ul ul ul {') !== false && strpos($article_css, 'list-style-type: square !important;') !== false, 'third-level generated unordered lists explicitly use square markers');
assert_true(strpos($post_type, "wp_set_post_terms(\$post_id, array(\$model_tag), 'post_tag', true)") !== false && strpos($post_type, "get_product_model_name(\$product_id)") !== false, 'generated articles are tagged with the product model on creation');
assert_true(strpos($post_type, 'preferred_news_term_id') !== false && strpos($post_type, "get_term_by('slug', \$slug, 'new')") !== false, 'generated news prefers the configured Technology News taxonomy term');
assert_true(strpos($post_type, "get_post_meta(\$post->ID, 'articles-text', true)") !== false, 'theme articles-text is the canonical visible body for fingerprinting and safe retry');
assert_true(strpos($post_type, '_lisun_generated_core_content_hash') !== false && strpos($post_type, '_lisun_generated_theme_content_hash') !== false, 'generated drafts store separate core and theme-body fingerprints');
assert_true(strpos($post_type, "metadata_exists('post', \$post->ID, \$meta_key)") !== false && strpos($post_type, "'__aiw_absent__'") !== false, 'theme-body fingerprint distinguishes an absent field from a present field cleared to empty');
assert_true(strpos($media_php, '$theme_handles_video') !== false && strpos($media_php, 'preserve their working iframe') !== false, 'unwrapped legacy articles keep direct iframe fallback on themes without the LISUN handler');
assert_true(strpos($post_type, 'function resolve_product_url') !== false && strpos($post_type, "get_post_meta(\$product_id, '_lisun_external_link', true)") !== false, 'product destination resolution honors external-link mode with local fallback');
assert_true(strpos($media_php, 'LISUN_AI_Writer_Post_Type::resolve_product_url') !== false && strpos($media_php, '? LISUN_AI_Writer_Post_Type::resolve_product_url') !== false, 'theme image caption link uses the shared product destination resolver');
$generator_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-article-generator.php');
$repository_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-job-repository.php');
assert_true(strpos($generator_src, '$cover_image_id = (int) $product[\'selected_image_id\']') !== false && strpos($post_type, '$has_explicit_cover = $cover_image_id !== null') !== false && strpos($post_type, 'set_post_thumbnail($post_id, $image_id)') !== false, 'the selected model-folder image becomes the article cover/thumbnail instead of leaving the old product image as hero');
assert_true(strpos($generator_src, "\$resolved_image_source = \$product['_lisun_resolved_media']['image']['source']") !== false && strpos($generator_src, "elseif (\$resolved_image_source === 'none')") !== false && strpos($generator_src, 'audit_meta($options[\'media_selection\'], $product)') !== false, 'cover selection and audit metadata use the resolved image outcome, so a missing frozen attachment with fallback disabled yields no cover and no false selected-id audit');
assert_true(strpos($job_service_src, "'group_job_active'") !== false && strpos($job_service_src, "'group_no_remaining'") !== false && strpos($job_service_src, 'active_jobs_for_group') !== false && strpos($repository_src, 'function active_jobs_for_group') !== false && strpos($job_service_src, '当前没有可运行的产品：请检查组内产品') === false, 'run-once distinguishes an already active job from a real limit/completed cycle and no longer emits the misleading upper-limit hint');
assert_true(strpos($admin_ajax_src, "get_error_code() === 'group_job_active'") !== false && strpos($admin_ajax_src, "wp_send_json_success(array('message' => \$result->get_error_message(), 'existing' => true") !== false, 'clicking run again while a job is active returns an idempotent informational response rather than an error');
assert_true(strpos($job_service_src, 'maybe_complete_group_cycle_after_success') !== false && strpos($job_service_src, 'self::maybe_complete_group_cycle_after_success($job)') !== false && strpos($job_service_src, "'cycle_completed_at_utc' => \$now") !== false, 'a successful final paused-group run marks its exhausted cycle complete so the next-round button appears without an extra failed run attempt');
$scheduled_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-scheduled-topics.php');
assert_true(strpos($job_service_src, "empty(\$snapshot['manual_run_once'])") !== false && strpos($job_service_src, 'if (!empty($group->cron_enabled))') !== false, 'automatic cycle-completion bookkeeping is limited to explicit run-once jobs on paused groups, leaving enabled auto-restart cycles to the scheduler');
assert_true(strpos($topic_admin_src, 'has_saved_authorization($group_id)') !== false && strpos($topic_admin_src, '$confirmed = true;') !== false && strpos($scheduled_src, 'function has_saved_authorization') !== false, 'an already authorized full-auto workflow can be saved again without a hidden confirmation checkbox while a changed type still requires confirmation');

// ---------- Per-group media pools ----------
$pool_all = array(22, 11, 44, 33);
$pick = LISUN_AI_Writer_Media_Pool::rotate_pick(array(), $pool_all, 22);
assert_true(!empty($pick['new_cycle']) && (int) $pick['chosen'] !== 22 && count($pick['remaining']) === 3, 'a new media cycle shuffles the full pool and avoids the original product image first when an alternative exists');
$seen = array((int) $pick['chosen'] => true); $remaining = $pick['remaining'];
while (!empty($remaining)) {
    $pick = LISUN_AI_Writer_Media_Pool::rotate_pick($remaining, $pool_all, 22);
    $seen[(int) $pick['chosen']] = true;
    $remaining = $pick['remaining'];
}
ksort($seen);
assert_same(array(11, 22, 33, 44), array_keys($seen), 'one complete rotation uses every eligible image exactly once before reshuffling');
$next_cycle = LISUN_AI_Writer_Media_Pool::rotate_pick(array(), $pool_all, null);
assert_true(!empty($next_cycle['new_cycle']) && count($next_cycle['remaining']) === 3, 'an exhausted media bag starts a fresh shuffled cycle');
$pruned = LISUN_AI_Writer_Media_Pool::rotate_pick(array(77, 22), array(11, 22, 33), null);
assert_true(empty($pruned['new_cycle']) && (int) $pruned['chosen'] === 22 && $pruned['remaining'] === array(), 'removed/ineligible media is pruned from the saved rotation state');
assert_true(!LISUN_AI_Writer_Media_Pool::attachment_text_matches_model('Needle Flame Test Device ZY-3S', 'ZY-3'), 'a directly suffixed sibling model image is excluded from the ZY-3 image pool');
assert_true(LISUN_AI_Writer_Media_Pool::attachment_text_matches_model('needle_flame_tester_ZY-3_AL.jpg', 'ZY-3') && LISUN_AI_Writer_Media_Pool::attachment_text_matches_model('ZY 3 reset button', 'ZY-3'), 'punctuation/spacing variants of the exact model remain eligible');
assert_true(LISUN_AI_Writer_Media_Pool::attachment_text_matches_model('Reset button detail', 'ZY-3'), 'model-agnostic detail images in the curated model folder remain eligible');
$yt_source_url = 'https://youtube.com/playlist?list=PLD4AosKyqIr3YW03WPCf11luXjWoNl3nY&si=tracking-token';
assert_same('PLD4AosKyqIr3YW03WPCf11luXjWoNl3nY', LISUN_AI_Writer_Media_Pool::playlist_id_from_value($yt_source_url), 'playlist URL is reduced to the API list id and ignores the sharing token');
assert_same('PLD4AosKyqIr3YW03WPCf11luXjWoNl3nY', LISUN_AI_Writer_Media_Pool::playlist_id_from_value('PLD4AosKyqIr3YW03WPCf11luXjWoNl3nY'), 'a raw playlist id remains supported');
$selection = array(
    'image' => array('source' => 'wpmf_model', 'attachment_id' => 6226),
    'video' => array('source' => 'youtube_playlist', 'video_id' => '-LBp3cQq--0', 'playlist_id' => 'PLD4AosKyqIr3YW03WPCf11luXjWoNl3nY'),
    'selected_at_utc' => '2026-12-21 03:30:00',
);
$audit = LISUN_AI_Writer_Media_Pool::audit_meta($selection);
assert_true(($audit['_lisun_media_image_source'] ?? '') === 'wpmf_model' && (int) ($audit['_lisun_media_image_id'] ?? 0) === 6226
    && ($audit['_lisun_media_video_source'] ?? '') === 'youtube_playlist' && ($audit['_lisun_media_video_id'] ?? '') === '-LBp3cQq--0'
    && ($audit['_lisun_media_playlist_id'] ?? '') === 'PLD4AosKyqIr3YW03WPCf11luXjWoNl3nY', 'chosen media ids, sources and playlist are auditable on the article');
$video_only = $selection; unset($video_only['image']);
$applied = LISUN_AI_Writer_Media_Pool::apply_to_product(array('video_id' => '-bnmdo4aySM', 'video_platform' => 'youtube', 'video_url' => 'old', 'video_thumb' => 'old', 'image_url' => 'original'), $video_only);
assert_true($applied['video_id'] === '-LBp3cQq--0' && strpos($applied['video_url'], '/embed/-LBp3cQq--0?') !== false && $applied['image_url'] === 'original', 'a frozen playlist choice replaces the product video while an unselected image stays original');
$no_media = LISUN_AI_Writer_Media_Pool::apply_to_product(array('video_id' => 'old', 'video_platform' => 'youtube', 'video_url' => 'old', 'video_thumb' => 'old', 'image_url' => 'old'), array('image' => array('source' => 'none'), 'video' => array('source' => 'none')));
assert_true($no_media['image_url'] === '' && !empty($no_media['suppress_product_image']) && $no_media['video_id'] === '' && $no_media['video_url'] === '' && LISUN_AI_Writer_Media::product_image_html(array_merge($no_media, array('id' => 1840, 'title' => 'Probe', 'model' => 'ZY-3'))) === '', 'when fallback is explicitly disabled, an unavailable image pool suppresses the original attachment in both cover and body rendering');
$media_pool_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-media-pool.php');
assert_true(strpos($job_service_src, "['media_selection']") !== false && strpos($job_service_src, '::select_for_group($group, $product)') !== false && strpos($media_pool_src, 'function select_for_group') !== false, 'group enqueue freezes a media selection in the job config');
assert_true(strpos($media_pool_src, "'fallback_allowed' => (bool) \$fallback") !== false, 'the image/video fallback policy is frozen into the job media snapshot at selection time');
$GLOBALS['test_media_urls'] = array(6226 => 'https://demo1.lisungroup.com/wp-content/uploads/2019/07/ZY-3_AL3.jpg');
$GLOBALS['test_media_is_image'] = array(6226 => true);
$GLOBALS['test_media_status'] = array(6226 => 'inherit');
$GLOBALS['test_media_posts'] = array(6226 => (object) array('post_type' => 'attachment', 'post_status' => 'inherit'));
$frozen = array('image' => array('source' => 'wpmf_model', 'attachment_id' => 6226, 'alt' => 'Chosen', 'caption' => 'Chosen', 'fallback_allowed' => false), 'video' => array('source' => 'product'));
$resolved = LISUN_AI_Writer_Media_Pool::apply_to_product(array('id' => 1840, 'image_url' => 'https://example.test/original.jpg', 'video_id' => 'orig'), $frozen);
$resolved_audit = LISUN_AI_Writer_Media_Pool::audit_meta($frozen, $resolved);
assert_true(($resolved['selected_image_id'] ?? 0) === 6226 && ($resolved['_lisun_resolved_media']['image']['source'] ?? '') === 'wpmf_model' && (int) ($resolved_audit['_lisun_media_image_id'] ?? 0) === 6226 && empty($resolved_audit['_lisun_media_image_requested_id']), 'an available frozen attachment still becomes the selected image and is audited by its real id');
// Simulate the selected attachment being deleted after enqueue and before a retry.
unset($GLOBALS['test_media_urls'][6226], $GLOBALS['test_media_is_image'][6226], $GLOBALS['test_media_status'][6226], $GLOBALS['test_media_posts'][6226]);
$missing_without_fallback = LISUN_AI_Writer_Media_Pool::apply_to_product(array('id' => 1840, 'image_url' => 'https://example.test/original.jpg', 'video_id' => 'orig'), $frozen);
$missing_audit = LISUN_AI_Writer_Media_Pool::audit_meta($frozen, $missing_without_fallback);
assert_true($missing_without_fallback['image_url'] === '' && !empty($missing_without_fallback['suppress_product_image']) && empty($missing_without_fallback['selected_image_id']) && LISUN_AI_Writer_Media::product_image_html(array_merge($missing_without_fallback, array('title' => 'Probe', 'model' => 'ZY-3'))) === '', 'a deleted frozen attachment with fallback disabled suppresses the original product image in both body renderer and cover selection');
assert_true(($missing_audit['_lisun_media_image_source'] ?? '') === 'none' && !isset($missing_audit['_lisun_media_image_id']) && (int) ($missing_audit['_lisun_media_image_requested_id'] ?? 0) === 6226 && ($missing_audit['_lisun_media_image_fallback_reason'] ?? '') === 'attachment_unavailable', 'audit reports no image and records the missing attachment only as the requested id, not as a selected image');
$frozen_fallback = $frozen; $frozen_fallback['image']['fallback_allowed'] = true;
$missing_with_fallback = LISUN_AI_Writer_Media_Pool::apply_to_product(array('id' => 1840, 'image_url' => 'https://example.test/original.jpg', 'video_id' => 'orig'), $frozen_fallback);
$fallback_audit = LISUN_AI_Writer_Media_Pool::audit_meta($frozen_fallback, $missing_with_fallback);
assert_true(($missing_with_fallback['image_url'] ?? '') === 'https://example.test/original.jpg' && empty($missing_with_fallback['suppress_product_image']) && ($missing_with_fallback['_lisun_resolved_media']['image']['source'] ?? '') === 'product_fallback' && ($fallback_audit['_lisun_media_image_source'] ?? '') === 'product_fallback' && !isset($fallback_audit['_lisun_media_image_id']) && (int) ($fallback_audit['_lisun_media_image_requested_id'] ?? 0) === 6226, 'a deleted frozen attachment with fallback enabled keeps the original product image and audits the real product_fallback source');

// ---------- Rank Math alignment: metadata invariants and structural readability ----------
assert_same('needle-flame-test-ignition-duration', LISUN_AI_Writer_RankMath_Aligner::slug_from_keyword('Needle Flame Test Ignition Duration'), 'a Latin primary keyword becomes a concise permalink slug');
assert_same('', LISUN_AI_Writer_RankMath_Aligner::slug_from_keyword('针焰试验点火持续时间'), 'non-Latin keywords do not get a mangled ASCII-only slug');
assert_same('gdjs-015b', LISUN_AI_Writer_RankMath_Aligner::slug_from_keyword('GDJS-015B选型'), 'mixed Chinese/Latin keywords keep only the real ASCII model fragment in the public slug');
assert_same('gdjs-015b', LISUN_AI_Writer_RankMath_Aligner::slug_from_keyword('高低温试验箱', 'GDJS-015B 高低温湿热试验箱'), 'pure-Chinese keywords can take a real ASCII model fragment from the article title');
$zh_headings = '<h2 class="lisun-ai-heading">Abstract</h2><p>中文摘要。</p><h2 class="lisun-ai-heading">1. Introduction</h2><p>中文引言。</p><h3 class="lisun-ai-heading">英文 model 名称不属于结构标签</h3><p>正文。</p><h2 class="lisun-ai-heading">Conclusion</h2><p>中文结论。</p>';
$zh_body = LISUN_AI_Writer_RankMath_Aligner::enhance_body($zh_headings, 'GDJS-015B选型', 'zh');
assert_true(strpos($zh_body, '>摘要</h2>') !== false && strpos($zh_body, '>1. 引言</h2>') !== false && strpos($zh_body, '>结论</h2>') !== false && strpos($zh_body, 'Abstract') === false && strpos($zh_body, 'Introduction') === false && strpos($zh_body, 'Conclusion') === false, 'Chinese articles localize only the leaked English structural labels and preserve genuine technical model names');
assert_same($zh_headings, LISUN_AI_Writer_RankMath_Aligner::enhance_body($zh_headings, 'GDJS-015B选型', 'en'), 'English articles do not get Chinese heading localization');
$bad_ref = $zh_body . '<h2 class="lisun-ai-heading">参考文献</h2><p>LISUN. GDJS 系列产品资料. LISUN 产品页面, 2025.</p>';
$clean_ref = LISUN_AI_Writer_RankMath_Aligner::strip_unverified_references($bad_ref);
assert_true(strpos($clean_ref, '参考文献') === false && strpos($clean_ref, 'LISUN 产品页面') === false && strpos($clean_ref, '>结论</h2>') !== false, 'without verified third-party citations, a fabricated/self product-page references section is removed while the article stays intact');
$gen_quality_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-article-generator.php');
assert_true(strpos($gen_quality_src, 'MANDATORY EDITORIAL VOICE AND VALUE RULES') !== false && strpos($gen_quality_src, '你是力汕（LISUN）的应用工程师') !== false && strpos($gen_quality_src, '绝不能把 LISUN 官网、产品页面、说明书或本司新闻列为参考文献') !== false && strpos($gen_quality_src, '不得凭记忆补写或假装已验证') !== false && strpos($gen_quality_src, 'strip_unverified_references') !== false, 'generation prompt now requires first-person manufacturer voice, forbids self-citation, and blocks invented standard procedures');
$zh_image_product = array('title' => 'GDJS-015B 高低温湿热试验箱', 'model' => 'GDJS-015B', 'id' => 0, 'selected_image_id' => 6226, 'selected_image_alt' => 'environmental chamber GDJS-015', 'selected_image_caption' => 'lab temperature chamber,environmental chamber,thermal chamber,heat chamber,temperature chamber,temperature chambers,walk in environmental chamber price');
$zh_image_html = LISUN_AI_Writer_Media::product_image_html($zh_image_product, 'GDJS-015B选型', 'zh');
assert_true(strpos($zh_image_html, 'alt="GDJS-015B选型"') !== false && strpos($zh_image_html, 'GDJS-015B 设备图') !== false && strpos($zh_image_html, 'environmental chamber') === false && strpos($zh_image_html, 'lab temperature chamber') === false, 'Chinese hero images use a Chinese keyword alt and a clean Chinese model caption instead of English attachment SEO spam');
$zh_image_product['selected_supporting_images'] = array(array('attachment_id' => 6227, 'alt' => 'GDJS_AL11', 'caption' => 'GDJS_AL11'));
$zh_gallery = LISUN_AI_Writer_Media::supporting_images_html($zh_image_product, 'GDJS-015B选型', 'zh');
assert_true(strpos($zh_gallery, 'GDJS-015B选型 — GDJS-015B 设备细节图 1') !== false && strpos($zh_gallery, '<figcaption>GDJS-015B 设备细节图 1</figcaption>') !== false && strpos($zh_gallery, 'GDJS_AL11') === false, 'Chinese supporting figures use localized model detail labels rather than English filename captions');
$primary_kw = 'needle flame test ignition duration';
$seo_raw = array('meta_title' => 'Needle Flame Test Ignition Duration Explained', 'meta_description' => 'Learn what the needle flame test detects: ignition, afterflame duration and flame spread in insulation materials, and how to read each measurement channel correctly.', 'focus_keyword' => 'changed-by-model');
$orig_article_title = 'Needle Flame Test Ignition Duration Explained';
$seo_fixed = LISUN_AI_Writer_RankMath_Aligner::normalize_metadata($seo_raw, $primary_kw, $orig_article_title, '<p>Body</p>', 'en', 'ZY-3');
assert_true($seo_fixed['focus_keyword'] === $primary_kw && mb_strlen($seo_fixed['meta_title']) <= 60 && mb_stripos($seo_fixed['meta_title'], $primary_kw) !== false && mb_strlen($seo_fixed['meta_description']) <= 160 && mb_stripos($seo_fixed['meta_description'], $primary_kw) !== false, 'the primary keyword is preserved and appears verbatim in both SEO title and the <=160-character description');
assert_same('Needle Flame Test Ignition Duration: A Clear ZY-3 Guide', $seo_fixed['meta_title'], 'an accurate model-based guide title earns the syntax/sentiment points without clickbait or an invented number');
$already_good_title = 'Needle Flame Test Ignition Duration: 3 Reliable Checks';
$kept_title = LISUN_AI_Writer_RankMath_Aligner::normalize_metadata(array('meta_title' => $already_good_title, 'meta_description' => 'Needle Flame Test Ignition Duration explains reliable checks.'), $primary_kw, $orig_article_title, '<p>Body</p>', 'en', 'ZY-3');
assert_same($already_good_title, $kept_title['meta_title'], 'a concise title that already contains a real number and accurate positive wording is kept as written');
assert_true($seo_fixed['rank_math_focus_keyword'] === $primary_kw || strpos($seo_fixed['rank_math_focus_keyword'], $primary_kw . ',') === 0, 'Rank Math keyword list keeps the primary phrase first so title/description checks still target it');
$generic = LISUN_AI_Writer_RankMath_Aligner::normalize_metadata(array('meta_title' => 'A Complete Practical Test Guide', 'meta_description' => 'A short description.', 'focus_keyword' => 'x'), 'Widget Testing', '', '<p>Widget Testing text.</p>', 'en', '');
assert_true(strpos($generic['meta_title'], 'Widget Testing') === 0 && strpos($generic['meta_description'], 'Widget Testing:') === 0 && $generic['focus_keyword'] === 'Widget Testing', 'missing keyword in generated title/description is repaired by leading with the exact keyword rather than inventing facts');
$high_content = '<p>' . str_repeat('technical ', 1000) . str_repeat('Needle flame test ignition duration ', 6) . str_repeat('ZY-3 ', 17) . '</p>';
$rm_list = LISUN_AI_Writer_RankMath_Aligner::rank_math_keywords($primary_kw, $high_content, 'ZY-3');
assert_true($rm_list === $primary_kw . ', ZY-3', 'the naturally frequent product model is added as Rank Math secondary keyword to move density into the healthy band');
$stuffed = '<p>' . str_repeat('technical ', 1000) . str_repeat('Needle flame test ignition duration ', 25) . '</p>';
assert_same($primary_kw, LISUN_AI_Writer_RankMath_Aligner::rank_math_keywords($primary_kw, $stuffed, 'ZY-3'), 'already-high keyword density is never amplified with additional keywords');
$alt_fixed = LISUN_AI_Writer_RankMath_Aligner::alt_with_keyword('ZY-3 Needle Flame Test', $primary_kw);
assert_true(mb_stripos($alt_fixed, $primary_kw) !== false && strpos($alt_fixed, 'ZY-3 Needle Flame Test') !== false, 'image alt includes the primary keyword while retaining the attachment-specific description');
assert_same('Ground resistance test setup', LISUN_AI_Writer_RankMath_Aligner::alt_with_keyword('Ground resistance test setup', 'ground resistance test'), 'an existing keyword-aware alt is not duplicated');
$long_sentence = 'This carefully written technical sentence adds a precise explanation for engineers and laboratory teams.';
$long_para = '<p>' . trim(str_repeat($long_sentence . ' ', 8)) . '</p>';
$split = LISUN_AI_Writer_RankMath_Aligner::split_long_paragraphs($long_para);
preg_match_all('/<p\b[^>]*>([\s\S]*?)<\/p>/i', $split, $split_matches);
$split_ok = count($split_matches[1]) > 1;
foreach ($split_matches[1] as $part) {
    if (count(preg_split('/\s+/u', trim(wp_strip_all_tags($part)), -1, PREG_SPLIT_NO_EMPTY)) > 120) $split_ok = false;
}
assert_true($split_ok && LISUN_AI_Writer_RankMath_Aligner::plain_text($split) === LISUN_AI_Writer_RankMath_Aligner::plain_text($long_para), 'a paragraph over 120 words is split only at sentence boundaries with its wording unchanged');
$inline_long = '<p><strong>' . trim(str_repeat('alpha ', 60)) . '. ' . trim(str_repeat('beta ', 60)) . '.</strong></p>';
assert_same($inline_long, LISUN_AI_Writer_RankMath_Aligner::split_long_paragraphs($inline_long), 'long paragraphs containing inline markup are kept intact instead of splitting tags across paragraph boundaries');
$toc_input = '<h2 class="lisun-ai-heading">Abstract</h2><p>Abstract text.</p><h2 class="lisun-ai-heading">1. Introduction</h2><p>Intro text.</p><h3 class="lisun-ai-heading">Background</h3><p>Background text.</p><h2 class="lisun-ai-heading">2. Method</h2><p>Method text.</p><h2 class="lisun-ai-heading">Conclusion</h2><p>End.</p>';
$enhanced_headings = LISUN_AI_Writer_RankMath_Aligner::enhance_body($toc_input, $primary_kw, 'en');
assert_same($toc_input, $enhanced_headings, 'the body pass never injects a second TOC or rewrites headings when no paragraph is overlong');
$existing_toc = '<div class="ez-toc-container"><nav><ul><li><a href="#intro">Intro</a></li></ul></nav></div><h2>Intro</h2><p>Text.</p>';
assert_same($existing_toc, LISUN_AI_Writer_RankMath_Aligner::enhance_body($existing_toc, $primary_kw, 'en'), 'the site-owned Easy Table of Contents markup is left untouched');
$aligner_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-rankmath-aligner.php');
$seo_generator_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-seo-generator.php');
assert_true(strpos($aligner_src, 'function add_toc') === false && strpos($aligner_src, 'wp-block-rank-math-toc-block') === false && strpos($aligner_src, 'PARAGRAPH_SOFT_MAX = 105') !== false && strpos($seo_generator_src, 'normalize_metadata(') !== false && strpos($seo_generator_src, 'rank_math_focus_keyword') !== false, 'the generation path stores normalized metadata and Rank Math-specific keywords but never generates a competing TOC');
assert_true(strpos($generator_src, 'product_image_html($product, $keyword, $language)') !== false && strpos($generator_src, 'supporting_images_html($product, $keyword, $language)') === false && strpos($media_php, 'alt_with_keyword') !== false, 'the renderer inserts exactly one language-aware product image and never a multi-image gallery');
$house_html = '<p>Intro</p><img src="model.jpg"><table><tr><td>First real table</td></tr></table><p>Body</p><table><tr><td>Second table</td></tr></table><table><tr><td>Third table</td></tr></table>';
$house_clean = LISUN_AI_Writer_RankMath_Aligner::enforce_house_structure($house_html);
assert_true(strpos($house_clean, '<img') === false && substr_count($house_clean, '<table') === 1 && strpos($house_clean, 'First real table') !== false && strpos($house_clean, 'Second table') === false, 'model-written images are discarded and at most one table survives the deterministic house-structure pass');
$table_free = '<h2 class="lisun-ai-heading">摘要</h2><p>内容。</p><h2 class="lisun-ai-heading">结论</h2><p>结尾。</p>';
$table_added = LISUN_AI_Writer_RankMath_Aligner::ensure_required_table($table_free, array(array('text' => '关键事实一'), array('text' => '关键事实二')), 'zh');
assert_true(substr_count($table_added, '<table') === 1 && strpos($table_added, '核心要点') !== false && strpos($table_added, '关键事实一') !== false && strpos($table_added, '关键事实二') !== false && strpos($table_added, '<table') < strpos($table_added, '结论'), 'a table-free response gets exactly one program-built key-points table from its own validated claims before the conclusion');
$table_from_article = LISUN_AI_Writer_RankMath_Aligner::ensure_required_table('<h2 class="lisun-ai-heading">摘要</h2><p>这款EMI接收机覆盖9kHz至3GHz频段，用于电磁兼容传导发射测量。</p><h2 class="lisun-ai-heading">结论</h2><p>设备适合电磁兼容实验室开展标准化测试，并保留完整测量记录。</p>', array(), 'zh');
assert_true(substr_count($table_from_article, '<table') === 1 && strpos($table_from_article, '9kHz至3GHz') !== false && strpos($table_from_article, '标准化测试') !== false && strpos($table_from_article, '气流') === false && strpos($table_from_article, '样品布置') === false, 'with no claims the fallback table only summarizes actual validated article sentences and invents no chamber-specific advice');
$tiny_article = '<p>短句。</p>';
assert_same($tiny_article, LISUN_AI_Writer_RankMath_Aligner::ensure_required_table($tiny_article, array(), 'zh'), 'no invented fallback table is added when the article has no evidence-bearing sentences to summarize');
$one_table = '<p>Lead</p><table><tr><td>Model-written evidence table</td></tr></table><h2 class="lisun-ai-heading">Conclusion</h2>';
assert_same($one_table, LISUN_AI_Writer_RankMath_Aligner::ensure_required_table($one_table, array(array('text' => 'Fallback')), 'en'), 'an existing evidence-grounded model table is preserved and no duplicate table is appended');
assert_true(strpos($generator_src, 'FIXED HOUSE STRUCTURE (hard limits)') !== false && strpos($generator_src, 'exactly ONE body image') !== false && strpos($generator_src, 'exactly TWO in-text internal links') !== false && strpos($generator_src, '内容参考力汕官网既有技术应用文章') !== false, 'every researched article receives the one-image/one-video/one-table/two-keyword-links house structure and production-reference style rules');
assert_true(strpos($gen_quality_src, 'EXACTLY ONE table is MANDATORY') !== false && strpos($gen_quality_src, 'ensure_required_table') !== false, 'the prompt mandates one useful table and the generator deterministically fills a missing table');
assert_true(strpos($gen_quality_src, 'HARD LENGTH GATE') !== false && strpos($gen_quality_src, '【硬性篇幅门槛】') !== false && strpos($gen_quality_src, '必须至少 {$word_min}、目标 {$word_max}') !== false && strpos($gen_quality_src, 'LENGTH RETRY') !== false, 'the generator explicitly enforces the configured minimum, gives Chinese section budgets, and tells length retries exactly how much substantive content is still needed');
$prompt_builder_php = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-prompt-builder.php');
assert_true(strpos($prompt_builder_php, '<h2 class="lisun-ai-heading">摘要</h2>') !== false && strpos($prompt_builder_php, '<h2 class="lisun-ai-heading">1. 引言</h2>') !== false && strpos($prompt_builder_php, '不要把 App、Guide、Abstract、Introduction、Conclusion 等英文说明性词句混进中文正文') !== false, 'the Chinese writer prompt requires Chinese structural headings and forbids English explanatory boilerplate in Chinese output');
assert_true(strpos($post_type, '::enhance_body($content, $focus_keyword, $language)') !== false && strpos($post_type, 'post_name') === false, 'new articles keep the readable TOC-enhanced body and defer slug/permalink generation to WordPress site settings');
$job_service_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-job-service.php');
$settings_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-settings.php');
$admin_pages_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-admin-pages.php');
assert_true(strpos($admin_pages_src, 'name="default_status"') !== false && strpos($admin_pages_src, 'value="publish"') !== false, 'publish mode is available in the settings UI');
assert_true(strpos($job_service_src, "'post_status'  => \$settings->get_default_status()") !== false, 'new jobs freeze the configured publish mode at enqueue time');
assert_true(strpos($job_service_src, 'publish_generated_article((int) $result[\'post_id\'], $job, $owner)') !== false && strpos($post_type, 'function publish_generated_article($post_id, $job, $lease_owner)') !== false, 'successful validated jobs publish with their live job and lease context');
assert_true(strpos($post_type, "fresh_runtime();") !== false && strpos($post_type, "owns_lease(\$job_id, \$lease_owner)") !== false, 'direct publish rechecks worker runtime state and lease ownership under the admission lock');
assert_true(strpos($settings_src, "get('default_status', 'draft') === 'publish'") !== false && strpos($settings_src, "=== 'publish' ? 'publish' : 'draft'") !== false, 'settings getter and sanitizer preserve both explicit draft and publish modes');
$article_css_src = file_get_contents(LISUN_AI_WRITER_DIR . 'assets/css/article.css');
$prompt_builder_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-prompt-builder.php');
assert_true(strpos($article_css_src, '.lisun-ai-video iframe') !== false && strpos($article_css_src, 'float: none !important') !== false && strpos($article_css_src, 'overflow: hidden') !== false, 'embedded video clears the theme iframe float and its wrapper contains the full height');
assert_true(strpos($admin_pages_src, 'name="custom_prompt_template"') !== false && strpos($admin_pages_src, 'built_in_system_prompt($settings->get_default_language())') !== false && strpos($admin_pages_src, 'id="system_prompt_zh"') === false && strpos($settings_src, "'system_prompt_zh'") === false, 'the existing custom Prompt field shows the built-in system instruction as its grey placeholder without extra settings');
assert_true(strpos($prompt_builder_src, 'build_system_prompt($language' ) !== false && strpos($prompt_builder_src, 'get_custom_prompt_template()') !== false && strpos($prompt_builder_src, "['custom_template']") === false, 'a saved custom Prompt replaces the built-in system instruction instead of being appended to the user message');
assert_true(strpos(file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-article-generator.php'), "build_system_prompt(\$language, \$product, \$keyword, \$options)") !== false && strpos(file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-article-generator.php'), "'custom_template' =>") === false, 'article generation sends the configured system instruction only through the system message');
$article_row_template_src = file_get_contents(LISUN_AI_WRITER_DIR . 'templates/admin-page.php');
$planner_source = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-content-planner.php');
assert_true(strpos($article_row_template_src, 'foreach ($words as $word)') !== false && strpos($article_row_template_src, 'class="aiw-choose"') !== false && strpos($article_row_template_src, 'class="aiw-keyword"') !== false && strpos($planner_source, 'available_keywords_for_products') !== false, 'article rows offer all available keywords and a separate editable target');
$admin_css_src = file_get_contents(LISUN_AI_WRITER_DIR . 'assets/css/admin.css');
assert_true(strpos($article_row_template_src, '通过校验后直接发布') === false && strpos($article_row_template_src, '计划状态') !== false && strpos($article_row_template_src, 'aiw-plan-badge') !== false && strpos($article_row_template_src, '移出计划') !== false && strpos($admin_css_src, '.aiw-plan-badge.is-joined') !== false, 'product rows clearly separate joined/unjoined status from the add/remove action and the stale publish-mode wording is gone');
$inventory_admin_src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-inventory-admin.php');
assert_true(strpos($inventory_admin_src, 'import_templates()') !== false && strpos($inventory_admin_src, 'id="aiw-import-templates"') !== false && strpos($admin_js_src, 'JSON.parse(templateNode.textContent') !== false && strpos($admin_js_src, 'importTemplates[kind]') !== false && strpos($admin_js_src, '123,温湿度箱校准') === false, 'download links use server-generated all-product templates instead of tiny fake-ID samples');
$articles_template_src = file_get_contents(LISUN_AI_WRITER_DIR . 'templates/articles.php');
assert_true(strpos($admin_pages_src, "'perm' => 'editable'") === false && strpos($articles_template_src, 'current_user_can(\'edit_post\', $id)') !== false, 'article manager lists scheduled articles by every administrator while retaining per-row edit capability checks');
$zh_system = $builder->build_system_prompt('zh');
$en_system = $builder->build_system_prompt('en');
assert_true(strpos($zh_system, '代表力汕直接向客户和行业读者写工程应用文章') !== false && strpos($zh_system, '根据LISUN公开资料') !== false && strpos($zh_system, '不构成建议或承诺') !== false && strpos($en_system, 'according to LISUN public materials') !== false && strpos($en_system, 'this article does not constitute advice') !== false, 'built-in system prompts identify the writer as LISUN itself and forbid public-material third-party phrasing and disclaimers');
$gen_voice_norm = str_replace(array("\r\n", "\r"), "\n", $gen_quality_src);
assert_true(strpos($gen_quality_src, '根据LISUN公开资料') !== false && strpos($gen_quality_src, '不构成建议／不构成承诺') !== false && preg_match('/if \(\$researched_topic\) \{.*?\n        }\n        \/\/ These rules apply to every generated article.*?MANDATORY EDITORIAL VOICE/s', $gen_voice_norm) === 1 && substr_count($gen_quality_src, 'MANDATORY EDITORIAL VOICE AND VALUE RULES') === 1, 'LISUN-own first-person voice rules are appended to every article, not only researched topics');
assert_true(strpos($zh_system, '正文中至少出现2次') !== false && strpos($zh_system, 'Abstract 标题后的第一段') !== false && strpos($zh_system, 'References 前的 Conclusion 末段') !== false && strpos($en_system, 'at least twice in body paragraphs') !== false && strpos($en_system, 'very first body paragraph') !== false && strpos($en_system, 'last paragraph of Conclusion') !== false && strpos($gen_quality_src, 'The article will be rejected and must be rewritten') !== false, 'system and task prompts explicitly require the keyword twice with one occurrence in the first paragraph and one in the final substantive paragraph');
$split_pos = strpos($gen_quality_src, "split_long_paragraphs(\$parsed['html'])");
$validate_pos = strpos($gen_quality_src, 'validate_draft($parsed, $validation_context)');
assert_true($split_pos !== false && $validate_pos !== false && $split_pos < $validate_pos, 'long paragraphs are split before placement validation so the final stored paragraph boundaries are what gets checked');
assert_true(strpos($job_service_src, "'keyword_frequency_invalid'") !== false && strpos($job_service_src, "'keyword_placement_invalid'") !== false, 'keyword frequency and placement failures are explicit retryable generation errors');

echo "\n{$tests} checks, {$failed} failed\n";
exit($failed ? 1 : 0);
