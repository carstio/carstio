<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add structured client names and backfill them from the legacy full name.';
    }

    public function up(Schema $schema): void
    {
        $clients = $this->connection->fetchAllAssociative('SELECT id, name FROM client');

        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->addSql('ALTER TABLE client ADD COLUMN first_name VARCHAR(100) DEFAULT NULL, ADD COLUMN last_name VARCHAR(150) DEFAULT NULL');
        } else {
            $this->addSql('ALTER TABLE client ADD first_name VARCHAR(100) DEFAULT NULL, ADD last_name VARCHAR(150) DEFAULT NULL');
        }

        foreach ($clients as $client) {
            [$firstName, $lastName] = self::splitName((string) $client['name']);
            $this->addSql(
                'UPDATE client SET first_name = ?, last_name = ? WHERE id = ?',
                [$firstName, $lastName, $client['id']],
                [Types::STRING, Types::STRING, Types::INTEGER],
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->addSql('ALTER TABLE client DROP COLUMN first_name, DROP COLUMN last_name');

            return;
        }

        $this->addSql('ALTER TABLE client DROP first_name, DROP last_name');
    }

    /** @return array{?string, ?string} */
    private static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', trim($name), 2) ?: [''];

        return isset($parts[1]) ? [$parts[0], $parts[1]] : [null, $parts[0] !== '' ? $parts[0] : null];
    }
}
