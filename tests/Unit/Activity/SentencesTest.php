<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Activity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Activity\Entry;
use ThreadCare\Activity\Sentences;

final class SentencesTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, bool|int|string>, string, string}> */
    public static function entries(): iterable
    {
        yield 'a run by hand' => ['run.start', ['items' => 1], 'Update run started (1 update)', Entry::UPDATES];
        yield 'a run by the rules' => ['run.start', ['by' => 'rules', 'items' => 3], 'Update run started by the rules (3 updates)', Entry::UPDATES];
        yield 'a run together' => ['run.start', ['by' => 'together'], 'Update run started together with other sites', Entry::UPDATES];
        yield 'a failure with its reason' => ['run.failed', ['reason' => 'The site gave no answer'], 'Update run failed: The site gave no answer', Entry::UPDATES];
        yield 'a refused backup' => ['backup.failed', [], 'Backup before the update failed', Entry::UPDATES];
        yield 'a site that fails' => ['read.failed', ['reason' => 'timeout'], 'Site stopped answering: timeout', Entry::SITES];
        yield 'a renamed site' => ['site.rename', ['from' => 'Old'], 'Site renamed from Old', Entry::SITES];
        yield 'the choice of backup' => ['site.update-choice', ['choice' => 'none'], 'Backup before updates set to none', Entry::SITES];
        yield 'the time zone' => ['system.timezone', ['zone' => 'Europe/Berlin'], 'Time zone set to Europe/Berlin', Entry::SYSTEM];
        yield 'mail that failed' => ['mail.failed', ['reason' => 'refused'], 'Mail could not be sent: refused', Entry::SYSTEM];
        yield 'a login by passkey' => ['login', ['via' => 'a passkey'], 'Logged in with a passkey', Entry::LOGIN];
        yield 'a passkey' => ['passkey.add', ['device' => 'Phone'], 'Passkey added: Phone', Entry::LOGIN];
        yield 'a switch' => ['self-update.switch', ['version' => '0.1.0-rc.11'], 'ThreadCare switched to 0.1.0-rc.11', Entry::THREADCARE];
        yield 'the limit' => ['activity.limited', ['of' => 'passkey.failed'], 'More than the allowed number of passkey.failed within an hour; the rest is counted, not written', Entry::SYSTEM];
        yield 'an event of a later release' => ['site.something-new', [], 'site.something-new', Entry::SITES];
    }

    /**
     * @param array<string, bool|int|string> $values
     */
    #[DataProvider('entries')]
    public function testAnEntryIsSaidInWords(string $event, array $values, string $sentence, string $kind): void
    {
        $entry = new Entry(1_800_000_000, $event, 'admin', '', 'blog', 'The blog', $values);

        self::assertSame($sentence, Sentences::of($entry));
        self::assertSame($kind, $entry->kind());
    }

    public function testEveryKindHasAName(): void
    {
        self::assertSame(['updates', 'sites', 'system', 'login', 'threadcare'], array_keys(Entry::KINDS));
    }
}
