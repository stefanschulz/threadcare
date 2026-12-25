<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Protocol;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Call;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Job;
use ThreadCare\Protocol\JobStore;
use ThreadCare\Tests\Support\TempDirectory;

/** The calls "update" and "status" and the job they are answered with (docs/CONNECTOR.md). */
final class UpdateProtocolTest extends TestCase
{
    use TempDirectory;

    private const ID = 'job-0123456789abcdef';
    private const UPDATE = '{"call":"update","job":"job-0123456789abcdef","kind":"plugin","id":"akismet/akismet.php","from":"5.3","to":"5.4"}';
    private const ANSWER = '{"protocol":1,"job":"job-0123456789abcdef","kind":"plugin","id":"akismet/akismet.php","from":"5.3","to":"5.4",'
        . '"state":"done","step":"","started":1000,"finished":1006,"version":"5.4","messages":["Plugin updated."]}';

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheCallsHaveAFixedForm(): void
    {
        $call = Call::fromJson(self::UPDATE);
        self::assertSame(Call::UPDATE, $call?->name);
        self::assertNotNull($call->job);
        self::assertSame(self::UPDATE, Call::update($call->job));
        self::assertSame('{"call":"status","job":"job-0123456789abcdef"}', Call::status(self::ID));
        self::assertSame(self::ID, Call::fromJson(Call::status(self::ID))?->jobId);
        self::assertSame(Call::INVENTORY, Call::fromJson('{"call":"inventory"}')?->name);
    }

    #[DataProvider('noCalls')]
    public function testWhatIsNoCallIsNothing(string $body): void
    {
        self::assertNull(Call::fromJson($body));
    }

    /** @return iterable<array{string}> */
    public static function noCalls(): iterable
    {
        yield [''];
        yield ['{"call":"delete"}'];
        yield ['{"call":"status","job":"../../etc"}'];
        yield ['{"call":"update","job":"job-0123456789abcdef"}'];
        yield [str_replace('"plugin"', '"package"', self::UPDATE)];
        yield [str_replace('job-0123456789abcdef', 'short', self::UPDATE)];
        yield [str_replace('"5.4"', '5.4', self::UPDATE)];
    }

    public function testAJobHasAFixedForm(): void
    {
        $job = Job::fromJson(self::ANSWER);
        self::assertSame(Job::DONE, $job->state);
        self::assertSame(self::ANSWER, $job->toJson());

        $this->expectException(InvalidArgumentException::class);
        Job::fromJson(str_replace('"done"', '"fine"', self::ANSWER));
    }

    public function testAJobIdRunsOnceAndOneJobRunsAtATime(): void
    {
        $store = new JobStore($this->tempDirectory() . '/jobs');
        $job = new Job(self::ID, 'plugin', 'a/a.php', '1.0', '1.1');
        $other = new Job('other-0123456789abcdef', 'plugin', 'b/b.php', '1.0', '1.1');

        self::assertSame(JobStore::STARTED, $store->start($job, 1000));
        self::assertSame(JobStore::KNOWN, $store->start($job, 1001));
        self::assertSame(JobStore::BUSY, $store->start($other, 1001));
        self::assertSame(Job::RUNNING, $store->find(self::ID)?->state);

        $job->end(Job::DONE, 1005, '1.1');
        $store->save($job);
        self::assertSame(JobStore::STARTED, $store->start($other, 1006));
        self::assertSame(JobStore::KNOWN, $store->start($job, 1007));
        self::assertSame('1.1', $store->find(self::ID)?->version);
        self::assertNull($store->find('unknown-0123456789'));
    }

    public function testAJobWithoutAnEndDoesNotBlockForever(): void
    {
        $store = new JobStore($this->tempDirectory());
        $store->start(new Job(self::ID, 'core', 'wordpress', '7.1', '7.2'), 1000);
        $next = new Job('other-0123456789abcdef', 'core', 'wordpress', '7.1', '7.2');

        self::assertSame(JobStore::STARTED, $store->start($next, 1000 + JobStore::DEAD_AFTER));
        self::assertSame(Job::RUNNING, $store->find(self::ID)?->state, 'nobody knows how it ended');
    }

    public function testTheSitesLimit(): void
    {
        foreach (['patch' => [false, true, true], 'minor' => [false, true, true], 'major' => [false, false, true], 'unknown' => [false, false, true]] as $kind => $expected) {
            self::assertSame($expected, array_map(static fn (string $allows): bool => Allows::permits($allows, $kind), Allows::ALL), $kind);
        }
    }

    public function testAnInventoryMaySayWhatTheSiteAllows(): void
    {
        $read = static fn (array $extra): Inventory => Inventory::fromJson((string) json_encode($extra + [
            'protocol' => 1, 'connector' => '0.3.0', 'system' => 'joomla', 'version' => '5.4.0', 'php' => '8.3.0',
            'memoryLimit' => -1, 'maxExecutionTime' => 0, 'components' => [], 'checkedAt' => null, 'problems' => [],
        ]));

        self::assertNull($read([])->allows);
        self::assertSame('small', $read(['allows' => 'small', 'automatic' => false])->allows);
        self::assertFalse($read(['automatic' => false])->automatic);
        self::assertSame('report', $read(['allows' => 'all of it'])->allows);
        self::assertStringContainsString('"allows":"small","automatic":false,', $read(['allows' => 'small', 'automatic' => false])->toJson());
    }

    public function testANewerVersionThanTheOfferedOneHasArrived(): void
    {
        $job = new Job(str_repeat('a', 16), 'extension', 'plugin:system:x:0', '0.3.0', '0.3.1');

        self::assertFalse($job->reached('0.3.0'));
        self::assertFalse($job->reached(''));
        self::assertTrue($job->reached('0.3.1'));
        self::assertSame([], $job->messages);
        self::assertTrue($job->reached('0.4.0'));
        self::assertSame(['Installed 0.4.0, which is newer than the 0.3.1 that was offered.'], $job->messages);
    }
}
