<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

use ThreadCare\Protocol\Presence;

defined('ABSPATH') || exit;

/**
 * Who is at work on the site: editors and administrators. WordPress keeps no time of last activity, so the connector notes
 * one value per such user, at most once a minute, and only while pairing is on. An open tab is not work: of the requests a
 * page sends by itself, only the heartbeat of a focused window counts, and the lock of a post that is being edited.
 */
final class Watch
{
    private const META = 'threadcare_seen';
    private const WITHIN = 900;
    private const EVERY = 60;
    /** WordPress refreshes the lock of an open post within this many seconds */
    private const LOCK = 150;

    /** On "admin_init" and "template_redirect": a page is loaded. It must never break one. */
    public static function note(): void
    {
        try {
            // the heartbeat says whether its window has the focus; other requests in the background are not told from work
            if (wp_doing_cron() || (wp_doing_ajax() && (($_POST['action'] ?? '') !== 'heartbeat' || ($_POST['has_focus'] ?? '') !== 'true'))) {
                return;
            }
            $user = wp_get_current_user();
            if (!self::counts($user) || !get_option(Door::OPTION)) {
                return;
            }
            $now = time();
            if ($now - (int) get_user_meta($user->ID, self::META, true) >= self::EVERY) {
                update_user_meta($user->ID, self::META, $now);
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /** Who has logged out is not at work. */
    public static function left($user = 0): void
    {
        if ($user) {
            delete_user_meta((int) $user, self::META);
        }
    }

    public static function presence(): Presence
    {
        global $wpdb;

        $now = time();
        $seen = [];
        $noted = $wpdb->get_results($wpdb->prepare("SELECT user_id, meta_value FROM $wpdb->usermeta WHERE meta_key = %s", self::META));
        foreach ($noted as $row) {
            if ($now - (int) $row->meta_value > DAY_IN_SECONDS) {
                delete_user_meta((int) $row->user_id, self::META);
            } elseif ($now - (int) $row->meta_value <= self::WITHIN) {
                $seen[(int) $row->user_id] = (int) $row->meta_value;
            }
        }
        // "time:user", and the times have the same number of digits
        $locks = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = '_edit_lock' AND meta_value >= %s",
            (string) ($now - self::LOCK)
        ));
        foreach ($locks as $lock) {
            $parts = explode(':', (string) $lock);
            if (count($parts) === 2) {
                $seen[(int) $parts[1]] = max((int) $parts[0], $seen[(int) $parts[1]] ?? 0);
            }
        }
        $seen = array_filter($seen, static function (int $user): bool {
            $data = get_userdata($user);

            return $data !== false && self::counts($data);
        }, ARRAY_FILTER_USE_KEY);

        return new Presence(count($seen), $seen === [] ? null : max($seen), self::WITHIN);
    }

    private static function counts(\WP_User $user): bool
    {
        return $user->exists() && ($user->has_cap('edit_posts') || $user->has_cap('manage_options'));
    }
}
