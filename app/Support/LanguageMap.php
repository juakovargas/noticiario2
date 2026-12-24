<?php

namespace App\Support;

/**
 * Reads settings with one value per language, written as "en=first,fr=second".
 */
class LanguageMap
{
    /**
     * @return array<string, string>
     */
    public static function parse(?string $value): array
    {
        $map = [];

        foreach (explode(',', (string) $value) as $pair) {
            [$language, $setting] = array_map('trim', [...explode('=', $pair, 2), '']);

            if ($language !== '' && $setting !== '') {
                $map[strtolower($language)] = $setting;
            }
        }

        return $map;
    }
}
