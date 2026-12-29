<?php

declare(strict_types=1);

namespace App\Service\Signature;

use App\Service\Settings\SettingsProvider;
use App\Settings\SettingsRegistry;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** HTTP client for a self-hosted DocuSeal server. */
class DocuSeal
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly SettingsProvider $settings,
    ) {
    }

    public function isConfigured(): bool
    {
        $baseUrl = $this->baseUrl();

        return $baseUrl !== ''
            && !str_contains($baseUrl, '?')
            && !str_contains($baseUrl, '#')
            && $this->token() !== ''
            && $this->templateId() > 0;
    }

    /**
     * Creates a submission with read-only values and without sending an email.
     *
     * @param array<string, string> $values field name => text shown to the signer
     *
     * @return array{id: int, url: string}
     */
    public function create(string $clientName, array $values): array
    {
        $fields = [];
        foreach ($values as $name => $value) {
            $fields[] = ['name' => $name, 'default_value' => $value, 'readonly' => true];
        }

        $submitters = $this->call('POST', '/api/submissions', [
            'template_id' => $this->templateId(),
            'send_email' => false,
            'submitters' => [['name' => $clientName, 'fields' => $fields]],
        ]);
        $submitter = $submitters[0] ?? null;
        if (
            !is_array($submitter)
            || !isset($submitter['submission_id'], $submitter['slug'])
            || !is_numeric($submitter['submission_id'])
            || (int) $submitter['submission_id'] <= 0
            || !is_string($submitter['slug'])
            || $submitter['slug'] === ''
        ) {
            throw new SignatureException('DocuSeal returned no signature link.');
        }

        $id = (int) $submitter['submission_id'];
        $responseValues = $submitter['values'] ?? [];
        $kept = [];
        if (is_array($responseValues)) {
            foreach ($responseValues as $value) {
                if (is_array($value) && isset($value['field']) && is_string($value['field'])) {
                    $kept[] = $value['field'];
                }
            }
        }

        // DocuSeal silently omits values for fields absent from the template.
        $missing = array_diff(array_keys($values), $kept);
        if ($missing !== []) {
            $this->erase($id);

            throw new SignatureException(sprintf('The DocuSeal template has no fields named: %s.', implode(', ', $missing)));
        }

        return ['id' => $id, 'url' => $this->baseUrl() . '/s/' . rawurlencode($submitter['slug'])];
    }

    /** @return array<mixed>|null null when the server no longer has the submission */
    public function find(int $id): ?array
    {
        return $this->call('GET', '/api/submissions/' . $id, allowMissing: true);
    }

    /** Downloads a PDF from the configured server, ignoring the URL's origin. */
    public function download(string $url): string
    {
        $this->assertConfigured();
        $path = parse_url($url, \PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($path, '/')) {
            throw new SignatureException('The signed document URL is invalid.');
        }

        try {
            $content = $this->httpClient->request('GET', $this->baseUrl() . $path, [
                'headers' => ['X-Auth-Token' => $this->token(), 'Accept' => 'application/pdf'],
                'timeout' => 20,
                'max_redirects' => 0,
            ])->getContent();
        } catch (ExceptionInterface $e) {
            throw new SignatureException('The signed document could not be downloaded.', 0, $e);
        }
        if (!str_starts_with($content, '%PDF-')) {
            throw new SignatureException('The downloaded file is not a PDF.');
        }

        return $content;
    }

    /** Permanently erases the remote submission, including its files. */
    public function erase(int $id): void
    {
        $this->call('DELETE', '/api/submissions/' . $id . '?permanently=true', allowMissing: true);
        if ($this->find($id) !== null) {
            throw new SignatureException('DocuSeal kept its copy of the submission.');
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>|null
     */
    private function call(string $method, string $path, array $body = [], bool $allowMissing = false): ?array
    {
        $this->assertConfigured();

        try {
            $response = $this->httpClient->request($method, $this->baseUrl() . $path, [
                'headers' => ['X-Auth-Token' => $this->token(), 'Accept' => 'application/json'],
                'timeout' => 20,
                'max_redirects' => 0,
            ] + ($body === [] ? [] : ['json' => $body]));

            $status = $response->getStatusCode();
            if ($status === 404 && $allowMissing) {
                return null;
            }
            if ($status === 401 || $status === 403) {
                throw new SignatureException('DocuSeal rejected the API token.');
            }
            if ($status >= 300) {
                throw new SignatureException(sprintf('DocuSeal rejected the request (HTTP %d).', $status));
            }
            if ($status === 204) {
                return null;
            }

            return $response->toArray();
        } catch (ExceptionInterface $e) {
            throw new SignatureException('Could not read the response from DocuSeal.', 0, $e);
        }
    }

    private function assertConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw new SignatureException('DocuSeal is not configured. Set its URL, template ID and API token in Settings.');
        }
    }

    private function baseUrl(): string
    {
        return rtrim((string) $this->settings->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL), '/');
    }

    private function templateId(): int
    {
        return $this->settings->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE) ?? 0;
    }

    private function token(): string
    {
        return $this->settings->decryptSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN) ?? '';
    }
}
