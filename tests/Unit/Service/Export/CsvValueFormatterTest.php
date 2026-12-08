<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Export;

use App\Enum\WorkOrderStatus;
use App\Service\Export\CsvDialect;
use App\Service\Export\CsvValueFormatter;
use App\Service\Export\ExportColumnType as Type;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvValueFormatterTest extends TestCase
{
    public function testValuesAreWrittenTheSameWayEverywhere(): void
    {
        $formatter = $this->formatter(CsvDialect::Standard);

        self::assertSame('', $formatter->format(null, Type::Text));
        self::assertSame('', $formatter->format(null, Type::Decimal));
        self::assertSame('', $formatter->format(null, Type::DateTime));
        self::assertSame('Иван Петров', $formatter->format('Иван Петров', Type::Text));
        self::assertSame('42', $formatter->format(42, Type::Integer));
        self::assertSame('42', $formatter->format('42', Type::Integer));
        self::assertSame('yes', $formatter->format(true, Type::Boolean));
        self::assertSame('no', $formatter->format(false, Type::Boolean));
        self::assertSame('yes', $formatter->format(1, Type::Boolean));
        self::assertSame('in_progress', $formatter->format(WorkOrderStatus::InProgress, Type::Text));
        self::assertSame('ROLE_ADMIN, ROLE_USER', $formatter->format(['ROLE_ADMIN', 'ROLE_USER'], Type::Text));
    }

    public function testNumbersFollowTheDialect(): void
    {
        self::assertSame('1234.50', $this->formatter(CsvDialect::Standard)->format('1234.50', Type::Decimal));
        self::assertSame('1234,50', $this->formatter(CsvDialect::Spreadsheet)->format('1234.50', Type::Decimal));
        self::assertSame('-0,05', $this->formatter(CsvDialect::Spreadsheet)->format('-0.05', Type::Decimal));
        self::assertSame('7', $this->formatter(CsvDialect::Spreadsheet)->format('7', Type::Decimal));

        // A part number that happens to look like a number is text, and stays as typed.
        self::assertSame('12.50', $this->formatter(CsvDialect::Spreadsheet)->format('12.50', Type::Text));
    }

    public function testDatesAreInTheTimezoneOfTheWorkshop(): void
    {
        $formatter = $this->formatter(CsvDialect::Standard, 'Europe/Sofia');
        $lateEvening = new \DateTimeImmutable('2026-03-31 22:30:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-04-01 01:30:00', $formatter->format($lateEvening, Type::DateTime));
        self::assertSame('2026-04-01', $formatter->format($lateEvening, Type::Date));
        self::assertSame('2026-03-31 22:30:00', $this->formatter(CsvDialect::Spreadsheet, 'UTC')->format($lateEvening, Type::DateTime));
    }

    #[DataProvider('formulas')]
    public function testTextASpreadsheetWouldRunIsDefused(string $text): void
    {
        self::assertSame("'" . $text, $this->formatter(CsvDialect::Standard)->format($text, Type::Text));
        self::assertSame("'" . $text, $this->formatter(CsvDialect::Spreadsheet)->format($text, Type::Text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formulas(): iterable
    {
        yield 'formula' => ['=1+1'];
        yield 'command' => ["=cmd|' /C calc'!A0"];
        yield 'hyperlink' => ['=HYPERLINK("http://evil.example","Click")'];
        yield 'at sign' => ['@SUM(1+1)'];
        yield 'plus' => ['+SUM(A1:A2)'];
        yield 'minus' => ['-2+3+cmd|x'];
        yield 'plus chain' => ['+1+1'];
        yield 'tab' => ["\t=1+1"];
        yield 'note starting with a dash' => ['- check the brakes'];
    }

    #[DataProvider('harmless')]
    public function testOrdinaryTextIsLeftAsTyped(string $text): void
    {
        self::assertSame($text, $this->formatter(CsvDialect::Standard)->format($text, Type::Text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmless(): iterable
    {
        yield 'phone' => ['+359 88 123 4567'];
        yield 'phone with brackets' => ['+1 (555) 010-0100'];
        yield 'negative number' => ['-12.50'];
        yield 'email' => ['ivan@example.com'];
        yield 'equals inside' => ['a = b'];
        yield 'quote' => ["O'Brien"];
        yield 'empty' => [''];
    }

    private function formatter(CsvDialect $dialect, string $timezone = 'UTC'): CsvValueFormatter
    {
        return new CsvValueFormatter($dialect, new \DateTimeZone($timezone));
    }
}
