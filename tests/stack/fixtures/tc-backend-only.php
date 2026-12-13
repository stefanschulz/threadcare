<?php
/**
 * Plugin Name: ThreadCare test: updater in the backend only
 * Version: 1.0.0
 * Description: For the test sites. Offers an update of itself only where is_admin() is true, as many paid plugins do.
 */

defined('ABSPATH') || exit;

if (is_admin()) {
    add_filter('pre_set_site_transient_update_plugins', static function ($transient) {
        if (is_object($transient)) {
            $file = plugin_basename(__FILE__);
            $transient->response[$file] = (object) ['slug' => 'tc-backend-only', 'plugin' => $file, 'new_version' => '1.1.0', 'package' => ''];
        }

        return $transient;
    });
}
