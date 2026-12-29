<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Entity\Attachment\Attachment;
use App\Entity\Car\Car;
use App\Entity\Client\Client;
use App\Entity\Client\Company;
use App\Entity\Part\Part;
use App\Entity\Sales\Offer;
use App\Entity\Sales\OfferItem;
use App\Entity\User;
use App\Entity\Workshop\Payment;
use App\Entity\Workshop\WorkOrder;
use App\Entity\Workshop\WorkOrderItem;
use App\Enum\AttachmentCategory;
use App\Enum\WorkOrderItemType;
use App\Service\Attachment\AttachmentManager;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Export\CsvDialect;
use App\Service\Export\DataExporter;
use App\Service\Export\DataExportOptions;
use App\Service\Export\ExportTables;
use App\Service\Formatting\DateFormatter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The export against the demo data: every record is in it, the files fit
 * together, and the uploaded files come along under their own names.
 */
final class DataExporterTest extends KernelTestCase
{
    private const FILES = [
        'clients' => Client::class,
        'companies' => Company::class,
        'cars' => Car::class,
        'parts' => Part::class,
        'offers' => Offer::class,
        'offer_items' => OfferItem::class,
        'work_orders' => WorkOrder::class,
        'work_order_items' => WorkOrderItem::class,
        'payments' => Payment::class,
        'users' => User::class,
        'attachments' => Attachment::class,
    ];

    private EntityManagerInterface $em;

    /** @var list<string> */
    private array $archives = [];

