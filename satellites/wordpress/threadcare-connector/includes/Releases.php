<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

defined('ABSPATH') || exit;

/** New versions of the connector itself, as its update address describes them. */
final class Releases
{
    private const SLUG = 'threadcare-connector';
    private const INFO = 'https://www.the-loom.de/extensions/threadcare/wordpress/update.json';

    /** @return array<string, mixed>|null */
    public static function info(): ?array
    {
        $response = wp_remote_get(self::INFO);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $info = json_decode(wp_remote_retrieve_body($response), true);

        return is_array($info) ? $info : null;
    }

    /**
     * The window behind "View details".
     *
     * @param mixed $result
     * @param mixed $action
     * @param mixed $args
     * @return mixed
     */
    public static function details($result, $action, $args)
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        $info = self::info();
        if ($info === null) {
            return $result;
        }

        return (object) [
            'name' => $info['name'] ?? 'ThreadCare Connector',
            'slug' => self::SLUG,
            'version' => $info['version'] ?? '',
            'requires' => $info['requires'] ?? '',
            'requires_php' => $info['requires_php'] ?? '',
            'tested' => $info['tested'] ?? '',
            'download_link' => $info['package'] ?? '',
            'sections' => ['changelog' => $info['changelog'] ?? ''],
        ];
    }

    /**
     * Downloads an update of the connector and hands it to the upgrader only if it matches the published checksum.
     * A first installation by hand does not pass here.
     *
     * @param mixed $reply
     * @param mixed $package
     * @param mixed $upgrader
     * @param mixed $hookExtra
     * @return mixed false to leave the download to WordPress, else the file or a WP_Error
     */
    public static function download($reply, $package, $upgrader, $hookExtra = [])
    {
        if ($reply !== false || ($hookExtra['plugin'] ?? '') !== plugin_basename(dirname(__DIR__) . '/' . self::SLUG . '.php')) {
            return $reply;
        }
        $info = self::info();
        if ($info === null || ($info['package'] ?? null) !== $package || !is_string($info['sha256'] ?? null)) {
            return new \WP_Error('threadcare_checksum', 'The checksum of this update is not available. Check for updates again.');
        }
        $file = download_url($package, 300);
        if (is_wp_error($file)) {
            return $file;
        }
        if (!hash_equals(strtolower($info['sha256']), (string) hash_file('sha256', $file))) {
            wp_delete_file($file);

            return new \WP_Error('threadcare_checksum', 'The downloaded file does not match its checksum.');
        }

        // WordPress unpacks the file and deletes it afterwards
        return $file;
    }
}
