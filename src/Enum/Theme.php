<?php

namespace App\Enum;

/** Available application color themes, stored as stable string codes. */
enum Theme: string
{
    case Default = 'default';
    case CatppuccinMocha = 'catppuccin-mocha';

    public function labelKey(): string
    {
        return match ($this) {
            self::Default => 'settings.appearance.theme.default',
            self::CatppuccinMocha => 'settings.appearance.theme.catppuccin_mocha',
        };
    }

    /** @return array<string, string> map of label key => stored value, for ChoiceType. */
    public static function choices(): array
    {
        $choices = [];
        foreach (self::cases() as $case) {
            $choices[$case->labelKey()] = $case->value;
        }

        return $choices;
    }

    /** @return list<string> list of valid codes for Assert\Choice. */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
