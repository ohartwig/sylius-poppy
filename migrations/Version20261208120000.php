<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Koh\Poppy\Storage\Dbal\PoppySchema;

/**
 * koh/sylius-poppy: the Personal Agent Protocol 1.0 layout.
 *
 * Adds the access-token and browser-join tables and the new Session and
 * refresh-token columns, from koh/poppy's PoppySchema::upgradeSql(). Nothing
 * is changed or dropped: the 0.2 columns and the session_token table stay,
 * unused. On an installation that ran the first migration with koh/poppy 2
 * already, there is nothing left to do.
 *
 * The bundle's schema filter hides these tables from Doctrine's schema tools,
 * and the schema manager would not see them either, so it is lifted while the
 * statements are computed.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'koh/sylius-poppy: Personal Agent Protocol 1.0 tables and columns';
    }

    public function up(Schema $schema): void
    {
        $configuration = $this->connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        try {
            $statements = PoppySchema::upgradeSql($this->connection, 'koh_poppy_');
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }

        foreach ($statements as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        // Additive only: the 0.2 code ignores the new tables and columns.
        $this->addSql('SELECT 1');
    }
}
