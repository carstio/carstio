<?php

declare(strict_types=1);

namespace App\Service\Export;

use App\Service\Formatting\DateFormatter;
use App\Service\Settings\SettingsProvider;
use App\Settings\SettingsRegistry;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exports the workshop's data as one ZIP archive: a CSV file per kind of
 * record ({@see ExportTables}), the uploaded files ({@see AttachmentExporter})
 * and a README that explains them ({@see ExportReadme}).
 *
 * The data belongs to the workshop. The archive is in formats any
 * spreadsheet or program reads, so it can be taken elsewhere, or simply
 * kept, without this software.
 *
 * Rows are read from the database as plain values and written one at a
 * time, and files are added to the archive from disk, so the size of the
 * export does not depend on the memory available to PHP. For the same
 * reason the archive is built in a directory of the application
 * (var/export) and not in the system's temporary directory, which on
 * current Linux distributions is kept in memory.
 */
final class DataExporter
{
    /** An archive nobody came for (a download that was interrupted) is removed after this long. */
    private const LEFTOVER_SECONDS = 86400;

    private const PREFIX = 'carstio-export-';

    private Filesystem $filesystem;

    public function __construct(
        private readonly string $workRoot,
        private readonly EntityManagerInterface $em,
        private readonly ExportTables $tables,
        private readonly AttachmentExporter $attachments,
        private readonly ExportReadme $readme,
        private readonly DateFormatter $dates,
        private readonly SettingsProvider $settings,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * What an export would contain right now.
     *
     * @return array<string, int> file name without ".csv" => rows, in the order of the archive
     */
    public function rowCounts(): array
    {
        $counts = [];
        foreach ($this->tables->all() as $table) {
            $counts[$table->name] = (int) $this->em->createQuery($table->countDql())->getSingleScalarResult();
        }
        $counts[AttachmentExporter::TABLE] = $this->attachments->totals()['count'];

        return $counts;
    }

    /**
     * Builds the archive.
     *
     * @return string the path of the archive; the caller sends it and deletes it
     */
    public function export(DataExportOptions $options): string
    {
        // The export holds everything the workshop knows about its clients:
        // nobody else on the machine gets to read it while it is being built.
        $previousUmask = umask(0o077);
        $workDir = sprintf('%s/%s%s', $this->workRoot, self::PREFIX, bin2hex(random_bytes(8)));
        $archivePath = $workDir . '.zip';

        try {
            $this->filesystem->mkdir($workDir, 0o700);
            $this->removeLeftovers();
            $this->build($archivePath, $workDir, $options);
        } catch (\Throwable $failure) {
            $this->filesystem->remove($archivePath);

            throw $failure;
        } finally {
            $this->filesystem->remove($workDir);
            umask($previousUmask);
        }

        return $archivePath;
    }

    private function removeLeftovers(): void
    {
        $expired = time() - self::LEFTOVER_SECONDS;

        foreach (glob($this->workRoot . '/' . self::PREFIX . '*') ?: [] as $path) {
            if ((int) @filemtime($path) < $expired) {
                $this->filesystem->remove($path);
            }
        }
    }

    private function build(string $archivePath, string $workDir, DataExportOptions $options): void
    {
        $timezone = $this->dates->timezone();
        $formatter = new CsvValueFormatter($options->dialect, $timezone);

        $archive = new \ZipArchive();
        if ($archive->open($archivePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create the export archive.');
        }

        $rowCounts = [];
        foreach ($this->tables->all() as $table) {
            $csvPath = $workDir . '/' . $table->fileName();
            $rowCounts[$table->name] = $this->writeTable($table, $csvPath, $formatter, $options->dialect);
            $this->addToArchive($archive, $csvPath, $table->fileName());
        }

        $attachmentsFile = AttachmentExporter::TABLE . '.csv';
        $rowCounts[AttachmentExporter::TABLE] = $this->attachments->export(
            $archive,
            $workDir . '/' . $attachmentsFile,
            $formatter,
            $options->dialect,
            $options->includeFiles,
        );
        $this->addToArchive($archive, $workDir . '/' . $attachmentsFile, $attachmentsFile);

        $archive->addFromString('README.txt', $this->readme->render(
            $rowCounts,
            $options,
            new \DateTimeImmutable('now', $timezone),
            $this->settings->getString(SettingsRegistry::SECTION_COMPANY, SettingsRegistry::KEY_COMPANY_NAME),
        ));

        // The files are read here, when the archive is written.
        if (!$archive->close()) {
            throw new \RuntimeException('Cannot write the export archive.');
        }
    }

    private function writeTable(ExportTable $table, string $csvPath, CsvValueFormatter $formatter, CsvDialect $dialect): int
    {
        $csv = new CsvFile($csvPath, $dialect, $table->headers());
        $types = $table->types();

        // Array hydration, not scalar: scalar hydration hands back dates,
        // enums and lists as the database driver returns them.
        $rows = $this->em->createQuery($table->dql())->toIterable([], AbstractQuery::HYDRATE_ARRAY);
        foreach ($rows as $row) {
            $cells = [];
            foreach ($types as $index => $type) {
                $cells[] = $formatter->format($row['c' . $index] ?? null, $type);
            }
            $csv->addRow($cells);
        }

        return $csv->close();
    }

    private function addToArchive(\ZipArchive $archive, string $path, string $entry): void
    {
        if (!$archive->addFile($path, $entry)) {
            throw new \RuntimeException(sprintf('Cannot add "%s" to the export.', $entry));
        }
    }
}
