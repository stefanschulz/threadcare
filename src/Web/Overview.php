<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use DateTimeImmutable;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Security\Ledger;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;
use ThreadCare\Update\Connectors;
use ThreadCare\Update\PhpReleases;
use ThreadCare\Update\UpdateKind;
use ThreadCare\Updating\NextRun;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

/**
 * The body of the overview (figures, a filter and one tile for each site) and of the page of a site, which is made of the same
 * parts. The filter needs no script: it is a group of radio
 * buttons that the stylesheet reads, so a new filter needs its rule in app.css.
 */
final class Overview
{
    private const FILTERS = [
        'all' => 'All', 'attention' => 'Attention', 'updates' => 'Updates', 'major' => 'Major', 'current' => 'Up to date',
        'joomla' => 'Joomla', 'wordpress' => 'WordPress',
    ];
    private const SYSTEMS = ['joomla' => 'Joomla', 'wordpress' => 'WordPress'];

    /** @param array<string, int> $vulnerable known vulnerabilities by site */
    public function __construct(private readonly SiteStore $store, private readonly PhpReleases $releases, private readonly string $csrf, private readonly ?RunStore $runs = null, private readonly ?TimingStore $timing = null, private readonly ?string $newer = null, private readonly array $vulnerable = [], private readonly ?Ledger $ledger = null)
    {
    }

    /** What stands level with the title: adding a site, and reading all of them once there are any. */
    public function actions(): string
    {
        $sites = count($this->store->all());
        $read = $sites === 0 ? '' : '<form method="post" action="?page=readall">' . Html::token($this->csrf)
            . '<button data-busy="Reading ' . $sites . ($sites === 1 ? ' site' : ' sites') . '…">Read all</button></form>';

        return '<div class="actions"><a class="button" href="?page=add">Add a site</a>' . $read . '</div>';
    }

    public function render(int $now, ?int $lastCall, string $flash): string
    {
        $tiles = [];
        $count = array_fill_keys(array_keys(self::FILTERS), 0);
        $pending = 0;
        $major = 0;
        foreach ($this->store->all() as $site) {
            $tile = $this->tile($site, $this->store->reading($site->id), $now);
            $tiles[] = $tile;
            foreach ($tile['tags'] as $tag) {
                $count[$tag]++;
            }
            $pending += $tile['pending'];
            $major += $tile['major'];
        }
        // what needs a look first, then the most to do
        usort($tiles, static fn (array $a, array $b): int => [$a['rank'], -$a['pending']] <=> [$b['rank'], -$b['pending']] ?: strnatcasecmp($a['name'], $b['name']));

        $body = $flash . ($this->newer === null ? '' : '<p class="notice warning">ThreadCare ' . Html::e($this->newer) . ' is available: <a href="?page=system&amp;part=update">update</a>.</p>') . ($lastCall === null
            ? '<p class="notice warning">The sites are not read by themselves yet: set up the <a href="?page=system&amp;part=cron">cron address</a>.</p>'
            : '<p class="hint">Last cron call ' . self::ago($now - $lastCall) . '</p>');
        if ($tiles === []) {
            // the tile is for the first site only: later the button at the top is in sight, however many sites there are
            return $body . '<p>No site yet.</p><div class="tiles"><a class="tile new" href="?page=add">+ Add a site</a></div>';
        }

        $body .= '<dl class="stats">' . self::stat('Sites', $count['all']) . self::stat('Need attention', $count['attention'], 'problem')
            . self::stat('Sites with updates', $count['updates'], 'update') . self::stat('Pending updates', $pending)
            . self::stat('Major updates', $major, 'warning') . self::stat('Up to date', $count['current']) . '</dl>';
        $filter = '<div class="filter"><span class="filter-label">Show</span>';
        foreach (self::FILTERS as $key => $label) {
            // the radio buttons stand before the bar and the tiles, so that the stylesheet can reach both from them
            $body .= '<input class="f" type="radio" name="f" id="f-' . $key . '"' . ($key === 'all' ? ' checked' : '') . '>';
            $filter .= '<label for="f-' . $key . '">' . $label . ' <b>' . $count[$key] . '</b></label>';
        }

        return $body . $filter . '</div><div class="tiles">' . implode('', array_column($tiles, 'html')) . '</div>';
    }

