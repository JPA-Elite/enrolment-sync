<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ValueNormalizer
{
    public static function email(?string $value): string
    {
        return mb_strtolower(trim((string) $value), 'UTF-8');
    }

    public static function name(?string $value): string
    {
        $value = trim((string) $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        if ($value === '') {
            return '';
        }

        $value = mb_convert_case($value, MB_CASE_TITLE, 'UTF-8');

        // MB_CASE_TITLE does not capitalise after apostrophes in all versions.
        $value = preg_replace_callback(
            "/(['’\-])(\p{L})/u",
            static fn (array $matches): string => $matches[1] . mb_strtoupper($matches[2], 'UTF-8'),
            $value,
        );

        return $value ?? '';
    }

    public static function code(?string $value): string
    {
        return trim((string) $value);
    }

    public static function enum(?string $value): string
    {
        return mb_strtolower(trim((string) $value), 'UTF-8');
    }
}
