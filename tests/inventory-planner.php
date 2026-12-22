<?php
require __DIR__ . '/bootstrap.php';
require LISUN_AI_WRITER_DIR . 'includes/class-content-planner.php';
$checks = $failed = 0;
function inv_t($ok, $name) { global $checks, $failed; $checks++; if (!$ok) $failed++; echo ($ok ? 'ok ' : 'FAIL ') . $checks . ' - ' . $name . "\n"; }
$slots = LISUN_AI_Writer_Inventory_Planner::normalize_slots('17:00, 09:00，13:00');
inv_t($slots === array('09:00', '13:00', '17:00'), 'slots normalize, deduplicate and sort');
inv_t(LISUN_AI_Writer_Inventory_Planner::normalize_slots('25:00, 9:00') === array(), 'invalid clock values are rejected');
$parsed = LISUN_AI_Writer_Inventory_Planner::parse_csv("产品,关键词\nGDJS-015B,温湿度箱校准\n750,温度 湿度   试验\n,空产品\n750,\n");
inv_t(count($parsed['rows']) === 2 && $parsed['rows'][1]['keyword'] === '温度 湿度 试验', 'CSV header skipped, whitespace collapsed and blank rows rejected');
inv_t(count($parsed['errors']) === 2, 'invalid CSV lines are reported separately');
$tab = LISUN_AI_Writer_Inventory_Planner::parse_csv("750\t温湿度箱露点\n");
inv_t(count($tab['rows']) === 1 && $tab['rows'][0]['product'] === '750', 'tab-separated spreadsheet paste is accepted');
inv_t(LISUN_AI_Writer_Inventory_Planner::keyword_hash('EMC Tester') !== LISUN_AI_Writer_Inventory_Planner::keyword_hash('emc   tester'), 'hash distinguishes different keyword text');
inv_t(LISUN_AI_Writer_Inventory_Planner::keyword_hash('EMC Tester') === LISUN_AI_Writer_Inventory_Planner::keyword_hash('emc tester'), 'keyword deduplication is case-insensitive');
inv_t(LISUN_AI_Writer_Inventory_Planner::normalize_model('gdjs-015b') === LISUN_AI_Writer_Inventory_Planner::normalize_model('GDJS 015B'), 'model variants normalize to one cooldown key');
inv_t(LISUN_AI_Writer_Inventory_Planner::normalize_model('', 88) === 'PRODUCT88', 'missing model falls back to product id');
$model_list = LISUN_AI_Writer_Inventory_Planner::parse_model_list("型号\nLMS-9000C\n LMS-8000A \n\nGDJS-015B,备注\n");
inv_t(count($model_list) === 3 && $model_list[1]['model'] === 'LMS-8000A' && $model_list[2]['model'] === 'GDJS-015B', 'model list accepts pasted column, CSV first column and optional header');
$tab_models = LISUN_AI_Writer_Inventory_Planner::parse_model_list("型号\t说明\nLPCE-2(LMS-9000)\tLED\n");
inv_t(count($tab_models) === 1 && $tab_models[0]['model'] === 'LPCE-2(LMS-9000)', 'tab-separated spreadsheet model column is accepted');
$src = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-content-planner.php');
inv_t(strpos($src, "status='reserved'") !== false && strpos($src, 'random_int(0, count($eligible) - 1)') !== false, 'random draw without replacement reserves inventory');
inv_t(strpos($src, 'get_next_run_timestamp') === false && strpos(file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-cron.php'), 'run_due()') !== false, 'cutover cron uses content plan rather than legacy group cycles');
$topic = file_get_contents(LISUN_AI_WRITER_DIR . 'includes/class-topic-research.php');
inv_t(strpos($topic, "source = 'group'") === false && strpos($topic, "g->keywords") === false, 'retired group keywords are never read by topic research');
echo "$checks checks, $failed failed\n";
exit($failed ? 1 : 0);
