<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Security\Affected;
use ThreadCare\Security\Entry;
use ThreadCare\Security\Matcher;
use ThreadCare\Security\Source;
use ThreadCare\Security\Vulnerabilities;
use ThreadCare\Tests\Support\TempDirectory;

/** The names are made up; the cases are those that gave wrong findings in the spike of stage 8. */
final class MatcherTest extends TestCase
{
    use TempDirectory;

    public function testJoomla(): void
    {
        $affected = $this->match('joomla', [
            self::record('J1', 'Example Forms extension for Joomla', '1.0-2.0'),
            self::record('J2', 'Other Mailer extension for Joomla', '1.0-9.0'),
            self::record('J3', 'Example Framework (plg_system_exframework)', '1.0-2.0'),
            self::record('J5', 'Long Product Name (LPN) extension for Joomla', '1.0-2.0'),
            self::record('J4', 'Joomla! CMS', '5.0.0-5.4.0'),
        ], [
            new Component('core', 'joomla', 'Joomla', '5.0.0', '6.0.0', true),
            new Component('extension', 'component::com_exampleforms:1', 'COM_EXAMPLEFORMS', '1.5', '2.0', true),
            // connects another product to Other Mailer, and carries its name
            new Component('extension', 'plugin:exampleforms:othermailer:0', 'plg_exampleforms_othermailer', '1.0', null, true),
            new Component('extension', 'plugin:system:exframework:0', 'System - Framework', '1.1', null, true),
            new Component('extension', 'component::com_lpn:1', 'COM_LPN', '1.0', null, true),
            new Component('translation', 'pkg_de-DE', 'Joomla! CMS', '1.0', null, true),
        ]);

        self::assertSame(['J4 joomla fixed', 'J1 component::com_exampleforms:1', 'J3 plugin:system:exframework:0', 'J5 component::com_lpn:1'], $affected);
    }

    /** A product of several extensions: its modules and plugins carry numbers of their own, the component carries its version. */
    public function testTheModulesAndPluginsOfAComponentFollowItsVersion(): void
    {
        $affected = $this->match('joomla', [
            self::record('J1', 'Example Forms component for Joomla', '1.0.0-4.4.7'),
            self::record('J2', 'Example Forms component for Joomla', '5.0.0-5.2.9'),
            // concerns the plugin alone: the component is not looked up under it
            self::record('J3', 'Example Forms Button (plg_exampleforms)', '1.0.0-1.0.5'),
            self::record('J4', 'Lone Gallery extension for Joomla', '1.0.0-2.0'),
        ], [
            new Component('extension', 'component::com_exampleforms:1', 'COM_EXAMPLEFORMS', '5.2.7', null, true),
            new Component('extension', 'module::mod_exampleforms:0', 'mod_exampleforms', '1.0', null, true),
            new Component('extension', 'plugin:system:exampleforms:0', 'PLG_SYSTEM_EXAMPLEFORMS', '1.0', null, true),
            new Component('extension', 'plugin:editors-xtd:exampleforms:0', 'PLG_EDITORS-XTD_EXAMPLEFORMS', '1.0', null, true),
            // no component of this name: the plugin is all there is to judge
            new Component('extension', 'plugin:content:lonegallery:0', 'plg_content_lonegallery', '1.0', null, true),
        ]);

        self::assertEqualsCanonicalizing([
            'J2 component::com_exampleforms:1',
            'J3 plugin:system:exampleforms:0',
            'J3 plugin:editors-xtd:exampleforms:0',
            'J4 plugin:content:lonegallery:0',
        ], $affected);
    }

    public function testWordPress(): void
    {
        $affected = $this->match('wordpress', [
            self::record('W1', 'Example Builder', '0 ≤2.9', 'example'),
            self::record('W2', 'Upload Addon - Example Forms', '0 ≤9', 'upload-addon'),
            self::record('W3', 'Example Theme', '0 <2.0', null, true),
        ], [
            new Component('theme', 'example', 'Example', '1.0', '2.0', true),
            new Component('plugin', 'example/plugin.php', 'Example', '1.0', '3.0', true),
            new Component('plugin', 'example-forms/forms.php', 'Example Forms', '1.0', null, true),
        ]);

        // the theme shares its name with the plugin, and the add-on names the plugin it extends
        self::assertSame(['W3 example fixed', 'W1 example/plugin.php fixed'], $affected);
    }

    /**
     * @param list<Entry> $entries
     * @param list<Component> $components
     * @return list<string>
     */
    private function match(string $system, array $entries, array $components): array
    {
        $source = new class ($system, $entries) implements Source {
            /** @param list<Entry> $entries */
            public function __construct(private readonly string $system, private readonly array $entries)
            {
            }

            public function key(): string
            {
                return 'test';
            }

            public function name(): string
            {
                return 'test';
            }

            public function pause(): int
            {
                return 0;
            }

            public function system(): string
            {
                return $this->system;
            }

            public function page(int $page, ?int $since): array
            {
                return ['entries' => $this->entries, 'more' => false];
            }
        };
        $vulnerabilities = new Vulnerabilities($this->tempDirectory(), [$source]);
        $vulnerabilities->refresh(1_800_000_000, 5);
        $inventory = new Inventory('1.0.0', $system, '1.0', '8.4.0', -1, 0, $components, null, []);

        return array_map(
            static fn (Affected $a): string => "{$a->finding->id} {$a->component->id}" . ($a->fixed ? ' fixed' : ''),
            (new Matcher($vulnerabilities))->match(['site' => $inventory])['site'],
        );
    }

    private static function record(string $id, string $name, string $versions, ?string $slug = null, bool $theme = false): Entry
    {
        return new Entry($id, null, [['vendor' => 'example.org', 'name' => $name, 'versions' => $versions]], null, 1, 1, $name, 'https://example.org/', $slug, $theme);
    }
}
