<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Signature;

use App\Service\Settings\SettingsProvider;
use App\Service\Signature\DocuSeal;
use App\Service\Signature\SignatureException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class DocuSealTest extends TestCase
{
    public function testCompleteConfigurationIsDetected(): void
    {
        $client = $this->client(new MockHttpClient());

        $this->assertTrue($client->isConfigured());
    }

    #[DataProvider('incompleteConfigurations')]
    public function testIncompleteConfigurationIsRejected(?string $url, ?int $templateId, ?string $token): void
    {
        $client = $this->client(new MockHttpClient(), $url, $templateId, $token);

        $this->assertFalse($client->isConfigured());
        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('DocuSeal is not configured.');
        $client->find(42);
    }

    /** @return iterable<string, array{?string, ?int, ?string}> */
    public static function incompleteConfigurations(): iterable
    {
        yield 'missing URL' => [null, 7, 'secret'];
        yield 'missing template' => ['https://docuseal.test', null, 'secret'];
        yield 'missing token' => ['https://docuseal.test', 7, null];
        yield 'URL with query' => ['https://docuseal.test?tenant=a', 7, 'secret'];
        yield 'URL with fragment' => ['https://docuseal.test#fragment', 7, 'secret'];
    }

    public function testCreateSendsReadOnlyValuesWithoutEmail(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://docuseal.test/api/submissions', $url);
            $this->assertContains('X-Auth-Token: secret', $options['headers']);
            $body = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame(7, $body['template_id']);
            $this->assertFalse($body['send_email']);
            $this->assertSame('Alice', $body['submitters'][0]['name']);
            $this->assertSame([
                ['name' => 'Client', 'default_value' => 'Alice', 'readonly' => true],
                ['name' => 'Total', 'default_value' => '10.00', 'readonly' => true],
            ], $body['submitters'][0]['fields']);

            return new MockResponse(json_encode([[
                'submission_id' => 42,
                'slug' => 'a b',
                'values' => [['field' => 'Client'], ['field' => 'Total']],
            ]], \JSON_THROW_ON_ERROR));
        });

        $result = $this->client($httpClient)->create('Alice', ['Client' => 'Alice', 'Total' => '10.00']);

        $this->assertSame(['id' => 42, 'url' => 'https://docuseal.test/s/a%20b'], $result);
    }

    public function testCreateErasesSubmissionWhenTemplateFieldIsMissing(): void
    {
        $calls = [];
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$calls): MockResponse {
            $calls[] = $method . ' ' . $url;

            return match ($method) {
                'POST' => new MockResponse(json_encode([[
                    'submission_id' => 42,
                    'slug' => 'abc',
                    'values' => [['field' => 'Client']],
                ]], \JSON_THROW_ON_ERROR)),
                'DELETE' => new MockResponse('', ['http_code' => 204]),
                'GET' => new MockResponse('', ['http_code' => 404]),
            };
        });

        try {
            $this->client($httpClient)->create('Alice', ['Client' => 'Alice', 'Total' => '10.00']);
            $this->fail('A missing template field must reject the submission.');
        } catch (SignatureException $e) {
            $this->assertSame('The DocuSeal template has no fields named: Total.', $e->getMessage());
        }

        $this->assertSame([
            'POST https://docuseal.test/api/submissions',
            'DELETE https://docuseal.test/api/submissions/42?permanently=true',
            'GET https://docuseal.test/api/submissions/42',
        ], $calls);
    }

    public function testFindReturnsNullForMissingSubmission(): void
    {
        $client = $this->client(new MockHttpClient(new MockResponse('', ['http_code' => 404])));

        $this->assertNull($client->find(42));
    }

    public function testDownloadUsesConfiguredOriginAndReturnsPdf(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://docuseal.test/files/signed.pdf', $url);
            $this->assertContains('X-Auth-Token: secret', $options['headers']);
            $this->assertContains('Accept: application/pdf', $options['headers']);

            return new MockResponse('%PDF-1.7 signed');
        });

        $content = $this->client($httpClient)->download('https://elsewhere.example/files/signed.pdf?ignored=true');

        $this->assertSame('%PDF-1.7 signed', $content);
    }

    public function testDownloadRejectsNonPdfContent(): void
    {
        $client = $this->client(new MockHttpClient(new MockResponse('not a PDF')));

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('The downloaded file is not a PDF.');
        $client->download('https://docuseal.test/files/signed.pdf');
    }

    public function testEraseVerifiesThatRemoteCopyWasRemoved(): void
    {
        $calls = [];
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$calls): MockResponse {
            $calls[] = $method . ' ' . $url;

            return $method === 'DELETE'
                ? new MockResponse('', ['http_code' => 204])
                : new MockResponse('', ['http_code' => 404]);
        });

        $this->client($httpClient)->erase(42);

        $this->assertSame([
            'DELETE https://docuseal.test/api/submissions/42?permanently=true',
            'GET https://docuseal.test/api/submissions/42',
        ], $calls);
    }

    public function testEraseFailsWhenRemoteCopyRemains(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('{"id":42}'),
        ]);

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('DocuSeal kept its copy of the submission.');
        $this->client($httpClient)->erase(42);
    }

    public function testUnauthorizedResponseHasSpecificError(): void
    {
        $client = $this->client(new MockHttpClient(new MockResponse('', ['http_code' => 403])));

        $this->expectException(SignatureException::class);
        $this->expectExceptionMessage('DocuSeal rejected the API token.');
        $client->find(42);
    }

    private function client(
        HttpClientInterface $httpClient,
        ?string $url = 'https://docuseal.test/',
        ?int $templateId = 7,
        ?string $token = 'secret',
    ): DocuSeal {
        $settings = $this->createStub(SettingsProvider::class);
        $settings->method('getString')->willReturn($url);
        $settings->method('getInt')->willReturn($templateId);
        $settings->method('decryptSecret')->willReturn($token);

        return new DocuSeal($httpClient, $settings);
    }
}
