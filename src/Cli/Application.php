<?php

declare(strict_types=1);

namespace ThreadCare\Cli;

use ThreadCare\Security\Ledger;
use ThreadCare\Security\Vulnerabilities;
use ThreadCare\Activity\Activity;
use ThreadCare\Activity\ActivityLog;
use ThreadCare\Activity\NullActivity;
use ThreadCare\Core\Version;
use ThreadCare\Release\Home;
use ThreadCare\Release\PackageException;
use ThreadCare\Release\SelfUpdate;
use ThreadCare\Release\HealthCheck;
use InvalidArgumentException;
use RuntimeException;
use ThreadCare\Auth\AccountException;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\Base64Url;
use ThreadCare\Auth\PasskeyStore;
use ThreadCare\Auth\PasskeyStoreException;
use ThreadCare\Auth\StoredPasskey;
use ThreadCare\Auth\TwoFactorStore;
use ThreadCare\Mail\MailFailed;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Mail\Notifier;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Release\Check;
use ThreadCare\Release\Preflight;
use ThreadCare\Remote\ApiTransport;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\PresenceAsker;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Remote\Transport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Tick;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;
use ThreadCare\Update\Pending;
use ThreadCare\Updating\BackupRefused;
use ThreadCare\Updating\Backups;
use ThreadCare\Updating\FailureMail;
use ThreadCare\Updating\NoBackup;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;
use ThreadCare\Updating\ThreadSafe\Client;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
use ThreadCare\Updating\ThreadSafe\ThreadSafeBackups;
use ThreadCare\Web\Sessions;

/** bin/threadcare. Exit codes: 0 done, 1 a site could not be read, 2 wrong use. */
final class Application
{
    private const USAGE = <<<'TEXT'
        threadcare site add <name> [--pairing-file=<file>]   pair a site (the pairing string comes from the file or stdin)
        threadcare site list                                 all sites with their state and pending updates
        threadcare site show <id>                            the pending updates of one site
        threadcare site remove <id>
        threadcare check [<id>]                              read one site, or all of them, now
        threadcare presence [<id>]                           who is at work: exit 0 nobody, 1 somebody, 2 unknown
        threadcare cron                                      the address to call regularly, and when it was called
        threadcare cron run                                  do what a call of the address does, for a crontab
        threadcare site set <id> backup <source>|-           none (update without a backup), threadsafe:<connection>/<profile>
        threadcare backup add <name> [--pairing-file=<file>] pair a ThreadSafe (the pairing string comes from the file or stdin)
        threadcare backup list                               the ThreadSafe connections and their profiles
        threadcare backup remove <connection>
        threadcare site set <id> check-text <text>|-         a text the front page must show
        threadcare update <id> <kind> <component> [...]      update these, one after the other
        threadcare runs <id>                                 the updates of a site
        threadcare tick <id> <run>                           a failed update has been seen to
        threadcare admin password                            set the password of the web interface (asked for, or from stdin)
        threadcare admin two-factor off                      the way back when the phone is lost
        threadcare admin passkey [list | remove <name> | remove-all]
                                                             the passkeys that can log in
        threadcare mail summary                              send the summary now (set up in the web interface)
        threadcare doctor                                    what this host allows: PHP, extensions, rights, limits
        threadcare self-update <package> --sha256=<sum> [--downgrade] [--no-check]
        threadcare self-update --rollback [--no-check]

        TEXT;

    private readonly Checker $checker;
    private readonly Activity $activity;

