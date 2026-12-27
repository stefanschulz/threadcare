<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use InvalidArgumentException;
use RuntimeException;
use ThreadCare\Activity\Activity;
use ThreadCare\Activity\NullActivity;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Call;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Job;
use ThreadCare\Protocol\Signature;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\JoomlaExtraction;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\Transport;
use ThreadCare\Rules\Planner;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;

/**
 * Drives a run, one step at a time: check the site, read it, ask for the backup, update one component after the other
 * with a check after each, read it again. Every step is saved, so that another caller can go on where one stopped.
 */
final class Runner
{
    /** Seconds after which a job without an end has failed, and a backup that is being made is given up. */
    private const PATIENCE = 3600;
    /** Seconds from the request a backup may wait for its turn at the source. */
    private const QUEUE_PATIENCE = 21600;
    /** How often in a row a site or a backup source may give no usable answer. */
    private const SILENT = 3;
    /** Seconds it has to be silent, on top of that, before it is given up: a site in maintenance says 503. */
    private const SILENCE = 600;
    /** Seconds a job the site says it does not know is asked about, before what the site shows decides. */
    private const FORGOTTEN = 300;
    /** What a download that did not work says; nothing was changed then, and the next component follows. */
    private const DOWNLOAD = '/download (failed|error)|failed to download|could not be downloaded|download package|package not available/i';

    public function __construct(
        private readonly SiteStore $sites,
        private readonly RunStore $runs,
        private readonly Transport $transport,
        private readonly SiteCheck $check,
        private readonly BackupSource $backup,
        private readonly Activity $activity = new NullActivity(),
    ) {
    }

    /**
     * @param list<string> $ids components as the inventory names them, "kind id", or "kind id offered" for one version
     * @param bool $byRules started by the rules, not by a person
     * @param bool $together started with the runs of other sites from the page of all updates
     * @param string $user who started it in the activity (`admin`, `cli`; the rules say `rules` themselves)
     * @param string $address of the person, if there is one
     * @param bool $confirmed every id carries the version a person saw and confirmed: where one is not offered like that
     * any more, nothing is started
     * @throws RuntimeException why no run can be started
     */
    public function create(Site $site, array $ids, int $now, bool $byRules = false, bool $together = false, string $user = 'admin', string $address = '', bool $confirmed = false): Run
    {
        // looking for a run that is in the way and storing the new one belong together: else two starts at the same
        // moment make two runs
        return $this->runs->alone($site->id, fn (): Run => $this->createHere($site, $ids, $now, $byRules, $together, $user, $address, $confirmed))
            ?? throw new RuntimeException('An update of this site is running.');
    }

    /** @param list<string> $ids */
    private function createHere(Site $site, array $ids, int $now, bool $byRules, bool $together, string $user, string $address, bool $confirmed): Run
    {
        if ($site->backup === '') {
            throw new RuntimeException('No backup source is chosen for this site.');
        }
        $blocking = $this->runs->blocking($site->id);
        if ($blocking !== null) {
            throw new RuntimeException($blocking->state === Run::RUNNING
                ? 'An update of this site is running.'
                : 'A failed update of this site has not been ticked off.');
        }
        $inventory = $this->sites->reading($site->id)->inventory;
        $changed = $confirmed ? Choice::changed($inventory, $ids) : null;
        if ($changed !== null) {
            throw new RuntimeException($changed);
        }
        $items = [];
        foreach ($inventory->components ?? [] as $c) {
            if ($c->offered !== null && (in_array("$c->kind $c->id", $ids, true) || in_array(Planner::version($c->kind, $c->id, $c->offered), $ids, true))) {
                if ($inventory !== null && $site->exposesPassword($inventory->system, $c->kind)) {
                    throw new RuntimeException(Site::CORE_NOT_OVER_HTTP);
                }
                $item = new Item($c->kind, $c->id, $c->installed, $c->offered);
                $item->name = $c->name;
                $items[] = $item;
            }
        }
        if ($items === []) {
            throw new RuntimeException('None of the chosen components has an update.');
        }
        // the core after the rest, so that a failure stops before the largest step; translations last, other updates may
        // bring or change them
        $rank = static fn (Item $i): int => match ($i->kind) {
            'translation' => 2,
            'core' => 1,
            default => 0,
        };
        usort($items, static fn (Item $a, Item $b): int => $rank($a) <=> $rank($b));
        $run = new Run(gmdate('Ymd-His', $now) . '-' . bin2hex(random_bytes(3)), $site->id, $site->backup, $now, $items);
        $run->byRules = $byRules;
        $run->together = $together;
        $this->runs->save($run);
        $this->activity->record('run.start', $byRules ? 'rules' : $user, $address, self::about($site) + ['run' => $run->id, 'items' => count($items)] + ($byRules ? ['by' => 'rules'] : ($together ? ['by' => 'together'] : [])));

        return $run;
    }

