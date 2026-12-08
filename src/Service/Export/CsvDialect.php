<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * How the CSV files of an export are written.
 *
 * There is no single CSV that every program reads: a spreadsheet set to a
 * language that writes numbers with a decimal comma (Bulgarian, German,
 * Spanish, French, ...) expects semicolons between the columns and commas
 * in the numbers, and shows a comma-separated file as one column of text.
 * So the person exporting chooses.
 */
enum CsvDialect: string
{
    /** Commas between columns, a decimal point: what other software expects. */
    case Standard = 'standard';

    /** Semicolons between columns, a decimal comma: opens as a table in a European spreadsheet. */
    case Spreadsheet = 'spreadsheet';

    /**
     * The dialect a spreadsheet in that language is most likely to open
     * correctly; only a suggestion, the choice is offered on the page.
     */
    public static function forLocale(string $locale): self
    {
        return str_starts_with(strtolower($locale), 'en') ? self::Standard : self::Spreadsheet;
    }

    public function delimiter(): string
    {
        return $this === self::Standard ? ',' : ';';
    }

    public function decimalSeparator(): string
    {
        return $this === self::Standard ? '.' : ',';
    }
}
