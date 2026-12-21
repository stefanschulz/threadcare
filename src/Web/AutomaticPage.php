<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\Activity;
use ThreadCare\Activity\NullActivity;
use DateTimeZone;
use ThreadCare\Rules\Timing;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\SiteStore;

/** The part "Automatic" of the page System: what the rules of all sites share. For a logged-in administrator only. */
final class AutomaticPage
{
    public function __construct(
        private readonly SiteStore $sites,
        private readonly TimingStore $timing,
        private readonly Cron $cron,
        private readonly Request $request,
        private readonly string $csrf,
        private readonly Activity $activity = new NullActivity(),
    ) {
    }

    public function handle(): Response
    {
        if (!$this->request->isPost()) {
            return $this->page('', '', 200);
        }
        $zone = (string) $this->request->post('zone');
        $window = WindowForm::read($this->request);
        if (!Timing::isZone($zone) || $window === null) {
            return $this->page('Choose a time zone, at least one day and both times.', '', 400);
        }
        $this->timing->save(new Timing($zone, $window));
        $this->activity->record('system.timezone', 'admin', $this->request->remoteAddress, ['zone' => $zone]);

        return $this->page('', 'Saved.', 200);
    }

    /** What to say when the cron address is called too rarely for the narrowest window. */
    public static function cronHint(SiteStore $sites, TimingStore $timing, Cron $cron): string
    {
        $gap = $cron->gap();
        if ($gap === null) {
            return '';
        }
        $all = $timing->load();
        $narrowest = null;
        foreach ($sites->all() as $site) {
            $rules = $sites->rules($site->id);
            if ($rules->on) {
                $narrowest = min($narrowest ?? PHP_INT_MAX, $all->windowFor($rules)->length());
            }
        }

        return $narrowest === null || $gap <= $narrowest ? '' : '<p class="notice warning">The last two cron calls were ' . (int) round($gap / 60)
            . ' minutes apart, and a window lasts ' . (int) ($narrowest / 60) . ' minutes: it can be missed. Call more often.</p>';
    }

    private function page(string $error, string $ok, int $status): Response
    {
        $timing = $this->timing->load();
        $zones = '';
        foreach (DateTimeZone::listIdentifiers() as $zone) {
            $zones .= '<option' . ($zone === $timing->zone ? ' selected' : '') . '>' . Html::e($zone) . '</option>';
        }
        $body = Html::systemTabs('automatic') . Html::notice($error) . Html::notice($ok, 'ok') . self::cronHint($this->sites, $this->timing, $this->cron)
            . '<p>ThreadCare updates a site by itself only where automatic updates are turned on, on the site’s page. What holds for all of them is set here.</p>'
            . '<form method="post" action="?page=system&amp;part=automatic">' . Html::token($this->csrf)
            . '<label>Time zone <select name="zone">' . $zones . '</select></label>'
            . '<h2>Window of sites without their own</h2>' . WindowForm::fields($timing->window)
            . '<div class="row"><button>Save</button></div></form>';

        return Html::page('System', $body, $this->csrf, $status, true, 'system');
    }
}
