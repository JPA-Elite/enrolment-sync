<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeZone;
use Throwable;

final class RowValidator
{
    private const ROLES = ['student', 'teacher', 'assistant'];
    private const STATUSES = ['active', 'suspended'];

    private DateParser $dates;

    public function __construct(DateTimeZone $institutionTimezone)
    {
        $this->dates = new DateParser($institutionTimezone);
    }

    /**
     * Validation runs before all file-level checks, as required by the brief.
     * Required-field presence is checked first; an invalid enum value has no
     * dedicated reason code in the brief, so it is reported as missing_field.
     *
     * @param array<string, string> $fields
     */
    public function validate(
        array $fields,
        int $line,
        bool $malformed = false,
        string $malformedReason = '',
    ): ValidationResult {
        if ($malformed) {
            return ValidationResult::fail('missing_field', $malformedReason);
        }

        $values = [];

        foreach (CsvFile::REQUIRED_COLUMNS as $column) {
            $values[$column] = trim($fields[$column] ?? '');

            if ($values[$column] === '') {
                return ValidationResult::fail(
                    'missing_field',
                    sprintf('Missing required field: %s.', $column),
                );
            }
        }

        $email = ValueNormalizer::email($values['email']);

        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ValidationResult::fail(
                'invalid_email',
                sprintf('Invalid email address: %s.', $this->excerpt($values['email'])),
            );
        }

        $firstName = ValueNormalizer::name($values['first_name']);
        $lastName = ValueNormalizer::name($values['last_name']);

        if ($firstName === '' || $lastName === '') {
            return ValidationResult::fail(
                'missing_field',
                'First name and last name must not be empty after normalisation.',
            );
        }

        $role = ValueNormalizer::enum($values['role']);

        if (!in_array($role, self::ROLES, true)) {
            return ValidationResult::fail(
                'missing_field',
                sprintf('Invalid role "%s"; expected student, teacher or assistant.', $this->excerpt($values['role'])),
            );
        }

        $status = ValueNormalizer::enum($values['status']);

        if (!in_array($status, self::STATUSES, true)) {
            return ValidationResult::fail(
                'missing_field',
                sprintf('Invalid status "%s"; expected active or suspended.', $this->excerpt($values['status'])),
            );
        }

        $startsAt = $this->dates->parse($values['starts_at']);

        if ($startsAt === null) {
            return ValidationResult::fail(
                'bad_date',
                sprintf('starts_at is not a valid ISO-8601 date-time: %s.', $this->excerpt($values['starts_at'])),
            );
        }

        $endsAt = $this->dates->parse($values['ends_at']);

        if ($endsAt === null) {
            return ValidationResult::fail(
                'bad_date',
                sprintf('ends_at is not a valid ISO-8601 date-time: %s.', $this->excerpt($values['ends_at'])),
            );
        }

        $sourceUpdatedAt = $this->dates->parse($values['source_updated_at']);

        if ($sourceUpdatedAt === null) {
            return ValidationResult::fail(
                'bad_date',
                sprintf(
                    'source_updated_at is not a valid ISO-8601 date-time: %s.',
                    $this->excerpt($values['source_updated_at']),
                ),
            );
        }

        if ($endsAt < $startsAt) {
            return ValidationResult::fail(
                'ends_before_start',
                'ends_at must be on or after starts_at.',
            );
        }

        return ValidationResult::ok(new ValidatedRow(
            line: $line,
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            courseCode: ValueNormalizer::code($values['course_code']),
            role: $role,
            startsAt: $startsAt,
            endsAt: $endsAt,
            status: $status,
            sourceUpdatedAt: $sourceUpdatedAt,
        ));
    }

    private function excerpt(string $value): string
    {
        $value = trim($value);

        if (mb_strlen($value) <= 80) {
            return $value;
        }

        return mb_substr($value, 0, 77) . '...';
    }
}
