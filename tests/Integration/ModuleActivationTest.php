<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Propel;
use QueryBuilder\Model\QueryBuilderRuleQuery;
use QueryBuilder\QueryBuilder;
use Thelia\Core\Install\Database;
use Thelia\Model\Map\ModuleTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\IntegrationTestCase;

/**
 * The module activates and deactivates on a fresh shop without error, and a
 * second activation leaves the schema alone (postActivation is idempotent).
 *
 * Prerequisites: a shop test database (bin/test-prepare) where the module is
 * registered (module:activate QueryBuilder, or a back-office module list refresh).
 */
final class ModuleActivationTest extends IntegrationTestCase
{
    private const TABLES = ['query_builder_rule', 'query_builder_action', 'query_builder_suggestion', 'query_builder_cart_discount'];

    //The activation commits its own transaction (DDL): no surrounding transaction
    protected bool $useTransaction = false;

    #[Test]
    public function theModuleActivatesAndDeactivatesOnAFreshShop(): void
    {
        $module = ModuleQuery::create()->findOneByCode(QueryBuilder::getModuleCode());

        if ($module === null) {
            self::markTestSkipped('The QueryBuilder module is not registered in the test database.');
        }

        // createInstance() hands back a bare module: activate() reaches for the
        // cache directory, the dispatcher and the kernel through the container,
        // the way Thelia\Action\Module wires it before toggling a module.
        $instance = $module->createInstance();
        $instance->setContainer(static::getContainer());

        if ((int) $module->getActivate() === BaseModule::IS_ACTIVATED) {
            $instance->deActivate($module);
        }

        // Counted rather than asserted to zero: the suite also runs on a shop that
        // already holds rules, and what is under test is that activation adds none.
        $rulesBeforeActivation = QueryBuilderRuleQuery::create()->count();

        $instance->activate($module);
        self::assertSame(BaseModule::IS_ACTIVATED, (int) $this->reloadModule()->getActivate());
        $this->assertTablesExist();
        self::assertSame($rulesBeforeActivation, QueryBuilderRuleQuery::create()->count(), 'the activation ships no rule of its own');

        $instance->deActivate($this->reloadModule());
        self::assertSame(BaseModule::IS_NOT_ACTIVATED, (int) $this->reloadModule()->getActivate());
        $this->assertTablesExist('the rule tables survive a deactivation');

        //Second activation: the SQL is not replayed on an initialized shop
        $instance->activate($this->reloadModule());
        self::assertSame(BaseModule::IS_ACTIVATED, (int) $this->reloadModule()->getActivate());
        $this->assertTablesExist();
        self::assertSame($rulesBeforeActivation, QueryBuilderRuleQuery::create()->count(), 'the second activation replays no SQL');
    }

    /**
     * The core calls update() inside a transaction, and MySQL commits it before a schema
     * change: nothing of the update scripts may run there.
     */
    #[Test]
    public function theUpdateLeavesTheTransactionOfTheCoreOpen(): void
    {
        $connection = Propel::getWriteConnection(ModuleTableMap::DATABASE_NAME);
        self::assertInstanceOf(ConnectionWrapper::class, $connection);

        $connection->beginTransaction();

        try {
            $this->moduleInstance()->update('2.4.0', '2.5.0', $connection);

            self::assertTrue($connection->inTransaction(), 'update() ended the transaction the core opened around it');
        } finally {
            //A transaction a schema change ended is opened again, for Propel to close the one it still counts
            if (!$connection->inTransaction()) {
                $connection->getWrappedConnection()->beginTransaction();
            }

            $connection->rollBack();
        }
    }

    #[Test]
    public function theSchemaChangesOfAnUpdateRunOnceItsTransactionIsCommitted(): void
    {
        $connection = $this->getPropelConnection();
        $instance = $this->moduleInstance();

        try {
            $connection->exec('DROP TABLE IF EXISTS `query_builder_cart_discount`');

            $instance->postUpdate('2.4.0', '2.5.0');
            $this->assertTablesExist('the table of 2.5.0 is created after the update');

            //Nothing calls postUpdate() again when it fails: it can be replayed by hand
            $instance->postUpdate('2.4.0', '2.5.0');
            $this->assertTablesExist();
        } finally {
            //Whatever happened above, the rest of the suite finds its table
            (new Database($connection))->insertSql(null, [\dirname(__DIR__, 2) . '/Config/update/2.5.0.sql']);
        }
    }

    #[Test]
    public function anUpdateFromTheCurrentVersionRunsNoScript(): void
    {
        $connection = $this->getPropelConnection();
        $connection->exec('DROP TABLE IF EXISTS `query_builder_cart_discount`');

        try {
            $this->moduleInstance()->postUpdate('2.5.0', '2.5.1');

            self::assertFalse(
                $connection->query("SHOW TABLES LIKE 'query_builder_cart_discount'")->fetch(),
                'the script of 2.5.0 is not replayed on a shop already in 2.5.0',
            );
        } finally {
            (new Database($connection))->insertSql(null, [\dirname(__DIR__, 2) . '/Config/update/2.5.0.sql']);
        }
    }

    private function moduleInstance(): BaseModule
    {
        $module = ModuleQuery::create()->findOneByCode(QueryBuilder::getModuleCode());

        if ($module === null) {
            self::markTestSkipped('The QueryBuilder module is not registered in the test database.');
        }

        $instance = $module->createInstance();
        $instance->setContainer(static::getContainer());

        return $instance;
    }

    private function assertTablesExist(string $message = ''): void
    {
        $connection = $this->getPropelConnection();

        foreach (self::TABLES as $table) {
            $statement = $connection->query(sprintf("SHOW TABLES LIKE '%s'", $table));

            self::assertNotFalse($statement->fetch(), $message !== '' ? $message : sprintf('table %s is missing', $table));
        }
    }

    private function reloadModule(): \Thelia\Model\Module
    {
        $module = ModuleQuery::create()->findOneByCode(QueryBuilder::getModuleCode());
        self::assertNotNull($module);

        return $module;
    }
}