    /**
     * @param resource $in
     * @param resource $out
     */
    public function __construct(
        private readonly SiteStore $store,
        private readonly Transport $transport,
        private $in,
        private $out,
        private readonly ?Cron $cron = null,
        private readonly ?string $data = null,
        private readonly ?string $home = null,
    ) {
        $this->activity = $data === null ? new NullActivity() : new ActivityLog($data . '/activity.log');
        $this->checker = new Checker($store, $transport, $this->activity);
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $file = null;
        foreach ($args as $i => $arg) {
            if (str_starts_with($arg, '--pairing-file=')) {
                $file = substr($arg, strlen('--pairing-file='));
                unset($args[$i]);
            }
        }
        $args = array_values($args);

        $removed = ($args[0] ?? '') === 'site' && ($args[1] ?? '') === 'remove' ? $this->store->find($args[2] ?? '')?->name : null;

        $code = match (true) {
            array_slice($args, 0, 2) === ['site', 'add'] && count($args) === 3 => $this->add($args[2], $file),
            $args === ['site', 'list'] => $this->list(),
            array_slice($args, 0, 2) === ['site', 'show'] && count($args) === 3 => $this->show($args[2]),
            array_slice($args, 0, 2) === ['site', 'remove'] && count($args) === 3 => $this->remove($args[2]),
            array_slice($args, 0, 2) === ['site', 'set'] && count($args) === 5 => $this->set($args[2], $args[3], $args[4]),
            array_slice($args, 0, 2) === ['backup', 'add'] && count($args) === 3 && $this->data !== null => $this->pair($this->data, $args[2], $file),
            $args === ['backup', 'list'] && $this->data !== null => $this->connections($this->data),
            array_slice($args, 0, 2) === ['backup', 'remove'] && count($args) === 3 && $this->data !== null => $this->unpair($this->data, $args[2]),
            ($args[0] ?? '') === 'update' && count($args) >= 4 && count($args) % 2 === 0 && $this->data !== null
                => $this->update($this->data, $args[1], array_slice($args, 2)),
            ($args[0] ?? '') === 'runs' && count($args) === 2 && $this->data !== null => $this->runs($this->data, $args[1]),
            ($args[0] ?? '') === 'tick' && count($args) === 3 && $this->data !== null => $this->tick($this->data, $args[1], $args[2]),
            ($args[0] ?? '') === 'check' && count($args) <= 2 => $this->check($args[1] ?? null),
            ($args[0] ?? '') === 'presence' && count($args) <= 2 => $this->presence($args[1] ?? null),
            $args === ['cron', 'run'] && $this->cron !== null && $this->data !== null => $this->cronRun($this->cron, $this->data),
            $args === ['cron'] && $this->cron !== null => $this->cron($this->cron),
            $args === ['admin', 'password'] && $this->data !== null => $this->password($this->data),
            $args === ['admin', 'two-factor', 'off'] && $this->data !== null => $this->factorOff($this->data),
            array_slice($args, 0, 2) === ['admin', 'passkey'] && $this->data !== null => $this->passkeys($this->data, array_slice($args, 2)),
            $args === ['mail', 'summary'] && $this->data !== null => $this->mailSummary($this->data),
            $args === ['self-check'] => $this->selfCheck(),
            ($args[0] ?? '') === 'self-update' && $this->data !== null => $this->selfUpdate(array_slice($args, 1), $this->data),
            $args === ['doctor'] && $this->data !== null => $this->doctor($this->home ?? dirname($this->data), $this->data),
            default => $this->fail(self::USAGE),
        };
        if ($code === 0) {
            $this->noteCommand($args, $removed);
        }

        return $code;
    }

    /**
     * What a command that changed something leaves in the activity (docs/PHASE6.md 3.1); the runs and the readings write
     * theirs themselves, and so does a command whose change stands although it ends with an error.
     *
     * @param list<string> $args
     */
    private function noteCommand(array $args, ?string $removed): void
    {
        $id = $args[2] ?? '';
        match (true) {
            array_slice($args, 0, 2) === ['site', 'remove'] => $this->activity->record('site.remove', 'cli', '', ['site' => $id, 'name' => $removed ?? '']),
            array_slice($args, 0, 2) === ['site', 'set'] && (($args[3] ?? '') === 'backup') => $this->activity->record('site.update-choice', 'cli', '', ['site' => $id, 'choice' => ($args[4] ?? '-') === '-' ? 'nothing' : $args[4]]),
            $args === ['admin', 'password'] => $this->activity->record('password.change', 'cli'),
            $args === ['admin', 'two-factor', 'off'] => $this->activity->record('two-factor.off', 'cli'),
            array_slice($args, 0, 3) === ['admin', 'passkey', 'remove'] => $this->activity->record('passkey.remove', 'cli', '', ['device' => $args[3] ?? '']),
            array_slice($args, 0, 3) === ['admin', 'passkey', 'remove-all'] => $this->activity->record('passkey.remove', 'cli', '', ['device' => 'all']),
            ($args[0] ?? '') === 'self-update' => $this->activity->record(in_array('--rollback', $args, true) ? 'self-update.rollback' : 'self-update.switch', 'cli'),
            default => null,
        };
    }

