<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\Client\Client;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Settings -> Data export: who gets to it, what the page promises and what
 * the button delivers.
 */
final class DataExportControllerTest extends WebTestCase
{
    public function testTheExportIsForAdministratorsOnly(): void
    {
        $client = static::createClient();
        $client->request('GET', '/settings/export');
        self::assertResponseRedirects('/login');
        $client->request('POST', '/settings/export', ['data_export' => ['dialect' => 'standard']]);
        self::assertResponseRedirects('/login');

        // A mechanic sees clients and work orders, but not costs, and does not take the lot home.
        $client->loginUser($this->user('mechanic@carstio.local'));
        $client->request('GET', '/settings/export');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/settings/export', ['data_export' => ['dialect' => 'standard']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testThePageSaysWhatWillBeExported(): void
    {
        $client = $this->loginAdmin();
        $crawler = $client->request('GET', '/settings/export');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Data export');
        self::assertSelectorTextContains('.settings-nav-item.is-active', 'Data export');

        $clients = static::getContainer()->get(EntityManagerInterface::class)->getRepository(Client::class)->count([]);
        self::assertSame(
            ['clients.csv', 'Your clients', (string) $clients],
            $crawler->filter('[data-export-file="clients"] td')->each(static fn ($cell): string => $cell->text()),
        );
        self::assertCount(12, $crawler->filter('[data-export-contents] tbody tr'), 'Eleven CSV files and the uploaded files.');
        self::assertMatchesRegularExpression('/^\d+ files?, \d+(\.\d)? (KB|MB|GB)$/', $crawler->filter('[data-export-file="files"] td')->last()->text());

        // English: a comma-separated file is suggested; the uploaded files are included unless unticked.
        self::assertCount(1, $crawler->filter('input[name="data_export[dialect]"][value="standard"][checked]'));
        self::assertCount(1, $crawler->filter('input[name="data_export[includeFiles]"][checked]'));
        self::assertSame('false', $crawler->filter('form[name="data_export"]')->attr('data-turbo'), 'A download, not a page.');

        // The other settings pages lead here.
        $crawler = $client->request('GET', '/settings/company');
        self::assertCount(1, $crawler->filter('.settings-nav a[href="/settings/export"]'));
    }

    public function testASpreadsheetFormatIsSuggestedToThoseWhoWriteNumbersWithAComma(): void
    {
        $client = static::createClient();
        $admin = $this->user('admin@carstio.local');
        $admin->setPreferredLocale('bg');
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($admin);
        $crawler = $client->request('GET', '/settings/export');

        self::assertSelectorTextContains('h1', 'Експорт на данни');
        self::assertCount(1, $crawler->filter('input[name="data_export[dialect]"][value="spreadsheet"][checked]'));
    }

    public function testTheButtonDownloadsTheArchive(): void
    {
        $client = $this->loginAdmin();
        $client->request('GET', '/settings/export');
        $client->submitForm('Download export', ['data_export[dialect]' => 'spreadsheet']);

        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('application/zip', $response->headers->get('Content-Type'));
        self::assertMatchesRegularExpression(
            '/^attachment; filename=carstio-export-\d{4}-\d{2}-\d{2}-\d{4}\.zip$/',
            (string) $response->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        // Sent, and then removed from the server's temporary directory.
        self::assertFileDoesNotExist($response->getFile()->getPathname());

        $path = sys_get_temp_dir() . '/carstio-download-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($path, $client->getInternalResponse()->getContent());
        try {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path));
            self::assertNotFalse($zip->locateName('README.txt'));
            self::assertStringStartsWith("\xEF\xBB\xBFid;name;first_name;last_name;phone;email;notes\r\n", (string) $zip->getFromName('clients.csv'));
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function testAnUnknownFormatIsNotExported(): void
    {
        $client = $this->loginAdmin();
        $client->request('POST', '/settings/export', ['data_export' => ['dialect' => 'xml']]);

        self::assertResponseStatusCodeSame(422);
        self::assertNotInstanceOf(BinaryFileResponse::class, $client->getResponse());
    }

    private function loginAdmin(): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser($this->user('admin@carstio.local'));

        return $client;
    }

    private function user(string $email): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);

        return $user;
    }
}
