<?php
/**
 * Capability boundary for the plugin.
 *
 * Nonces protect against CSRF only. They are deliberately not used as an
 * authorization boundary.
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Capabilities {

    const MANAGE   = 'manage_lisun_ai_writer';
    const GENERATE = 'generate_lisun_ai_articles';

    /**
     * Grant the plugin capabilities to administrators.
     *
     * Runs on activation and after a database upgrade because WordPress does
     * not fire the activation hook when an already active plugin is updated.
     */
    public static function install() {
        $role = get_role('administrator');
        if (!$role) {
            return;
        }
        $role->add_cap(self::MANAGE);
        $role->add_cap(self::GENERATE);
    }

    /**
     * Remove the plugin capabilities from every role on uninstall.
     */
    public static function uninstall() {
        foreach (wp_roles()->roles as $role_name => $unused) {
            $role = get_role($role_name);
            if ($role) {
                $role->remove_cap(self::MANAGE);
                $role->remove_cap(self::GENERATE);
            }
        }
    }

    public static function can_manage() {
        return current_user_can(self::MANAGE) || current_user_can('manage_options');
    }

    public static function can_generate() {
        return current_user_can(self::GENERATE) || self::can_manage();
    }
}