    /** The page of a site: its tile, how it is reached, its server, everything installed and the ways to change and remove it. */
    /** @param string $settings the tile about updates: from RunPages */
    public function detail(Site $site, int $now, string $settings = ''): string
    {
        $reading = $this->store->reading($site->id);
        $inventory = $reading->inventory;
        $action = '?page=edit&id=' . $site->id;
        $status = match (true) {
            $reading->failure === SiteState::Unreachable => 'no answer',
            $reading->failure === SiteState::Refused => 'refused',
            $reading->readAt === null => 'not tried yet',
            default => 'works',
        };
        $pairing = Html::e($status) . ' <code>' . Html::e(Pairing::fingerprint($site->secret)) . '</code> ' . Html::pen('pairing', 'Pair again');
        $body = '<div class="tiles two">' . $this->tile($site, $reading, $now, true)['html']
            . self::facts('Connection', [
                'Address' => $site->url,
                'Last attempt' => Html::time($reading->triedAt),
                'Last read' => Html::time($reading->readAt),
                'Updates looked up' => Html::time($inventory?->checkedAt),
            ], '<div><dt>Pairing</dt><dd>' . $pairing . '</dd></div>');
        if ($inventory !== null) {
            $body .= self::facts('Server', [
                'Connector' => Connectors::installed($inventory),
                'Memory limit' => $inventory->memoryLimit < 0 ? 'none' : intdiv($inventory->memoryLimit, 1048576) . ' MB',
                'Time limit' => $inventory->maxExecutionTime > 0 ? "$inventory->maxExecutionTime s" : 'none',
            ]);
        }
        $body .= $settings . '</div>';
        if ($inventory !== null) {
            $items = '';
            $count = 0;
            $core = false;
            foreach (Installed::lines($inventory) as $line) {
                $head = $line['head'];
                $newer = self::newer($inventory->system, $line['offer']);
                // the core is installed once, however many offers there are (WordPress: its branch and a newer release)
                if ($head->kind === 'core' && $core) {
                    // the core stands first: its row takes the first offer there is, a second one goes below
                    if ($head->offered !== null) {
                        $none = '<span></span><span></span></li>';
                        $items = str_ends_with($items, $none) ? substr($items, 0, -strlen($none)) . $newer . '</li>'
                            : substr($items, 0, -strlen('</li>')) . '<span class="more"></span><span class="more"></span>' . $newer . '</li>';
                    }
                    continue;
                }
                $core = $core || $head->kind === 'core';
                $count++;
                $items .= self::installed($inventory->system, $head, $line['offer'], self::parts($inventory->system, $line['open'], $line['folded']));
            }
            $body .= '<section class="tile wide"><header><h2>Installed</h2><span class="badge">' . $count . '</span></header>'
                . '<ul class="installed">' . $items . '</ul></section>';
        }

        $body .= Html::editor('pairing', 'Pair again', $action, '<p>Only if the site moved, or a new pairing was made in its connector.</p>'
            . '<label>New pairing string<textarea name="pairing" rows="4" required autocomplete="off" spellcheck="false"></textarea></label>', $this->csrf);

        return $body . '<section class="tile wide"><header><h2>Remove</h2></header><form method="post" action="?page=remove&amp;id=' . Html::e($site->id) . '">'
            . Html::token($this->csrf) . '<label class="check"><input type="checkbox" name="sure" value="1"> Forget this site, its secret and the history of its updates</label>'
            . '<button class="danger">Remove the site</button></form></section>';
    }

    /** @param array<string, string> $facts */
    private static function facts(string $title, array $facts, string $more = ''): string
    {
        $rows = '';
        foreach ($facts as $label => $value) {
            $rows .= '<div><dt>' . $label . '</dt><dd>' . Html::e($value) . '</dd></div>';
        }

        return '<section class="tile"><header><h2>' . $title . '</h2></header><dl class="rows facts-rows">' . $rows . $more . '</dl></section>';
    }

