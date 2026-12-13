<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Remote;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ThreadCare\Protocol\Job;
use ThreadCare\Remote\JoomlaExtraction;
use ThreadCare\Remote\Transport;

final class JoomlaExtractionTest extends TestCase
{
    public function testTheAddressComesFromThePairedOne(): void
    {
        self::assertSame(
            'https://a.example/sub/administrator/components/com_joomlaupdate/extract.php',
            JoomlaExtraction::address('https://a.example/sub/index.php?threadcare=1')
        );
        $this->expectException(InvalidArgumentException::class);
        JoomlaExtraction::address('https://a.example/?threadcare=1');
    }

    public function testItRunsStepByStepAndSaysWhenItIsThrough(): void
    {
        $transport = $this->transport(['{"status":true,"done":false,"instance":"abc"}', '{"status":true,"done":true}', '{"status":true}']);
        (new JoomlaExtraction($transport))->run('http://a/index.php?threadcare=1', 'secret');

        self::assertSame([
            'password=secret&task=startExtract',
            'password=secret&task=stepExtract&instance=abc',
            'password=secret&task=finalizeUpdate',
        ], $transport->sent);
    }

    public function testARefusalStopsIt(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid login');
        (new JoomlaExtraction($this->transport(['{"status":false,"message":"Invalid login"}'])))->run('http://a/index.php?threadcare=1', 'x');
    }

    public function testWhatAJobHandsOverGoesWithItsEnd(): void
    {
        $job = new Job('job-0123456789abcdef', 'core', 'joomla', '5.4.10', '5.4.12');
        $job->handover = ['password' => 'secret'];
        self::assertSame(['password' => 'secret'], Job::fromJson($job->toJson())->handover);

        $job->end(Job::DONE, 1, '5.4.12');
        self::assertStringNotContainsString('secret', $job->toJson());
    }

    /**
     * @param list<string> $answers
     * @return Transport&object{sent: list<string>}
     */
    private function transport(array $answers): Transport
    {
        return new class ($answers) implements Transport {
            /** @var list<string> */
            public array $sent = [];

            /** @param list<string> $answers */
            public function __construct(private array $answers)
            {
            }

            public function post(string $url, array $headers, string $body): array
            {
                $this->sent[] = $body;

                return [200, (string) array_shift($this->answers)];
            }
        };
    }
}
