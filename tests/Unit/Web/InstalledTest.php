<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Web\Installed;

final class InstalledTest extends TestCase
{
    public function testAPackageWithOneComponentIsOneLineUnderItsName(): void
    {
        $lines = Installed::lines(self::inventory(
            self::one('package::pkg_x:0', 'X package', '1.0', '1.1'),
            self::one('component::com_x:1', 'X', '5.2', null, 'package::pkg_x:0'),
            self::one('plugin:system:anything:0', 'System - X', '1.0', null, 'package::pkg_x:0'),
        ));

        self::assertCount(1, $lines);
        self::assertSame('X', $lines[0]['head']->name);
        self::assertSame('1.1', $lines[0]['offer']?->offered);
        self::assertSame(['System - X'], self::names($lines[0]['folded']));
        self::assertSame([], $lines[0]['open']);
    }

    public function testAPackageWithoutASingleComponentKeepsItsOwnName(): void
    {
        $lines = Installed::lines(self::inventory(
            self::one('package::pkg_y:0', 'Y package', '2.0'),
            self::one('plugin:system:a:0', 'A', '2.0', null, 'package::pkg_y:0'),
            self::one('module::mod_b:0', 'B', '2.0', null, 'package::pkg_y:0'),
        ));

        self::assertCount(1, $lines);
        self::assertSame('Y package', $lines[0]['head']->name);
        self::assertSame(['A', 'B'], self::names($lines[0]['folded']));
    }

    public function testWithoutAPackageASharedNameOrFolderGroups(): void
    {
        $lines = Installed::lines(self::inventory(
            self::one('component::com_convert:1', 'Convert', '5.0'),
            self::one('module::mod_convert:0', 'Convert module', '1.0'),
            self::one('plugin:system:convert:0', 'Convert system', '1.0'),
            self::one('plugin:convert:mail:0', 'Convert mail', '1.0'),
            self::one('plugin:system:other:0', 'Other', '1.0'),
            // its package is not among them
            self::one('module::mod_lost:0', 'Lost', '1.0', null, 'package::pkg_gone:0'),
        ));

        self::assertSame(['Convert', 'Lost', 'Other'], array_map(static fn (array $l): string => $l['head']->name, $lines));
        self::assertSame(['Convert mail', 'Convert module', 'Convert system'], self::names($lines[0]['folded']));
    }

    public function testWithoutThePackageFieldAPackageIsFoundByItsName(): void
    {
        // as a connector before 0.6.0 sends it: no part names its package
        $lines = Installed::lines(self::inventory(
            self::one('package::pkg_x:0', 'X Extension Package', '3.0', '3.1'),
            self::one('component::com_x:1', 'X Editor', '3.0'),
            self::one('plugin:editors:x:0', 'Editor - X', '3.0'),
            self::one('package::pkg_link:0', 'Link', '2.0'),
            self::one('plugin:system:link:0', 'System - Link', '2.0'),
            self::one('package::pkg_de-DE:0', 'German Language Pack', '6.0'),
            self::one('language::de-DE:0', 'German (DE)', '6.0'),
            self::one('language::de-DE:1', 'German (DE)', '6.0'),
        ));

        self::assertSame(['German Language Pack', 'Link', 'X Editor'], array_map(static fn (array $l): string => $l['head']->name, $lines));
        $lines = array_slice($lines, 1);
        self::assertSame(['System - Link'], self::names($lines[0]['folded']));
        self::assertSame(['Editor - X'], self::names($lines[1]['folded']));
        self::assertSame('3.1', $lines[1]['offer']?->offered);
    }

    public function testTwoOfOneNameAndVersionAreOneLine(): void
    {
        $lines = Installed::lines(self::inventory(
            self::one('library::syw:0', 'Library', '2.7.1'),
            self::one('file::file_other:0', 'Library', '2.7.1', '2.8'),
            self::one('file::file_old:0', 'Strapper', '1.0'),
            self::one('file::file_new:0', 'Strapper', '2.0'),
        ));

        self::assertSame(['Library', 'Strapper', 'Strapper'], array_map(static fn (array $l): string => $l['head']->name, $lines));
        self::assertSame('2.8', $lines[0]['offer']?->offered);
        self::assertSame(['Library'], self::names($lines[0]['folded']));
    }

    public function testAPartWithAnOfferIsNeverFolded(): void
    {
        $lines = Installed::lines(self::inventory(
            self::one('package::pkg_x:0', 'X package', '1.0', '1.1'),
            self::one('component::com_x:1', 'X', '1.0', '1.0.5', 'package::pkg_x:0'),
            self::one('plugin:content:x:0', 'Content X', '1.0', '1.0.1', 'package::pkg_x:0'),
            self::one('plugin:system:x:0', 'System X', '1.0', null, 'package::pkg_x:0'),
        ));

        // the package's offer stands in the line, that of its component beside it
        self::assertSame('1.1', $lines[0]['offer']?->offered);
        self::assertSame(['Content X', 'X'], self::names($lines[0]['open']));
        self::assertSame(['System X'], self::names($lines[0]['folded']));
    }

    public function testAnOfferOfTheComponentAloneStandsInTheLine(): void
    {
        $lines = Installed::lines(self::inventory(
            self::one('package::pkg_x:0', 'X package', '1.0'),
            self::one('component::com_x:1', 'X', '1.0', '1.2', 'package::pkg_x:0'),
        ));

        self::assertSame('1.2', $lines[0]['offer']?->offered);
        self::assertSame([], $lines[0]['open']);
        self::assertSame([], $lines[0]['folded']);
    }

    public function testWordPressHasNoGroups(): void
    {
        $inventory = new Inventory('0.7.0', 'wordpress', '7.1', '8.3.0', -1, 0, [
            new Component('plugin', 'x/x.php', 'X', '1.0', null, true),
            new Component('theme', 'x', 'X theme', '1.0', null, true),
        ], 1000, []);

        self::assertCount(2, Installed::lines($inventory));
    }

    private static function one(string $id, string $name, string $installed, ?string $offered = null, ?string $package = null): Component
    {
        return new Component('extension', $id, $name, $installed, $offered, true, true, $package);
    }

    private static function inventory(Component ...$components): Inventory
    {
        return new Inventory('0.6.0', 'joomla', '6.0.0', '8.3.0', -1, 0, array_values($components), 1000, []);
    }

    /**
     * @param list<Component> $components
     * @return list<string>
     */
    private static function names(array $components): array
    {
        return array_map(static fn (Component $c): string => $c->name, $components);
    }
}