    /** @return array{name: string, rank: int, tags: list<string>, pending: int, major: int, html: string} */
    private function tile(Site $site, Reading $reading, int $now, bool $detail = false): array
    {
        $state = $reading->state($now);
        $inventory = $reading->inventory;
        $system = $inventory->system ?? '';
        $core = [];
        $extensions = [];
        // a folded group counts as the one line it is
        $active = $inventory === null ? 0 : count(array_filter(Installed::lines($inventory), static fn (array $line): bool => $line['head']->kind !== 'core' && $line['head']->enabled));
        $major = 0;
        $without = 0;
        foreach ($inventory->components ?? [] as $component) {
            if ($component->offered === null) {
                continue;
            }
            $kind = Classifier::classify($system, $component);
            $major += $kind === UpdateKind::Major ? 1 : 0;
            $without += $component->obtainable ? 0 : 1;
            if ($component->kind === 'core') {
                $core[] = [$component, $kind];
            } else {
                $extensions[] = [$component, $kind];
            }
        }
        $offered = count($core) + count($extensions);
        // what cannot be downloaded is not counted as an update that is due
        $pending = $offered - $without;
        $problems = $inventory->problems ?? [];
        $attention = $state !== SiteState::Fresh || $problems !== [];
        [$level, $word, $rank] = match (true) {
            $state === SiteState::Unreachable => ['problem', 'No answer', 0],
            $state === SiteState::Refused => ['problem', 'Refused', 0],
            $state === SiteState::Stale => ['warning', 'Stale', 1],
            $state === SiteState::Never => ['never', 'Never read', 1],
            $problems !== [] => ['warning', 'Incomplete', 1],
            $pending > 0 => ['update', $pending === 1 ? '1 update' : "$pending updates", 2],
            $without > 0 => ['warning', "$without without package", 2],
            default => ['ok', 'Up to date', 3],
        };
        $known = $this->vulnerable[$site->id] ?? 0;
        if ($known > 0) {
            $attention = true;
            if ($level === 'ok') {
                [$level, $word, $rank] = ['warning', 'Vulnerable', 1];
            }
        }
        $blocking = $this->runs?->blocking($site->id);
        if ($blocking !== null) {
            [$level, $word, $rank] = $blocking->state === Run::RUNNING ? ['update', 'Updating', 0] : ['problem', 'Needs you', 0];
            $attention = true;
        }
        $tags = array_keys(array_filter([
            'all' => true, 'attention' => $attention, 'updates' => $offered > 0, 'major' => $major > 0, 'current' => $level === 'ok',
            'joomla' => $system === 'joomla', 'wordpress' => $system === 'wordpress',
        ]));

        $coreOffers = [];
        usort($core, static fn (array $a, array $b): int => version_compare($a[0]->offered ?? '', $b[0]->offered ?? ''));
        foreach ($core as [$component, $kind]) {
            $coreOffers[] = [$component->offered ?? '', $kind->value];
        }
        $version = $inventory === null ? '–' : (self::SYSTEMS[$system] ?? $system) . ' ' . $inventory->version;
        $body = '<dl class="rows">' . self::row('Website', $version, $coreOffers)
            . self::row('PHP', $inventory->php ?? '–', $inventory === null ? [] : $this->releases->offers($inventory->php))
            . self::row('Extensions', $inventory === null ? '–' : "$active active", [])
            . $this->coming($site, $now) . '</dl>';
        if ($extensions !== []) {
            usort($extensions, static fn (array $a, array $b): int => strnatcasecmp($a[0]->name, $b[0]->name));
            $body .= '<ul class="pending">' . implode('', array_map(self::extension(...), $extensions)) . '</ul>';
        }
        if ($reading->failure !== null) {
            $body .= '<p class="note problem">' . Html::e($reading->error) . '</p>';
        }
        foreach ($problems as $problem) {
            $body .= '<p class="note warning">' . Html::e($problem) . '</p>';
        }
        if ($state !== SiteState::Fresh && $reading->readAt !== null) {
            // what stands above is what was true then
            $body .= '<p class="note warning">Last successful read ' . self::ago($now - $reading->readAt) . '.</p>';
        }

        if ($known > 0) {
            $frozen = $this->ledger?->frozenAt();
            $body .= '<p class="note problem"><a href="?page=vulnerabilities">' . $known . ($known === 1 ? ' known vulnerability' : ' known vulnerabilities') . ($frozen ? ', as of ' . gmdate('Y-m-d', $frozen) : '') . '</a></p>';
        }

        $connector = $inventory === null ? '' : Connectors::installed($inventory);
        $newer = $inventory === null ? null : Connectors::newer($system, $connector);
        if ($newer !== null) {
            // no update of the site: the tile keeps its state and counts
            $body .= '<p class="note warning">Connector ' . Html::e($connector) . ' is installed, ' . Html::e($newer) . ' is available: install its archive over it.</p>';
        }

        $id = Html::e($site->id);
        // the way to the updates, off while there is nothing to do there; on the site's page the history is reached, too
        $update = $offered > 0 || $blocking !== null ? '<a class="go" href="?page=updates&amp;id=' . $id . '">Update</a>' : '<span class="go" aria-disabled="true">Update</span>';
        $html = '<article class="tile ' . $level . ' t-' . implode(' t-', $tags) . '" data-state="' . $state->name . '">'
            . '<header><h2>' . ($detail ? 'Status' : Html::e($site->name)) . '</h2><span class="badge ' . $level . '">' . $word . '</span></header>' . $body
            . '<div class="act">' . ($detail ? '' : '<a href="?page=site&amp;id=' . $id . '">Details</a>') . '<form method="post" action="?page=check&amp;id=' . $id . '">'
            . Html::token($this->csrf) . '<button data-busy="Reading…">Read now</button></form>'
            . ($detail && ($this->runs?->of($site->id) ?? []) !== [] ? '<a href="?page=updates&amp;id=' . $id . '">History</a>' : '')
            . $update . '</div></article>';

        return ['name' => $site->name, 'rank' => $rank, 'tags' => $tags, 'pending' => $pending, 'major' => $major, 'html' => $html];
    }