    /** One step. Returns null if somebody else is at it. */
    public function advance(Site $site, string $id, int $now): ?Run
    {
        return $this->runs->alone($site->id, function () use ($site, $id, $now): ?Run {
            $run = $this->runs->find($site->id, $id);
            if ($run === null || $run->state !== Run::RUNNING) {
                return $run;
            }
            $run->touched = $now;
            $before = $run->step;
            $stopped = $this->runs->stopRequested($site->id, $run->id);
            if ($stopped) {
                $this->stopHere($run, $now);
            }
            match ($run->state === Run::RUNNING ? $run->step : 'none') {
                'none' => null,
                'check' => $this->checkBefore($site, $run, $now),
                'read' => $this->read($site, $run, $now),
                'backup' => $this->backUp($site, $run, $now),
                'update' => $this->update($site, $run, $now),
                default => $this->close($site, $run, $now),
            };
            $this->runs->save($run);
            if ($run->state !== Run::RUNNING) {
                $this->runs->clearStop($site->id, $run->id);
                $this->runs->prune($site->id);
            }
            // a run stopped while its backup was awaited is refused, not a backup that failed
            $this->noteStep($site, $run, $stopped ? '' : $before);

            return $run;
        });
    }

    /**
     * A person asks a running run to stop. What is being updated is finished and checked; nothing further is started
     * (docs/PHASE3D.md 2).
     */
    public function stop(Site $site, string $id, string $user = 'admin', string $address = ''): void
    {
        $run = $this->runs->find($site->id, $id);
        if ($run === null || $run->state !== Run::RUNNING || $this->runs->stopRequested($site->id, $id)) {
            return;
        }
        $this->runs->stop($site->id, $id);
        $this->activity->record('run.stop', $user, $address, self::about($site) + ['run' => $id]);
    }

    private function stopHere(Run $run, int $now): void
    {
        if (in_array($run->step, ['check', 'read', 'backup'], true)) {
            foreach ($run->items as $item) {
                if ($item->state === Item::WAITING) {
                    $item->end(Item::SKIPPED, 'Stopped before it started.');
                }
            }
            $this->refuse($run, $now, 'Stopped by hand, nothing was changed.');

            return;
        }
        foreach ($run->items as $item) {
            if ($item->state === Item::WAITING) {
                $item->end(Item::SKIPPED, 'Stopped before it started.');
            }
        }
    }

    /** What a step has led to: a backup that is done or refused, a run that is done, failed or refused. */
    private function noteStep(Site $site, Run $run, string $before): void
    {
        $about = self::about($site) + ['run' => $run->id];
        if ($before === 'backup' && $run->step === 'update' && $run->backupName !== '') {
            $this->activity->record('backup.done', '-', '', $about + ['backup' => $run->backupName]);
        }
        $last = $run->messages === [] ? '' : (string) end($run->messages);
        if ($run->state === Run::DONE) {
            $done = count(array_filter($run->items, static fn (Item $i): bool => $i->state === Item::DONE));
            $this->activity->record('run.done', '-', '', $about + ['items' => $done]);
        } elseif ($run->state === Run::FAILED) {
            $why = '';
            foreach ($run->items as $item) {
                if ($item->state === Item::FAILED) {
                    $why = $item->messages === [] ? '' : (string) end($item->messages);
                }
            }
            $this->activity->record('run.failed', '-', '', $about + ($why !== '' ? ['reason' => $why] : []));
        } elseif ($run->state === Run::REFUSED) {
            $this->activity->record($before === 'backup' ? 'backup.failed' : 'run.refused', '-', '', $about + ($last !== '' ? ['reason' => $last] : []));
        }
    }

    /** @return array{site: string, name: string} */
    private static function about(Site $site): array
    {
        return ['site' => $site->id, 'name' => $site->name];
    }

