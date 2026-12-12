<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Update\Classifier;
use ThreadCare\Update\UpdateKind;

final class ClassifierTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, UpdateKind}> */
    public static function cases(): iterable
    {
        yield 'patch' => ['joomla', 'core', '5.4.10', '5.4.12', UpdateKind::Patch];
        yield 'minor' => ['joomla', 'core', '5.3.0', '5.4.0', UpdateKind::Minor];
        yield 'major' => ['joomla', 'core', '5.4.12', '6.0.0', UpdateKind::Major];
        yield 'WordPress core release' => ['wordpress', 'core', '6.8.3', '6.9', UpdateKind::Major];
        yield 'WordPress core maintenance' => ['wordpress', 'core', '6.9', '6.9.1', UpdateKind::Patch];
        yield 'WordPress plugin' => ['wordpress', 'plugin', '5.6', '5.7.2', UpdateKind::Minor];
        yield 'fourth number' => ['joomla', 'extension', '1.2.3', '1.2.3.1', UpdateKind::Patch];
        yield 'suffix' => ['joomla', 'extension', '1.2.3', '1.3.0-beta1', UpdateKind::Unknown];
        yield 'a date' => ['joomla', 'extension', '2025.01', '2026.01', UpdateKind::Unknown];
        yield 'nothing installed' => ['joomla', 'extension', '', '1.0', UpdateKind::Unknown];
        yield 'translation' => ['wordpress', 'translation', '', '6.9', UpdateKind::Patch];
    }

    #[DataProvider('cases')]
    public function testTheKind(string $system, string $kind, string $installed, string $offered, UpdateKind $expected): void
    {
        self::assertSame($expected, Classifier::classify($system, new Component($kind, 'x', 'X', $installed, $offered, true)));
    }
}
