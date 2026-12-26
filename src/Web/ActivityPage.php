<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use DateTimeImmutable;
use ThreadCare\Activity\ActivityLog;
use ThreadCare\Activity\Entry;
use ThreadCare\Activity\Sentences;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\RunStore;

/** What ThreadCare has done (docs/PHASE6.md 3.4): the whole list under System, and the last few entries for the overview. */
final class ActivityPage
{
    private const int PAGE = 50;
    private const int OVERVIEW = 5;

    public function __construct(
        private readonly ActivityLog $log,
        private readonly SiteStore $sites,
        private readonly TimingStore $timing,
        private readonly RunStore $runs,
        private readonly Request $request,
        private readonly string $csrf,
    ) {
    }

    public function handle(): Response
    {
        $kind = $this->request->query('kind');
        $kind = $kind !== null && isset(Entry::KINDS[$kind]) ? $kind : null;
        $site = $this->request->query('site');
        $site = $site !== null && $site !== '' ? $site : null;
        $entries = $this->log->recent(self::PAGE, $site, $kind);

        $body = Html::systemTabs('activity') . '<p>The last ' . self::PAGE . ' things ThreadCare did or was told to do, the newest first. '
            . 'Reading the sites by the cron address is not listed while it works.</p>' . $this->filter($site, $kind);
        $body .= $entries === []
            ? '<p>' . ($site !== null || $kind !== null ? 'Nothing of this kind has happened yet.' : 'Nothing has happened yet.') . '</p>'
            : '<div class="scroll">' . $this->table($entries, $kind) . '</div>';

        return Html::page('System', $body, $this->csrf, 200, true, 'system');
    }

    /** @return string the last entries for the overview, or an empty text while there are none */
    public function block(): string
    {
        $entries = $this->log->recent(self::OVERVIEW);
        if ($entries === []) {
            return '';
        }

        return '<h2>Recent activity</h2><div class="scroll">' . $this->table($entries, null) . '</div>'
            . '<p><a class="button secondary" href="?page=system&amp;part=activity">See more</a></p>';
    }

    private function filter(?string $site, ?string $kind): string
    {
        $link = static fn (?string $siteId, ?string $kindId, string $label, bool $current): string => '<a href="?page=system&amp;part=activity'
            . ($siteId === null ? '' : '&amp;site=' . rawurlencode($siteId)) . ($kindId === null ? '' : '&amp;kind=' . $kindId) . '"'
            . ($current ? ' aria-current="true"' : '') . '>' . Html::e($label) . '</a>';
        $kinds = [$link($site, null, 'All', $kind === null)];
        foreach (Entry::KINDS as $id => $label) {
            $kinds[] = $link($site, $id, $label, $kind === $id);
        }
        $out = '<p class="filter-links">Show: ' . implode(' · ', $kinds) . '</p>';
        if ($site !== null) {
            $name = $this->sites->find($site)->name ?? $site;
            $out .= '<p class="filter-links">Only ' . Html::e($name) . '. ' . $link(null, $kind, 'All sites', false) . '</p>';
        }

        return $out;
    }

    /** @param list<Entry> $entries */
    private function table(array $entries, ?string $kind): string
    {
        $zone = $this->timing->load()->zone();
        $rows = '';
        foreach ($entries as $e) {
            $when = (new DateTimeImmutable('@' . $e->time))->setTimezone($zone)->format('Y-m-d H:i');
            $who = match ($e->user) {
                '-' => '–',
                'admin' => 'you',
                default => $e->user,
            };
            $bad = str_ends_with($e->event, '.failed') || str_ends_with($e->event, '.refused');
            $text = Html::e(Sentences::of($e));
            $run = $e->run();
            if ($run !== null && $e->site !== null && $this->sites->find($e->site) !== null && $this->runs->find($e->site, $run) !== null) {
                $text .= ' <a href="?page=run&amp;id=' . rawurlencode($e->site) . '&amp;run=' . rawurlencode($run) . '">Details</a>';
            }
            $rows .= '<tr><td class="when">' . Html::e($when) . '</td><td>' . Html::e($who) . '</td><td' . ($bad ? ' class="bad"' : '') . '>' . $text . '</td><td>'
                . $this->site($e, $kind) . '</td></tr>';
        }

        return '<table class="activity"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Site</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    private function site(Entry $e, ?string $kind): string
    {
        if ($e->site === null) {
            return '';
        }
        $current = $this->sites->find($e->site);
        $name = Html::e($e->name ?? $e->site);
        if ($current === null) {
            return $name . ' <small>(removed)</small>';
        }

        return '<a href="?page=site&amp;id=' . rawurlencode($e->site) . '">' . $name . '</a> '
            . '<small><a href="?page=system&amp;part=activity&amp;site=' . rawurlencode($e->site) . ($kind === null ? '' : '&amp;kind=' . $kind) . '">only this</a></small>';
    }
}
