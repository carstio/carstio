<?php

namespace App\Tests\Functional\Controller;

use App\Repository\Settings\SettingRepository;
use App\Repository\UserRepository;
use App\Service\Settings\SettingsManager;
use App\Service\Settings\SettingsProvider;
use App\Settings\SettingsRegistry;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class SignatureSettingsControllerTest extends WebTestCase
{
    private function loginAdmin(): KernelBrowser
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@carstio.local']);
        self::assertNotNull($user);
        $client->loginUser($user);

        return $client;
    }

    private function loginMechanic(): KernelBrowser
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'mechanic@carstio.local']);
        self::assertNotNull($user);
        $client->loginUser($user);

        return $client;
    }

    private function provider(): SettingsProvider
    {
        $provider = static::getContainer()->get(SettingsProvider::class);
        $provider->clearCache();

        return $provider;
    }

    public function testSignatureSettingsRequireAdminRole(): void
    {
        $client = $this->loginMechanic();
        $client->request('GET', '/settings/signature');

        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }

    public function testSignaturePageLoadsWithWriteOnlyTokenField(): void
    {
        $client = $this->loginAdmin();
        $crawler = $client->request('GET', '/settings/signature');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('a[href="/settings/signature"]');
        $this->assertCount(1, $crawler->filter('input[name="settings_section[url]"]'));
        $this->assertCount(1, $crawler->filter('input[name="settings_section[template_id]"]'));
        $this->assertCount(1, $crawler->filter('input[name="settings_section[newToken]"][type="password"]'));
        $this->assertCount(0, $crawler->filter('input[name="settings_section[api_token]"]'));
    }

    public function testBlankOptionalSettingsCanBeSaved(): void
    {
        $client = $this->loginAdmin();
        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = '';
        $form['settings_section[template_id]'] = '';
        $form['settings_section[newToken]'] = '';

        $client->submit($form);

        $this->assertResponseRedirects('/settings/signature');
        $provider = $this->provider();
        $this->assertNull($provider->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
        $this->assertNull($provider->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE));
        $this->assertFalse($provider->isSet(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN));
    }

    public function testSettingsAndEncryptedTokenCanBeSaved(): void
    {
        $client = $this->loginAdmin();
        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = 'https://docuseal.example.com';
        $form['settings_section[template_id]'] = '42';
        $form['settings_section[newToken]'] = 'secret-token';

        $client->submit($form);

        $this->assertResponseRedirects('/settings/signature');
        $provider = $this->provider();
        $this->assertSame('https://docuseal.example.com', $provider->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
        $this->assertSame(42, $provider->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE));
        $this->assertSame('secret-token', $provider->decryptSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN));

        $row = static::getContainer()->get(SettingRepository::class)->findOneByKey(
            SettingsRegistry::SECTION_SIGNATURE,
            SettingsRegistry::KEY_SIGNATURE_TOKEN,
        );
        $this->assertNotNull($row?->getValue());
        $this->assertStringStartsWith('enc1:', (string) $row->getValue());
        $this->assertStringNotContainsString('secret-token', (string) $row->getValue());

        $crawler = $client->followRedirect();
        $this->assertCount(1, $crawler->filter('.status-badge'));
        $this->assertSame('', (string) $crawler->filter('input[name="settings_section[newToken]"]')->attr('value'));
    }

    public function testEmptyTokenPreservesStoredCiphertext(): void
    {
        $client = $this->loginAdmin();
        $manager = static::getContainer()->get(SettingsManager::class);
        $manager->setMany(SettingsRegistry::SECTION_SIGNATURE, [
            SettingsRegistry::KEY_SIGNATURE_URL => 'https://docuseal.example.com',
            SettingsRegistry::KEY_SIGNATURE_TEMPLATE => 42,
        ]);
        $manager->setSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN, 'first-token');

        $repository = static::getContainer()->get(SettingRepository::class);
        $original = $repository->findOneByKey(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN)?->getValue();
        $this->assertNotNull($original);

        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = 'https://docuseal.example.com:443/root';
        $form['settings_section[template_id]'] = '43';
        $form['settings_section[newToken]'] = '';
        $client->submit($form);

        $this->assertResponseRedirects('/settings/signature');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $row = $repository->findOneByKey(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN);
        $this->assertSame($original, $row?->getValue());
        $provider = $this->provider();
        $this->assertSame('https://docuseal.example.com:443/root', $provider->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
        $this->assertSame(43, $provider->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE));
        $this->assertSame('first-token', $provider->decryptSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN));
    }

    public function testOriginChangeRequiresNewTokenAndDoesNotSaveAnything(): void
    {
        $client = $this->loginAdmin();
        $manager = static::getContainer()->get(SettingsManager::class);
        $manager->setMany(SettingsRegistry::SECTION_SIGNATURE, [
            SettingsRegistry::KEY_SIGNATURE_URL => 'https://docuseal.example.com',
            SettingsRegistry::KEY_SIGNATURE_TEMPLATE => 42,
        ]);
        $manager->setSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN, 'first-token');

        $repository = static::getContainer()->get(SettingRepository::class);
        $original = $repository->findOneByKey(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN)?->getValue();
        $this->assertNotNull($original);

        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = 'https://other-docuseal.example.com';
        $form['settings_section[template_id]'] = '43';
        $form['settings_section[newToken]'] = '';
        $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $content = (string) $client->getResponse()->getContent();
        $this->assertStringContainsString('Enter the API token again when changing the DocuSeal server origin.', $content);
        $this->assertStringNotContainsString('settings.signature.error.token_required_for_url', $content);

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $row = $repository->findOneByKey(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN);
        $this->assertSame($original, $row?->getValue());
        $provider = $this->provider();
        $this->assertSame('https://docuseal.example.com', $provider->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
        $this->assertSame(42, $provider->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE));
        $this->assertSame('first-token', $provider->decryptSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN));
    }

    public function testClearingUrlDoesNotRequireNewToken(): void
    {
        $client = $this->loginAdmin();
        $manager = static::getContainer()->get(SettingsManager::class);
        $manager->setMany(SettingsRegistry::SECTION_SIGNATURE, [
            SettingsRegistry::KEY_SIGNATURE_URL => 'https://docuseal.example.com',
            SettingsRegistry::KEY_SIGNATURE_TEMPLATE => 42,
        ]);
        $manager->setSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN, 'first-token');

        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = '';
        $form['settings_section[template_id]'] = '42';
        $form['settings_section[newToken]'] = '';
        $client->submit($form);

        $this->assertResponseRedirects('/settings/signature');
        $provider = $this->provider();
        $this->assertNull($provider->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
        $this->assertSame(42, $provider->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE));
        $this->assertSame('first-token', $provider->decryptSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN));
    }

    public function testOriginChangeAcceptsNewToken(): void
    {
        $client = $this->loginAdmin();
        $manager = static::getContainer()->get(SettingsManager::class);
        $manager->setMany(SettingsRegistry::SECTION_SIGNATURE, [
            SettingsRegistry::KEY_SIGNATURE_URL => 'https://docuseal.example.com',
            SettingsRegistry::KEY_SIGNATURE_TEMPLATE => 42,
        ]);
        $manager->setSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN, 'first-token');

        $repository = static::getContainer()->get(SettingRepository::class);
        $original = $repository->findOneByKey(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN)?->getValue();
        $this->assertNotNull($original);

        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = 'https://other-docuseal.example.com';
        $form['settings_section[template_id]'] = '43';
        $form['settings_section[newToken]'] = 'second-token';
        $client->submit($form);

        $this->assertResponseRedirects('/settings/signature');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $row = $repository->findOneByKey(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN);
        $this->assertNotSame($original, $row?->getValue());
        $provider = $this->provider();
        $this->assertSame('https://other-docuseal.example.com', $provider->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
        $this->assertSame(43, $provider->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE));
        $this->assertSame('second-token', $provider->decryptSecret(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TOKEN));
    }

    #[DataProvider('urlsWithQueryOrFragment')]
    public function testUrlWithQueryOrFragmentIsRejected(string $url): void
    {
        $client = $this->loginAdmin();
        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = $url;
        $form['settings_section[template_id]'] = '42';
        $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorExists('.invalid-feedback');
        $this->assertNull($this->provider()->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
    }

    /** @return iterable<string, array{string}> */
    public static function urlsWithQueryOrFragment(): iterable
    {
        yield 'query' => ['https://docuseal.example.com?tenant=a'];
        yield 'fragment' => ['https://docuseal.example.com#fragment'];
    }

    public function testInvalidUrlIsRejectedWithoutOverwritingStoredValue(): void
    {
        $client = $this->loginAdmin();
        $manager = static::getContainer()->get(SettingsManager::class);
        $manager->set(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL, 'https://docuseal.example.com');

        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = 'ftp://docuseal.example.com';
        $form['settings_section[template_id]'] = '42';
        $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorExists('.invalid-feedback');
        $this->assertSame('https://docuseal.example.com', $this->provider()->getString(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_URL));
    }

    public function testNonPositiveTemplateIdIsRejected(): void
    {
        $client = $this->loginAdmin();
        $crawler = $client->request('GET', '/settings/signature');
        $form = $crawler->selectButton('Save')->form();
        $form['settings_section[url]'] = 'https://docuseal.example.com';
        $form['settings_section[template_id]'] = '0';
        $client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorExists('.invalid-feedback');
        $this->assertNull($this->provider()->getInt(SettingsRegistry::SECTION_SIGNATURE, SettingsRegistry::KEY_SIGNATURE_TEMPLATE));
    }
}
