<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Pairing;

defined('ABSPATH') || exit;

/** Settings > ThreadCare: pairing on and off. */
final class Settings
{
    /** Set by the activation, until the notice has been shown once. */
    private const WELCOME = 'threadcare_welcome';

    public static function activated(): void
    {
        add_option(self::WELCOME, '1', '', 'no');
    }

    /** @param array<int|string, string> $links of this plugin in the list of plugins */
    public static function links(array $links): array
    {
        return current_user_can('manage_options') ? array_merge(['settings' => self::link('Settings')], $links) : $links;
    }

    /** Once after the activation: what is left to do, with the way there. */
    public static function welcome(): void
    {
        if (!current_user_can('manage_options') || get_option(self::WELCOME) === false) {
            return;
        }
        delete_option(self::WELCOME);
        $secret = get_option(Door::OPTION);
        if (is_string($secret) && $secret !== '') {
            return;
        }
        echo '<div class="notice notice-info is-dismissible"><p>To finish: switch pairing on and copy the pairing string into ThreadCare. '
            . self::link('Set up ThreadCare') . '</p></div>';
    }

    private static function link(string $text): string
    {
        return '<a href="' . esc_url(admin_url('options-general.php?page=threadcare')) . '">' . esc_html($text) . '</a>';
    }

    /** The pairing string as code, with a button that copies it. */
    private static function copyable(string $text): string
    {
        return '<div style="display:flex;align-items:flex-start;gap:8px;max-width:50em;padding:10px 10px 10px 12px;background:rgba(127,127,127,.08);border:1px solid rgba(127,127,127,.4);border-radius:4px">'
            . '<code id="threadcare-pairing" style="flex:1;min-width:0;padding:0;background:none;color:inherit;word-break:break-all;user-select:all">' . esc_html($text) . '</code>'
            . '<button type="button" id="threadcare-copy" class="button-link" title="Copy" aria-label="Copy the pairing string" style="display:inline-flex;text-decoration:none">'
            . '<span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button></div>'
            . '<p id="threadcare-copied" role="status" class="screen-reader-text"></p>'
            // the clipboard API is there over https only; the older way does elsewhere
            . '<script>(function(){var b=document.getElementById("threadcare-copy"),s=document.getElementById("threadcare-pairing"),'
            . 'i=b.firstChild,done=function(){i.className="dashicons dashicons-yes";document.getElementById("threadcare-copied").textContent="Copied";'
            . 'setTimeout(function(){i.className="dashicons dashicons-admin-page";},2000);},'
            . 'old=function(){var r=document.createRange();r.selectNodeContents(s);var g=window.getSelection();g.removeAllRanges();g.addRange(r);'
            . 'if(document.execCommand("copy")){done();}};'
            . 'b.addEventListener("click",function(){if(navigator.clipboard){navigator.clipboard.writeText(s.textContent).then(done,old);}else{old();}});}());</script>';
    }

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
                . self::copyable($string)
                . '<p>Fingerprint: <code>' . esc_html(Pairing::fingerprint($secret)) . '</code></p>';
        } else {
            echo '<p>Pairing is off: the connector answers nobody.</p>';
        }
        echo '<form method="post">';
        wp_nonce_field('threadcare_pairing');
        echo '<input type="hidden" name="threadcare_pairing" value="' . ($paired ? 'off' : 'on') . '">';
        submit_button($paired ? 'Switch pairing off' : 'Switch pairing on', $paired ? 'delete' : 'primary');
        echo '</form>';
        echo '<p>While pairing is on, the time an editor or administrator was last seen is noted for one day, so that ThreadCare '
            . 'can say whether somebody is at work. It is told how many, never who.</p>';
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
