<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Export;

use App\Service\Export\CsvDialect;
use App\Service\Export\CsvFile;
use PHPUnit\Framework\TestCase;

final class CsvFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/carstio-csv-' . bin2hex(random_bytes(4)) . '.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testTheFileIsUtf8WithAMarkAndQuotedAsTheStandardSays(): void
    {
        $csv = new CsvFile($this->path, CsvDialect::Standard, ['id', 'name', 'notes']);
        $csv->addRow(['1', 'Иван "Ваньо" Петров', "two\nlines, and a comma"]);
        $csv->addRow(['2', 'back\\slash', '']);

        self::assertSame(2, $csv->close());
        self::assertSame(
            "\xEF\xBB\xBFid,name,notes\r\n"
            . "1,\"Иван \"\"Ваньо\"\" Петров\",\"two\nlines, and a comma\"\r\n"
            . "2,back\\slash,\r\n",
            file_get_contents($this->path),
        );
    }

    public function testASpreadsheetGetsSemicolons(): void
    {
        $csv = new CsvFile($this->path, CsvDialect::Spreadsheet, ['id', 'amount', 'note']);
        $csv->addRow(['1', '12,50', 'a; b']);
        $csv->close();

        self::assertSame("\xEF\xBB\xBFid;amount;note\r\n1;12,50;\"a; b\"\r\n", file_get_contents($this->path));
    }

    public function testAFileWithoutRowsStillHasItsHeader(): void
    {
        $csv = new CsvFile($this->path, CsvDialect::Standard, ['id', 'name']);

        self::assertSame(0, $csv->close());
        self::assertSame("\xEF\xBB\xBFid,name\r\n", file_get_contents($this->path));
    }

    public function testTheSuggestedDialectFollowsTheLanguage(): void
    {
        self::assertSame(CsvDialect::Standard, CsvDialect::forLocale('en'));
        self::assertSame(CsvDialect::Standard, CsvDialect::forLocale('en_GB'));
        foreach (['bg', 'de', 'es', 'fr'] as $locale) {
            self::assertSame(CsvDialect::Spreadsheet, CsvDialect::forLocale($locale), $locale);
        }
    }
}
