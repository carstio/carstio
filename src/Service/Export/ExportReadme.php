<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * The README.txt of an export: what each file is and how to read it, for
 * whoever opens the archive later, with or without this software.
 *
 * In English whatever the language of the user, like the column names:
 * the archive is meant to be handed to other people and other programs.
 */
final class ExportReadme
{
    private const DESCRIPTIONS = [
        'clients' => 'Your clients',
        'companies' => 'The companies of your clients (invoicing details)',
        'cars' => 'The cars of your clients',
        'parts' => 'Your parts catalogue',
        'offers' => 'Offers',
        'offer_items' => 'The lines of the offers (labour, parts, other)',
        'work_orders' => 'Work orders',
        'work_order_items' => 'The lines of the work orders (labour, parts, other)',
        'payments' => 'Payments received for work orders',
        'users' => 'The people who use the software (no passwords)',
        AttachmentExporter::TABLE => 'The files uploaded to work orders',
    ];

    /**
     * @param array<string, int> $rowCounts file name without ".csv" => rows
     */
    public function render(
        array $rowCounts,
        DataExportOptions $options,
        \DateTimeImmutable $exportedAt,
        ?string $workshopName,
    ): string {
        $timezone = $exportedAt->getTimezone()->getName();
        $lines = [
            'Carstio data export',
            '===================',
            '',
        ];

        if ($workshopName !== null && $workshopName !== '') {
            $lines[] = 'Workshop:  ' . $workshopName;
        }
        $lines[] = sprintf('Exported:  %s (%s)', $exportedAt->format('Y-m-d H:i'), $timezone);

        array_push($lines, '', 'What is in this archive', '-----------------------');
        foreach ($rowCounts as $name => $rows) {
            $lines[] = sprintf('  %-22s %7d %-4s   %s', $name . '.csv', $rows, $rows === 1 ? 'row' : 'rows', self::DESCRIPTIONS[$name] ?? '');
        }
        $lines[] = sprintf(
            '  %-22s %s',
            'files/',
            $options->includeFiles
                ? 'The uploaded files themselves, in a folder per work order'
                : 'Not in this export: it was made without the uploaded files',
        );

        array_push(
            $lines,
            '',
            'How the files fit together',
            '--------------------------',
            'Every file starts with the "id" of the record. A column named',
            '"<something>_id" holds the "id" of a record in another file:',
            '',
            '  client_id      -> clients.csv',
            '  car_id         -> cars.csv',
            '  part_id        -> parts.csv',
            '  offer_id       -> offers.csv',
            '  work_order_id  -> work_orders.csv',
            '',
            'Next to it the most telling field of that record is repeated',
            '(client_name, car_license_plate, work_order_number, ...), so a file',
            'can be read without the others.',
            '',
            'In attachments.csv, "owner_type" and "owner_id" say what a file',
            'belongs to (work_order + the id in work_orders.csv), and "file" is',
            'its path in this archive. "file" is empty when the export was made',
            'without the uploaded files, or when a file is no longer on the server.',
            '',
            'Format',
            '------',
            '- Text is UTF-8 (the files start with a byte order mark).',
            sprintf(
                '- Columns are separated by a %s; numbers have a decimal %s and no',
                $options->dialect === CsvDialect::Standard ? 'comma' : 'semicolon',
                $options->dialect === CsvDialect::Standard ? 'point' : 'comma',
            ),
            '  thousands separator.',
            '- Dates are written YYYY-MM-DD, dates with a time YYYY-MM-DD HH:MM:SS,',
            sprintf('  in the timezone of the workshop (%s).', $timezone),
            '- "yes" and "no" stand for true and false. An empty cell means no value.',
            '- Amounts are in the currency named in the "currency" column of the row.',
            '- Statuses, types and methods are the values the software stores',
            '  (for example "in_progress"), not translated.',
            '- A text that a spreadsheet could take for a formula (it starts with',
            '  =, @, + or -) has an apostrophe (\') put in front of it.',
            '',
            'Not included',
            '------------',
            'The settings of the software (company details, numbering, email',
            'server) and the passwords of its users.',
            '',
        );

        return implode("\r\n", $lines);
    }
}