    /** A person has seen to the failed run: the site may be updated again. */
    public function tick(Site $site, string $id, int $now, string $user = 'admin', string $address = ''): void
    {
        $run = $this->runs->inTurn($site->id, function () use ($site, $id, $now): ?Run {
            $run = $this->runs->find($site->id, $id);
            if ($run === null || $run->state !== Run::FAILED || $run->ticked !== null) {
                return null;
            }
            $run->ticked = $now;
            $this->runs->save($run);

            return $run;
        });
        if ($run === null) {
            return;
        }
        if ($run->backupName !== '') {
            try {
                $this->backup->release($site->withBackup($run->source), $run->backupName);
            } catch (ReadFailed | BackupRefused $e) {
                $this->note($site, $id, "The backup $run->backupName is still held, release it in ThreadSafe: {$e->getMessage()}");
            }
        }
        $this->activity->record('run.ticked', $user, $address, self::about($site) + ['run' => $run->id]);
    }

    private function note(Site $site, string $id, string $message): void
    {
        $this->runs->inTurn($site->id, function () use ($site, $id, $message): void {
            $run = $this->runs->find($site->id, $id);
            if ($run !== null) {
                $run->messages[] = $message;
                $this->runs->save($run);
            }
        });
    }

    private function refuse(Run $run, int $now, string $reason): void
    {
        $run->messages[] = $reason;
        $run->state = Run::REFUSED;
        $run->finished = $now;
    }

    private function checkBefore(Site $site, Run $run, int $now): void
    {
        $run->system = (string) $this->sites->reading($site->id)->inventory?->system;
        $result = $this->check->check($site, $run->system);
        if ($result['problems'] !== []) {
            $this->refuse($run, $now, 'The site does not pass the check before the update, nothing was changed: ' . implode(' ', $result['problems']));

            return;
        }
        $run->pages = $result['status'];
        $run->step = 'read';
    }

    private function read(Site $site, Run $run, int $now): void
    {
        $reading = $this->fresh($site, $now);
        $inventory = $reading->inventory;
        if ($reading->failure !== null || $inventory === null) {
            $this->refuse($run, $now, "The site cannot be read, nothing was changed: $reading->error");

            return;
        }
        foreach ($run->items as $item) {
            $c = self::component($reading, $item);
            if ($inventory->allows === null) {
                $item->end(Item::SKIPPED, 'The connector of this site cannot update; install its newest version.');
            } elseif ($c === null || $c->installed !== $item->from || $c->offered !== $item->to) {
                $item->end(Item::SKIPPED, 'This update is not offered any more.');
            } elseif ($run->byRules && !$c->obtainable) {
                $item->end(Item::SKIPPED, 'No package is offered for this update (licence or download key?).');
            } elseif ($site->exposesPassword($inventory->system, $c->kind)) {
                $item->end(Item::SKIPPED, Site::CORE_NOT_OVER_HTTP);
            } elseif (!Allows::permits($inventory->allows, Classifier::classify($inventory->system, $c)->value)) {
                $item->end(Item::SKIPPED, "The site does not allow this update (set to \"$inventory->allows\").");
            }
        }
        $run->step = self::next($run) === null ? 'close' : 'backup';
    }

    private function backUp(Site $site, Run $run, int $now): void
    {
        // the source of the run, also if the setting of the site changes meanwhile
        $site = $site->withBackup($run->source);
        if ($run->backupAsked === null) {
            $run->backupAsked = $now;
            // kept before the call: a step that is killed there does not start the time anew
            $this->runs->save($run);
        }
        try {
            $backup = $run->backupHandle === ''
                // the same id again if no answer came: the source then answers with the same job
                ? $this->backup->start($site, "threadcare-$run->id", self::reason($run))
                : $this->backup->status($site, $run->backupHandle);
        } catch (BackupRefused $e) {
            if (!$e->wait || self::late($run, $now)) {
                $this->noBackup($run, $now, $e->getMessage());
            } else {
                $run->backup = "Waiting. {$e->getMessage()}";
            }

            return;
        } catch (ReadFailed $e) {
            $run->backupSilent++;
            $run->backupSilentSince ??= $now;
            if (($run->backupSilent >= self::SILENT && $now - $run->backupSilentSince >= self::SILENCE) || self::late($run, $now)) {
                $this->noBackup($run, $now, $e->getMessage());
            } else {
                $run->backup = "Waiting. {$e->getMessage()}";
            }

            return;
        }
        $run->backupSilent = 0;
        $run->backupSilentSince = null;
        $run->backup = $backup->text;
        $run->backupHandle = $backup->handle;
        $run->backupName = $backup->name;
        if ($backup->state === Backup::RUNNING) {
            $run->backupBegan ??= $now;
        }
        if ($backup->state === Backup::DONE) {
            $run->step = 'update';
        } elseif ($backup->state === Backup::FAILED || self::late($run, $now)) {
            $this->noBackup($run, $now, $backup->state === Backup::FAILED ? $backup->text : 'The backup took too long.');
        }
    }

