<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

use ThreadCare\Protocol\ReplayStore;
use ThreadCare\Protocol\Signature;

defined('ABSPATH') || exit;

/** The door of ThreadCare: /?threadcare=1 (docs/CONNECTOR.md). */
final class Door
{
    /** An option, not a file: an update of the plugin replaces its directory. */
    public const OPTION = 'threadcare_secret';

    public static function answer(): void
    {
        if (!isset($_GET['threadcare'])) {
            return;
        }

        $secret = get_option(self::OPTION);
        $body = (string) file_get_contents('php://input', false, null, 0, 4096);
        $refused = !is_string($secret) || $secret === '' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || Signature::verify(
            new ReplayStore(wp_upload_dir(null, false)['basedir'] . '/threadcare/nonces'),
            $secret,
            'POST',
            // as it was sent: WordPress adds slashes to what is in $_SERVER
            (string) wp_unslash($_SERVER['REQUEST_URI'] ?? ''),
            $body,
            (string) ($_SERVER['HTTP_X_THREADCARE_TIME'] ?? ''),
            (string) ($_SERVER['HTTP_X_THREADCARE_NONCE'] ?? ''),
            (string) ($_SERVER['HTTP_X_THREADCARE_SIGNATURE'] ?? ''),
            time()
        ) !== null;
        $call = json_decode($body, true);

        if ($refused || !is_array($call) || ($call['call'] ?? null) !== 'inventory') {
            // the theme's own "not found" page
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();

            return;
        }

        ob_start();
        $json = (new Collector())->collect()->toJson();
        // nothing that another plugin printed may get into the answer
        ob_end_clean();
        status_header(200);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        echo $json;
        exit;
    }
}
