<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use Propel\Runtime\Propel;
use QueryBuilder\EventListener\CartDiscountListener;
use QueryBuilder\Model\QueryBuilderCartDiscountQuery;
use QueryBuilder\QueryBuilder;
use QueryBuilder\Service\CartDiscountLedger;
use Thelia\Model\Cart;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\IntegrationTestCase;

/**
 * The discount column and what the ledger keeps of it are written together: in a
 * transaction of the listener when the caller opened none, in the transaction of the
 * caller otherwise, which a failed discount must not prevent from committing.
 *
 * Prerequisites: a shop test database (bin/test-prepare) where the module is
 * activated (module:activate QueryBuilder).
 */
final class CartDiscountWriteAtomicityTest extends IntegrationTestCase
{
    //The transaction under test is the outermost one: no surrounding transaction
    protected bool $useTransaction = false;

    private ?Cart $cart = null;

    protected function setUp(): void
    {
        parent::setUp();

        $module = ModuleQuery::create()->findOneByCode(QueryBuilder::getModuleCode());

        if ($module === null || (int) $module->getActivate() !== BaseModule::IS_ACTIVATED) {
            self::markTestSkipped('The QueryBuilder module is not activated in the test database.');
        }

        $this->cart = new Cart();
        $this->cart->save();
    }

    protected function tearDown(): void
    {
        //Nothing rolls back for this test: the cart goes, and its ledger row with it
        $this->cart?->delete();

        parent::tearDown();
    }

    #[Test]
    public function aWriteThatFailsLeavesNothingBehindWhenTheCallerOpenedNoTransaction(): void
    {
        $cartId = (int) $this->cart?->getId();

        try {
            $this->writeInOneTransaction(static function () use ($cartId): void {
                (new CartDiscountLedger())->nextTotal($cartId, 5.0, 10.0);

                throw new \RuntimeException('the cart could not be saved');
            });
            self::fail('the failure reaches the listener, which logs it');
        } catch (\RuntimeException $exception) {
            self::assertSame('the cart could not be saved', $exception->getMessage());
        }

        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cartId));
        self::assertFalse(Propel::getWriteConnection(CartTableMap::DATABASE_NAME)->inTransaction());
    }

    #[Test]
    public function aWriteIsCommittedWhenTheCallerOpenedNoTransaction(): void
    {
        $cartId = (int) $this->cart?->getId();

        $this->writeInOneTransaction(static function () use ($cartId): void {
            (new CartDiscountLedger())->nextTotal($cartId, 5.0, 10.0);
        });

        self::assertNotNull(QueryBuilderCartDiscountQuery::create()->findPk($cartId));
        self::assertFalse(Propel::getWriteConnection(CartTableMap::DATABASE_NAME)->inTransaction());
    }

    #[Test]
    public function aWriteThatFailsLetsTheTransactionOfTheCallerCommit(): void
    {
        $connection = Propel::getWriteConnection(CartTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            try {
                $this->writeInOneTransaction(static function (): void {
                    throw new \RuntimeException('the cart could not be saved');
                });
            } catch (\RuntimeException) {
                //Logged by the listener, the caller goes on
            }

            $this->cart?->setToken('written-by-the-caller')->save();
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->forceRollBack();

            throw $throwable;
        }

        $this->cart?->reload();
        self::assertSame('written-by-the-caller', $this->cart?->getToken());
    }

    /**
     * The ledger is written in single statements: one that fails (the cart is gone) only
     * fails. Through a model it would roll back a nested transaction, which refuses the
     * commit of the caller: the save of the cart, or the transaction of the core around it.
     */
    #[Test]
    public function aLedgerWriteThatFailsLetsTheTransactionOfTheCallerCommit(): void
    {
        $cartThatIsGone = new Cart();
        $cartThatIsGone->save();
        $cartIdThatIsGone = (int) $cartThatIsGone->getId();
        $cartThatIsGone->delete();
        $connection = Propel::getWriteConnection(CartTableMap::DATABASE_NAME);
        $failed = false;
        $connection->beginTransaction();

        try {
            try {
                (new CartDiscountLedger())->nextTotal($cartIdThatIsGone, 5.0, 10.0);
            } catch (\Throwable) {
                //Logged by the listener, the caller goes on
                $failed = true;
            }

            $this->cart?->setToken('written-after-the-ledger')->save();
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->forceRollBack();

            throw $throwable;
        }

        self::assertTrue($failed, 'no row is kept for a cart that is gone');
        $this->cart?->reload();
        self::assertSame('written-after-the-ledger', $this->cart?->getToken());
    }

    private function writeInOneTransaction(callable $write): void
    {
        (new \ReflectionMethod(CartDiscountListener::class, 'inOneTransaction'))
            ->invoke($this->getService(CartDiscountListener::class), $write);
    }
}
