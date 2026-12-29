<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\Settings\AndroidConnectionType;
use App\Service\Android\VpnHelperClient;
use App\Service\Android\VpnHelperException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AndroidController extends AbstractController
{
    private const ANDROID_SOURCE_FILES = [
        'android/MainActivity.java',
        'android/AndroidManifest.xml',
        'android/construire.sh',
        'android/icone.svg',
        'android/res/values/carstio.xml',
        'android/res/xml/network_security_config.xml',
    ];

    #[Route('/settings/android', name: 'app_settings_android', methods: ['GET', 'POST'])]
    public function index(Request $request, VpnHelperClient $helper, LoggerInterface $logger): Response
    {
        $form = $this->createForm(AndroidConnectionType::class);
        $form->handleRequest($request);
        $qrPng = null;
        $statusCode = Response::HTTP_OK;

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $current = $helper->status();
                $rekey = (bool) ($current['configured'] ?? false);
                $result = $helper->setup((string) $form->get('endpoint')->getData(), $rekey);
                $qrPng = $this->validatedPng($result['qr_png'] ?? null);
                $this->addFlash('success', 'flash.settings.android.created');
            } catch (VpnHelperException $e) {
                $logger->warning('Android VPN setup failed: ' . $e->getMessage());
                $this->addFlash('error', 'flash.settings.android.helper_error');
                $statusCode = Response::HTTP_BAD_GATEWAY;
            }
        } elseif ($form->isSubmitted()) {
            $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return $this->renderPage($form, $helper, $qrPng, $statusCode);
    }

    #[Route('/settings/android/remove', name: 'app_settings_android_remove', methods: ['POST'])]
    public function remove(Request $request, VpnHelperClient $helper, LoggerInterface $logger): Response
    {
        if (!$this->isCsrfTokenValid('remove-android-vpn', $request->request->get('_token'))
            || $request->request->get('confirm') !== 'yes'
        ) {
            $this->addFlash('error', 'flash.settings.android.remove_confirmation');

            return $this->redirectToRoute('app_settings_android');
        }

        try {
            $helper->remove();
            $this->addFlash('success', 'flash.settings.android.removed');
        } catch (VpnHelperException $e) {
            $logger->warning('Android VPN removal failed: ' . $e->getMessage());
            $this->addFlash('error', 'flash.settings.android.helper_error');
        }

        return $this->redirectToRoute('app_settings_android');
    }

    #[Route('/settings/android/apk', name: 'app_settings_android_apk', methods: ['GET'])]
    public function apk(#[Autowire('%kernel.project_dir%')] string $projectDir): Response
    {
        $relative = 'var/appli/carstio.apk';
        if (!$this->isRegularFileWithoutSymlinks($projectDir, $relative)) {
            throw $this->createNotFoundException('Build the APK with android/construire.sh first.');
        }
        $contents = $this->readRegularFileWithoutSymlinks($projectDir, $relative);
        $response = new StreamedResponse(static function () use ($contents): void {
            echo $contents;
        });
        $response->headers->set('Content-Type', 'application/vnd.android.package-archive');
        $response->headers->set('Content-Disposition', 'attachment; filename="carstio.apk"');
        $response->headers->set('Content-Length', (string) strlen($contents));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/settings/android/source', name: 'app_settings_android_source', methods: ['GET'])]
    public function source(#[Autowire('%kernel.project_dir%')] string $projectDir): Response
    {
        if (!$this->androidSourcesAvailable($projectDir)) {
            throw $this->createNotFoundException('Android sources are not installed.');
        }

        $files = [];
        foreach (self::ANDROID_SOURCE_FILES as $relative) {
            $files[$relative] = $this->readRegularFileWithoutSymlinks($projectDir, $relative);
        }
        $zip = $this->createSourceZip($files);
        $response = new StreamedResponse(static function () use ($zip): void {
            echo $zip;
        });
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Content-Disposition', 'attachment; filename="carstio-android-source.zip"');
        $response->headers->set('Content-Length', (string) strlen($zip));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function isRegularFileWithoutSymlinks(string $projectDir, string $relative): bool
    {
        clearstatcache(true);
        if (is_link($projectDir)) {
            return false;
        }

        $path = $projectDir;
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
            $path .= '/' . $segment;
            if (is_link($path)) {
                return false;
            }
        }

        return is_file($path);
    }

    private function readRegularFileWithoutSymlinks(string $projectDir, string $relative): string
    {
        $binary = getenv('CARSTIO_SAFE_READ_BIN');
        if (!is_string($binary) || $binary === '') {
            $binary = '/usr/local/bin/carstio-safe-read';
        }
        if (!is_executable($binary)) {
            throw new \RuntimeException('The safe file reader is not installed.');
        }

        $process = proc_open(
            [$binary, $projectDir, $relative],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the safe file reader.');
        }

        fclose($pipes[0]);
        $contents = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0 || $contents === false || $error === false) {
            throw new \RuntimeException('The safe file reader rejected the requested path.');
        }

        return $contents;
    }

    /** @param array<string, string> $files */
    private function createSourceZip(array $files): string
    {
        $local = '';
        $central = '';
        $dosTime = 0;
        $dosDate = 33; // 1980-01-01, for reproducible archives.

        foreach ($files as $name => $contents) {
            $offset = strlen($local);
            $nameLength = strlen($name);
            $size = strlen($contents);
            $crc = crc32($contents);
            $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, $dosTime, $dosDate, $crc, $size, $size, $nameLength, 0);
            $local .= $header . $name . $contents;
            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, 0, 0, $dosTime, $dosDate, $crc, $size, $size,
                $nameLength, 0, 0, 0, 0, 0, $offset,
            ) . $name;
        }

        $count = count($files);

        return $local . $central . pack(
            'VvvvvVVv',
            0x06054b50, 0, 0, $count, $count, strlen($central), strlen($local), 0,
        );
    }

    private function androidSourcesAvailable(string $projectDir): bool
    {
        foreach (self::ANDROID_SOURCE_FILES as $relative) {
            if (!$this->isRegularFileWithoutSymlinks($projectDir, $relative)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param FormInterface<array{endpoint: string|null}|null> $form
     */
    private function renderPage(FormInterface $form, VpnHelperClient $helper, ?string $qrPng, int $statusCode): Response
    {
        $status = ['available' => false, 'configured' => false, 'units' => []];
        try {
            $raw = $helper->status();
            $status['available'] = true;
            $status['configured'] = (bool) ($raw['configured'] ?? false);
            $status['units'] = is_array($raw['units'] ?? null) ? $raw['units'] : [];
        } catch (VpnHelperException) {
            // The page remains useful for manual setup and APK/source downloads.
        }

        $projectDir = (string) $this->getParameter('kernel.project_dir');
        $response = $this->render('settings/android.html.twig', [
            'form' => $form,
            'status' => $status,
            'qr_png' => $qrPng,
            'apk_available' => $this->isRegularFileWithoutSymlinks($projectDir, 'var/appli/carstio.apk'),
            'source_available' => $this->androidSourcesAvailable($projectDir),
            'active_section' => 'android',
        ]);
        $response->setStatusCode($statusCode);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function validatedPng(mixed $encoded): string
    {
        if (!is_string($encoded) || strlen($encoded) > 2800000) {
            throw new VpnHelperException('Invalid QR image size.');
        }
        $decoded = base64_decode($encoded, true);
        if ($decoded === false || !str_starts_with($decoded, "\x89PNG\r\n\x1a\n")) {
            throw new VpnHelperException('Invalid QR image.');
        }

        return $encoded;
    }
}
