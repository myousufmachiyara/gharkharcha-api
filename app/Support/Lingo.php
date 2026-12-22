<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Server texts in the user's language: English, Urdu or Roman Urdu.
 *
 * Texts are English templates with :placeholders; the translations live in
 * lang/ur.json and lang/roman_ur.json, keyed by the English template.
 * Values are formatted per language by their name:
 *   amount*  whole rupees     -> "Rs 12,345"
 *   date*    Y-m-d            -> "24 Dec" / "24 دسمبر"
 *   month*   Y-m              -> "November" / "نومبر"
 *   count*   number           -> as is
 *   anything else             -> translated if it is a known text
 *                                (budget group names), else as is (names).
 */
class Lingo
{
    public const LANGUAGES = ['en', 'ur', 'roman_ur'];

    private const URDU_MONTHS = [
        1 => 'جنوری', 'فروری', 'مارچ', 'اپریل', 'مئی', 'جون',
        'جولائی', 'اگست', 'ستمبر', 'اکتوبر', 'نومبر', 'دسمبر',
    ];

    public static function t(?string $template, array $params = [], string $language = 'en'): ?string
    {
        if ($template === null) {
            return null;
        }
        $language = in_array($language, self::LANGUAGES, true) ? $language : 'en';

        $values = [];
        foreach ($params as $name => $value) {
            $values[$name] = self::value((string) $name, $value, $language);
        }

        return __($template, $values, $language);
    }

    private static function value(string $name, mixed $value, string $language): string
    {
        if (str_starts_with($name, 'amount')) {
            return 'Rs '.number_format((int) $value);
        }
        if (str_starts_with($name, 'date')) {
            $date = CarbonImmutable::parse((string) $value, PayPeriod::TIMEZONE);

            return $language === 'ur'
                ? $date->day.' '.self::URDU_MONTHS[$date->month]
                : $date->format('j M');
        }
        if (str_starts_with($name, 'month')) {
            $date = CarbonImmutable::parse($value.'-01', PayPeriod::TIMEZONE);

            return $language === 'ur' ? self::URDU_MONTHS[$date->month] : $date->format('F');
        }
        if (str_starts_with($name, 'count')) {
            return (string) $value;
        }

        return __((string) $value, [], $language);
    }
}
