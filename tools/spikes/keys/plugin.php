<?php
/**
 * Plugin Name: ThreadCare key spike NAME
 * Version: 1.0.0
 * Description: THROW-AWAY (spike 4). A paid plugin with its own updater and a stored key.
 */

defined('ABSPATH') || exit;

// ADMINONLY: the updater of "tcadmin" is there only in the backend, as with many paid plugins
if (!ADMINONLY || is_admin()) {
    add_filter('pre_set_site_transient_update_plugins', static function ($transient) {
        if (!is_object($transient)) {
            return $transient;
        }
        $file = 'NAME/NAME.php';
        $installed = get_file_data(__FILE__, ['v' => 'Version'])['v'];
        if (version_compare($installed, '1.1.0', '<')) {
            $transient->response[$file] = (object) [
                'slug' => 'NAME', 'plugin' => $file, 'new_version' => '1.1.0',
                'package' => home_url('/spike4/server.php') . '?what=zip&element=NAME&key=' . rawurlencode((string) get_option('NAME_key', '')),
            ];
        }

        return $transient;
    });
}
