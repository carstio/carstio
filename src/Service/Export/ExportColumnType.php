<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * What a column of an export holds, which decides how its values are
 * written ({@see CsvValueFormatter}).
 */
enum ExportColumnType
{
    /** Text as entered; also enum values and lists. */
    case Text;
    case Integer;
    /** Money, quantities, rates: stored as decimal strings. */
    case Decimal;
    case Boolean;
    /** A day, without a time. */
    case Date;
    case DateTime;
}
