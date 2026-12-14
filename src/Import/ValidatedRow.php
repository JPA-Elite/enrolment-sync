<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

final readonly class ValidatedRow
{
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public string $status,
        public DateTimeImmutable $sourceUpdatedAt,
    ) {
    }
}
