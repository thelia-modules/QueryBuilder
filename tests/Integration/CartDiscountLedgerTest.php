<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use QueryBuilder\Model\QueryBuilderCartDiscountQuery;
use QueryBuilder\QueryBuilder;
use QueryBuilder\Service\CartDiscountLedger;
use Thelia\Model\Cart;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\IntegrationTestCase;

/**
 * What the module wrote in cart.discount is kept in a row of the cart.
 *
 * Prerequisites: a shop test database (bin/test-prepare) where the module is
 * activated (module:activate QueryBuilder).
 */
final class CartDiscountLedgerTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $module = ModuleQuery::create()->findOneByCode(QueryBuilder::getModuleCode());

        if ($module === null || (int) $module->getActivate() !== BaseModule::IS_ACTIVATED) {
            self::markTestSkipped('The QueryBuilder module is not activated in the test database.');
        }
    }

    #[Test]
    public function theRuleAmountIsAddedOnTopOfTheCouponDiscount(): void
    {
        self::assertSame(15.0, (new CartDiscountLedger())->nextTotal($this->cartId(), 5.0, 10.0));
    }

    #[Test]
    public function aNestedPassOnAnUntouchedColumnDoesNotAccumulate(): void
    {
        $ledger = new CartDiscountLedger();
        $cartId = $this->cartId();
        $written = $ledger->nextTotal($cartId, 5.0, 10.0);

        //The cart events nest: the column still holds what the first pass wrote
        self::assertSame(15.0, $ledger->nextTotal($cartId, $written, 10.0));
        self::assertSame(15.0, $ledger->nextTotal($cartId, 15.0, 10.0));
    }

    #[Test]
    public function aRecomputedRuleAmountReplacesThePreviousOne(): void
    {
        $ledger = new CartDiscountLedger();
        $cartId = $this->cartId();
        $written = $ledger->nextTotal($cartId, 5.0, 10.0);

        //Quantity changed: the rule amount is now 12, the coupon part (5) is kept once
        self::assertSame(17.0, $ledger->nextTotal($cartId, $written, 12.0));
    }

    #[Test]
    public function anUpstreamResetOfTheColumnStartsFromItsNewValue(): void
    {
        $ledger = new CartDiscountLedger();
        $cartId = $this->cartId();
        $ledger->nextTotal($cartId, 5.0, 10.0);

        //The core rewrote the column (a coupon was added): our part is gone, add it again
        self::assertSame(18.0, $ledger->nextTotal($cartId, 8.0, 10.0));
    }

    #[Test]
    public function totalsAreRoundedToCents(): void
    {
        $ledger = new CartDiscountLedger();
        $cartId = $this->cartId();

        self::assertSame(10.0, $ledger->nextTotal($this->cartId(), 0.0, 10.0));
        self::assertSame(3.33, $ledger->nextTotal($cartId, 0.0, 3.333));
        self::assertSame(3.33, $ledger->nextTotal($cartId, 3.33, 3.333));
    }

    #[Test]
    public function whatWasWrittenIsKeptWithTheCartForTheNextRequest(): void
    {
        $cartId = $this->cartId();
        (new CartDiscountLedger())->nextTotal($cartId, 5.0, 10.0);

        $entry = QueryBuilderCartDiscountQuery::create()->findPk($cartId);
        self::assertNotNull($entry);
        self::assertSame(15.0, (float) $entry->getWritten());
        self::assertSame(10.0, (float) $entry->getApplied());

        //Next request, whatever its session: the core left the column as it was
        self::assertSame(15.0, (new CartDiscountLedger())->nextTotal($cartId, 15.0, 10.0));
    }

    #[Test]
    public function aRuleThatNoLongerAppliesTakesBackWhatItAdded(): void
    {
        $ledger = new CartDiscountLedger();
        $cartId = $this->cartId();
        $ledger->nextTotal($cartId, 5.0, 10.0);

        self::assertSame(5.0, $ledger->totalWithoutRule($cartId, 15.0));
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cartId));
        self::assertNull($ledger->totalWithoutRule($cartId, 5.0), 'forgotten once taken back');
    }

    #[Test]
    public function aColumnRewrittenSinceHoldsNothingOfTheRule(): void
    {
        $ledger = new CartDiscountLedger();
        $cartId = $this->cartId();
        $ledger->nextTotal($cartId, 5.0, 10.0);

        self::assertNull($ledger->totalWithoutRule($cartId, 5.0), 'the core rewrote the coupons alone');
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cartId), 'nothing of the rule is left to remember');
        self::assertNull($ledger->totalWithoutRule($this->cartId(), 7.0), 'nothing was ever written for this cart');
    }

    /**
     * Known limit, kept on purpose: coupons rewritten to exactly the total written last
     * cannot be told from an untouched column, and the rule amount is taken off them once.
     */
    #[Test]
    public function couponsRewrittenToTheLastTotalAreReadAsAnUntouchedColumn(): void
    {
        $ledger = new CartDiscountLedger();
        $cartId = $this->cartId();
        $ledger->nextTotal($cartId, 10.0, 5.0);

        //A 15 coupon replaced the 10 one: the truth would be 20
        self::assertSame(15.0, $ledger->nextTotal($cartId, 15.0, 5.0));
    }

    #[Test]
    public function eachCartKeepsWhatWasWrittenOnIt(): void
    {
        $ledger = new CartDiscountLedger();
        $firstCartId = $this->cartId();
        $secondCartId = $this->cartId();

        $ledger->nextTotal($firstCartId, 5.0, 10.0);
        $ledger->nextTotal($secondCartId, 0.0, 4.0);

        self::assertSame(5.0, $ledger->totalWithoutRule($firstCartId, 15.0));
        self::assertSame(0.0, $ledger->totalWithoutRule($secondCartId, 4.0));
    }

    #[Test]
    public function aDeletedCartTakesAlongWhatWasWrittenOnIt(): void
    {
        $cart = new Cart();
        $cart->save();
        $cartId = (int) $cart->getId();
        (new CartDiscountLedger())->nextTotal($cartId, 5.0, 10.0);

        $cart->delete();

        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cartId));
    }

    #[Test]
    public function aCartNotSavedYetIsNotRemembered(): void
    {
        $ledger = new CartDiscountLedger();

        self::assertSame(15.0, $ledger->nextTotal(0, 5.0, 10.0));
        self::assertSame(25.0, $ledger->nextTotal(0, 15.0, 10.0), 'nothing is known: the column is taken as it is');
        self::assertNull($ledger->totalWithoutRule(0, 15.0));
    }

    private function cartId(): int
    {
        $cart = new Cart();
        $cart->save();

        return (int) $cart->getId();
    }
}
