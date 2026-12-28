<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use RuntimeException;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\Choice;
use ThreadCare\Updating\Hindrance;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

/**
 * All pending updates of all sites on one page, to choose from across sites (docs/PHASE3C.md 2.1 and 2.2). What may be
 * chosen is {@see Choice}'s answer, the same as on the page of a site.
 */
final class UpdatesPage
{
    /** What the quick choices tick, by the kinds of update. */
    private const PICKS = ['patch' => ['patch'], 'minor' => ['patch', 'minor']];

    /** Numbers the boxes of the page: the request holds a field for each. */
    private int $field = 0;

    public function __construct(
        private readonly SiteStore $store,
        private readonly RunStore $runs,
        private readonly RunPages $updates,
        private readonly Request $request,
        private readonly string $csrf,
    ) {
    }

    public function render(string $flash): string
    {
        $pick = (string) $this->request->post('pick');
        // a stray Enter keeps what is ticked
        $pick = $pick === 'keep' ? '' : $pick;
        $ticked = $pick === '' ? $this->selected() : [];
        $blocks = '';
        foreach ($this->sites() as [$site, $choice]) {
            $blocks .= $this->block($site, $choice, $pick, $ticked);
        }
        $head = $flash
            . ($this->going() === [] ? '' : '<form method="post" action="?page=stopall">' . Html::token($this->csrf) . '<button class="danger">Stop all waiting updates</button></form>');
        if ($blocks === '') {
            return $head . '<p>No site has a pending update.</p>';
        }

        return $head
            . '<form method="post" action="?page=pending">' . Html::token($this->csrf)
            // Enter in the page must not do a quick choice or start anything
            . '<button hidden name="pick" value="keep" tabindex="-1" aria-hidden="true"></button>'
            . '<div class="bulk quick"><span>Select:</span><button name="pick" value="patch">patches</button><button name="pick" value="minor">patches and minor</button>'
            . '<button name="pick" value="none">none</button></div>'
            . $blocks
            . '<div class="bulk"><button formaction="?page=review">Review the selection</button></div></form>';
    }

    /**
     * What the selection comes to, for the page of confirmation; the status is 400 when nothing is selected.
     *
     * @return array{string, int} the body of the page, and its status
     */
    public function review(): array
    {
        $rows = '';
        $hidden = '';
        $n = 0;
        $selected = $this->selected();
        $asked = [];
        foreach ($this->sites() as [$site]) {
            if (($selected[$site->id] ?? []) !== []) {
                $asked[] = $site;
            }
        }
        $there = $this->updates->presenceStatement($asked);
        foreach ($this->sites() as [$site, $choice]) {
            $list = '';
            foreach ($choice->options as $option) {
                $inventory = $this->store->reading($site->id)->inventory;
                if ($inventory !== null && in_array($option->key(), $selected[$site->id] ?? [], true) && $choice->has($option->key())) {
                    $list .= '<li>' . RunPages::component($inventory, $option->component) . '</li>';
                    $hidden .= '<input type="hidden" name="u' . $n++ . '" value="' . Html::e($site->id . '|' . $option->version()) . '">';
                }
            }
            if ($list !== '') {
                $rows .= '<section class="tile wide"><header><h2>' . Html::e($site->name) . '</h2></header><ul class="choose">' . $list . '</ul>' . $this->updates->backupStatement($site) . ($there[$site->id] ?? '') . '</section>';
            }
        }
        if ($rows === '') {
            return ['<p>Nothing is selected.</p><p><a href="?page=pending">Back</a></p>', 400];
        }

        return ['<p>These are updated, one run for each site and the components of a site one after the other:</p>' . $rows
            . '<form method="post" action="?page=startall">' . Html::token($this->csrf) . $hidden
            . '<button data-busy="Starting…">Update now</button></form><p><a href="?page=pending">Do not update</a></p>', 200];
    }

    /** Starts one run for each site that has something chosen; says what came of it. */
    public function start(): Notice
    {
        $sites = [];
        foreach ($this->sites() as [$site, $choice]) {
            $sites[$site->id] = [$site, $choice];
        }
        $started = 0;
        $problems = [];
        foreach ($this->selected() as $id => $keys) {
            [$site, $choice] = $sites[$id] ?? [null, null];
            $found = $site ?? $this->store->find($id);
            $name = $found->name ?? 'A site';
            $changed = $found === null ? null : Choice::changed($this->store->reading($found->id)->inventory, $keys);
            if ($changed !== null) {
                $problems[] = "$name: $changed";
                continue;
            }
            $keys = $choice === null ? [] : array_values(array_filter($keys, static fn (string $k): bool => $choice->has($k)));
            if ($site === null || $keys === []) {
                // it changed since the page of confirmation
                $problems[] = "$name: nothing of what was chosen can be updated any more.";
                continue;
            }
            try {
                $this->updates->runner()->create($site, $keys, time(), together: true, address: $this->request->remoteAddress, confirmed: true);
                $started++;
            } catch (RuntimeException $e) {
                $problems[] = "$name: " . $e->getMessage();
            }
        }

        $said = ($started === 0 ? 'Nothing was started.' : ($started === 1 ? '1 run was started.' : "$started runs were started.") . ' The cron address goes on with them; this page follows them.')
            . ($problems === [] ? '' : ' ' . implode(' ', $problems));

        return match (true) {
            $started === 0 => Notice::error($said),
            $problems !== [] => Notice::warning($said),
            default => Notice::ok($said),
        };
    }

