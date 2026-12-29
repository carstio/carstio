<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Part\Part;
use App\Entity\Sales\Offer;
use App\Entity\Workshop\WorkOrder;
use App\Form\PartCatalog;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PartMarkupTest extends WebTestCase
{
    public function testCatalogGivesNameAndPricesToTheBrowser(): void
    {
        $part = (new Part())->setName('Filtre à huile')->setCostPrice('9.00')->setSellPrice(null);
        (new \ReflectionProperty(Part::class, 'id'))->setValue($part, 7);

        self::assertSame(
            ['7' => ['name' => 'Filtre à huile', 'sell' => null, 'cost' => '9.00']],
            json_decode(PartCatalog::json([$part], true), true),
        );
    }

    public function testPurchasePriceStaysHiddenWithoutTheRight(): void
    {
        $part = (new Part())->setName('Filtre')->setCostPrice('9.00')->setSellPrice('12.00');
        (new \ReflectionProperty(Part::class, 'id'))->setValue($part, 7);

        self::assertNull(json_decode(PartCatalog::json([$part], false), true)['7']['cost']);
    }

    public function testCatalogIsRenderedOnceOnEachCollectionContainer(): void
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@carstio.local']);
        $client->loginUser($user);

        $em = static::getContainer()->get('doctrine')->getManager();
        $offer = $em->getRepository(Offer::class)->findOneBy(['number' => 'OF-2026-0001']);
        $workOrder = $em->getRepository(WorkOrder::class)->findOneBy(['number' => 'WO-2026-0001']);

        foreach (['/offers/' . $offer->getId() . '/edit', '/work-orders/' . $workOrder->getId() . '/edit'] as $path) {
            $crawler = $client->request('GET', $path);
            $this->assertResponseIsSuccessful();

            $container = $crawler->filter('[data-controller~="part-price"]');
            $this->assertCount(1, $container, $path);
            $catalog = $container->attr('data-part-price-catalog');
            $this->assertNotNull($catalog, $path);
            $this->assertNotSame([], json_decode($catalog, true), $path);
            $this->assertCount(0, $crawler->filter('select[data-catalog]'), $path);
            $this->assertStringNotContainsString('data-catalog', (string) $container->attr('data-collection-prototype-value'), $path);
        }
    }
}
