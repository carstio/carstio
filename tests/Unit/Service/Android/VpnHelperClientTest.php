<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Android;

use App\Service\Android\VpnHelperClient;
use App\Service\Android\VpnHelperException;
use PHPUnit\Framework\TestCase;

final class VpnHelperClientTest extends TestCase
{
    private string $path;
    private string $requestFile;
    /** @var resource|null */
    private $process;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
        @unlink($this->path);
        @unlink($this->requestFile);
    }

    public function testStatusReadsJsonLineRequest(): void
    {
        $this->startServer('status');
        $result = (new VpnHelperClient($this->path))->status();

        self::assertTrue($result['configured']);
        self::assertSame(['action' => 'status'], json_decode((string) file_get_contents($this->requestFile), true));
    }

    public function testSetupSendsEndpointAndReturnsPng(): void
    {
        $this->startServer('setup');
        $result = (new VpnHelperClient($this->path))->setup('vpn.example.com');

        self::assertSame(base64_encode("\x89PNG\r\n\x1a\ntest"), $result['qr_png']);
        self::assertSame(
            ['action' => 'setup', 'endpoint' => 'vpn.example.com'],
            json_decode((string) file_get_contents($this->requestFile), true),
        );
    }

    public function testRekeySendsAnExplicitBoolean(): void
    {
        $this->startServer('setup');
        (new VpnHelperClient($this->path))->setup('vpn.example.com', true);

        self::assertSame(
            ['action' => 'setup', 'endpoint' => 'vpn.example.com', 'rekey' => true],
            json_decode((string) file_get_contents($this->requestFile), true),
        );
    }

    public function testErrorResponseThrowsHelperException(): void
    {
        $this->startServer('error');
        $this->expectException(VpnHelperException::class);
        $this->expectExceptionMessage('Denied by test');
        (new VpnHelperClient($this->path))->status();
    }

    public function testInvalidJsonThrowsHelperException(): void
    {
        $this->startServer('invalid');
        $this->expectException(VpnHelperException::class);
        $this->expectExceptionMessage('invalid JSON');
        (new VpnHelperClient($this->path))->status();
    }

    public function testOversizedResponseIsRejected(): void
    {
        $this->startServer('large');
        $this->expectException(VpnHelperException::class);
        $this->expectExceptionMessage('too large');
        (new VpnHelperClient($this->path))->status();
    }

    public function testMissingSocketIsUnavailable(): void
    {
        $this->path = sys_get_temp_dir() . '/carstio-missing-' . bin2hex(random_bytes(6)) . '.sock';
        $this->requestFile = $this->path . '.request';
        $this->expectException(VpnHelperException::class);
        $this->expectExceptionMessage('unavailable');
        (new VpnHelperClient($this->path))->status();
    }

    private function startServer(string $mode): void
    {
        $this->path = sys_get_temp_dir() . '/carstio-helper-' . bin2hex(random_bytes(6)) . '.sock';
        $this->requestFile = $this->path . '.request';
        $server = dirname(__DIR__, 3) . '/Support/vpn_helper_server.php';
        $this->process = proc_open(
            [PHP_BINARY, $server, $this->path, $mode, $this->requestFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($this->process);
        fclose($pipes[0]);

        $deadline = microtime(true) + 3;
        while (!file_exists($this->path) && microtime(true) < $deadline) {
            usleep(10000);
        }
        self::assertFileExists($this->path, 'The test socket server did not start.');
    }
}
