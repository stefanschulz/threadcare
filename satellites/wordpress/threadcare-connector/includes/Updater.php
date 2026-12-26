<?php

declare(strict_types=1);

namespace ThreadCare\WordPress;

use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Classification;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Job;
use ThreadCare\Protocol\JobStore;

defined('ABSPATH') || exit;

/**
 * Updates one plugin, theme, translation or WordPress itself with WordPress's own upgraders (docs/PHASE0.md, spike 3),
 * within the site's limit. After WordPress itself, "status" runs the new code and brings the database up to it.
 */
final class Updater
{
    private const MEMORY = 67108864;
    private const SECONDS = 30;

    private JobStore $store;
    private string $allows;
    private bool $backend;
    private bool $busy = false;

    public function __construct(JobStore $store, string $allows, bool $backend)
    {
        $this->store = $store;
        $this->allows = $allows;
        $this->backend = $backend;
    }

    /** Runs the job, or says what became of it if its id was here before. */
    public function update(Job $job): Job
    {
        $known = $this->store->find($job->id);
        if ($known !== null) {
            return $known;
        }
        // noted before the search for updates, which can take long: whoever asks meanwhile, after a connection that
        // broke, hears that the job is there
        $job->step = 'prepare';
        $started = $this->store->start($job, time());
        if ($started !== JobStore::STARTED) {
            $job->step = '';

            return $started === JobStore::KNOWN ? $this->store->find($job->id) ?? $job : $this->refuse($job, 'Another update is running on this site.');
        }
        $this->guard($job);
        Collector::forgetSearch();
        $inventory = (new Collector())->collect($this->backend);
        $component = null;
        foreach ($inventory->components as $c) {
            if ($c->kind === $job->kind && $c->id === $job->component) {
                $component = $c;
            }
        }
        $reason = $this->objection($job, $component, $inventory->memoryLimit, $inventory->maxExecutionTime);
        $job->step = '';
        if ($reason !== null) {
            $this->refuse($job, $reason);
            $this->busy = false;
            $this->store->save($job);

            return $job;
        }
        $this->store->save($job);
        $this->run($job);

        return $job;
    }

    /** What became of a job; after WordPress itself, the database takes its step. */
    public function status(string $id): Job
    {
        $job = $this->store->find($id);
        if ($job === null) {
            return $this->refuse(new Job($id, 'plugin', 'unknown', '', ''), 'This site knows no such job.');
        }
        if ($job->state === Job::RUNNING && $job->step === 'database') {
            $this->upgradeDatabase($job);
        }

        return $job;
    }

