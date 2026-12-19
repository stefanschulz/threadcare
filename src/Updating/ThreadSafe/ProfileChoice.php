<?php

declare(strict_types=1);

namespace ThreadCare\Updating\ThreadSafe;

use ThreadCare\Site\Site;

/**
 * The profiles of ThreadSafe as offered for one site: those that look like this site first, those another site has last, so
 * that one is found among many.
 */
final readonly class ProfileChoice
{
    /**
     * @param string $setting the backup setting that chooses the profile
     * @param string $label its name, with the connection only if there is more than one
     * @param string $about the address or path the profile backs up
     * @param list<string> $usedBy names of the other sites that have it
     */
    private function __construct(public string $setting, public string $label, public string $about, public bool $suggested, public array $usedBy)
    {
    }

    /**
     * @param list<Connection> $connections
     * @param list<Site> $sites all sites
     * @return list<self> suggested ones, then free ones, then used ones; each by name
     */
    public static function for(Site $site, array $connections, array $sites): array
    {
        $choices = [];
        foreach ($connections as $connection) {
            foreach ($connection->profiles as $profile) {
                $setting = ThreadSafeBackups::setting($connection->id, $profile['id']);
                $usedBy = [];
                foreach ($sites as $other) {
                    if ($other->id !== $site->id && $other->backup === $setting) {
                        $usedBy[] = $other->name;
                    }
                }
                $label = $profile['name'] . (count($connections) > 1 ? " ($connection->id)" : '');
                $choices[] = new self($setting, $label, $profile['site'], $usedBy === [] && self::looksLike($site, $profile), $usedBy);
            }
        }
        usort($choices, static fn (self $a, self $b): int => [!$a->suggested, $a->usedBy !== [], strtolower($a->label)] <=> [!$b->suggested, $b->usedBy !== [], strtolower($b->label)]);

        return $choices;
    }

    /** @param array{id: string, name: string, site: string} $profile */
    private static function looksLike(Site $site, array $profile): bool
    {
        if (strcasecmp(trim($profile['name']), trim($site->name)) === 0) {
            return true;
        }
        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($site->url, PHP_URL_HOST))) ?? '';
        if ($host === '') {
            return false;
        }
        // the host as a whole: example.org is neither blog.example.org nor example.org.uk
        $whole = '/(?<![a-z0-9.-])(?:www\.)?' . preg_quote($host, '/') . '(?![a-z0-9-]|\.[a-z0-9])/i';

        return preg_match($whole, $profile['site']) === 1 || preg_match($whole, $profile['name']) === 1;
    }
}
