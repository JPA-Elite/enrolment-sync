<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses the brief's offset-less ISO-8601 timestamps in the institution's
 * timezone and returns UTC instants. Explicit offsets are also accepted.
 */
final class DateParser
{
    private DateTimeZone $utc;

    public function __construct(private readonly DateTimeZone $institutionTimezone)
    {
        $this->utc = new DateTimeZone('UTC');
    }

    public function parse(string $value): ?DateTimeImmutable
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $hasOffset = (bool) preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $value);
        $parseValue = $value;

        if (str_ends_with(strtoupper($value), 'Z')) {
            $parseValue = substr($value, 0, -1) . '+00:00';
        }

        if ($hasOffset) {
            $formats = [
                'Y-m-d\TH:i:s.uP',
                'Y-m-d\TH:i:sP',
                'Y-m-d\TH:iP',
            ];
        } else {
            $formats = [
                'Y-m-d\TH:i:s.u',
                'Y-m-d\TH:i:s',
                'Y-m-d\TH:i',
                'Y-m-d H:i:s.u',
                'Y-m-d H:i:s',
                'Y-m-d H:i',
            ];
        }

        foreach ($formats as $format) {
            $timezone = $hasOffset ? null : $this->institutionTimezone;
            $date = DateTimeImmutable::createFromFormat($format, $parseValue, $timezone);

            if ($date === false) {
                continue;
            }

            $errors = DateTimeImmutable::getLastErrors();

            if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            if (!$hasOffset && !$this->matchesLocalWallClock($value, $date)) {
                // createFromFormat silently shifts non-existent DST times.
                continue;
            }

            return $date->setTimezone($this->utc);
        }

        return null;
    }

    private function matchesLocalWallClock(string $input, DateTimeImmutable $date): bool
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?/', $input, $matches)) {
            return true;
        }

        $canonical = $matches[1] . 'T' . $matches[2] . ':' . ($matches[3] ?? '00');

        return $date->format('Y-m-d\TH:i:s') === $canonical;
    }
}
