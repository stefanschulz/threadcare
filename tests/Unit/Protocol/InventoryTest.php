<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Protocol;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;

final class InventoryTest extends TestCase
{
    public function testAnInventorySurvivesTheWay(): void
    {
        $sent = new Inventory('0.1.0', 'joomla', '5.4.10', '8.3.0', 134217728, 30, [
            new Component('core', 'joomla', 'Joomla', '5.4.10', '5.4.12', true),
        ], 1800000000, ['update site X failed']);

        self::assertEquals($sent, Inventory::fromJson($sent->toJson()));
    }

    public function testThePackageOfAPartSurvivesTheWayAndAnOlderConnectorSendsNone(): void
    {
        $part = new Component('extension', 'plugin:system:x:0', 'X', '1.0.0', null, true, true, 'package::pkg_x:0');
        self::assertSame('package::pkg_x:0', Component::fromArray($part->toArray())->package);

        $alone = (new Component('extension', 'plugin:system:y:0', 'Y', '1.0.0', null, true))->toArray();
        self::assertArrayNotHasKey('package', $alone);
        self::assertNull(Component::fromArray($alone)->package);

        $this->expectException(InvalidArgumentException::class);
        Component::fromArray(['package' => 268] + $alone);
    }

    public function testAnOfferThatIsNotNewerIsNone(): void
    {
        self::assertNull((new Component('core', 'joomla', 'Joomla', '5.4.12', '5.4.12', true))->offered);
        self::assertNull((new Component('plugin', 'a', 'A', '2.0', '1.9', true))->offered);
        self::assertSame('6.9', (new Component('translation', 'core:de_DE', 'German', '6.9', '6.9', true))->offered);
    }

    /** @return iterable<string, array{string}> */
    public static function bad(): iterable
    {
        $good = '"protocol":1,"connector":"1","system":"joomla","version":"5","php":"8","memoryLimit":-1,'
            . '"maxExecutionTime":0,"checkedAt":null,"problems":[]';
        yield 'not JSON' => ['<html>'];
        yield 'other protocol' => ['{"protocol":2}'];
        yield 'no components' => ['{' . $good . '}'];
        yield 'wrong component' => ['{' . $good . ',"components":[{"kind":"virus"}]}'];
    }

    #[DataProvider('bad')]
    public function testWhatASiteSendsIsChecked(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        Inventory::fromJson($json);
    }

    public function testTheBackendIsAPathOnTheSameHostOrNothing(): void
    {
        $read = static function (string $backend): ?string {
            $json = json_encode(['protocol' => 1, 'connector' => '0.2.0', 'system' => 'wordpress', 'version' => '7.0', 'php' => '8.3.0',
                'memoryLimit' => -1, 'maxExecutionTime' => 0, 'components' => [], 'checkedAt' => null, 'problems' => [], 'backend' => $backend]);

            return Inventory::fromJson((string) $json)->backend;
        };

        self::assertSame('/blog/wp-admin/admin-ajax.php?action=threadcare', $read('/blog/wp-admin/admin-ajax.php?action=threadcare'));
        foreach (['//evil.example/admin-ajax.php?action=threadcare', 'https://evil.example/admin-ajax.php?action=threadcare',
            '@evil.example/admin-ajax.php?action=threadcare', '/admin-ajax.php?action=other', "/admin-ajax.php?action=threadcare\n"] as $bad) {
            self::assertNull($read($bad), $bad);
        }
    }
}