    private function add(string $name, ?string $file): int
    {
        $text = $file === null ? fgets($this->in) : (is_file($file) ? file_get_contents($file) : false);
        if ($text === false) {
            return $this->fail("No pairing string.\n");
        }
        try {
            $pairing = Pairing::decode($text);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage() . "\n");
        }
        $site = new Site($this->store->freeId($name), $name, $pairing['url'], $pairing['secret']);
        $this->store->save($site);
        // noted here: the site is there even if it does not answer and the command ends with an error
        $this->activity->record('site.add', 'cli', '', ['site' => $site->id, 'name' => $site->name]);
        $this->line("Added \"$site->id\", fingerprint {$pairing['fingerprint']}.");
        if (str_starts_with($site->url, 'http://')) {
            $this->line('Warning: plain HTTP. What the site answers can be read and forged on the way.');
        }

        return $this->check($site->id);
    }

    private function isSource(string $value): bool
    {
        if ($value === '' || $value === NoBackup::NAME) {
            return true;
        }
        if (!str_starts_with($value, ThreadSafeBackups::PREFIX) || $this->data === null) {
            return false;
        }
        [$id, $profile] = explode('/', substr($value, strlen(ThreadSafeBackups::PREFIX)), 2) + [1 => ''];

        return (new ConnectionStore($this->data))->find($id)?->profile($profile) !== null;
    }

    private function pair(string $data, string $name, ?string $file): int
    {
        $text = $file === null ? fgets($this->in) : (is_file($file) ? file_get_contents($file) : false);
        if ($text === false) {
            return $this->fail("No pairing string.\n");
        }
        $connections = new ConnectionStore($data);
        try {
            $connection = Connection::pair($connections->freeId($name), $text);
            $transport = $this->transport instanceof ApiTransport ? $this->transport : new StreamTransport(30);
            $connection = $connection->withProfiles((new Client($connection, $transport))->profiles());
        } catch (InvalidArgumentException | BackupRefused | ReadFailed $e) {
            return $this->fail($e->getMessage() . "\n");
        }
        $connections->save($connection);
        $this->activity->record('system.backup-connection', 'cli', '', ['action' => 'paired']);
        $this->line("Paired \"$connection->id\", fingerprint $connection->fingerprint.");
        if (str_starts_with($connection->url, 'http://')) {
            $this->line('Warning: plain HTTP.');
        }

        return $this->connections($data);
    }

    private function connections(string $data): int
    {
        foreach ((new ConnectionStore($data))->all() as $connection) {
            $this->line($this->clean("$connection->id  $connection->url"));
            foreach ($connection->profiles as $p) {
                $this->line($this->clean('  ' . ThreadSafeBackups::setting($connection->id, $p['id']) . "  {$p['name']}  {$p['site']}"));
            }
        }

        return 0;
    }

    private function unpair(string $data, string $id): int
    {
        $connections = new ConnectionStore($data);
        if ($connections->find($id) !== null) {
            $connections->remove($id);
            $this->activity->record('system.backup-connection', 'cli', '', ['action' => 'removed']);
        }

        return 0;
    }

    private function set(string $id, string $key, string $value): int
    {
        $site = $this->store->find($id);
        $value = $value === '-' ? '' : $value;
        if ($site === null || !in_array($key, ['backup', 'check-text'], true) || ($key === 'backup' && !$this->isSource($value))) {
            return $this->fail(self::USAGE);
        }
        $this->store->save(new Site(
            $site->id,
            $site->name,
            $site->url,
            $site->secret,
            $key === 'backup' ? $value : $site->backup,
            $key === 'check-text' ? $value : $site->checkText,
        ));
        if ($key === 'backup' && $value === NoBackup::NAME) {
            $this->line('Updates of this site are made without a backup.');
        }

        return 0;
    }

    /** @param list<string> $args pairs of kind and component id, as the inventory names them */
    private function update(string $data, string $id, array $args): int
    {
        $site = $this->store->find($id);
        if ($site === null) {
            return $this->fail("No such site.\n");
        }
        $ids = array_map(static fn (array $pair): string => implode(' ', $pair), array_chunk($args, 2));
        $transport = new StreamTransport(300);
        $runs = new RunStore($data);
        $runner = new Runner($this->store, $runs, $transport, new SiteCheck($transport), new Backups($data, $transport), $this->activity);
        try {
            $run = $runner->create($site, $ids, time(), user: 'cli');
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage() . "\n");
        }
        while ($run->state === Run::RUNNING) {
            $next = $runner->advance($site, $run->id, time());
            if ($next === null) {
                return $this->fail("Somebody else is at this site.\n");
            }
            $run = $next;
            if ($run->waitsForBackup() || $run->unanswered()) {
                sleep(5);
            }
        }
        (new FailureMail($data, $runs, Notifier::mailer(...)))->send($site, $run, 30);
        $this->printRun($run);

        return $run->state === Run::DONE ? 0 : 1;
    }

    private function runs(string $data, string $id): int
    {
        foreach ((new RunStore($data))->of($id) as $run) {
            $this->printRun($run);
        }

        return 0;
    }

    private function tick(string $data, string $id, string $run): int
    {
        $site = $this->store->find($id);
        if ($site === null) {
            return $this->fail("No such site.\n");
        }
        $transport = new StreamTransport();
        (new Runner($this->store, new RunStore($data), $transport, new SiteCheck($transport), new Backups($data, $transport), $this->activity))->tick($site, $run, time(), 'cli');

        return 0;
    }

    private function printRun(Run $run): void
    {
        $this->line("$run->id $run->state" . ($run->ticked === null ? '' : ' (ticked off)') . ($run->byRules ? ' automatically' : ($run->together ? ' started together' : '')));
        if ($run->backupName !== '') {
            $this->line("  backup $run->backupName");
        }
        foreach ($run->items as $item) {
            $this->line("  $item->state  $item->kind $item->id  $item->from -> $item->to");
            foreach ($item->messages as $message) {
                $this->line("      $message");
            }
        }
        foreach ($run->messages as $message) {
            $this->line("  $message");
        }
    }

    private function list(): int
    {
        $this->line(sprintf('%-20s %-14s %-12s %-6s %s', 'SITE', 'STATE', 'SYSTEM', 'PHP', 'PENDING'));
        foreach ($this->store->all() as $site) {
            $reading = $this->store->reading($site->id);
            $inventory = $reading->inventory;
            $state = $reading->state(time());
            $this->line(sprintf(
                '%-20s %-14s %-12s %-6s %s',
                $site->id,
                $state->value,
                $inventory === null ? '-' : "$inventory->system $inventory->version",
                $inventory === null ? '-' : substr($inventory->php, 0, 6),
                Pending::summary($reading, time()),
            ));
        }

        return 0;
    }

    private function show(string $id): int
    {
        if ($this->store->find($id) === null) {
            return $this->fail("No such site.\n");
        }
        $reading = $this->store->reading($id);
        $this->line("$id: {$reading->state(time())->value}" . ($reading->error === '' ? '' : " - $reading->error"));
        $inventory = $reading->inventory;
        if ($inventory === null) {
            return 0;
        }
        foreach ($inventory->problems as $problem) {
            $this->line('problem: ' . self::clean($problem));
        }
        foreach ($inventory->components as $c) {
            if ($c->offered !== null) {
                $kind = Classifier::classify($inventory->system, $c)->value;
                $this->line(self::clean(sprintf('%-8s %-12s %s %s -> %s', $kind, $c->kind, $c->name, $c->installed, $c->offered) . ($c->obtainable ? '' : ' (no package)')));
            }
        }

        return 0;
    }

    private function remove(string $id): int
    {
        if ($this->store->find($id) === null) {
            return $this->fail("No such site.\n");
        }
        if ($this->data !== null && (new RunStore($this->data))->running($id) !== null) {
            return $this->fail("An update of this site is running. Stop it on its page in the web interface, or wait until it has ended.\n");
        }
        $this->store->remove($id);
        $this->line("Removed \"$id\". Switch pairing off on the site too.");

        return 0;
    }

    private function check(?string $id): int
    {
        $sites = $id === null ? $this->store->all() : array_filter([$this->store->find($id)]);
        if ($id !== null && $sites === []) {
            return $this->fail("No such site.\n");
        }
        $code = 0;
        foreach ($sites as $site) {
            $reading = $this->checker->check($site, time());
            if ($reading->failure === null) {
                $this->line("$site->id: read, " . Pending::summary($reading, time()));
            } else {
                $code = 1;
                $this->line("$site->id: {$reading->failure->value} - " . self::clean($reading->error));
            }
        }

        return $code;
    }

    /** For a script before work on the server: only 0 says that nobody is in the way. */
    private function presence(?string $id): int
    {
        $sites = $id === null ? $this->store->all() : array_filter([$this->store->find($id)]);
        if ($id !== null && $sites === []) {
            return $this->fail("No such site.\n");
        }
        // somebody may wait for the answer: a site gets less time than for a reading
        $transport = $this->transport instanceof StreamTransport ? new StreamTransport(PresenceAsker::TIMEOUT) : $this->transport;
        $asker = new PresenceAsker($this->store, $transport);
        $busy = $unknown = false;
        foreach ($sites as $site) {
            try {
                $presence = $asker->ask($site);
            } catch (ReadFailed $e) {
                $unknown = true;
                $this->line("$site->id: unknown - " . self::clean($e->getMessage()));
                continue;
            }
            if ($presence->active === 0) {
                $this->line("$site->id: free");
                continue;
            }
            $busy = true;
            $seen = $presence->last === null ? '' : ', last seen ' . max(0, intdiv(time() - $presence->last, 60)) . ' min ago';
            $this->line("$site->id: $presence->active at work$seen");
        }

        return $busy ? 1 : ($unknown ? 2 : 0);
    }

    private function cron(Cron $cron): int
    {
        $this->line('Call this address every few minutes, behind the address of your installation (keep it secret):');
        $this->line('  ' . $cron->path());
        $last = $cron->lastCall();
        $this->line($last === null ? 'It has not been called yet.' : 'Last call: ' . gmdate('Y-m-d H:i', $last) . ' UTC');

        return 0;
    }

    /** The same work as a call of the address; without a web server's limit, but no longer than such a call. */
    private function cronRun(Cron $cron, string $data): int
    {
        $work = new Tick($data, static fn (int $timeout): StreamTransport => new StreamTransport($timeout));
        $this->line(rtrim($cron->alone(static fn (): string => $work->run(50))));

        return 0;
    }

    private function password(string $data): int
    {
        // typed input is hidden where the terminal allows it
        $typed = stream_isatty($this->in);
        $hide = $typed && PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec');
        if ($typed) {
            fwrite($this->out, $hide ? 'New password: ' : 'New password (it will be visible): ');
        }
        if ($hide) {
            shell_exec('stty -echo');
        }
        $password = rtrim((string) fgets($this->in), "\r\n");
        if ($hide) {
            shell_exec('stty echo');
            $this->line('');
        }
        try {
            (new AccountStore("$data/account.json"))->setPassword(AccountStore::DEFAULT_USER, $password);
        } catch (AccountException $e) {
            return $this->fail($e->getMessage() . "\n");
        }
        // whoever was logged in with the old password is out
        (new Sessions("$data/sessions"))->destroyExcept('');
        $this->line('The password of "' . AccountStore::DEFAULT_USER . '" is set.');

        return 0;
    }

    private function factorOff(string $data): int
    {
        $was = (new TwoFactorStore("$data/two-factor.json"))->disable(AccountStore::DEFAULT_USER);
        (new Sessions("$data/sessions"))->destroyExcept('');
        $this->line($was ? 'The second factor is off. It is set up again at the next login.' : 'The second factor was not on.');

        return 0;
    }

    /**
     * Lists and removes passkeys, for when the web interface cannot be reached (docs/PHASE5.md 3.4). A passkey is made in the browser only.
     *
     * @param list<string> $args
     */
    private function passkeys(string $data, array $args): int
    {
        $store = new PasskeyStore("$data/passkeys.json");
        try {
            if ($args === [] || $args === ['list']) {
                $all = $store->all();
                if ($all === []) {
                    $this->line('No passkeys. The login asks for the password.');

                    return 0;
                }
                $this->line('Passkeys of ' . $store->rpId() . ':');
                foreach ($all as $p) {
                    $this->line(sprintf('  %s  %s  (%s, added %s, %s)', substr(Base64Url::encode($p->credential->id), 0, 8), $p->name,
                        $p->kind(), $p->created, $p->lastUsed === null ? 'not used yet' : 'last used ' . $p->lastUsed));
                }

                return 0;
            }
            if ($args === ['remove-all']) {
                $had = $store->fileExists();
                $count = $store->removeAll();
                (new Sessions("$data/sessions"))->destroyExcept('');
                $this->line($had ? ($count > 0 ? "Removed $count passkey(s)." : 'The file of the passkeys could not be read and is removed.') : 'There were no passkeys.');

                return 0;
            }
            if (count($args) === 2 && $args[0] === 'remove') {
                // by the name, or by how the id starts
                $all = $store->all();
                $found = array_values(array_filter($all, static fn (StoredPasskey $p): bool => $p->name === $args[1]))
                    ?: array_values(array_filter($all, static fn (StoredPasskey $p): bool => $args[1] !== '' && str_starts_with(Base64Url::encode($p->credential->id), $args[1])));
                if (count($found) !== 1) {
                    return $this->fail($found === []
                        ? "No passkey is called \"$args[1]\" or has an id that starts so.\n"
                        : "More than one passkey matches \"$args[1]\"; use more of its id.\n");
                }
                $store->remove($found[0]->credential->id);
                (new Sessions("$data/sessions"))->destroyExcept('');
                $this->line('Removed the passkey "' . $found[0]->name . '".');

                return 0;
            }
        } catch (PasskeyStoreException $e) {
            return $this->fail($e->getMessage() . "\nThe password login is not affected. \"admin passkey remove-all\" removes the file.\n");
        }

        return $this->fail(self::USAGE);
    }

    private function selfCheck(): int
    {
        $this->line(HealthCheck::answer(Version::CURRENT));

        return 0;
    }

    /** @param list<string> $args */
    private function selfUpdate(array $args, string $data): int
    {
        if (!Home::isInstalled() || $this->home === null) {
            return $this->fail("This ThreadCare runs from a clone of its repository. Update it with git pull and composer install.\n");
        }
        $file = $sum = null;
        $check = true;
        $downgrade = $back = false;
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--sha256=')) {
                $sum = substr($arg, 9);
            } elseif ($arg === '--no-check') {
                $check = false;
            } elseif ($arg === '--downgrade') {
                $downgrade = true;
            } elseif ($arg === '--rollback') {
                $back = true;
            } elseif (!str_starts_with($arg, '-') && $file === null) {
                $file = $arg;
            } else {
                return $this->fail(self::USAGE);
            }
        }
        if ($back ? ($file !== null || $sum !== null) : ($file === null || $sum === null)) {
            return $this->fail(self::USAGE);
        }
        $update = new SelfUpdate($this->home, $data, HealthCheck::commandLine($this->home), 3600.0);
        try {
            if ($back) {
                $version = $update->rollback($check);
            } else {
                $update->prepare((string) $file, (string) $sum, $downgrade);
                while (!$update->step()) {
                }
                $version = $update->apply($check);
            }
        } catch (PackageException $e) {
            $this->activity->record('self-update.failed', 'cli', '', ['reason' => $e->getMessage()]);

            return $this->fail($e->getMessage() . "\n");
        }
        $this->line("ThreadCare $version is in place.");

        return 0;
    }

    private function doctor(string $home, string $data): int
    {
        $checks = Preflight::run(Preflight::facts($home, $data), $home, $data);
        foreach ($checks as $check) {
            $mark = match ($check->status) {
                Check::OK => 'ok     ',
                Check::WARNING => 'WARNING',
                default => 'FAILED ',
            };
            $this->line($mark . ' ' . $check->name . ': ' . $check->found);
            if ($check->advice !== '') {
                $this->line('        ' . $check->advice);
            }
        }
        $ready = Preflight::ready($checks);
        $this->line($ready ? 'This host can run ThreadCare.' : 'This host cannot run ThreadCare yet: see what FAILED.');

        return $ready ? 0 : 1;
    }

    private function mailSummary(string $data): int
    {
        $settings = MailSettings::load($data);
        if ($settings === null) {
            return $this->fail("Mail is not set up: see the page \"Mail\" of the web interface.\n");
        }
        try {
            Notifier::mailer($settings, 30)->send(...(new Notifier($data, $this->store, Notifier::mailer(...), new RunStore($data), new Ledger($data, $this->store, Vulnerabilities::sources($data))))->summary(time()));
        } catch (MailFailed $e) {
            $this->line(self::clean($e->getMessage()));

            return 1;
        }
        $this->line('The summary was handed over.');

        return 0;
    }

    /** What a site sends must not steer the terminal. */
    private static function clean(string $text): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', ' ', $text);
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text . "\n");
    }

    private function fail(string $text): int
    {
        fwrite($this->out, $text);

        return 2;
    }
}
