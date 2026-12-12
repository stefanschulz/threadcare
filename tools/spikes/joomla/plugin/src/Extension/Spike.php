<?php

/** THROW-AWAY spike code (docs/PHASE0.md, spike 2). Never install it on a real site: its key is fixed. */

namespace ThreadCare\Spike\Joomla\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;

final class Spike extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['onAfterRoute' => 'run'];
    }

    public function run(): void
    {
        $app = $this->getApplication();
        $in = $app->getInput();
        $task = $in->getCmd('tcspike');

        if ($task === '' || $task === null || $in->getCmd('key') !== 'spike') {
            return;
        }

        $start = microtime(true);
        register_shutdown_function(static function () use ($task) {
            $e = error_get_last();
            if ($e && ($e['type'] & (E_ERROR | E_COMPILE_ERROR))) {
                echo json_encode(['task' => $task, 'fatal' => $e['message']]);
            }
        });

        try {
            $app->getLanguage()->load('lib_joomla', JPATH_ADMINISTRATOR);
            $out = match ($task) {
                'inventory' => $this->inventory(),
                'extupdate' => $this->extensionUpdate($in->getInt('uid')),
                'prepare' => $this->prepare(),
                'finalise' => $this->finalise($in->getString('from'), $in->getString('file')),
            };
        } catch (\Throwable $e) {
            $out = ['error' => \get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()];
        }

        header('Content-Type: application/json');
        echo json_encode($out + [
            'task' => $task,
            'ms' => (int) ((microtime(true) - $start) * 1000),
            'peakMB' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);
        $app->close();
    }

    private function model(string $component, string $name): object
    {
        return Factory::getApplication()->bootComponent($component)->getMVCFactory()
            ->createModel($name, 'Administrator', ['ignore_request' => true]);
    }

    private function inventory(): array
    {
        $this->model('com_installer', 'Update')->findUpdates(0, 0);
        $core = $this->model('com_joomlaupdate', 'Update');
        $core->refreshUpdates(true);
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $extensions = $db->setQuery('SELECT extension_id, type, element, folder, client_id, enabled, manifest_cache FROM #__extensions')->loadObjectList();
        $updates = $db->setQuery('SELECT update_id, extension_id, type, element, version FROM #__updates WHERE extension_id <> 0')->loadObjectList();

        return [
            'joomla' => JVERSION,
            'php' => PHP_VERSION,
            'coreLatest' => $core->getUpdateInformation()['latest'] ?? null,
            'extensions' => \count($extensions),
            'withVersion' => \count(array_filter($extensions, static fn ($e) => !empty(json_decode((string) $e->manifest_cache)->version))),
            'updates' => $updates,
        ];
    }

    private function extensionUpdate(int $uid): array
    {
        $model = $this->model('com_installer', 'Update');
        $model->update([$uid]);
        $messages = Factory::getApplication()->getMessageQueue();

        return ['result' => $model->getState('result'), 'messages' => $messages];
    }

    /** Download, checksum and update.php, as the automated update of Joomla does it. */
    private function prepare(): array
    {
        $model = $this->model('com_joomlaupdate', 'Update');
        $model->refreshUpdates(true);
        $latest = $model->getUpdateInformation()['latest'];

        return ['from' => JVERSION, 'to' => $latest] + $model->prepareAutoUpdate($latest);
    }

    private function finalise(string $from, string $file): array
    {
        $app = Factory::getApplication();
        $app->setUserState('com_joomlaupdate.oldversion', $from);
        $app->setUserState('com_joomlaupdate.file', basename($file));
        $model = $this->model('com_joomlaupdate', 'Update');
        $ok = $model->finaliseUpgrade();
        $model->cleanUp();

        return ['ok' => $ok, 'version' => (new \Joomla\CMS\Version())->getShortVersion()];
    }
}
