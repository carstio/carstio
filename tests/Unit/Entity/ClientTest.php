<?php

namespace App\Tests\Unit\Entity;

use App\Entity\Client\Client;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    public function testStructuredNamesAreTrimmedAndComposed(): void
    {
        $client = (new Client())
            ->setFirstName('  John  ')
            ->setLastName("  van Doe \n");

        $this->assertSame('John', $client->getFirstName());
        $this->assertSame('van Doe', $client->getLastName());
        $this->assertSame('John van Doe', $client->getName());
    }

    public function testLegacyNameFallsBackToFirstWordAndRemainder(): void
    {
        $client = (new Client())->setName('John van Doe');

        $this->assertSame('John', $client->getFirstName());
        $this->assertSame('van Doe', $client->getLastName());
        $this->assertSame('John van Doe', $client->getName());
    }

    public function testSingleWordLegacyNameIsTreatedAsLastName(): void
    {
        $client = (new Client())->setName('Madonna');

        $this->assertNull($client->getFirstName());
        $this->assertSame('Madonna', $client->getLastName());
        $this->assertSame('Madonna', $client->getName());
    }

    public function testUnicodeWhitespaceSplitsLegacyName(): void
    {
        $client = (new Client())->setName("John\u{00A0}Doe");

        $this->assertSame('John', $client->getFirstName());
        $this->assertSame('Doe', $client->getLastName());
    }

    public function testSetNameInvalidatesPreviouslyStructuredParts(): void
    {
        $client = (new Client())
            ->setFirstName('John')
            ->setLastName('Doe');

        $client->setName('Alice Smith');

        $this->assertSame('Alice', $client->getFirstName());
        $this->assertSame('Smith', $client->getLastName());
        $this->assertSame('Alice Smith', $client->getName());
    }

    public function testEditingOnePartPreservesTheOtherLegacyPart(): void
    {
        $client = (new Client())->setName('John van Doe');

        $client->setFirstName('Johnny');
        $this->assertSame('van Doe', $client->getLastName());
        $this->assertSame('Johnny van Doe', $client->getName());

        $client->setLastName('Smith');
        $this->assertSame('Johnny', $client->getFirstName());
        $this->assertSame('Johnny Smith', $client->getName());
    }
}
