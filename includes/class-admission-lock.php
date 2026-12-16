<?php
/**
 * Cross-request MySQL named lock for atomic quota check + job insertion.
 *
 * GET_LOCK is connection-scoped and released explicitly in finally/failure.
 * The lock key is namespaced per database/table prefix so separate sites do
 * not serialize each other.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Admission_Lock {

    private static $held = false;

    private static function name() {
        global $wpdb;
        $db = defined('DB_NAME') ? DB_NAME : 'db';
        return 'lisw_admit_' . substr(md5($db . '|' . $wpdb->prefix), 0, 24);
    }

    /**
     * @param int $timeout Seconds to wait for another admission transaction.
     */
    public static function acquire($timeout = 10) {
        global $wpdb;
        if (self::$held) {
            return true;
        }
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::name(), max(0, (int) $timeout)));
        self::$held = ((string) $got === '1');
        return self::$held;
    }

    public static function release() {
        global $wpdb;
        if (!self::$held) {
            return;
        }
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::name()));
        self::$held = false;
    }

    public static function is_held() {
        return self::$held;
    }
}
