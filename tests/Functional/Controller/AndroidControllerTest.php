<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\AndroidController;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Android\VpnHelperClient;
use App\Service\Android\VpnHelperException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AndroidControllerTest extends WebTestCase
{
    public function testAndroidPagesRequireAnAdministrator(): void
    {
        $client = static::createClient();
        $client->request('GET', '/settings/android');
        self::assertResponseRedirects('/login');

        $client->loginUser($this->user('mechanic@carstio.local'));
        foreach (['/settings/android', '/settings/android/apk', '/settings/android/source'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
    }

    public function testPageWorksWithoutHelperAndDisablesRootAction(): void
    {
        $helper = $this->createStub(VpnHelperClient::class);
        $helper->method('status')->willThrowException(new VpnHelperException('No socket.'));
        $client = $this->loginAdmin($helper);
        $client->request('GET', '/settings/android');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Android connection');
        self::assertSelectorTextContains('.status-badge', 'Assistant not installed');
        self::assertCount(1, $client->getCrawler()->filter('button[type="submit"][disabled]'));
        self::assertCount(1, $client->getCrawler()->filter('a[href="/settings/android/source"]'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    #[DataProvider('validEndpoints')]
    public function testSetupDisplaysPngOnceWithNoStore(string $endpoint): void
    {
        $png = base64_encode("\x89PNG\r\n\x1a\ntest-image");
        $helper = $this->createMock(VpnHelperClient::class);
        $helper->method('status')->willReturn(['ok' => true, 'configured' => false, 'units' => []]);
        $helper->expects(self::once())->method('setup')->with($endpoint, false)->willReturn([
            'ok' => true,
            'qr_png' => $png,
        ]);
        $client = $this->loginAdmin($helper);
        $crawler = $client->request('GET', '/settings/android');
        $form = $crawler->filter('form[name="android_connection"]')->form();
        $form['android_connection[endpoint]'] = $endpoint;
        $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $client->getCrawler()->filter('img[src^="data:image/png;base64,"]'));
        self::assertSame('data:image/png;base64,' . $png, $client->getCrawler()->filter('img[src^="data:image/png;base64,"]')->attr('src'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testConfiguredTunnelCanBeRekeyed(): void
    {
        $png = base64_encode("\x89PNG\r\n\x1a\nnew-key");
        $helper = $this->createMock(VpnHelperClient::class);
        $helper->method('status')->willReturn(['ok' => true, 'configured' => true, 'units' => []]);
        $helper->expects(self::once())->method('setup')->with('vpn.example.com', true)->willReturn([
            'ok' => true,
            'qr_png' => $png,
        ]);
        $client = $this->loginAdmin($helper);
        $crawler = $client->request('GET', '/settings/android');
        self::assertSelectorTextContains('form[name="android_connection"] button[type="submit"]', 'Replace tunnel and display new QR code');
        $form = $crawler->filter('form[name="android_connection"]')->form();
        $form['android_connection[endpoint]'] = 'vpn.example.com';
        $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $client->getCrawler()->filter('img[src^="data:image/png;base64,"]'));
    }

    /** @return iterable<string, array{string}> */
    public static function validEndpoints(): iterable
    {
        yield 'DNS name' => ['vpn.example.com'];
        yield 'IPv4 address' => ['192.0.2.10'];
    }

    #[DataProvider('invalidEndpoints')]
    public function testInvalidEndpointIsRejectedWithoutCallingSetup(string $endpoint): void
    {
        $helper = $this->createMock(VpnHelperClient::class);
        $helper->method('status')->willReturn(['ok' => true, 'configured' => false, 'units' => []]);
        $helper->expects(self::never())->method('setup');
        $client = $this->loginAdmin($helper);
        $crawler = $client->request('GET', '/settings/android');
        $form = $crawler->filter('form[name="android_connection"]')->form();
        $form['android_connection[endpoint]'] = $endpoint;
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.invalid-feedback');
        self::assertStringNotContainsString('settings.android.error.endpoint_invalid', (string) $client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidEndpoints(): iterable
    {
        yield 'scheme' => ['https://vpn.example.com'];
        yield 'port' => ['vpn.example.com:51820'];
        yield 'invalid IPv4' => ['999.1.1.1'];
        yield 'leading hyphen' => ['-bad.example'];
        yield 'trailing dot' => ['vpn.example.com.'];
        yield 'underscore' => ['bad_host.example'];
    }

    public function testHelperErrorDoesNotLeakHostDetails(): void
    {
        $helper = $this->createMock(VpnHelperClient::class);
        $helper->method('status')->willReturn(['ok' => true, 'configured' => false, 'units' => []]);
        $helper->expects(self::once())->method('setup')->willThrowException(new VpnHelperException('Sensitive host path.'));
        $client = $this->loginAdmin($helper);
        $crawler = $client->request('GET', '/settings/android');
        $form = $crawler->filter('form[name="android_connection"]')->form();
        $form['android_connection[endpoint]'] = 'vpn.example.com';
        $client->submit($form);

        self::assertResponseStatusCodeSame(502);
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('The host VPN assistant could not complete the request.', $content);
        self::assertStringNotContainsString('Sensitive host path', $content);
    }

    public function testRemoveRequiresConfirmationAndValidCsrf(): void
    {
        $helper = $this->createMock(VpnHelperClient::class);
        $helper->method('status')->willReturn(['ok' => true, 'configured' => true, 'units' => []]);
        $helper->expects(self::never())->method('remove');
        $client = $this->loginAdmin($helper);
        $client->request('POST', '/settings/android/remove', ['_token' => 'invalid', 'confirm' => 'yes']);
        self::assertResponseRedirects('/settings/android');
    }

    public function testConfirmedRemoveCallsHelper(): void
    {
        $helper = $this->createMock(VpnHelperClient::class);
        $helper->method('status')->willReturn(['ok' => true, 'configured' => true, 'units' => []]);
        $helper->expects(self::once())->method('remove')->willReturn(['ok' => true]);
        $client = $this->loginAdmin($helper);
        $crawler = $client->request('GET', '/settings/android');
        $token = $crawler->filter('form[action="/settings/android/remove"] input[name="_token"]')->attr('value');
        $client->request('POST', '/settings/android/remove', ['_token' => $token, 'confirm' => 'yes']);

        self::assertResponseRedirects('/settings/android');
    }

    public function testApkDownloadServesTheBuiltFile(): void
    {
        $client = $this->loginAdmin();
        $projectDir = (string) static::getContainer()->getParameter('kernel.project_dir');
        $path = $projectDir . '/var/appli/carstio.apk';
        $created = !is_file($path);
        if ($created) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'test-apk');
        }

        try {
            $expected = file_get_contents($path);
            $client->request('GET', '/settings/android/apk');

            self::assertResponseIsSuccessful();
            self::assertInstanceOf(StreamedResponse::class, $client->getResponse());
            self::assertSame('application/vnd.android.package-archive', $client->getResponse()->headers->get('Content-Type'));
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            self::assertSame($expected, $client->getInternalResponse()->getContent());
        } finally {
            if ($created) {
                @unlink($path);
            }
        }
    }

    public function testSourceArchiveContainsOnlyPublicAllowlistedCode(): void
    {
        $client = $this->loginAdmin();
        $projectDir = (string) static::getContainer()->getParameter('kernel.project_dir');
        $names = ['test-secret.jks', 'test.apk', 'mot-de-passe', 'test.p12', 'phone-qr.png', 'keystore.properties'];
        $artifacts = array_map(fn (string $name): string => $projectDir . '/android/' . $name, $names);
        foreach ($artifacts as $artifact) {
            self::assertFileDoesNotExist($artifact);
            file_put_contents($artifact, 'not-public');
        }
        $target = $projectDir . '/var/android-source-test-' . bin2hex(random_bytes(4));
        $link = $projectDir . '/android/test-linked-secret';
        file_put_contents($target, 'not-public');
        self::assertFileDoesNotExist($link);
        self::assertTrue(symlink($target, $link));

        try {
            $client->request('GET', '/settings/android/source');

            self::assertResponseIsSuccessful();
            self::assertInstanceOf(StreamedResponse::class, $client->getResponse());
            self::assertSame('application/zip', $client->getResponse()->headers->get('Content-Type'));
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));

            $path = sys_get_temp_dir() . '/carstio-android-test-' . bin2hex(random_bytes(4)) . '.zip';
            file_put_contents($path, $client->getInternalResponse()->getContent());
            try {
                $zip = new \ZipArchive();
                self::assertTrue($zip->open($path));
                self::assertSame(6, $zip->numFiles);
                self::assertNotFalse($zip->locateName('android/MainActivity.java'));
                self::assertSame(file_get_contents($projectDir . '/android/MainActivity.java'), $zip->getFromName('android/MainActivity.java'));
                self::assertNotFalse($zip->locateName('android/construire.sh'));
                self::assertNotFalse($zip->locateName('android/res/values/carstio.xml'));
                foreach ($names as $name) {
                    self::assertFalse($zip->locateName('android/' . $name));
                }
                self::assertFalse($zip->locateName('android/test-linked-secret'));
                $zip->close();
            } finally {
                @unlink($path);
            }
        } finally {
            foreach ($artifacts as $artifact) {
                @unlink($artifact);
            }
            @unlink($link);
            @unlink($target);
        }
    }

    public function testSymlinkedSourceComponentsAreRejected(): void
    {
        $root = sys_get_temp_dir() . '/carstio-source-path-' . bin2hex(random_bytes(4));
        $controller = new AndroidController();
        $method = new \ReflectionMethod(AndroidController::class, 'isRegularFileWithoutSymlinks');
        $method->setAccessible(true);
        $relative = 'android/res/values/carstio.xml';

        try {
            mkdir($root . '/real', 0777, true);
            mkdir($root . '/android/res/values', 0777, true);
            file_put_contents($root . '/real/carstio.xml', 'public');
            file_put_contents($root . '/android/res/values/carstio.xml', 'public');
            self::assertTrue($method->invoke($controller, $root, $relative));

            unlink($root . '/android/res/values/carstio.xml');
            rmdir($root . '/android/res/values');
            self::assertTrue(symlink($root . '/real', $root . '/android/res/values'));
            self::assertFalse($method->invoke($controller, $root, $relative));

            unlink($root . '/android/res/values');
            mkdir($root . '/android/res/values');
            self::assertTrue(symlink($root . '/real/carstio.xml', $root . '/android/res/values/carstio.xml'));
            self::assertFalse($method->invoke($controller, $root, $relative));
        } finally {
            @unlink($root . '/android/res/values/carstio.xml');
            @unlink($root . '/android/res/values');
            @rmdir($root . '/android/res/values');
            @rmdir($root . '/android/res');
            @rmdir($root . '/android');
            @unlink($root . '/real/carstio.xml');
            @rmdir($root . '/real');
            @rmdir($root);
        }
    }

    private function loginAdmin(?VpnHelperClient $helper = null): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        if ($helper !== null) {
            static::getContainer()->set(VpnHelperClient::class, $helper);
        }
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
