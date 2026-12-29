<?php

namespace App\Tests\Unit\Enum;

use App\Enum\Theme;
use PHPUnit\Framework\TestCase;

class ThemeTest extends TestCase
{
    public function testChoicesUseTranslationKeysAndStableValues(): void
    {
        $this->assertSame([
            'settings.appearance.theme.default' => 'default',
            'settings.appearance.theme.catppuccin_mocha' => 'catppuccin-mocha',
        ], Theme::choices());
        $this->assertSame(['default', 'catppuccin-mocha'], Theme::values());
    }

    public function testLabelKeysFollowTheCase(): void
    {
        $this->assertSame('settings.appearance.theme.default', Theme::Default->labelKey());
        $this->assertSame('settings.appearance.theme.catppuccin_mocha', Theme::CatppuccinMocha->labelKey());
    }
}
