<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Mail\Notifier;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;

/** The summary arrives in the Mailpit of the stack. */
final class MailpitTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheSummaryArrives(): void
    {
        if (@file_get_contents('http://mailpit:8025/api/v1/info') === false) {
            self::markTestSkipped('Mailpit is not running');
        }
        $data = $this->tempDirectory();
        $to = 'stack-' . bin2hex(random_bytes(6)) . '@example.org';
        (new MailSettings($to, 'threadcare@example.org', 'smtp', 'mailpit', 1025, 'none'))->save($data);

        $result = (new Notifier($data, new SiteStore($data), Notifier::mailer(...)))->run(time(), true, 10);

        self::assertSame('sent', $result);
        $found = json_decode((string) file_get_contents('http://mailpit:8025/api/v1/search?query=' . rawurlencode("to:$to")), true);
        self::assertIsArray($found);
        self::assertSame('ThreadCare: no site is paired', $found['messages'][0]['Subject'] ?? null);
    }
}
