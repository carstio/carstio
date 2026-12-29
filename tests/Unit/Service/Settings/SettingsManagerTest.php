<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Settings;

use App\Entity\Settings\Setting;
use App\Repository\Settings\SettingRepository;
use App\Service\Settings\SettingsManager;
use App\Service\Settings\SettingsProvider;
use App\Service\Settings\SmtpPasswordEncrypter;
use App\Settings\SettingsRegistry;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class SettingsManagerTest extends TestCase
{
    public function testSectionAndSecretAreWrittenInOneFlush(): void
    {
        $repository = $this->createStub(SettingRepository::class);
        $repository->method('findOneByKey')->willReturn(null);

        $persisted = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->exactly(3))->method('persist')->willReturnCallback(
            static function (Setting $setting) use (&$persisted): void {
                $persisted[] = $setting;
            },
        );
        $entityManager->expects($this->once())->method('flush');

        $provider = $this->createMock(SettingsProvider::class);
        $provider->expects($this->once())->method('clearCache');

        $encrypter = $this->createMock(SmtpPasswordEncrypter::class);
        $encrypter->expects($this->once())->method('encrypt')->with('secret-token')->willReturn('enc1:ciphertext');

        $manager = new SettingsManager($repository, $entityManager, new SettingsRegistry(), $provider, $encrypter);
        $manager->setManyWithSecret(
            SettingsRegistry::SECTION_SIGNATURE,
            [
                SettingsRegistry::KEY_SIGNATURE_URL => 'https://docuseal.example.com',
                SettingsRegistry::KEY_SIGNATURE_TEMPLATE => 42,
            ],
            SettingsRegistry::KEY_SIGNATURE_TOKEN,
            'secret-token',
        );

        $values = [];
        foreach ($persisted as $setting) {
            $values[$setting->getKey()] = $setting->getValue();
        }
        $this->assertSame([
            'url' => 'https://docuseal.example.com',
            'template_id' => '42',
            'api_token' => 'enc1:ciphertext',
        ], $values);
    }
}
