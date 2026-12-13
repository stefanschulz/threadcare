<?php

declare(strict_types=1);

namespace ThreadCare\Cli;

use InvalidArgumentException;
use ThreadCare\Auth\AccountException;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\TwoFactorStore;
use ThreadCare\Mail\MailFailed;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Mail\Notifier;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\Transport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;
use ThreadCare\Update\Pending;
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
        threadcare cron                                      the address to call regularly, and when it was called
        threadcare admin password                            set the password of the web interface (asked for, or from stdin)
        threadcare admin two-factor off                      the way back when the phone is lost
        threadcare mail summary                              send the summary now (set up in the web interface)

        TEXT;

    private readonly Checker $checker;

    /**
     * @param resource $in
     * @param resource $out
     */
    public function __construct(
        private readonly SiteStore $store,
        Transport $transport,
        private $in,
        private $out,
        private readonly ?Cron $cron = null,
        private readonly ?string $data = null,
    ) {
        $this->checker = new Checker($store, $transport);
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

        return match (true) {
            array_slice($args, 0, 2) === ['site', 'add'] && count($args) === 3 => $this->add($args[2], $file),
            $args === ['site', 'list'] => $this->list(),
            array_slice($args, 0, 2) === ['site', 'show'] && count($args) === 3 => $this->show($args[2]),
            array_slice($args, 0, 2) === ['site', 'remove'] && count($args) === 3 => $this->remove($args[2]),
            ($args[0] ?? '') === 'check' && count($args) <= 2 => $this->check($args[1] ?? null),
            $args === ['cron'] && $this->cron !== null => $this->cron($this->cron),
            $args === ['admin', 'password'] && $this->data !== null => $this->password($this->data),
            $args === ['admin', 'two-factor', 'off'] && $this->data !== null => $this->factorOff($this->data),
            $args === ['mail', 'summary'] && $this->data !== null => $this->mailSummary($this->data),
            default => $this->fail(self::USAGE),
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
        $this->line("Added \"$site->id\", fingerprint {$pairing['fingerprint']}.");
        if (str_starts_with($site->url, 'http://')) {
            $this->line('Warning: plain HTTP. What the site answers can be read and forged on the way.');
        }

        return $this->check($site->id);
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
                $this->line(self::clean(sprintf('%-8s %-12s %s %s -> %s', $kind, $c->kind, $c->name, $c->installed, $c->offered)));
            }
        }

        return 0;
    }

    private function remove(string $id): int
    {
        if ($this->store->find($id) === null) {
            return $this->fail("No such site.\n");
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

    private function cron(Cron $cron): int
    {
        $this->line('Call this address every few minutes, behind the address of your installation (keep it secret):');
        $this->line('  ' . $cron->path());
        $last = $cron->lastCall();
        $this->line($last === null ? 'It has not been called yet.' : 'Last call: ' . gmdate('Y-m-d H:i', $last) . ' UTC');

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

    private function mailSummary(string $data): int
    {
        $settings = MailSettings::load($data);
        if ($settings === null) {
            return $this->fail("Mail is not set up: see the page \"Mail\" of the web interface.\n");
        }
        try {
            Notifier::mailer($settings, 30)->send(...(new Notifier($data, $this->store, Notifier::mailer(...)))->summary(time()));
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
