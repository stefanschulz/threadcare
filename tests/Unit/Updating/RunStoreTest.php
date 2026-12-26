<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use PHPUnit\Framework\TestCase;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

final class RunStoreTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheNewestRunsStayAndThoseThatStillNeedSomebody(): void
    {
        $runs = new RunStore($this->tempDirectory());
        for ($i = 0; $i < 150; $i++) {
            $run = $this->run_($i);
            // among the oldest: one going, one failed that nobody ticked off, one whose mail has not gone
            [$run->state, $run->ticked, $run->mail] = match ($i) {
                3 => [Run::RUNNING, null, ''],
                5 => [Run::FAILED, null, 'sent'],
                7 => [Run::REFUSED, null, 'due'],
                9 => [Run::FAILED, 1, 'sent'],
                default => [Run::DONE, null, ''],
            };
            $runs->save($run);
        }
        $runs->stop('a', 'r009');

        $runs->prune('a');

        $kept = array_map(static fn (Run $run): string => $run->id, $runs->of('a'));
        self::assertCount(103, $kept);
        self::assertSame(['r149', 'r050'], [$kept[0], $kept[99]]);
        self::assertSame(['r007', 'r005', 'r003'], array_slice($kept, 100));
        self::assertFalse($runs->stopRequested('a', 'r009'), 'its mark goes with it');
    }

    public function testWhoeverHasTheLockOfASiteSeesWhatOthersWrote(): void
    {
        $directory = $this->tempDirectory();
        $mine = new RunStore($directory);
        self::assertSame([], $mine->of('a'));

        (new RunStore($directory))->save($this->run_(1));

        // read once for a request, and anew where it counts
        self::assertSame([], $mine->of('a'));
        self::assertCount(1, (array) $mine->alone('a', static fn (): array => $mine->of('a')));
        (new RunStore($directory))->save($this->run_(2));
        self::assertCount(2, (array) $mine->inTurn('a', static fn (): array => $mine->of('a')));

        // and what it writes itself it sees at once
        $mine->save($this->run_(3));
        self::assertCount(3, $mine->of('a'));
    }

    private function run_(int $i): Run
    {
        return new Run(sprintf('r%03d', $i), 'a', 'none', 1000 + $i, [new Item('extension', 'x', '1.0', '1.1')]);
    }
}
