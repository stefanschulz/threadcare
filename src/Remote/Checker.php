<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

use InvalidArgumentException;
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

    public function __construct(private readonly SiteStore $store, private readonly Transport $transport)
    {
    }

    public function check(Site $site, int $now): Reading
    {
        $last = $this->store->reading($site->id);
        try {
            $reading = new Reading($now, null, '', $now, $this->inventory($site));
        } catch (ReadFailed $e) {
            // what was read before stays, and the state says that it is not current
            $reading = new Reading($now, $e->state, $e->getMessage(), $last->readAt, $last->inventory);
        }
        $this->store->saveReading($site->id, $reading);

        return $reading;
    }

    private function inventory(Site $site): Inventory
    {
        $parts = parse_url($site->url);
        $uri = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $url = isset($parts['path']) ? $site->url : str_replace('?', '/?', $site->url);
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
            throw new ReadFailed(SiteState::Refused, $e->getMessage());
        }
    }
}
