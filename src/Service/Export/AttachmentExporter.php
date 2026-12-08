<?php

declare(strict_types=1);

namespace App\Service\Export;

use App\Entity\Attachment\Attachment;
use App\Entity\Sales\Offer;
use App\Entity\Workshop\WorkOrder;
use App\Enum\AttachmentOwnerType;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Export\ExportColumnType as Type;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The uploaded files of an export: attachments.csv, which lists every
 * attachment, and the files themselves under files/.
 *
 * On the server a file has a random name; in the archive it gets back the
 * name it was uploaded with and sits in a folder named after what it
 * belongs to (files/work_orders/WO-2026-0001/12-invoice.pdf), so the
 * archive can be browsed without the list. The attachment's id in front
 * keeps two files with the same name apart.
 */
final class AttachmentExporter
{
    public const TABLE = 'attachments';

    private const COLUMNS = [
        'id' => Type::Integer,
        'owner_type' => Type::Text,
        'owner_id' => Type::Integer,
        'owner_number' => Type::Text,
        'category' => Type::Text,
        'original_filename' => Type::Text,
        'mime_type' => Type::Text,
        'size_bytes' => Type::Integer,
        'description' => Type::Text,
        'uploaded_by' => Type::Text,
        'created_at' => Type::DateTime,
        'file' => Type::Text,
    ];

    /** Owners that have a number people know them by, and the folder their files go to. */
    private const NUMBERED_OWNERS = [
        AttachmentOwnerType::WorkOrder->value => [WorkOrder::class, 'work_orders'],
        AttachmentOwnerType::Offer->value => [Offer::class, 'offers'],
    ];

    private const MAX_NAME_LENGTH = 120;

    /** @var array<string, array<int, string>> owner type => owner id => number */
    private array $numbers = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AttachmentStorage $storage,
    ) {
    }

    /**
     * @return array{count: int, bytes: int} how many attachments there are and what their files add up to
     */
    public function totals(): array
    {
        $row = $this->em->createQuery(sprintf('SELECT COUNT(a.id) AS files, SUM(a.size) AS bytes FROM %s a', Attachment::class))
            ->getSingleResult();

        return ['count' => (int) $row['files'], 'bytes' => (int) $row['bytes']];
    }

    /**
     * Writes attachments.csv to $csvPath and, when asked to, adds the files
     * to the archive.
     *
     * @return int the number of attachments listed
     */
    public function export(\ZipArchive $archive, string $csvPath, CsvValueFormatter $formatter, CsvDialect $dialect, bool $includeFiles): int
    {
        $this->numbers = [];
        $csv = new CsvFile($csvPath, $dialect, array_keys(self::COLUMNS));

        $query = $this->em->createQuery(sprintf('SELECT a, u FROM %s a LEFT JOIN a.uploadedBy u ORDER BY a.id', Attachment::class));

        /** @var Attachment $attachment */
        foreach ($query->toIterable() as $attachment) {
            $entry = '';
            if ($includeFiles && $this->storage->exists($attachment)) {
                $entry = $this->entryName($attachment);
                $this->addFile($archive, $this->storage->absolutePath($attachment), $entry);
            }

            $values = [
                'id' => $attachment->getId(),
                'owner_type' => $attachment->getOwnerType(),
                'owner_id' => $attachment->getOwnerId(),
                'owner_number' => $this->ownerNumber($attachment),
                'category' => $attachment->getCategory(),
                'original_filename' => $attachment->getOriginalFilename(),
                'mime_type' => $attachment->getMimeType(),
                'size_bytes' => $attachment->getSize(),
                'description' => $attachment->getDescription(),
                'uploaded_by' => $attachment->getUploadedBy()?->getFullName(),
                'created_at' => $attachment->getCreatedAt(),
                'file' => $entry,
            ];

            $cells = [];
            foreach (self::COLUMNS as $header => $type) {
                $cells[] = $formatter->format($values[$header], $type);
            }
            $csv->addRow($cells);

            $this->em->detach($attachment);
        }

        $this->numbers = [];

        return $csv->close();
    }

    /**
     * Where a file goes in the archive.
     */
    private function entryName(Attachment $attachment): string
    {
        $ownerType = $attachment->getOwnerType()->value;
        $folder = self::NUMBERED_OWNERS[$ownerType][1] ?? $ownerType;
        $owner = $this->ownerNumber($attachment) ?? (string) $attachment->getOwnerId();

        return sprintf(
            'files/%s/%s/%d-%s',
            $folder,
            $this->safeName($owner, 'unknown'),
            (int) $attachment->getId(),
            $this->safeName($attachment->getOriginalFilename(), 'file'),
        );
    }

    private function addFile(\ZipArchive $archive, string $path, string $entry): void
    {
        if (!$archive->addFile($path, $entry)) {
            throw new \RuntimeException(sprintf('Cannot add "%s" to the export.', $entry));
        }

        // Photos and PDFs are compressed already; storing them as they are
        // costs no size and saves most of the time an export takes.
        $archive->setCompressionName($entry, \ZipArchive::CM_STORE);
    }

    private function ownerNumber(Attachment $attachment): ?string
    {
        $ownerType = $attachment->getOwnerType()->value;
        if (!isset(self::NUMBERED_OWNERS[$ownerType])) {
            return null;
        }

        if (!isset($this->numbers[$ownerType])) {
            $rows = $this->em->createQuery(sprintf('SELECT o.id, o.number FROM %s o', self::NUMBERED_OWNERS[$ownerType][0]))
                ->getArrayResult();
            $this->numbers[$ownerType] = array_column($rows, 'number', 'id');
        }

        return $this->numbers[$ownerType][$attachment->getOwnerId()] ?? null;
    }

    /**
     * A name that every system accepts as one path segment: nothing that
     * separates folders, nothing Windows refuses, no leading or trailing
     * dots or spaces. Letters of any alphabet are kept.
     */
    private function safeName(string $name, string $fallback): string
    {
        $name = preg_replace('#[\x00-\x1F\x7F<>:"/\\\\|?*]+#u', '-', $name) ?? '';
        $name = trim($name, " .-\t");

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $extension = pathinfo($name, \PATHINFO_EXTENSION);
            $extension = $extension !== '' && mb_strlen($extension) <= 10 ? '.' . $extension : '';
            $name = rtrim(mb_substr($name, 0, self::MAX_NAME_LENGTH - mb_strlen($extension)), ' .') . $extension;
        }

        return $name === '' ? $fallback : $name;
    }
}
