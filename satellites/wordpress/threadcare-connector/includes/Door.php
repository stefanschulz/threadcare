<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

use ThreadCare\Protocol\Call;
use ThreadCare\Protocol\JobStore;
use ThreadCare\Protocol\ReplayStore;
use ThreadCare\Protocol\Signature;

defined('ABSPATH') || exit;

/** The door of ThreadCare: /?threadcare=1, and the same in the backend (docs/CONNECTOR.md). */
final class Door
{
    /** An option, not a file: an update of the plugin replaces its directory. */
    public const OPTION = 'threadcare_secret';

    private static bool $answered = false;
    private static ?Call $asked = null;
    private static bool $looked = false;

    /**
     * Called as the plugin is loaded. Another plugin may end a request of the backend before the answer is made, or while
     * WordPress searches: whoever is paired is then told where it ended, after the other one's parting words.
     */
    public static function watch(): void
    {
        if (!wp_doing_ajax() || ($_GET['action'] ?? '') !== 'threadcare') {
            return;
        }
        register_shutdown_function(static function (): void {
            if (self::$answered || self::asked() === null) {
                return;
            }
            while (ob_get_level() > 0 && ob_end_clean()) {
                continue;
            }
            echo self::stoppedBy();
        });
    }

    public static function answer(): void
    {
        if (!isset($_GET['threadcare'])) {
            return;
        }
        if (self::asked() === null) {
            // the theme's own "not found" page
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();

            return;
        }
        self::send(false);
    }

    /** /wp-admin/admin-ajax.php?action=threadcare */
    public static function answerBackend(): void
    {
        if (self::asked() === null) {
            // as WordPress answers an action nobody has
            wp_die('0', 400);
        }
        self::send(true);
    }

    /** The call, if this is a request of ThreadCare that may be answered. Looked at once: a second look would be a replay. */
    private static function asked(): ?Call
    {
        if (!self::$looked) {
            self::$looked = true;
            self::$asked = self::verify();
        }

        return self::$asked;
    }

    private static function verify(): ?Call
    {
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

        return $refused ? null : Call::fromJson($body);
    }

    private static function send(bool $backend): void
    {
        ob_start();
        $call = self::asked();
        if ($call->name === Call::PRESENCE) {
            $json = Watch::presence()->toJson();
        } elseif ($call->name === Call::INVENTORY) {
            $json = (new Collector())->collect($backend)->toJson();
        } else {
            $updater = new Updater(new JobStore(wp_upload_dir(null, false)['basedir'] . '/threadcare/jobs'), Collector::allows(), $backend);
            $json = ($call->job !== null ? $updater->update($call->job) : $updater->status((string) $call->jobId))->toJson();
        }
        self::$answered = true;
        // nothing that another plugin printed may get into the answer
        ob_end_clean();
        status_header(200);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        echo $json;
        exit;
    }

    /** The hook the request ended in, and whose functions were running on it. Names of plugins and themes only. */
    private static function stoppedBy(): string
    {
        global $wp_current_filter, $wp_filter;

        $hook = (string) end($wp_current_filter);
        if ($hook === '' || !isset($wp_filter[$hook])) {
            $when = 'while plugins were loading';
            foreach (['plugins_loaded' => 'after the plugins were loaded', 'init' => 'after init', 'admin_init' => 'after admin_init'] as $action => $text) {
                $when = did_action($action) ? $text : $when;
            }
            // where it ends while a file is read, the last file read is the one
            $last = '';
            foreach (get_included_files() as $file) {
                if (preg_match('#/(mu-plugins|plugins|themes)/([^/]+)#', str_replace('\\', '/', $file), $match) === 1) {
                    $last = "$match[1]/$match[2]";
                }
            }

            return "Stopped outside of any hook, $when; the last file read is of $last";
        }
        $priority = $wp_filter[$hook]->current_priority();
        $names = [];
        foreach ($wp_filter[$hook]->callbacks[$priority] ?? [] as $callback) {
            $names[] = self::owner($callback['function']);
        }

        return 'Stopped during "' . $hook . '" by: ' . implode(', ', array_unique(array_filter($names)));
    }

    /**
     * The folder of the plugin or theme a function comes from.
     *
     * @param mixed $function
     */
    private static function owner($function): string
    {
        try {
            if (is_array($function)) {
                $reflection = new \ReflectionMethod($function[0], $function[1]);
            } elseif (is_string($function) && strpos($function, '::') !== false) {
                $reflection = new \ReflectionMethod(...explode('::', $function));
            } elseif (is_object($function) && !$function instanceof \Closure) {
                $reflection = new \ReflectionMethod($function, '__invoke');
            } else {
                $reflection = new \ReflectionFunction($function);
            }
        } catch (\ReflectionException $e) {
            return 'unknown';
        }
        $file = str_replace('\\', '/', (string) $reflection->getFileName());

        return preg_match('#/(mu-plugins|plugins|themes)/([^/]+)#', $file, $match) === 1 ? "$match[1]/$match[2]" : 'WordPress itself';
    }
}
