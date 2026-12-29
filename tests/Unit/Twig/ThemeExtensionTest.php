<?php

namespace App\Tests\Unit\Twig;

use App\Service\Settings\SettingsProvider;
use App\Settings\SettingsRegistry;
use App\Twig\ThemeExtension;
use PHPUnit\Framework\TestCase;

class ThemeExtensionTest extends TestCase
{
    public function testConfiguredThemeIsReturned(): void
    {
        $extension = new ThemeExtension($this->settingsReturning('catppuccin-mocha'));

        $this->assertSame('catppuccin-mocha', $extension->theme());
    }

    public function testUnknownThemeFallsBackToDefault(): void
    {
        $extension = new ThemeExtension($this->settingsReturning('unknown'));

        $this->assertSame('default', $extension->theme());
    }

    public function testMissingThemeFallsBackToDefault(): void
    {
        $extension = new ThemeExtension($this->settingsReturning(null));

        $this->assertSame('default', $extension->theme());
    }

    private function settingsReturning(?string $value): SettingsProvider
    {
        $settings = $this->createMock(SettingsProvider::class);
        $settings->expects($this->once())
            ->method('getString')
            ->with(SettingsRegistry::SECTION_APPEARANCE, SettingsRegistry::KEY_THEME)
            ->willReturn($value);

        return $settings;
    }
}
