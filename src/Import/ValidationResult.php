<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class ValidationResult
{
    private function __construct(
        public bool $valid,
        public string $reason,
        public string $message,
        public ?ValidatedRow $row,
    ) {
    }

    public static function ok(ValidatedRow $row): self
    {
        return new self(true, 'ok', '', $row);
    }

    public static function fail(string $reason, string $message): self
    {
        return new self(false, $reason, $message, null);
    }
}
