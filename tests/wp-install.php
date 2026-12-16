<?php
/**
 * Install a disposable WordPress database for tests/wp-smoke.php.
 * Never point this at production.
 *
 * Env: AIW_WP_ROOT, AIW_TEST_DB_NAME, AIW_TEST_DB_USER,
 *      AIW_TEST_DB_PASS, AIW_TEST_DB_HOST
 */

$root = getenv('AIW_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) {
    fwrite(STDERR, "Set AIW_WP_ROOT.\n");
    exit(2);
}
if (!getenv('AIW_TEST_DB_NAME')) {
    fwrite(STDERR, "Set AIW_TEST_DB_NAME to a disposable database.\n");
    exit(2);
}
define('WP_INSTALLING', true);
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

if (is_blog_installed()) {
    echo "WordPress already installed.\n";
    exit(0);
}
$result = wp_install('AIW Dev Test', 'admin', 'admin@example.test', true, '', 'AiWTestPass!234_');
echo "WordPress installed, user id: " . (int) ($result['user_id'] ?? 0) . "\n";
