<?php

declare(strict_types=1);

namespace ThreadCare\Cli;

use InvalidArgumentException;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\Transport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;
use ThreadCare\Update\UpdateKind;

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
                $this->summary($site->id, $state),
            ));
        }

        return 0;
    }

    private function summary(string $id, SiteState $state): string
    {
        $inventory = $this->store->reading($id)->inventory;
        if ($inventory === null) {
            return '-';
        }
        $counts = [];
        foreach ($inventory->components as $component) {
            if ($component->offered !== null) {
                $kind = Classifier::classify($inventory->system, $component)->value;
                $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            }
        }
        $parts = [];
        foreach (UpdateKind::cases() as $kind) {
            if (isset($counts[$kind->value])) {
                $parts[] = "{$counts[$kind->value]} $kind->value";
            }
        }
        $text = implode(', ', $parts);
        if ($state !== SiteState::Fresh) {
            return ($text === '' ? 'unknown' : "$text (old)");
        }
        // a site whose update sources failed may have more than it says
        if ($inventory->problems !== []) {
            return ($text === '' ? 'unknown' : $text) . ' (update check incomplete)';
        }

        return $text === '' ? 'up to date' : $text;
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
                $this->line("$site->id: read, " . $this->summary($site->id, SiteState::Fresh));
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
