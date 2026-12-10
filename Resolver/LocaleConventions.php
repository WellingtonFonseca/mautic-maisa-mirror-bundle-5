<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Resolver;

/**
 * How dates are written per language. Same table as the n8n Dispatch plugin's LocaleConventions: copied on purpose, plugins are independent.
 * Lookup: the exact code, then its language part ('en_US' -> 'en'), then pt_BR.
 */
final class LocaleConventions
{
    private const DEFAULT_LOCALE = 'pt_BR';

    private const DATES = [
        'pt_BR' => 'd/m/Y',
        'en'    => 'm/d/Y',
        'en_GB' => 'd/m/Y',
    ];

    public static function dateFormat(string $locale): string
    {
        return self::DATES[$locale] ?? self::DATES[explode('_', $locale)[0]] ?? self::DATES[self::DEFAULT_LOCALE];
    }
}
