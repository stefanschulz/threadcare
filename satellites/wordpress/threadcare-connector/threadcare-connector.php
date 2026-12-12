<?php
/**
 * Plugin Name: ThreadCare Connector
 * Description: Lets ThreadCare read which updates are pending on this site. It changes nothing.
 * Version: 0.1.0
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
require_once __DIR__ . '/includes/Settings.php';

// before the redirects of WordPress, which run on the same hook
add_action('template_redirect', [ThreadCare\WordPress\Door::class, 'answer'], 0);
add_action('admin_menu', [ThreadCare\WordPress\Settings::class, 'register']);
