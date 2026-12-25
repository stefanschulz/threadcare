<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;

defined('ABSPATH') || exit;

/** Reads what is installed and what WordPress's own update check offers (docs/PHASE0.md, spike 3). */
final class Collector
{
    private const VERSION = '0.6.0';
    /** Seconds after which the backend's own search for plugins and themes is made again. */
    private const FRESH = 3600;
    private const SEARCHED = 'threadcare_searched';

    public function collect(bool $backend): Inventory
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';

        $problems = [];
        $watch = static function ($response, $context, $class, $args, $url) use (&$problems): void {
            if (strpos((string) $url, 'api.wordpress.org') === false) {
                return;
            }
            if (is_wp_error($response)) {
                $problems[] = $response->get_error_message();
            } elseif ((int) wp_remote_retrieve_response_code($response) !== 200) {
                $problems[] = 'api.wordpress.org answered ' . wp_remote_retrieve_response_code($response);
            }
        };
        add_action('http_api_debug', $watch, 10, 5);
        // not forced: WordPress asks again only when its last answer is old
        wp_version_check();
        if ($backend) {
            $this->expireForeignSearches();
        }
        wp_update_plugins();
        wp_update_themes();
        if ($backend) {
            update_option(self::SEARCHED, $this->searched(), false);
        }
        remove_action('http_api_debug', $watch, 10);

        $components = array_merge($this->core(), $this->plugins(), $this->themes(), $this->translations());

        $checked = [];
        foreach (['update_core', 'update_plugins', 'update_themes'] as $name) {
            $checked[] = (int) (get_site_transient($name)->last_checked ?? 0);
        }

        return new Inventory(
            self::VERSION,
            'wordpress',
            $this->version(),
            PHP_VERSION,
            $this->bytes((string) ini_get('memory_limit')),
            (int) ini_get('max_execution_time'),
            $components,
            min($checked) > 0 ? min($checked) : null,
            array_values(array_unique($problems)),
            // the path only: ThreadCare puts it on the host it is paired with
            (string) wp_parse_url(admin_url('admin-ajax.php'), PHP_URL_PATH) . '?action=threadcare',
            self::allows(),
            $this->automatic()
        );
    }

    /** What the administrator set on Settings > ThreadCare. */
    public static function allows(): string
    {
        $allows = get_option('threadcare_allows');

        return in_array($allows, Allows::ALL, true) ? $allows : Allows::REPORT;
    }

    /** Before an update: the next search in the backend is made anew, as a changed download key is only taken up then. */
    public static function forgetSearch(): void
    {
        delete_option(self::SEARCHED);
    }

    private function automatic(): bool
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        return !(new \WP_Automatic_Updater())->is_disabled();
    }

    /**
     * A search made elsewhere, by the front of the site or by its cron, has no offers of updaters that load only in the
     * backend. Unless the last search was one of these, and not long ago, WordPress is made to think its answer is old.
     * The offers stay until the new search has succeeded.
     */
    private function expireForeignSearches(): void
    {
        $mine = get_option(self::SEARCHED);
        foreach ($this->searched() as $name => $at) {
            $known = is_array($mine) ? (int) ($mine[$name] ?? 0) : 0;
            $offers = get_site_transient($name);
            if (is_object($offers) && ($at !== $known || time() - $at >= self::FRESH)) {
                $offers->last_checked = 0;
                set_site_transient($name, $offers);
            }
        }
    }

    /** @return array<string, int> when plugins and themes were last searched for */
    private function searched(): array
    {
        $searched = [];
        foreach (['update_plugins', 'update_themes'] as $name) {
            $searched[$name] = (int) (get_site_transient($name)->last_checked ?? 0);
        }

        return $searched;
    }

    private function version(): string
    {
        require ABSPATH . WPINC . '/version.php';

        return $wp_version;
    }

    /**
     * The core can have two offers: the newest of its own branch (6.9.x), and the newest of all.
     *
     * @return list<Component>
     */
    private function core(): array
    {
        $installed = $this->version();
        $branch = implode('.', array_slice(explode('.', $installed), 0, 2));
        $same = null;
        $newest = null;
        // the minor offers are only here, get_core_updates() leaves them out
        foreach (get_site_transient('update_core')->updates ?? [] as $offer) {
            $version = (string) ($offer->current ?? '');
            if (version_compare($version, $installed, '<=')) {
                continue;
            }
            if (($version === $branch || strpos($version, "$branch.") === 0) && ($same === null || version_compare($version, $same, '>'))) {
                $same = $version;
            }
            if ($newest === null || version_compare($version, $newest, '>')) {
                $newest = $version;
            }
        }

        $components = [new Component('core', 'wordpress', 'WordPress', $installed, $same, true)];
        if ($newest !== null && $newest !== $same) {
            $components[] = new Component('core', 'wordpress-major', 'WordPress (new release)', $installed, $newest, true);
        }

        return $components;
    }

    /** @return list<Component> */
    private function plugins(): array
    {
        $offers = get_site_transient('update_plugins')->response ?? [];
        $components = [];
        foreach (get_plugins() as $file => $data) {
            $components[] = new Component(
                'plugin',
                $file,
                mb_substr((string) $data['Name'], 0, 200),
                (string) $data['Version'],
                isset($offers[$file]->new_version) ? (string) $offers[$file]->new_version : null,
                is_plugin_active($file),
                // WordPress has nothing to download without a licence that gives an address
                !empty($offers[$file]->package)
            );
        }

        return $components;
    }

    /** @return list<Component> */
    private function themes(): array
    {
        $offers = get_site_transient('update_themes')->response ?? [];
        $active = [get_stylesheet(), get_template()];
        $components = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $slug = (string) $slug;
            $components[] = new Component(
                'theme',
                $slug,
                mb_substr((string) $theme->get('Name'), 0, 200),
                (string) $theme->get('Version'),
                isset($offers[$slug]['new_version']) ? (string) $offers[$slug]['new_version'] : null,
                in_array($slug, $active, true),
                !empty($offers[$slug]['package'])
            );
        }

        return $components;
    }

    /** @return list<Component> */
    private function translations(): array
    {
        $components = [];
        foreach (wp_get_translation_updates() as $pack) {
            $id = "$pack->type:$pack->slug:$pack->language";
            $components[$id] = new Component('translation', $id, "$pack->slug ($pack->language)", '', (string) $pack->version, true);
        }

        return array_values($components);
    }

    private function bytes(string $limit): int
    {
        $number = (int) $limit;
        $unit = strtoupper(substr(trim($limit), -1));

        return $number < 0 ? -1 : $number * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][$unit] ?? 1);
    }
}