    private function objection(Job $job, ?Component $component, int $memory, int $seconds): ?string
    {
        if ($component === null) {
            return 'There is no such component on this site.';
        }
        if ($component->installed !== $job->from || $component->offered !== $job->to) {
            return 'The site has another version installed or offered now: ' . $component->installed . ', offered ' . ($component->offered ?? 'nothing') . '.';
        }
        $size = Classification::of('wordpress', $component);
        if (!Allows::permits($this->allows, $size)) {
            return "The site does not allow this update ($size; set to \"$this->allows\").";
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (!wp_is_file_mod_allowed('capability_update_core') || get_filesystem_method() !== 'direct') {
            return 'This site does not let WordPress write its own files.';
        }
        if (($memory >= 0 && $memory < self::MEMORY) || ($seconds > 0 && $seconds < self::SECONDS)) {
            return 'PHP allows too little memory or time for an update.';
        }

        return null;
    }

    private function refuse(Job $job, string $reason): Job
    {
        $job->say($reason);
        $job->end(Job::REFUSED, time());

        return $job;
    }

    /** A request that dies in the middle still leaves an end. */
    private function guard(Job $job): void
    {
        ignore_user_abort(true);
        $this->busy = true;
        register_shutdown_function(function () use ($job): void {
            if ($this->busy && $job->state === Job::RUNNING) {
                $error = error_get_last();
                if ($job->step === 'prepare') {
                    // nothing was touched yet
                    $job->say('The request ended before the update began; nothing was changed.');
                    // only what ended the request: the last error can be a notice from long before
                    if ($error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)) !== 0) {
                        $job->say((string) $error['message']);
                    }
                    $job->step = '';
                    $job->end(Job::REFUSED, time());
                } else {
                    $job->say($error === null ? 'The request ended during the update.' : (string) $error['message']);
                    $job->end(Job::FAILED, time());
                }
                $this->store->save($job);
            }
        });
    }

    private function run(Job $job): void
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $skin = new \Automatic_Upgrader_Skin();
        $result = null;
        try {
            if ($job->kind === 'plugin') {
                // bulk_upgrade, unlike upgrade, leaves an active plugin active
                $result = (new \Plugin_Upgrader($skin))->bulk_upgrade([$job->component])[$job->component] ?? false;
            } elseif ($job->kind === 'theme') {
                $result = (new \Theme_Upgrader($skin))->bulk_upgrade([$job->component])[$job->component] ?? false;
            } elseif ($job->kind === 'translation') {
                $result = (new \Language_Pack_Upgrader($skin))->bulk_upgrade($this->translation($job->component));
                $result = is_array($result) ? reset($result) : $result;
            } else {
                $offer = $this->coreOffer($job->to);
                $result = $offer === null ? false : (new \Core_Upgrader($skin))->upgrade($offer);
            }
        } catch (\Throwable $e) {
            $job->say($e->getMessage());
        }
        foreach ($skin->get_upgrade_messages() as $message) {
            $job->say(html_entity_decode(wp_strip_all_tags((string) $message), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($result instanceof \WP_Error) {
            $job->say($result->get_error_message());
            // the message above is in the language of the site; ThreadCare knows a failed download by these words
            if (in_array($result->get_error_code(), ['no_package', 'download_failed'], true)) {
                $job->say('The package could not be downloaded.');
            }
        }
        $version = $this->installed($job);
        // a translation has no version of its own to read
        $done = !empty($result) && !$result instanceof \WP_Error && ($job->kind === 'translation' || ($job->kind === 'core' ? $version === $job->to : $job->reached((string) $version)));
        if ($done && $job->kind === 'core') {
            $job->step = 'database';
        } else {
            $job->end($done ? Job::DONE : Job::FAILED, time(), $version);
        }
        $this->busy = false;
        $this->store->save($job);
    }

    /** In a request of its own, which runs the new code. */
    private function upgradeDatabase(Job $job): void
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $job->step = 'finalise';
        $this->store->save($job);
        $this->guard($job);
        $done = false;
        try {
            global $wp_db_version;
            if ((int) get_option('db_version') !== (int) $wp_db_version) {
                wp_upgrade();
                wp_cache_flush();
            }
            $done = (int) get_option('db_version') === (int) $wp_db_version;
        } catch (\Throwable $e) {
            $job->say($e->getMessage());
        }
        $version = $this->installed($job);
        $job->end($done && $version === $job->to ? Job::DONE : Job::FAILED, time(), $version);
        $this->busy = false;
        $this->store->save($job);
    }

    private function installed(Job $job): ?string
    {
        if ($job->kind === 'core') {
            require ABSPATH . WPINC . '/version.php';

            return (string) $wp_version;
        }
        if ($job->kind === 'plugin') {
            $file = WP_PLUGIN_DIR . '/' . $job->component;

            return is_file($file) ? (string) get_plugin_data($file, false, false)['Version'] : null;
        }
        if ($job->kind === 'theme') {
            wp_clean_themes_cache(false);
            $theme = wp_get_theme($job->component);

            return $theme->exists() ? (string) $theme->get('Version') : null;
        }

        return null;
    }

    /** @return array<int, object> the one offer of a translation, named as the inventory names it: type:slug:language */
    private function translation(string $component): array
    {
        foreach (wp_get_translation_updates() as $update) {
            if ("$update->type:$update->slug:$update->language" === $component) {
                return [$update];
            }
        }

        return [];
    }

    private function coreOffer(string $version): ?object
    {
        $found = null;
        foreach (get_site_transient('update_core')->updates ?? [] as $offer) {
            // a release of the installed branch is offered as "autoupdate" only
            if (($offer->current ?? '') === $version && ($found === null || $offer->response === 'upgrade')) {
                $found = $offer;
            }
        }

        return $found;
    }
}
