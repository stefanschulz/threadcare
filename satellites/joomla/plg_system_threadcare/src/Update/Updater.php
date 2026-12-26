<?php

namespace ThreadCare\Joomla\Update;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use ThreadCare\Joomla\Inventory\Collector;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Classification;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Job;
use ThreadCare\Protocol\JobStore;

/**
 * Updates one extension, one template or Joomla itself with Joomla's own updater (docs/PHASE0.md, spike 2), within the
 * site's limit. Joomla itself takes several requests: "update" fetches the package, ThreadCare unpacks it with Joomla's
 * extract.php, and "status" finishes, then running the new code.
 */
final class Updater
{
    private const MEMORY = 64 * 1048576;
    /** Fetching and checking the package of Joomla took up to 99 MB (spike 2). */
    private const CORE_MEMORY = 128 * 1048576;
    private const SECONDS = 30;

    private bool $busy = false;

    public function __construct(private readonly JobStore $store, private readonly string $allows)
    {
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
        $inventory = (new Collector())->collect($this->allows);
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
        $job->kind === 'core' ? $this->fetchCore($job) : $this->run($job);

        return $job;
    }

    /** What became of a job; Joomla's update takes its next step. */
    public function status(string $id): Job
    {
        $job = $this->store->find($id);
        if ($job === null) {
            return $this->refuse(new Job($id, 'extension', 'unknown', '', ''), 'This site knows no such job.');
        }
        if ($job->state === Job::RUNNING && $job->kind === 'core' && $job->step === 'extract') {
            $this->finishCore($job);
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
        $size = Classification::of('joomla', $component);
        if (!Allows::permits($this->allows, $size)) {
            return "The site does not allow this update ($size; set to \"$this->allows\").";
        }
        if (($memory >= 0 && $memory < ($job->kind === 'core' ? self::CORE_MEMORY : self::MEMORY)) || ($seconds > 0 && $seconds < self::SECONDS)) {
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
                    $job->end(Job::FAILED, time(), $job->kind === 'core' ? null : $this->installed($job->component));
                }
                $this->store->save($job);
            }
        });
    }

    /** First step of Joomla's update: the package is fetched and checked, and extract.php gets its one-time password. */
    private function fetchCore(Job $job): void
    {
        $app = Factory::getApplication();
        try {
            $model = $this->coreModel();
            $package = $model->download();
            if ($package['version'] !== $job->to) {
                throw new \RuntimeException('Joomla now offers another version: ' . $package['version'] . '.');
            }
            if (!$package['basename'] || $package['check'] === false) {
                throw new \RuntimeException($package['basename'] ? 'The checksum of the package is wrong.' : 'The package could not be downloaded.');
            }
            if (!$model->createUpdateFile($package['basename'])) {
                throw new \RuntimeException('The file for the extraction could not be written.');
            }
            $job->step = 'extract';
            $job->handover = ['password' => (string) $app->getUserState('com_joomlaupdate.password'), 'package' => (string) $package['basename']];
        } catch (\Throwable $e) {
            $job->say($e->getMessage());
            $job->end(Job::FAILED, time(), JVERSION);
        }
        $this->busy = false;
        $this->store->save($job);
    }

    /** Last step, in a request that already runs the new code: the database and the clean-up. */
    private function finishCore(Job $job): void
    {
        $app = Factory::getApplication();
        $pending = JPATH_ADMINISTRATOR . '/components/com_joomlaupdate/update.php';
        // extract.php removes its file when it is through
        if (is_file($pending)) {
            if (time() - $job->started >= JobStore::DEAD_AFTER) {
                @unlink($pending);
                $job->say('The package was never unpacked.');
                $job->end(Job::FAILED, time(), JVERSION);
                $this->store->save($job);
            }

            return;
        }
        if (JVERSION !== $job->to) {
            $job->say('The extraction did not bring the new version.');
            $job->end(Job::FAILED, time(), JVERSION);
            $this->store->save($job);

            return;
        }
        $package = $job->handover['package'] ?? '';
        $job->step = 'finalise';
        $job->handover = [];
        $this->store->save($job);
        $this->guard($job);
        $before = \count($app->getMessageQueue());
        $result = false;
        try {
            $model = $this->coreModel();
            $app->setUserState('com_joomlaupdate.oldversion', $job->from);
            $app->setUserState('com_joomlaupdate.file', $package);
            $result = (bool) $model->finaliseUpgrade();
            $model->cleanUp();
        } catch (\Throwable $e) {
            $job->say($e->getMessage());
        }
        foreach (\array_slice($app->getMessageQueue(), $before) as $message) {
            $job->say(html_entity_decode(strip_tags((string) $message['message']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $job->end($result ? Job::DONE : Job::FAILED, time(), JVERSION);
        $this->busy = false;
        $this->store->save($job);
    }

    private function coreModel(): object
    {
        // Joomla before 5.4 writes and removes its files relative to the running component
        \defined('JPATH_COMPONENT_ADMINISTRATOR') || \define('JPATH_COMPONENT_ADMINISTRATOR', JPATH_ADMINISTRATOR . '/components/com_joomlaupdate');
        $app = Factory::getApplication();
        $app->getLanguage()->load('com_joomlaupdate', JPATH_ADMINISTRATOR);

        return $app->bootComponent('com_joomlaupdate')->getMVCFactory()->createModel('Update', 'Administrator', ['ignore_request' => true]);
    }

    private function run(Job $job): void
    {
        $app = Factory::getApplication();
        $language = $app->getLanguage();
        $language->load('com_installer', JPATH_ADMINISTRATOR);
        $before = \count($app->getMessageQueue());
        $result = false;
        // Joomla says this in the language of the site: its text up to the address it fills in
        $failed = explode('%', $language->_('COM_INSTALLER_PACKAGE_DOWNLOAD_FAILED'))[0];
        $noPackage = false;
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $extension = $this->extensionId($job->component);
            $query = $db->getQuery(true)->select('update_id')->from('#__updates')
                ->where('extension_id = :id')->where('version = :version')
                ->bind(':id', $extension, ParameterType::INTEGER)->bind(':version', $job->to);
            $update = (int) $db->setQuery($query)->loadResult();
            $model = $app->bootComponent('com_installer')->getMVCFactory()->createModel('Update', 'Administrator', ['ignore_request' => true]);
            $model->update([$update]);
            $result = (bool) $model->getState('result');
        } catch (\Throwable $e) {
            $job->say($e->getMessage());
        }
        foreach (\array_slice($app->getMessageQueue(), $before) as $message) {
            $noPackage = $noPackage || ($failed !== '' && strpos((string) $message['message'], $failed) === 0);
            $job->say(html_entity_decode(strip_tags((string) $message['message']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($noPackage) {
            $job->say('The package could not be downloaded.');
        }
        $version = $this->installed($job->component);
        $job->end($result && $job->reached((string) $version) ? Job::DONE : Job::FAILED, time(), $version);
        $this->busy = false;
        $this->store->save($job);
    }

    /** The id of a component as the inventory names it: type:folder:element:client. */
    private function extensionId(string $component): int
    {
        [$type, $folder, $element, $client] = array_pad(explode(':', $component), 4, '');
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $client = (int) $client;
        $query = $db->getQuery(true)->select('extension_id')->from('#__extensions')
            ->where('type = :type')->where('folder = :folder')->where('element = :element')->where('client_id = :client')
            ->bind(':type', $type)->bind(':folder', $folder)->bind(':element', $element)->bind(':client', $client, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult();
    }

    private function installed(string $component): ?string
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $id = $this->extensionId($component);
        $query = $db->getQuery(true)->select('manifest_cache')->from('#__extensions')->where('extension_id = :id')->bind(':id', $id, ParameterType::INTEGER);
        $manifest = json_decode((string) $db->setQuery($query)->loadResult());

        return isset($manifest->version) ? (string) $manifest->version : null;
    }
}
