<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

use InvalidArgumentException;
use RuntimeException;

/**
 * Unpacks a package of Joomla on a site with Joomla's own extract.php, as Joomla's automated update does it from outside:
 * the second step of a core update (docs/CONNECTOR.md 3a). The address is made from the paired one; the site only hands
 * over the one-time password.
 */
final class JoomlaExtraction
{
    /** More requests than any package needs; a site that never says "done" ends here. */
    private const MAX_STEPS = 1000;

    public function __construct(private readonly Transport $transport)
    {
    }

    public static function address(string $paired): string
    {
        $url = preg_replace('#/index\.php\?threadcare=1$#D', '/administrator/components/com_joomlaupdate/extract.php', $paired, 1, $count);
        if ($url === null || $count !== 1) {
            throw new InvalidArgumentException('Not the address of a Joomla connector.');
        }

        return $url;
    }

    /** @throws RuntimeException|ReadFailed if the package did not get unpacked */
    public function run(string $paired, #[\SensitiveParameter] string $password): void
    {
        $url = self::address($paired);
        $fields = ['password' => $password, 'task' => 'startExtract'];
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $answer = $this->call($url, $fields);
            if (($answer['status'] ?? false) !== true) {
                $message = $answer['message'] ?? null;
                throw new RuntimeException('Joomla could not unpack the package: ' . (is_string($message) ? substr($message, 0, 300) : 'no reason given'));
            }
            if (($answer['done'] ?? false) === true) {
                // removes update.php, which is how the connector sees that the extraction is through
                $this->call($url, ['password' => $password, 'task' => 'finalizeUpdate']);

                return;
            }
            $instance = $answer['instance'] ?? null;
            $fields = ['password' => $password, 'task' => 'stepExtract', 'instance' => is_string($instance) ? $instance : ''];
        }
        throw new RuntimeException('Joomla did not finish unpacking the package.');
    }

    /**
     * @param array<string, string> $fields
     * @return array<mixed>
     */
    private function call(string $url, array $fields): array
    {
        [$status, $body] = $this->transport->post($url, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($fields));
        $answer = json_decode($body, true);
        if ($status !== 200 || !is_array($answer)) {
            throw new RuntimeException("Joomla's extractor answered with status $status and no result.");
        }

        return $answer;
    }
}
