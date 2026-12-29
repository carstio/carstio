<?php

namespace App\Twig;

use App\Enum\Theme;
use App\Service\Settings\SettingsProvider;
use App\Settings\SettingsRegistry;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Exposes the configured theme to the base layout. */
class ThemeExtension extends AbstractExtension
{
    public function __construct(private readonly SettingsProvider $settings)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('app_theme', [$this, 'theme']),
        ];
    }

    public function theme(): string
    {
        $stored = $this->settings->getString(
            SettingsRegistry::SECTION_APPEARANCE,
            SettingsRegistry::KEY_THEME,
        );

        $theme = Theme::tryFrom((string) $stored);

        return $theme === null ? Theme::Default->value : $theme->value;
    }
}
