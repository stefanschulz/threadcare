<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Web\Sessions;

final class SessionsTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testWhatARequestChangedIsKeptInASessionThatIsStillThere(): void
    {
        $sessions = new Sessions($this->tempDirectory() . '/sessions');
        [$token, $data] = $sessions->create();

        $sessions->update($token, ['flash' => 'Saved.'] + $data);

        self::assertSame('Saved.', $sessions->load($token)['flash'] ?? null);
    }

    public function testAnUpdateDoesNotBringBackASessionThatWasDestroyed(): void
    {
        $sessions = new Sessions($this->tempDirectory() . '/sessions');
        [$token] = $sessions->create();
        $data = $sessions->load($token) ?? [];
        $sessions->destroy($token);

        $sessions->update($token, $data);

        self::assertNull($sessions->load($token));
    }

    public function testNorOneThatEndedWithAllTheOthers(): void
    {
        $sessions = new Sessions($this->tempDirectory() . '/sessions');
        [$token] = $sessions->create();
        [$other] = $sessions->create();
        $data = $sessions->load($token) ?? [];
        self::assertSame(1, $sessions->destroyExcept($other));

        $sessions->update($token, $data);

        self::assertNull($sessions->load($token));
        self::assertNotNull($sessions->load($other));
    }
}
