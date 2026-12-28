<?php

namespace ThreadCare\Joomla\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;
use Joomla\Router\Exception\RouteNotFoundException;
use ThreadCare\Joomla\Inventory\Collector;
use ThreadCare\Joomla\Presence\Watch;
use ThreadCare\Joomla\Update\Updater;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Call;
use ThreadCare\Protocol\JobStore;
use ThreadCare\Protocol\ReplayStore;
use ThreadCare\Protocol\SecretFile;
use ThreadCare\Protocol\Signature;

/** The door of ThreadCare: index.php?threadcare=1 (docs/CONNECTOR.md). */
final class ThreadCare extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['onAfterInitialise' => 'answer', 'onExtensionAfterSave' => 'forget'];
    }

    /** Pairing switched off: the secret goes, so that switching it on again makes a new one. */
    public function forget($event): void
    {
        $arguments = array_values($event->getArguments());
        $table = $arguments[1] ?? null;
        if (
            ($arguments[0] ?? '') === 'com_plugins.plugin'
            && ($table->element ?? '') === 'threadcare' && ($table->folder ?? '') === 'system'
            && !(json_decode((string) $table->params)->pairing ?? 0)
        ) {
            $this->secretFile()->delete();
        }
    }

    public function answer(): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('site') || $app->getInput()->get->get('threadcare') === null) {
            return;
        }

        $secret = $this->params->get('pairing') ? $this->secretFile()->read() : null;
        $body = (string) file_get_contents('php://input', false, null, 0, 4096);
        $server = $app->getInput()->server;
        $refused = $secret === null || $server->getMethod() !== 'POST' || Signature::verify(
            new ReplayStore(\dirname(__DIR__, 2) . '/data/nonces'),
            $secret,
            'POST',
            (string) ($_SERVER['REQUEST_URI'] ?? ''),
            $body,
            (string) ($_SERVER['HTTP_X_THREADCARE_TIME'] ?? ''),
            (string) ($_SERVER['HTTP_X_THREADCARE_NONCE'] ?? ''),
            (string) ($_SERVER['HTTP_X_THREADCARE_SIGNATURE'] ?? ''),
            time()
        ) !== null;

        $call = $refused ? null : Call::fromJson($body);
        if ($call === null) {
            throw new RouteNotFoundException(Text::_('JERROR_PAGE_NOT_FOUND'), 404);
        }

        $app->getLanguage()->load('lib_joomla', JPATH_ADMINISTRATOR);
        $allows = (string) $this->params->get('allows', Allows::REPORT);
        if ($call->name === Call::PRESENCE) {
            $presence = (new Watch())->presence(time());
            if ($presence === null) {
                // ThreadCare reads this as "unknown": there is nothing to look at
                throw new \RuntimeException('This site keeps no session table.', 501);
            }
            $json = $presence->toJson();
        } elseif ($call->name === Call::INVENTORY) {
            $json = (new Collector())->collect($allows)->toJson();
        } else {
            $updater = new Updater(new JobStore(\dirname(__DIR__, 2) . '/data/jobs'), $allows);
            $json = ($call->job !== null ? $updater->update($call->job) : $updater->status((string) $call->jobId))->toJson();
        }
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->setHeader('Cache-Control', 'no-store', true);
        $app->sendHeaders();
        echo $json;
        $app->close();
    }

    private function secretFile(): SecretFile
    {
        return new SecretFile(\dirname(__DIR__, 2) . '/data/secret.php');
    }
}