    /** The row of a site with updates and rules that are on: when they run by themselves, or why not. */
    private function coming(Site $site, int $now): string
    {
        $rules = $this->store->rules($site->id);
        if (!$rules->on || $this->runs === null || $this->timing === null) {
            return '';
        }
        $timing = $this->timing->load();
        $next = NextRun::of($site, $rules, $this->store, $timing, $this->runs->of($site->id), $this->runs->blocking($site->id) !== null, $now, $this->ledger?->fixes($site->id) ?? []);
        if ($next->pending === 0) {
            return '';
        }
        $row = static fn (string $value): string => '<div><dt>Automatic</dt>' . $value . '</div>';
        if ($next->at === null) {
            // a reason is a sentence: it takes the room of the offers, too
            return $row('<dd class="why">' . Html::e(match (true) {
                $next->hold !== null => $next->hold,
                $next->taken === 0 => 'The rules take none of these.',
                default => 'The window has no day.',
            }) . '</dd>');
        }
        $when = $next->at === $now ? 'next cron call' : (new DateTimeImmutable("@{$next->at}"))->setTimezone($timing->zone())->format('Y-m-d H:i');
        $part = $next->taken < $next->pending ? "{$next->taken} of {$next->pending}" : '';

        return $row('<dd>' . Html::e($when) . '</dd><dd class="offers"><small>' . $part . '</small></dd>');
    }

    /** @param list<array{string, string}> $offers newer versions and what kind of step each is */
    private static function row(string $label, string $value, array $offers): string
    {
        $newer = '';
        foreach ($offers as [$version, $kind]) {
            $newer .= '<span>' . self::offer($version, $kind) . '</span>';
        }

        return '<div><dt>' . $label . '</dt><dd>' . Html::e($value) . '</dd><dd class="offers">' . $newer . '</dd></div>';
    }

    private static function offer(string $version, string $kind, string $installed = ''): string
    {
        return '<span class="ver">' . Html::e(ltrim("$installed → ")) . Html::e($version) . '</span><span class="badge k-' . $kind . '">' . $kind . '</span>';
    }

    private static function newer(string $system, ?Component $offer): string
    {
        return $offer === null || $offer->offered === null ? '<span></span><span></span>'
            : self::offer($offer->offered, Classifier::classify($system, $offer)->value);
    }

    private static function installed(string $system, Component $head, ?Component $offer, string $parts = ''): string
    {
        // the offer of a package may count otherwise than the component the line is named after
        $package = $offer !== null && $offer !== $head && $offer->installed !== $head->installed ? ', package ' . $offer->installed : '';

        return '<li><span>' . Html::e($head->name) . '<small>' . Html::e($head->kind . $package) . ($head->enabled ? '' : ', disabled') . '</small>'
            . self::hint($offer ?? $head) . '</span><span class="ver">' . Html::e($head->installed) . '</span>' . self::newer($system, $offer) . $parts . '</li>';
    }

    /**
     * @param list<Component> $open with an offer, always seen
     * @param list<Component> $folded
     */
    private static function parts(string $system, array $open, array $folded): string
    {
        $list = static fn (array $parts): string => $parts === [] ? '' : '<ul class="installed parts">'
            . implode('', array_map(static fn (Component $part): string => self::installed($system, $part, $part->offered === null ? null : $part), $parts)) . '</ul>';
        $html = $list($open);
        if ($folded !== []) {
            $html .= '<details><summary>+ ' . count($folded) . (count($folded) === 1 ? ' part' : ' parts') . '</summary>' . $list($folded) . '</details>';
        }

        return $html === '' ? '' : '<div class="of">' . $html . '</div>';
    }

    private static function hint(Component $component): string
    {
        return $component->obtainable ? '' : '<small>no package (licence or download key?)</small>';
    }

    /** @param array{Component, UpdateKind} $update */
    private static function extension(array $update): string
    {
        [$component, $kind] = $update;

        return '<li><span>' . Html::e($component->name) . self::hint($component) . '</span>' . self::offer($component->offered ?? '', $kind->value, $component->installed) . '</li>';
    }

    private static function stat(string $label, int $value, string $kind = ''): string
    {
        return '<div class="stat ' . ($value > 0 ? $kind : '') . '"><dt>' . $label . '</dt><dd>' . $value . '</dd></div>';
    }

    private static function ago(int $seconds): string
    {
        [$number, $unit] = match (true) {
            $seconds < 3600 => [max(0, intdiv($seconds, 60)), 'minute'],
            $seconds < 2 * 86400 => [intdiv($seconds, 3600), 'hour'],
            default => [intdiv($seconds, 86400), 'day'],
        };

        return "$number $unit" . ($number === 1 ? '' : 's') . ' ago';
    }
}
