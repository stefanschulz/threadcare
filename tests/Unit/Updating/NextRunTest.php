<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Timing;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\NextRun;

final class NextRunTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testAfterTheWaitAtTheNextWindowOrNotAtAllAndWhy(): void
    {
        $sites = new SiteStore($this->tempDirectory());
        $site = new Site('a', 'A', 'https://a.example/', str_repeat('c', 64), 'threadsafe:x/y');
        $sites->save($site);
        $sites->saveReading('a', new Reading(1000, null, '', 1000, new Inventory('0.3.2', 'wordpress', '6.5.0', '8.3.0', -1, 0, [
            new Component('plugin', 'one/one.php', 'One', '1.0.0', '1.0.1', true),
        ], 1, [], null, Allows::EVERYTHING)));
        $of = static fn (Site $s, Rules $rules): NextRun => NextRun::of($s, $rules, $sites, new Timing(), [], false, 2000);

        // the window of a new installation opens at 02:00 UTC
        self::assertSame(7200, $of($site, new Rules(true, true, 0))->at);
        self::assertSame(3 * 86400 + 7200, $of($site, new Rules(true, true, 3))->at);
        $held = $of($site->withBackup(''), new Rules(true, true, 0));
        self::assertNull($held->at);
        self::assertSame('No backup source is set.', $held->hold);
    }
}
