<?php
/**
 * Plugin Name: ThreadCare spike
 * Description: THROW-AWAY spike code (docs/PHASE0.md, spike 3). Never install it on a real site: its key is fixed.
 */

defined('ABSPATH') || exit;

add_action('wp_loaded', static function (): void {
    $task = $_GET['tcspike'] ?? '';
    if ($task === '' || ($_GET['key'] ?? '') !== 'spike') {
        return;
    }

    $start = microtime(true);
    register_shutdown_function(static function (): void {
        $e = error_get_last();
        if ($e && ($e['type'] & (E_ERROR | E_COMPILE_ERROR))) {
            echo "\n" . json_encode(['fatal' => $e['message']]);
        }
    });

    require_once ABSPATH . 'wp-admin/includes/admin.php';
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

    $skin = new Automatic_Upgrader_Skin();
    $item = (string) ($_GET['item'] ?? '');
    ob_start();

    switch ($task) {
        case 'inventory':
            wp_version_check([], true);
            wp_update_plugins();
            wp_update_themes();
            $plugins = get_site_transient('update_plugins');
            $themes = get_site_transient('update_themes');
            $out = [
                'wp' => wp_get_wp_version(),
                'php' => PHP_VERSION,
                'fs' => get_filesystem_method(),
                'core' => array_values(array_unique(array_map(static fn ($u) => "$u->response:$u->current", get_site_transient('update_core')->updates ?? []))),
                'plugins' => array_map(static fn ($u) => $u->new_version, $plugins->response ?? []),
                'themes' => array_map(static fn ($u) => $u['new_version'], $themes->response ?? []),
                'translations' => array_map(static fn ($u) => "$u->type:$u->slug:$u->language", wp_get_translation_updates()),
                'active' => get_option('active_plugins'),
                'theme' => get_stylesheet(),
                'installed' => [
                    'plugins' => array_map(static fn ($p) => $p['Version'], get_plugins()),
                    'themes' => array_map(static fn ($t) => $t->get('Version'), wp_get_themes()),
                ],
            ];
            break;
        case 'plugin':
        case 'plugin-bulk':
            wp_update_plugins();
            $upgrader = new Plugin_Upgrader($skin);
            $result = $task === 'plugin' ? $upgrader->upgrade($item) : $upgrader->bulk_upgrade([$item]);
            $out = ['result' => $result === true || is_array($result), 'activeAfter' => is_plugin_active($item)];
            break;
        case 'theme':
            wp_update_themes();
            $out = ['result' => (new Theme_Upgrader($skin))->upgrade($item), 'themeAfter' => get_stylesheet()];
            break;
        case 'translations':
            $result = (new Language_Pack_Upgrader($skin))->bulk_upgrade();
            $out = ['count' => is_array($result) ? count($result) : $result];
            break;
        case 'core':
            wp_version_check([], true);
            $offer = find_core_update($item, get_locale()) ?: find_core_update($item, 'en_US');
            $result = $offer ? (new Core_Upgrader($skin))->upgrade($offer) : new WP_Error('no_offer', "no offer for $item");
            $out = ['result' => is_wp_error($result) ? $result->get_error_message() : $result];
            break;
        case 'coredb':
            global $wp_db_version;
            $before = (int) get_option('db_version');
            wp_upgrade();
            $out = ['wp' => wp_get_wp_version(), 'dbBefore' => $before, 'dbAfter' => (int) get_option('db_version'), 'dbCode' => $wp_db_version];
            break;
        default:
            $out = ['error' => 'unknown task'];
    }

    $noise = ob_get_clean();
    $errors = $skin->get_upgrade_messages();
    header('Content-Type: application/json');
    echo wp_json_encode($out + [
        'messages' => in_array($task, ['inventory', 'coredb'], true) ? [] : array_slice($errors, -4),
        'noise' => strlen((string) $noise),
        'ms' => (int) ((microtime(true) - $start) * 1000),
        'peakMB' => round(memory_get_peak_usage(true) / 1048576, 1),
    ]);
    exit;
});
