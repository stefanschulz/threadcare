<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

use InvalidArgumentException;
use ThreadCare\Activity\Activity;
use ThreadCare\Activity\NullActivity;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Signature;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;

/** Reads the inventory of one site and keeps the result. */
final class Checker
{
    private const BODY = '{"call":"inventory"}';

    public function __construct(private readonly SiteStore $store, private readonly Transport $transport, private readonly Activity $activity = new NullActivity())
    {
    }

    public function check(Site $site, int $now): Reading
    {
        $last = $this->store->reading($site->id);
        try {
            $reading = new Reading($now, null, '', $now, $this->inventory($site, $last->inventory?->backend));
        } catch (ReadFailed $e) {
            // what was read before stays, and the state says that it is not current
            $reading = new Reading($now, $e->state, $e->getMessage(), $last->readAt, $last->inventory);
        }
        if ($this->store->find($site->id) === null) {
            // removed while it was read: nothing is kept of it
            return $reading;
        }
        $this->store->saveReading($site->id, $reading);
        // only a change is an event: a site that keeps failing, or answering, says nothing more
        if (($last->failure === null) !== ($reading->failure === null)) {
            $this->activity->record($reading->failure !== null ? 'read.failed' : 'read.recovered', '-', '', ['site' => $site->id, 'name' => $site->name] + ($reading->failure !== null && $reading->error !== '' ? ['reason' => $reading->error] : []));
        }

        return $reading;
    }

    /**
     * WordPress is read in its backend where the connector names it there, since some updaters load only there. The
     * paired address remains the way in, and the way back where the backend does not answer (a security plugin).
     *
     * @throws ReadFailed
     */
    private function inventory(Site $site, ?string $known): Inventory
    {
        $reason = '';
        if ($known !== null) {
            try {
                return $this->ask($site, self::backendUrl($site, $known));
            } catch (ReadFailed $e) {
                // the paired address says whether the site answers at all
                $reason = $e->getMessage();
            }
        }
        $front = $this->ask($site, self::address($site));
        if ($front->backend === null) {
            return $front;
        }
        if ($front->backend !== $known) {
            try {
                return $this->ask($site, self::backendUrl($site, $front->backend));
            } catch (ReadFailed $e) {
                $reason = $e->getMessage();
            }
        }
        $front->problems[] = 'The backend of the site does not answer: updates of plugins that look for them only there may be missing. '
            . "Its answer: $reason";

        return $front;
    }

    /** Where the connector of a site is called: in the backend where it names one, else at the paired address. */
    public static function address(Site $site, ?string $backend = null): string
    {
        if ($backend !== null) {
            return self::backendUrl($site, $backend);
        }

        return isset(parse_url($site->url)['path']) ? $site->url : str_replace('?', '/?', $site->url);
    }

    /** The named path on the paired scheme, host and port: a site cannot send ThreadCare elsewhere. */
    private static function backendUrl(Site $site, string $path): string
    {
        $parts = parse_url($site->url);

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    /** @throws ReadFailed */
    private function ask(Site $site, string $url): Inventory
    {
        $parts = parse_url($url);
        $uri = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        [$status, $body] = $this->transport->post($url, Signature::headers($site->secret, 'POST', $uri, self::BODY), self::BODY);

        if ($status >= 500) {
            throw new ReadFailed(SiteState::Unreachable, "The site answered with an error ($status).");
        }
        if ($status !== 200) {
            throw new ReadFailed(
                SiteState::Refused,
                "The site answered $status: not paired (any more), the connector is off, or the clocks differ by more than "
                    . Signature::WINDOW . ' seconds.'
            );
        }
        try {
            return Inventory::fromJson($body);
        } catch (InvalidArgumentException $e) {
            // its beginning tells what got in the way; written as JSON, so that line breaks and marks can be seen
            throw new ReadFailed(SiteState::Refused, $e->getMessage() . ' It is ' . strlen($body) . ' bytes and begins: '
                . json_encode(mb_scrub(mb_strcut($body, 0, 200, 'UTF-8'), 'UTF-8'), JSON_UNESCAPED_SLASHES));
        }
    }
}
