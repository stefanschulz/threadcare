<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

use InvalidArgumentException;
use ThreadCare\Protocol\Presence;
use ThreadCare\Protocol\Signature;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;

/** Asks a site who is at work on it, now. Nothing of the answer is kept: it is worthless a moment later. */
final class PresenceAsker
{
    /** Seconds a site has, for those who ask while somebody waits. */
    public const TIMEOUT = 10;
    private const BODY = '{"call":"presence"}';

    public function __construct(private readonly SiteStore $store, private readonly Transport $transport) {}

    /** @throws ReadFailed when the site cannot say: its state is then unknown, never free */
    public function ask(Site $site): Presence
    {
        $backend = $this->store->reading($site->id)->inventory?->backend;
        try {
            return $this->at($site, Checker::address($site, $backend));
        } catch (ReadFailed $e) {
            // a backend that is closed to ThreadCare: the connector answers at the paired address too
            if ($backend === null || $e->state === SiteState::Unreachable) {
                throw $e;
            }

            return $this->at($site, Checker::address($site));
        }
    }

    /** @throws ReadFailed */
    private function at(Site $site, string $url): Presence
    {
        $parts = parse_url($url);
        $uri = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        [$status, $body] = $this->transport->post($url, Signature::headers($site->secret, 'POST', $uri, self::BODY), self::BODY);
        if ($status >= 500) {
            throw new ReadFailed(SiteState::Unreachable, "The site answered with an error ($status).");
        }
        if ($status !== 200) {
            throw new ReadFailed(SiteState::Refused, "The site answered $status: its connector is too old to say, or not paired any more.");
        }
        try {
            return Presence::fromJson($body);
        } catch (InvalidArgumentException $e) {
            throw new ReadFailed(SiteState::Refused, $e->getMessage());
        }
    }
}
