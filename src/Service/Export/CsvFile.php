<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * A CSV file being written: UTF-8 with a byte order mark (without it a
 * spreadsheet takes the file for the local 8-bit encoding and garbles
 * Cyrillic and accents), fields quoted as in RFC 4180, lines ending CRLF.
 */
final class CsvFile
{
    /** @var resource */
    private $handle;

    private int $rows = 0;

    /**
     * @param list<string> $headers
     */
    public function __construct(
        string $path,
        private readonly CsvDialect $dialect,
        array $headers,
    ) {
        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Cannot write "%s".', $path));
        }

        $this->handle = $handle;
        fwrite($this->handle, "\xEF\xBB\xBF");
        $this->write($headers);
    }

    /**
     * @param list<string> $cells already formatted ({@see CsvValueFormatter})
     */
    public function addRow(array $cells): void
    {
        $this->write($cells);
        ++$this->rows;
    }

    /**
     * @return int the number of rows written, not counting the header
     */
    public function close(): int
    {
        fclose($this->handle);

        return $this->rows;
    }

    /**
     * @param list<string> $cells
     */
    private function write(array $cells): void
    {
        if (fputcsv($this->handle, $cells, $this->dialect->delimiter(), '"', '', "\r\n") === false) {
            throw new \RuntimeException('Cannot write to the export file.');
        }
    }
}
