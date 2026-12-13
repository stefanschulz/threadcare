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

/** Updates one extension or template with Joomla's own updater (docs/PHASE0.md, spike 2), within the site's limit. */
final class Updater
{
    private const MEMORY = 64 * 1048576;
    private const SECONDS = 30;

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
        $inventory = (new Collector())->collect($this->allows);
        $component = null;
        foreach ($inventory->components as $c) {
            if ($c->kind === $job->kind && $c->id === $job->component) {
                $component = $c;
            }
        }
        $reason = $this->objection($job, $component, $inventory->memoryLimit, $inventory->maxExecutionTime);
        if ($reason !== null) {
            return $this->refuse($job, $reason);
        }
        $started = $this->store->start($job, time());
        if ($started !== JobStore::STARTED) {
            return $started === JobStore::KNOWN ? $this->store->find($job->id) ?? $job : $this->refuse($job, 'Another update is running on this site.');
        }
        $this->run($job);

        return $job;
    }

    /** What became of a job. */
    public function status(string $id): Job
    {
        return $this->store->find($id) ?? $this->refuse(new Job($id, 'extension', 'unknown', '', ''), 'This site knows no such job.');
    }

    private function objection(Job $job, ?Component $component, int $memory, int $seconds): ?string
    {
        if ($job->kind === 'core') {
            return 'This connector cannot update Joomla itself yet.';
        }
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

    private function run(Job $job): void
    {
        ignore_user_abort(true);
        // a fatal error still leaves an end
        register_shutdown_function(function () use ($job): void {
            if ($job->state === Job::RUNNING) {
                $error = error_get_last();
                $job->say($error === null ? 'The request ended during the update.' : (string) $error['message']);
                $job->end(Job::FAILED, time(), $this->installed($job->component));
                $this->store->save($job);
            }
        });

        $app = Factory::getApplication();
        $language = $app->getLanguage();
        $language->load('com_installer', JPATH_ADMINISTRATOR);
        $before = \count($app->getMessageQueue());
        $result = false;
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
            $job->say(strip_tags((string) $message['message']));
        }
        $version = $this->installed($job->component);
        $job->end($result && $version === $job->to ? Job::DONE : Job::FAILED, time(), $version);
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
