<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * What the person exporting chose on the export page.
 */
final class DataExportOptions
{
    public function __construct(
        public CsvDialect $dialect = CsvDialect::Standard,
        /** Whether the uploaded files themselves go into the archive, or only their list. */
        public bool $includeFiles = true,
    ) {
    }
}