    /** @var list<Attachment> */
    private array $attachments = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->archives as $archive) {
            @unlink($archive);
        }

        // The database is rolled back after each test; the files are not.
        $storage = static::getContainer()->get(AttachmentStorage::class);
        foreach ($this->attachments as $attachment) {
            $storage->delete($attachment);
        }

        parent::tearDown();
    }

    public function testTheArchiveHoldsEveryRecordOfTheWorkshop(): void
    {
        $archive = $this->export(new DataExportOptions(CsvDialect::Standard));

        $entries = $this->entries($archive);
        foreach (array_keys(self::FILES) as $name) {
            self::assertContains($name . '.csv', $entries);
        }
        self::assertContains('README.txt', $entries);
        self::assertNotContains('settings.csv', $entries, 'Settings describe the software, not the work.');

        foreach (self::FILES as $name => $entity) {
            $rows = $this->csv($archive, $name . '.csv');
            self::assertCount($this->em->getRepository($entity)->count([]), $rows, $name);
            if ($name !== 'attachments') {
                self::assertNotEmpty($rows, 'The demo data has ' . $name . '.');
            }
        }

        self::assertSame($this->exporter()->rowCounts(), array_map(
            fn (string $name): int => \count($this->csv($archive, $name . '.csv')),
            array_combine(array_keys(self::FILES), array_keys(self::FILES)),
        ));
    }

    public function testARecordIsExportedAsItIs(): void
    {
        $workOrder = $this->workOrderWithEverything();
        $client = $workOrder->getClient();
        $car = $workOrder->getCar();

        $archive = $this->export(new DataExportOptions(CsvDialect::Standard));

        $row = $this->rowById($this->csv($archive, 'work_orders.csv'), (int) $workOrder->getId());
        self::assertSame($workOrder->getNumber(), $row['number']);
        self::assertSame($workOrder->getStatus()->value, $row['status']);
        self::assertSame((string) $client->getId(), $row['client_id']);
        self::assertSame($client->getName(), $row['client_name']);
        self::assertSame((string) $car->getId(), $row['car_id']);
        self::assertSame((string) $car->getLicensePlate(), $row['car_license_plate']);
        self::assertSame($car->getModel()->getName(), $row['car_model']);
        self::assertSame($car->getModel()->getBrand()->getName(), $row['car_brand']);
        self::assertSame($workOrder->getTotalAmount(), $row['total_amount']);
        self::assertSame($workOrder->getPaidAmount(), $row['paid_amount']);
        self::assertSame($workOrder->getCurrencyCode(), $row['currency']);
        self::assertSame($workOrder->getPaymentStatus()->value, $row['payment_status']);
        self::assertSame($workOrder->getComplaint(), $row['complaint']);

        // Times are those of the workshop's clock, whatever the server's is.
        $timezone = static::getContainer()->get(DateFormatter::class)->timezone();
        self::assertNotSame(0, $timezone->getOffset($workOrder->getOpenedAt()), 'The demo workshop is not on UTC.');
        self::assertSame($workOrder->getOpenedAt()->setTimezone($timezone)->format('Y-m-d H:i:s'), $row['opened_at']);
        self::assertSame($workOrder->getCreatedAt()->setTimezone($timezone)->format('Y-m-d H:i:s'), $row['created_at']);
        self::assertSame($workOrder->getClosedAt()?->setTimezone($timezone)->format('Y-m-d H:i:s') ?? '', $row['closed_at']);

        // Its lines, in the order they have on the document.
        $items = array_values(array_filter(
            $this->csv($archive, 'work_order_items.csv'),
            static fn (array $item): bool => $item['work_order_id'] === (string) $workOrder->getId(),
        ));
        self::assertCount($workOrder->getItems()->count(), $items);
        $positions = array_map(static fn (array $item): int => (int) $item['position'], $items);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);
        self::assertSame($workOrder->getNumber(), $items[0]['work_order_number']);
        self::assertNotNull(WorkOrderItemType::tryFrom($items[0]['type']), 'The stored value, not a translation.');

        // Its payments.
        $payments = array_filter(
            $this->csv($archive, 'payments.csv'),
            static fn (array $payment): bool => $payment['work_order_id'] === (string) $workOrder->getId(),
        );
        self::assertCount($workOrder->getPayments()->count(), $payments);
        foreach ($payments as $payment) {
            self::assertSame($client->getName(), $payment['client_name']);
            self::assertSame($workOrder->getCurrencyCode(), $payment['currency']);
        }

        // Yes and no, on every database engine.
        $parts = $this->csv($archive, 'parts.csv');
        foreach ($this->em->getRepository(Part::class)->findAll() as $part) {
            self::assertSame($part->isActive() ? 'yes' : 'no', $this->rowById($parts, (int) $part->getId())['active']);
        }

        // The client and the car themselves.
        $clientRow = $this->rowById($this->csv($archive, 'clients.csv'), (int) $client->getId());
        self::assertSame($client->getName(), $clientRow['name']);
        self::assertSame($client->getFirstName(), $clientRow['first_name']);
        self::assertSame($client->getLastName(), $clientRow['last_name']);
        self::assertSame($client->getPhone(), $clientRow['phone']);
        self::assertSame((string) $car->getVin(), $this->rowById($this->csv($archive, 'cars.csv'), (int) $car->getId())['vin']);
    }

    public function testEveryReferencePointsAtARowOfTheOtherFile(): void
    {
        $archive = $this->export(new DataExportOptions(CsvDialect::Standard));

        $ids = [];
        foreach (['clients', 'cars', 'parts', 'offers', 'work_orders'] as $name) {
            $ids[$name] = array_column($this->csv($archive, $name . '.csv'), 'id');
        }

        $references = [
            'companies' => ['client_id' => 'clients'],
            'cars' => ['client_id' => 'clients'],
            'offers' => ['client_id' => 'clients', 'car_id' => 'cars', 'work_order_id' => 'work_orders'],
            'offer_items' => ['offer_id' => 'offers', 'part_id' => 'parts'],
            'work_orders' => ['client_id' => 'clients', 'car_id' => 'cars'],
            'work_order_items' => ['work_order_id' => 'work_orders', 'part_id' => 'parts'],
            'payments' => ['work_order_id' => 'work_orders', 'client_id' => 'clients'],
        ];

        foreach ($references as $file => $columns) {
            foreach ($this->csv($archive, $file . '.csv') as $row) {
                foreach ($columns as $column => $target) {
                    if ($row[$column] !== '') {
                        self::assertContains($row[$column], $ids[$target], sprintf('%s.csv %s=%s', $file, $column, $row[$column]));
                    }
                }
            }
        }
    }

    public function testNoPasswordLeavesTheWorkshop(): void
    {
        $archive = $this->export(new DataExportOptions(CsvDialect::Standard));

        $users = $this->csv($archive, 'users.csv');
        self::assertSame(['id', 'full_name', 'email', 'roles', 'active', 'language', 'created_at'], array_keys($users[0]));

        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => 'admin@carstio.local']);
        self::assertSame('ROLE_ADMIN', $this->rowById($users, (int) $admin->getId())['roles']);

        $zip = new \ZipArchive();
        $zip->open($archive);
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $content = (string) $zip->getFromIndex($i);
            self::assertStringNotContainsString((string) $admin->getPassword(), $content, (string) $zip->getNameIndex($i));
            self::assertStringNotContainsString('$2y$', $content);
            self::assertStringNotContainsString('$argon2', $content);
        }
        $zip->close();
    }

    public function testASpreadsheetExportUsesSemicolonsAndDecimalCommas(): void
    {
        $workOrder = $this->workOrderWithEverything();
        $archive = $this->export(new DataExportOptions(CsvDialect::Spreadsheet));

        $raw = $this->read($archive, 'work_orders.csv');
        self::assertStringStartsWith("\xEF\xBB\xBFid;number;status;", $raw);

        $row = $this->rowById($this->csv($archive, 'work_orders.csv', ';'), (int) $workOrder->getId());
        self::assertSame(str_replace('.', ',', $workOrder->getTotalAmount()), $row['total_amount']);
        self::assertSame($workOrder->getNumber(), $row['number']);

        self::assertStringContainsString('separated by a semicolon; numbers have a decimal comma', $this->read($archive, 'README.txt'));
    }

    public function testUploadedFilesComeAlongUnderTheirOwnNames(): void
    {
        $workOrder = $this->workOrderWithEverything();
        $pdf = $this->attach($workOrder, 'Фактура: части?.pdf', '%PDF-1.4 the invoice', 'Supplier invoice');
        $photo = $this->attach($workOrder, 'photo.jpg', 'not really a photo', null);
        $lost = $this->attach($workOrder, 'lost.pdf', '%PDF-1.4 gone', null);
        static::getContainer()->get(AttachmentStorage::class)->delete($lost);

        $archive = $this->export(new DataExportOptions(CsvDialect::Standard));

        $folder = 'files/work_orders/' . $workOrder->getNumber() . '/';
        $pdfEntry = sprintf('%s%d-Фактура- части-.pdf', $folder, $pdf->getId());
        $photoEntry = sprintf('%s%d-photo.jpg', $folder, $photo->getId());

        self::assertSame('%PDF-1.4 the invoice', $this->read($archive, $pdfEntry));
        self::assertSame('not really a photo', $this->read($archive, $photoEntry));

        $rows = $this->csv($archive, 'attachments.csv');
        $row = $this->rowById($rows, (int) $pdf->getId());
        self::assertSame('work_order', $row['owner_type']);
        self::assertSame((string) $workOrder->getId(), $row['owner_id']);
        self::assertSame($workOrder->getNumber(), $row['owner_number']);
        self::assertSame('Фактура: части?.pdf', $row['original_filename'], 'The name as it was uploaded.');
        self::assertSame('Supplier invoice', $row['description']);
        self::assertSame((string) \strlen('%PDF-1.4 the invoice'), $row['size_bytes']);
        self::assertSame($pdfEntry, $row['file']);
        self::assertSame($photoEntry, $this->rowById($rows, (int) $photo->getId())['file']);

        // A file that is no longer on the server is listed, without a path, and does not stop the export.
        self::assertSame('', $this->rowById($rows, (int) $lost->getId())['file']);

        // Nothing in the archive can land outside the folder it is unpacked to.
        foreach ($this->entries($archive) as $entry) {
            self::assertStringStartsNotWith('/', $entry);
            self::assertStringNotContainsString('..', $entry);
            self::assertStringNotContainsString('\\', $entry);
        }
    }

    public function testFilesCanBeLeftOut(): void
    {
        $workOrder = $this->workOrderWithEverything();
        $pdf = $this->attach($workOrder, 'invoice.pdf', '%PDF-1.4 the invoice', null);

        $archive = $this->export(new DataExportOptions(CsvDialect::Standard, includeFiles: false));

        foreach ($this->entries($archive) as $entry) {
            self::assertStringStartsNotWith('files/', $entry);
        }
        $row = $this->rowById($this->csv($archive, 'attachments.csv'), (int) $pdf->getId());
        self::assertSame('invoice.pdf', $row['original_filename']);
        self::assertSame('', $row['file']);
        self::assertStringContainsString('made without the uploaded files', $this->read($archive, 'README.txt'));
    }

    public function testTheReadmeSaysWhatIsInTheArchive(): void
    {
        $archive = $this->export(new DataExportOptions(CsvDialect::Standard));
        $readme = $this->read($archive, 'README.txt');

        foreach (array_keys(self::FILES) as $name) {
            self::assertMatchesRegularExpression(
                sprintf('/^  %s\s+%d rows? +\S/m', preg_quote($name . '.csv', '/'), \count($this->csv($archive, $name . '.csv'))),
                $readme,
            );
        }
        self::assertStringContainsString('separated by a comma; numbers have a decimal point', $readme);
        self::assertStringContainsString('client_id      -> clients.csv', $readme);
        self::assertMatchesRegularExpression('/^Exported:  \d{4}-\d{2}-\d{2} \d{2}:\d{2} \(\S+\)\r?$/m', $readme);
    }

    public function testNothingIsLeftBehindBesidesTheArchive(): void
    {
        $root = (string) static::getContainer()->getParameter('app.export_work_dir');
        self::assertStringNotContainsString(sys_get_temp_dir(), $root, 'On disk, not in a temporary directory that may be kept in memory.');

        $before = glob($root . '/carstio-export-*') ?: [];
        $archive = $this->export(new DataExportOptions(CsvDialect::Standard));
        $after = glob($root . '/carstio-export-*') ?: [];

        self::assertSame([$archive], array_values(array_diff($after, $before)));
        self::assertSame('0600', substr(sprintf('%o', fileperms($archive)), -4), 'Only the web server reads the archive.');
    }

    public function testAnArchiveNobodyCameForIsRemovedByALaterExport(): void
    {
        $root = (string) static::getContainer()->getParameter('app.export_work_dir');
        $first = $this->export(new DataExportOptions(CsvDialect::Standard));

        // One download was interrupted two days ago, another is going on right now.
        $abandoned = $this->archives[] = $root . '/carstio-export-abandoned.zip';
        file_put_contents($abandoned, 'left behind');
        touch($abandoned, time() - 2 * 86400);
        $unrelated = $this->archives[] = $root . '/keep-me.txt';
        file_put_contents($unrelated, 'not ours');
        touch($unrelated, time() - 2 * 86400);

        $this->export(new DataExportOptions(CsvDialect::Standard));

        self::assertFileDoesNotExist($abandoned);
        self::assertFileExists($first, 'A recent archive may still be on its way to someone.');
        self::assertFileExists($unrelated);
    }

    /**
     * An entity gains a field: it is either exported or deliberately left
     * out here. Without this test a new field would silently stay behind.
     */
    public function testEveryFieldOfTheExportedRecordsIsAccountedFor(): void
    {
        $leftOut = [
            User::class => ['password'],
        ];

        foreach (static::getContainer()->get(ExportTables::class)->all() as $table) {
            $metadata = $this->em->getClassMetadata($table->entity);
            $expected = array_merge(
                $metadata->getFieldNames(),
                array_filter($metadata->getAssociationNames(), $metadata->isSingleValuedAssociation(...)),
            );

            $expressions = implode(' ', array_column(array_values($table->columns), 0));
            foreach (array_diff($expected, $leftOut[$table->entity] ?? []) as $field) {
                self::assertMatchesRegularExpression(
                    sprintf('/\b%s\.%s\b|\b%s\.\w+/', preg_quote($table->alias, '/'), preg_quote($field, '/'), preg_quote($this->joinAlias($table->joins, $table->alias, $field), '/')),
                    $expressions,
                    sprintf('%s::$%s is not in %s', $table->entity, $field, $table->fileName()),
                );
            }
        }
    }

    /**
     * The alias a to-one association is joined under ("LEFT JOIN car.client client" -> "client").
     */
    private function joinAlias(string $joins, string $alias, string $field): string
    {
        return preg_match(sprintf('/\b%s\.%s (\w+)/', preg_quote($alias, '/'), preg_quote($field, '/')), $joins, $match) === 1
            ? $match[1]
            : '__not_joined__';
    }

    private function exporter(): DataExporter
    {
        return static::getContainer()->get(DataExporter::class);
    }

    private function export(DataExportOptions $options): string
    {
        return $this->archives[] = $this->exporter()->export($options);
    }

    /**
     * A work order of the demo data that has lines and at least one payment.
     */
    private function workOrderWithEverything(): WorkOrder
    {
        foreach ($this->em->getRepository(WorkOrder::class)->findBy([], ['id' => 'ASC']) as $workOrder) {
            if ($workOrder->getItems()->count() > 1 && $workOrder->getPayments()->count() > 0) {
                return $workOrder;
            }
        }

        self::fail('The demo data has no work order with lines and a payment.');
    }

    private function attach(WorkOrder $workOrder, string $name, string $content, ?string $description): Attachment
    {
        $path = sys_get_temp_dir() . '/carstio-upload-' . bin2hex(random_bytes(4));
        file_put_contents($path, $content);

        return $this->attachments[] = static::getContainer()->get(AttachmentManager::class)->createForWorkOrder(
            $workOrder,
            new UploadedFile($path, $name, null, null, true),
            AttachmentCategory::Other,
            $description,
            null,
        );
    }

    /**
     * @return list<string>
     */
    private function entries(string $archive): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archive));

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $entries;
    }

    private function read(string $archive, string $entry): string
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archive));
        $content = $zip->getFromName($entry);
        $zip->close();

        self::assertIsString($content, $entry . ' is in the archive.');

        return $content;
    }

    /**
     * @return list<array<string, string>> the rows of a CSV file, by header
     */
    private function csv(string $archive, string $entry, string $delimiter = ','): array
    {
        $content = $this->read($archive, $entry);
        self::assertStringStartsWith("\xEF\xBB\xBF", $content);

        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, substr($content, 3));
        rewind($stream);

        $headers = fgetcsv($stream, null, $delimiter, '"', '');
        self::assertIsArray($headers);

        $rows = [];
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            self::assertCount(\count($headers), $cells, $entry . ': every row has every column.');
            $rows[] = array_combine($headers, $cells);
        }
        fclose($stream);

        return $rows;
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return array<string, string>
     */
    private function rowById(array $rows, int $id): array
    {
        foreach ($rows as $row) {
            if ($row['id'] === (string) $id) {
                return $row;
            }
        }

        self::fail(sprintf('No row with id %d.', $id));
    }
}
