<?php
declare(strict_types=1);

namespace Hms;

/** Every code here needs a matching [data-theme="…"] block in public/themes.css. */
final class Themes
{
    public const FALLBACK = 'evergreen';
    public const ALL = [
        'evergreen' => 'Evergreen',
        'ocean' => 'Ocean',
        'terracotta' => 'Terracotta',
        'lavender' => 'Lavender',
        'rose' => 'Rose',
        'savanna' => 'Savanna',
        'graphite' => 'Graphite',
        'dark' => 'Dark',
        'midnight' => 'Midnight blue',
        'aubergine' => 'Aubergine night',
    ];

    /** The person's own choice, then the business default, then the built-in look. */
    public static function pick(?string ...$choices): string
    {
        foreach ($choices as $choice) {
            if ($choice !== null && isset(self::ALL[$choice])) {
                return $choice;
            }
        }
        return self::FALLBACK;
    }

    public static function submitted(): string
    {
        $theme = input('theme', 20);
        if (!isset(self::ALL[$theme])) {
            throw new Rejected('Choose one of the listed themes.');
        }
        return $theme;
    }
}
