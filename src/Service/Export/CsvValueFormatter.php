<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * Turns a value from the database into the text of a CSV cell.
 *
 * The aim is a file that both a program and a spreadsheet read the same
 * way everywhere: dates as YYYY-MM-DD (in the workshop's timezone), yes/no
 * for booleans, numbers without thousands separators and with the decimal
 * separator of the chosen dialect.
 *
 * Text that a spreadsheet would run as a formula is defused: a cell that
 * starts with "=" or "@" (or with "+" / "-" and is not simply a number or
 * a phone number) gets a leading apostrophe. What people type into a
 * workshop's records must not be able to do anything on the computer of
 * whoever opens the export.
 */
final class CsvValueFormatter
{
    public function __construct(
        private readonly CsvDialect $dialect,
        private readonly \DateTimeZone $timezone,
    ) {
    }

    public function format(mixed $value, ExportColumnType $type): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        return match ($type) {
            ExportColumnType::Text => $this->text($value),
            ExportColumnType::Integer => (string) (int) $value,
            ExportColumnType::Decimal => $this->decimal($value),
            ExportColumnType::Boolean => $value ? 'yes' : 'no',
            ExportColumnType::Date => $this->dateTime($value, 'Y-m-d'),
            ExportColumnType::DateTime => $this->dateTime($value, 'Y-m-d H:i:s'),
        };
    }

    private function text(mixed $value): string
    {
        if (\is_array($value)) {
            $value = implode(', ', array_map(static fn (mixed $item): string => \is_scalar($item) ? (string) $item : '', $value));
        }

        $text = \is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';

        return $this->looksLikeFormula($text) ? "'" . $text : $text;
    }

    private function decimal(mixed $value): string
    {
        $number = \is_scalar($value) ? (string) $value : '';

        // Anything that is not a plain number is left for the reader to judge.
        if (preg_match('/^-?\d+(\.\d+)?$/', $number) !== 1) {
            return $this->text($number);
        }

        return str_replace('.', $this->dialect->decimalSeparator(), $number);
    }

    private function dateTime(mixed $value, string $format): string
    {
        if (!$value instanceof \DateTimeInterface) {
            return $this->text($value);
        }

        return \DateTimeImmutable::createFromInterface($value)->setTimezone($this->timezone)->format($format);
    }

    private function looksLikeFormula(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        return match ($text[0]) {
            '=', '@', "\t", "\r" => true,
            // "+359 88 123 456" and "-12.50" are data; "+SUM(A1)" is not.
            '+', '-' => preg_match('#^[+-][\d\s().,/-]*$#', $text) !== 1,
            default => false,
        };
    }
}