    /** Asks every run that is going to stop; returns what to say about it. */
    public function stopAll(): Notice
    {
        $going = $this->going();
        foreach ($going as [$site, $run]) {
            $this->updates->runner()->stop($site, $run->id, address: $this->request->remoteAddress);
        }

        return $going === [] ? Notice::warning('No run is going.') : Notice::ok('Nothing further is started. What is being updated is finished first.');
    }

    /** @return list<array{Site, Run}> the runs going on any site, also on one with nothing else pending */
    private function going(): array
    {
        $going = [];
        foreach ($this->store->all() as $site) {
            $run = $this->runs->blocking($site->id);
            if ($run !== null && $run->state === Run::RUNNING) {
                $going[] = [$site, $run];
            }
        }

        return $going;
    }

    /** Whether a run of a listed site is going. */
    public function running(): bool
    {
        foreach ($this->sites() as [, $choice]) {
            if ($choice->blocking?->state === Run::RUNNING) {
                return true;
            }
        }

        return false;
    }
    /** @return list<array{Site, Choice}> the sites that have a pending update: held ones first, then those with most */
    private function sites(): array
    {
        $found = [];
        foreach ($this->store->all() as $site) {
            $choice = Choice::of($site, $this->store->reading($site->id), $this->runs->blocking($site->id));
            if ($choice->hindrance !== Hindrance::Nothing) {
                $found[] = [$site, $choice];
            }
        }
        usort($found, static function (array $a, array $b): int {
            return [(int) ($b[1]->blocking !== null), count($b[1]->options)] <=> [(int) ($a[1]->blocking !== null), count($a[1]->options)]
                ?: strnatcasecmp($a[0]->name, $b[0]->name);
        });

        return $found;
    }

    /**
     * What is ticked, by site: a field each, "site|kind id".
     *
     * @return array<string, list<string>>
     */
    private function selected(): array
    {
        $selected = [];
        foreach ($this->request->post as $name => $value) {
            if (preg_match('/^u\d+$/D', (string) $name) === 1 && str_contains($value, '|')) {
                [$site, $key] = explode('|', $value, 2);
                $selected[$site][] = $key;
            }
        }

        return $selected;
    }

    /** @param array<string, list<string>> $ticked */
    private function block(Site $site, Choice $choice, string $pick, array $ticked): string
    {
        $name = Html::e($site->name);
        $head = '<header><h2><a href="?page=site&amp;id=' . Html::e($site->id) . '">' . $name . '</a></h2></header>';
        $why = match ($choice->hindrance) {
            Hindrance::Blocked => $this->blockedText($site, $choice->blocking),
            Hindrance::OldConnector => '<p class="notice warning">The connector of this site is too old to update. Install its newest version.</p>',
            Hindrance::NoBackup => '<p class="notice warning">No backup source is chosen. <a href="?page=site&amp;id=' . Html::e($site->id) . '">Choose one on the site’s page</a>, in the box <em>Updates</em>.</p>',
            default => '',
        };
        $inventory = $this->store->reading($site->id)->inventory;
        $rows = '';
        foreach ($choice->options as $option) {
            $on = $choice->hindrance === null && $option->allowed && match ($pick) {
                '' => in_array($option->key(), $ticked[$site->id] ?? [], true),
                'patch', 'minor' => in_array($option->kind, self::PICKS[$pick], true),
                default => false,
            };
            $box = $choice->hindrance === null && $option->allowed
                ? '<input type="checkbox" name="u' . $this->field++ . '" value="' . Html::e($site->id . '|' . $option->key()) . '"' . ($on ? ' checked' : '') . '> '
                : '<input type="checkbox" disabled> ';
            $rows .= '<li><label class="check">' . $box . ($inventory === null ? '' : RunPages::component($inventory, $option->component)) . '</label>'
                . ($choice->hindrance === null && !$option->allowed ? '<small>' . Html::e($option->why) . '</small>' : '') . '</li>';
        }

        return '<section class="tile wide">' . $head . $why . '<ul class="choose">' . $rows . '</ul></section>';
    }

    private function blockedText(Site $site, ?Run $run): string
    {
        $done = $run === null ? 0 : count(array_filter($run->items, static fn (Item $i): bool => !in_array($i->state, [Item::WAITING, Item::RUNNING], true)));
        $text = $run?->state === Run::RUNNING
            ? 'An update of this site is running: ' . $done . ' of ' . count($run->items) . ' components done.'
            : 'An update failed and waits for you.';

        return '<p class="notice warning">' . $text . ' <a href="?page=run&amp;id=' . Html::e($site->id) . ($run === null ? '' : '&amp;run=' . Html::e($run->id)) . '">Show it</a></p>';
    }
}
