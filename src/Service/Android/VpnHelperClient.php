<?php

declare(strict_types=1);

namespace App\Service\Android;

/** JSON-line client for the fixed-action, peer-credential-checked host socket. */
class VpnHelperClient
{
    private const MAX_RESPONSE = 3 * 1024 * 1024;

    public function __construct(
        private readonly string $socketPath = '/run/carstio-vpn-helper.sock',
    ) {
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        return $this->request(['action' => 'status'], 3);
    }

    /** @return array<string, mixed> */
    public function setup(string $endpoint, bool $rekey = false): array
    {
        $payload = ['action' => 'setup', 'endpoint' => $endpoint];
        if ($rekey) {
            $payload['rekey'] = true;
        }

        return $this->request($payload, 240);
    }

    /** @return array<string, mixed> */
    public function remove(): array
    {
        return $this->request(['action' => 'remove'], 240);
    }

    /**
     * @param array<string, string|bool> $payload
     *
     * @return array<string, mixed>
     */
    private function request(array $payload, int $timeout): array
    {
        $socket = @stream_socket_client('unix://' . $this->socketPath, $errorCode, $errorMessage, $timeout);
        if ($socket === false) {
            throw new VpnHelperException('The host VPN assistant is unavailable.');
        }

        try {
            stream_set_timeout($socket, $timeout);
            $json = json_encode($payload, \JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($socket, $json) !== strlen($json)) {
                throw new VpnHelperException('Could not write to the host VPN assistant.');
            }

            $data = '';
            while (!str_ends_with($data, "\n")) {
                $chunk = fread($socket, 8192);
                if ($chunk === false) {
                    throw new VpnHelperException('Could not read from the host VPN assistant.');
                }
                if ($chunk === '') {
                    $meta = stream_get_meta_data($socket);
                    if ($meta['timed_out']) {
                        throw new VpnHelperException('The host VPN assistant timed out.');
                    }
                    if (feof($socket)) {
                        break;
                    }
                    continue;
                }
                $data .= $chunk;
                if (strlen($data) > self::MAX_RESPONSE) {
                    throw new VpnHelperException('The host VPN assistant response is too large.');
                }
            }
        } finally {
            fclose($socket);
        }

        try {
            $response = json_decode($data, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new VpnHelperException('The host VPN assistant returned invalid JSON.', 0, $e);
        }
        if (!is_array($response)) {
            throw new VpnHelperException('The host VPN assistant returned an invalid response.');
        }
        if (($response['ok'] ?? false) !== true) {
            $message = $response['error'] ?? 'The host VPN assistant rejected the request.';
            throw new VpnHelperException(is_string($message) ? $message : 'The host VPN assistant rejected the request.');
        }

        return $response;
    }
}
