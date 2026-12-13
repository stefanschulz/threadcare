<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Web\Html;

final class LogoTest extends TestCase
{
    public function testTheMarkOfThePagesIsTheFavicon(): void
    {
        $file = (string) file_get_contents(dirname(__DIR__, 3) . '/public/favicon.svg');

        self::assertStringContainsString(Html::LOGO_MARK . '</svg>', $file);
    }
}
