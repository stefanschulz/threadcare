<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Pairing;

defined('ABSPATH') || exit;

/** Settings > ThreadCare: pairing on and off. */
final class Settings
{
    public static function register(): void
    {
        add_options_page('ThreadCare', 'ThreadCare', 'manage_options', 'threadcare', [self::class, 'page']);
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (isset($_POST['threadcare_pairing'])) {
            check_admin_referer('threadcare_pairing');
            if ($_POST['threadcare_pairing'] === 'on') {
                add_option(Door::OPTION, Pairing::secret(), '', 'no');
            } else {
                delete_option(Door::OPTION);
            }
        }
        if (isset($_POST['threadcare_allows'])) {
            check_admin_referer('threadcare_allows');
            $choice = (string) wp_unslash($_POST['threadcare_allows']);
            update_option('threadcare_allows', in_array($choice, Allows::ALL, true) ? $choice : Allows::REPORT, false);
        }
        $secret = get_option(Door::OPTION);
        $paired = is_string($secret) && $secret !== '';

        echo '<div class="wrap"><h1>ThreadCare</h1>';
        if ($paired) {
            $string = Pairing::encode(home_url('/?threadcare=1'), $secret);
            echo '<p>Paste this pairing string into ThreadCare. Keep it secret.</p>'
                . '<textarea class="large-text code" rows="4" readonly onclick="this.select()">' . esc_textarea($string) . '</textarea>'
                . '<p>Fingerprint: <code>' . esc_html(Pairing::fingerprint($secret)) . '</code></p>';
        } else {
            echo '<p>Pairing is off: the connector answers nobody.</p>';
        }
        echo '<form method="post">';
        wp_nonce_field('threadcare_pairing');
        echo '<input type="hidden" name="threadcare_pairing" value="' . ($paired ? 'off' : 'on') . '">';
        submit_button($paired ? 'Switch pairing off' : 'Switch pairing on', $paired ? 'delete' : 'primary');
        echo '</form>';
        echo '<form method="post"><h2>ThreadCare may</h2>';
        wp_nonce_field('threadcare_allows');
        foreach ([
            Allows::REPORT => 'Report only',
            Allows::SMALL => 'Install small updates (patch and minor, and translations)',
            Allows::EVERYTHING => 'Install every update',
        ] as $value => $label) {
            echo '<p><label><input type="radio" name="threadcare_allows" value="' . esc_attr($value) . '"'
                . checked(Collector::allows(), $value, false) . '> ' . esc_html($label) . '</label></p>';
        }
        submit_button('Save');
        echo '</form></div>';
    }
}
