<?php
/**
 * Plugin Name: ThreadCare Connector
 * Description: Lets ThreadCare read which updates are pending on this site. It installs them only if you allow it.
 * Version: 0.7.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Stefan Schulz
 * License: GPL-3.0-or-later
 * Update URI: https://www.the-loom.de/extensions/threadcare/wordpress/
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/shared/load.php';
require_once __DIR__ . '/includes/Door.php';
require_once __DIR__ . '/includes/Collector.php';
require_once __DIR__ . '/includes/Updater.php';
require_once __DIR__ . '/includes/Releases.php';
require_once __DIR__ . '/includes/Settings.php';
require_once __DIR__ . '/includes/Watch.php';

ThreadCare\WordPress\Door::watch();

// who is at work: a page of the backend or the front, and the end of it
add_action('admin_init', [ThreadCare\WordPress\Watch::class, 'note']);
add_action('template_redirect', [ThreadCare\WordPress\Watch::class, 'note']);
add_action('wp_logout', [ThreadCare\WordPress\Watch::class, 'left']);

// before the redirects of WordPress, which run on the same hook
add_action('template_redirect', [ThreadCare\WordPress\Door::class, 'answer'], 0);
// the same as part of the backend: there is_admin() is true from the start, and updaters that load only there are seen
add_action('wp_ajax_threadcare', [ThreadCare\WordPress\Door::class, 'answerBackend']);
add_action('wp_ajax_nopriv_threadcare', [ThreadCare\WordPress\Door::class, 'answerBackend']);
// new versions of the connector come from the address of "Update URI" above, which WordPress 5.8 on asks through this filter
add_filter('update_plugins_www.the-loom.de', static function ($update, $data, $file) {
    if ($file !== plugin_basename(__FILE__)) {
        return $update;
    }

    return ThreadCare\WordPress\Releases::info() ?? $update;
}, 10, 3);
// "View details", and only a download that matches the published checksum is installed
add_filter('plugins_api', [ThreadCare\WordPress\Releases::class, 'details'], 10, 3);
add_filter('upgrader_pre_download', [ThreadCare\WordPress\Releases::class, 'download'], 10, 4);
add_action('admin_menu', [ThreadCare\WordPress\Settings::class, 'register']);
register_activation_hook(__FILE__, [ThreadCare\WordPress\Settings::class, 'activated']);
add_filter('plugin_action_links_' . plugin_basename(__FILE__), [ThreadCare\WordPress\Settings::class, 'links']);
add_action('admin_notices', [ThreadCare\WordPress\Settings::class, 'welcome']);
