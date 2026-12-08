<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Koh\SyliusPoppy\Doctrine\PoppySchemaFilter;
use Koh\SyliusPoppy\Migrations\Version20261027120000;
use Koh\SyliusPoppy\Migrations\Version20261208120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SchemaTest extends TestCase
{
    public function testTheFilterHidesOnlyThePoppyTables(): void
    {
        $filter = new PoppySchemaFilter();

        self::assertFalse($filter('koh_poppy_session'));
        self::assertFalse($filter(new Table('koh_poppy_replay')));
        self::assertTrue($filter('sylius_order'));
        self::assertTrue($filter('app_koh_poppy_session'), 'a prefix, not a substring');
        self::assertFalse((new PoppySchemaFilter('tx_'))('tx_kohpoppy_session'));
    }

    public function testTheMigrationCreatesAndDropsTheTablesWithPlainSql(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migration = new Version20261027120000($connection, new NullLogger());

        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
        $tables = $connection->createSchemaManager()->listTableNames();
        sort($tables);
        self::assertSame(['koh_poppy_access_token', 'koh_poppy_account_token', 'koh_poppy_authorization_code', 'koh_poppy_browser_join', 'koh_poppy_device_authorization', 'koh_poppy_feedback', 'koh_poppy_replay', 'koh_poppy_session', 'koh_poppy_session_token'], $tables);

        $upgrade = new Version20261208120000($connection, new NullLogger());
        $upgrade->up(new Schema());
        self::assertSame([], array_filter($upgrade->getSql(), static fn ($query): bool => 'SELECT 1' !== $query->getStatement()), 'a fresh installation is already at the 1.0 layout');

        $down = new Version20261027120000($connection, new NullLogger());
        $down->down(new Schema());
        foreach ($down->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
        self::assertSame([], $connection->createSchemaManager()->listTableNames());
    }

    public function testTheUpgradeAddsTheOnePointZeroLayoutBehindTheSchemaFilter(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE koh_poppy_session (id VARCHAR(64) NOT NULL, client_id VARCHAR(512) NOT NULL, user_id VARCHAR(255) NOT NULL, account_id VARCHAR(191) DEFAULT NULL, account_token_id VARCHAR(64) DEFAULT NULL, scopes VARCHAR(1024) DEFAULT \'\' NOT NULL, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, PRIMARY KEY(id))');
        $filter = new PoppySchemaFilter();
        $connection->getConfiguration()->setSchemaAssetsFilter($filter);

        $upgrade = new Version20261208120000($connection, new NullLogger());
        $upgrade->up(new Schema());
        foreach ($upgrade->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

        self::assertSame($filter, $connection->getConfiguration()->getSchemaAssetsFilter(), 'the filter is put back');
        $connection->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => true);
        $session = $connection->createSchemaManager()->introspectTable('koh_poppy_session');
        self::assertTrue($session->hasColumn('sid'));
        self::assertTrue($session->hasColumn('scopes'), 'nothing is dropped');
        self::assertTrue($connection->createSchemaManager()->tablesExist(['koh_poppy_browser_join', 'koh_poppy_access_token']));
    }
}
