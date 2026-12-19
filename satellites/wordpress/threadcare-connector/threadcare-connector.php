<?php
/**
 * Plugin Name: ThreadCare Connector
 * Description: Lets ThreadCare read which updates are pending on this site. It installs them only if you allow it.
 * Version: 0.3.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Stefan Schulz
 * License: GPL-3.0-or-later
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/shared/load.php';
require_once __DIR__ . '/includes/Door.php';
require_once __DIR__ . '/includes/Collector.php';
require_once __DIR__ . '/includes/Updater.php';
require_once __DIR__ . '/includes/Settings.php';

ThreadCare\WordPress\Door::watch();

// before the redirects of WordPress, which run on the same hook
add_action('template_redirect', [ThreadCare\WordPress\Door::class, 'answer'], 0);
// the same as part of the backend: there is_admin() is true from the start, and updaters that load only there are seen
add_action('wp_ajax_threadcare', [ThreadCare\WordPress\Door::class, 'answerBackend']);
add_action('wp_ajax_nopriv_threadcare', [ThreadCare\WordPress\Door::class, 'answerBackend']);
add_action('admin_menu', [ThreadCare\WordPress\Settings::class, 'register']);
register_activation_hook(__FILE__, [ThreadCare\WordPress\Settings::class, 'activated']);
add_filter('plugin_action_links_' . plugin_basename(__FILE__), [ThreadCare\WordPress\Settings::class, 'links']);
add_action('admin_notices', [ThreadCare\WordPress\Settings::class, 'welcome']);
