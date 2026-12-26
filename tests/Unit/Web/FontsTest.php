<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;

/** A preloaded font is only of use under the very address the styles name, and is only kept with a version. */
final class FontsTest extends TestCase
{
    public function testEveryFontHasAVersionAndThePreloadedOnesAreThoseOfTheStyles(): void
    {
        $root = dirname(__DIR__, 3);
        $css = (string) file_get_contents("$root/public/app.css");
        preg_match_all('#url\("(fonts/[^"]+)"\)#', $css, $named);
        self::assertNotEmpty($named[1]);
        foreach ($named[1] as $address) {
            self::assertStringEndsWith('.woff2?v=1', $address);
            self::assertFileExists("$root/public/" . strtok($address, '?'));
        }

        preg_match("#FONTS = \[([^\]]+)\]#", (string) file_get_contents("$root/src/Web/Html.php"), $list);
        preg_match_all("#'([^']+)'#", $list[1] ?? '', $preloaded);
        self::assertNotEmpty($preloaded[1]);
        foreach ($preloaded[1] as $font) {
            self::assertContains("fonts/ibm-plex-$font-normal.woff2?v=1", $named[1]);
        }
    }
}