    /**
     * Whether the backup has had its time. One that is being made has an hour; one that waits for its turn at the
     * source six hours from the request; what the source does not even accept, or answer, an hour from the request.
     */
    private static function late(Run $run, int $now): bool
    {
        if ($run->backupBegan !== null) {
            return $now - $run->backupBegan > self::PATIENCE;
        }

        return $now - (int) $run->backupAsked > ($run->backupHandle === '' ? self::PATIENCE : self::QUEUE_PATIENCE);
    }

    private function noBackup(Run $run, int $now, string $why): void
    {
        $this->refuse($run, $now, "There is no backup, so nothing was updated. $why");
        $run->mail = 'due';
    }

    private static function reason(Run $run): string
    {
        return 'before update: ' . implode(', ', array_map(static fn (Item $i): string => "$i->name $i->from to $i->to", $run->items));
    }

    private function update(Site $site, Run $run, int $now): void
    {
        $item = self::next($run);
        if ($item === null) {
            $run->step = 'close';

            return;
        }
        $start = $item->state === Item::WAITING;
        if ($start) {
            $item->state = Item::RUNNING;
            $item->job = 'run-' . bin2hex(random_bytes(12));
            $item->started = $now;
            // noted before the call: whoever goes on asks the site about this job and does not start a second one
            $this->runs->save($run);
        }
        try {
            $job = $this->ask($site, $start
                ? Call::update(new Job($item->job, $item->kind, $item->id, $item->from, $item->to))
                : Call::status($item->job));
            if ($job->state === Job::RUNNING && $job->step === 'extract' && isset($job->handover['password'])) {
                (new JoomlaExtraction($this->transport))->run($site->url, $job->handover['password']);
            }
        } catch (ReadFailed | RuntimeException | InvalidArgumentException $e) {
            // the site may still be at it, and it says 503 to everyone while it is in maintenance: it is asked again
            $item->silent++;
            $item->silentSince ??= $now;
            $gone = $item->silent >= self::SILENT && $now - $item->silentSince >= self::SILENCE;
            if ($gone || $now - $item->started >= self::PATIENCE) {
                $this->fail($site, $run, $item, $now, "The connector does not answer any more: {$e->getMessage()}" . $this->installedNow($site, $item, $now));
            }

            return;
        }
        // A connector before Joomla 0.4.2 and WordPress 0.6.2 notes a job only after its search for updates: asked
        // then, after a connection that broke, it does not know the job yet, and does the update all the same
        if (!$start && self::isUnknown($job)) {
            $item->silent++;
            $item->silentSince ??= $now;
            if (($item->silent >= self::SILENT && $now - $item->silentSince >= self::FORGOTTEN) || $now - $item->started >= self::PATIENCE) {
                $this->settleUnknown($site, $run, $item, $now);
            }

            return;
        }
        $item->silent = 0;
        $item->silentSince = null;
        if ($job->state === Job::RUNNING) {
            if ($now - $item->started >= self::PATIENCE) {
                $this->fail($site, $run, $item, $now, 'The update did not come to an end.');
            }

            return;
        }
        foreach ($job->messages as $message) {
            $item->messages[] = $message;
        }
        if ($job->state === Job::REFUSED) {
            // a site that refuses changed nothing
            $item->end(Item::SKIPPED);

            return;
        }
        $result = $this->check->check($site, $run->system, $run->pages);
        if ($result['problems'] !== []) {
            $this->fail($site, $run, $item, $now, 'The check after the update failed: ' . implode(' ', $result['problems']));
        } elseif ($job->state === Job::DONE) {
            $item->end(Item::DONE);
            $this->settle($site, $run, $now);
        } elseif ($job->version === $item->from && preg_match(self::DOWNLOAD, implode(' ', $job->messages)) === 1) {
            // the rules do not try this version again (docs/PHASE3.md 2.3)
            $this->sites->refuse($site->id, Planner::version($item->kind, $item->id, $item->to));
            $item->end(Item::SKIPPED, 'The package could not be downloaded; nothing was changed.');
        } else {
            $this->fail($site, $run, $item, $now, 'The updater reported an error.');
        }
    }

    /** After a component: what another update already did is not asked for. */
    private function settle(Site $site, Run $run, int $now): void
    {
        $reading = $this->fresh($site, $now);
        if ($reading->failure !== null) {
            return;
        }
        foreach ($run->items as $item) {
            if ($item->state !== Item::WAITING) {
                continue;
            }
            $c = self::component($reading, $item);
            // a translation that is installed is not listed any more
            if (($c !== null && version_compare($c->installed, $item->to, '>=') && $c->offered === null) || ($c === null && $item->kind === 'translation')) {
                $item->end(Item::DONE, 'Installed along with another update.');
            }
        }
    }

    /** How a connector answers "status" for a job it does not have. */
    private static function isUnknown(Job $job): bool
    {
        return $job->state === Job::REFUSED && $job->component === 'unknown' && $job->to === '';
    }

    /**
     * The site does not know the job, and it may have done it: what it shows decides, after the check that follows
     * every update.
     */
    private function settleUnknown(Site $site, Run $run, Item $item, int $now): void
    {
        $result = $this->check->check($site, $run->system, $run->pages);
        if ($result['problems'] !== []) {
            $this->fail($site, $run, $item, $now, 'This site knows no such job, and the check afterwards failed: ' . implode(' ', $result['problems']));

            return;
        }
        $reading = $this->fresh($site, $now);
        if ($reading->failure !== null) {
            $this->fail($site, $run, $item, $now, "This site knows no such job, and it cannot be read: $reading->error");

            return;
        }
        $component = self::component($reading, $item);
        // after a major version of WordPress the entry that offered it is gone: the core says what is installed
        foreach ($component === null && $item->kind === 'core' ? $reading->inventory->components ?? [] : [] as $c) {
            $component ??= $c->kind === 'core' ? $c : null;
        }
        if (($component === null && $item->kind === 'translation') || ($component !== null && version_compare($component->installed, $item->to, '>=') && $component->offered !== $item->to)) {
            $item->end(Item::DONE, 'This site knows no such job, but it shows the update as installed and passes the check.');
            $this->settle($site, $run, $now);
        } elseif ($component !== null && $component->installed === $item->from) {
            $item->end(Item::SKIPPED, 'This site knows no such job, and nothing was changed.');
        } else {
            $this->fail($site, $run, $item, $now, 'This site knows no such job, and it shows neither the old nor the new version.');
        }
    }

    /** A last look before silence counts as failed: the site may show the new version, and a person should know. */
    private function installedNow(Site $site, Item $item, int $now): string
    {
        $reading = $this->fresh($site, $now);
        $installed = $reading->failure === null ? self::component($reading, $item)?->installed : null;

        return $installed !== null && version_compare($installed, $item->to, '>=')
            ? " The site shows $installed as installed: look at it before you tick the run off."
            : '';
    }

    private function fail(Site $site, Run $run, Item $item, int $now, string $reason): void
    {
        $item->end(Item::FAILED, $reason);
        foreach ($run->items as $other) {
            if ($other->state === Item::WAITING) {
                $other->end(Item::SKIPPED, 'Not started: an update before it failed.');
            }
        }
        $run->state = Run::FAILED;
        $run->finished = $now;
        $run->mail = 'due';
        if ($run->backupName !== '') {
            try {
                $note = $this->backup->hold($site->withBackup($run->source), $run->backupName);
            } catch (ReadFailed | BackupRefused $e) {
                $note = "The backup $run->backupName could not be held, do it in ThreadSafe: {$e->getMessage()}";
            }
            if ($note !== '') {
                $run->messages[] = $note;
            }
        }
    }

    private function close(Site $site, Run $run, int $now): void
    {
        $this->fresh($site, $now);
        $run->state = Run::DONE;
        $run->finished = $now;
    }

    private function fresh(Site $site, int $now): Reading
    {
        return (new Checker($this->sites, $this->transport))->check($site, $now);
    }

    /** @throws ReadFailed|InvalidArgumentException|RuntimeException */
    private function ask(Site $site, string $body): Job
    {
        $url = Checker::address($site, $this->sites->reading($site->id)->inventory?->backend);
        $parts = parse_url($url);
        $uri = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        [$status, $answer] = $this->transport->post($url, Signature::headers($site->secret, 'POST', $uri, $body), $body);
        if ($status !== 200) {
            throw new RuntimeException("The site answered with status $status.");
        }

        return Job::fromJson($answer);
    }

    private static function next(Run $run): ?Item
    {
        foreach ($run->items as $item) {
            if ($item->state === Item::RUNNING || $item->state === Item::WAITING) {
                return $item;
            }
        }

        return null;
    }

    private static function component(Reading $reading, Item $item): ?Component
    {
        foreach ($reading->inventory->components ?? [] as $c) {
            if ($c->kind === $item->kind && $c->id === $item->id) {
                return $c;
            }
        }

        return null;
    }
}
