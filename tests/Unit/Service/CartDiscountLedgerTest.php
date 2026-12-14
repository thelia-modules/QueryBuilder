<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use QueryBuilder\Service\CartDiscountLedger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class CartDiscountLedgerTest extends TestCase
{
    #[Test]
    public function theRuleAmountIsAddedOnTopOfTheCouponDiscount(): void
    {
        $ledger = new CartDiscountLedger();

        self::assertSame(15.0, $ledger->nextTotal(1, 5.0, 10.0));
    }

    #[Test]
    public function aNestedPassOnAnUntouchedColumnDoesNotAccumulate(): void
    {
        $ledger = new CartDiscountLedger();
        $written = $ledger->nextTotal(1, 5.0, 10.0);

        //The cart events nest: the column still holds what the first pass wrote
        self::assertSame(15.0, $ledger->nextTotal(1, $written, 10.0));
        self::assertSame(15.0, $ledger->nextTotal(1, 15.0, 10.0));
    }

    #[Test]
    public function aRecomputedRuleAmountReplacesThePreviousOne(): void
    {
        $ledger = new CartDiscountLedger();
        $written = $ledger->nextTotal(1, 5.0, 10.0);

        //Quantity changed: the rule amount is now 12, the coupon part (5) is kept once
        self::assertSame(17.0, $ledger->nextTotal(1, $written, 12.0));
    }

    #[Test]
    public function anUpstreamResetOfTheColumnStartsFromItsNewValue(): void
    {
        $ledger = new CartDiscountLedger();
        $ledger->nextTotal(1, 5.0, 10.0);

        //The core rewrote the column (a coupon was added): our part is gone, add it again
        self::assertSame(18.0, $ledger->nextTotal(1, 8.0, 10.0));
    }

    #[Test]
    public function totalsAreRoundedToCents(): void
    {
        $ledger = new CartDiscountLedger();

        self::assertSame(10.0, $ledger->nextTotal(1, 0.0, 10.0));
        self::assertSame(3.33, $ledger->nextTotal(2, 0.0, 3.333));
        self::assertSame(3.33, $ledger->nextTotal(2, 3.33, 3.333));
    }

    #[Test]
    public function theSessionRemembersWhatWasWrittenForTheNextRequest(): void
    {
        $requestStack = $this->requestStackWithAStartedSession();
        (new CartDiscountLedger($requestStack))->nextTotal(1, 5.0, 10.0);

        //Next request: a new ledger, the same session; the core left the column as it was
        self::assertSame(15.0, (new CartDiscountLedger($requestStack))->nextTotal(1, 15.0, 10.0));
    }

    #[Test]
    public function aResetForgetsTheRequestButNotTheSession(): void
    {
        $withoutSession = new CartDiscountLedger();
        $withoutSession->nextTotal(1, 5.0, 10.0);
        $withoutSession->reset();

        self::assertSame(25.0, $withoutSession->nextTotal(1, 15.0, 10.0), 'nothing is known of the previous request');

        $withSession = new CartDiscountLedger($this->requestStackWithAStartedSession());
        $withSession->nextTotal(1, 5.0, 10.0);
        $withSession->reset();

        self::assertSame(15.0, $withSession->nextTotal(1, 15.0, 10.0), 'the session still knows');
    }

    #[Test]
    public function aRuleThatNoLongerAppliesTakesBackWhatItAdded(): void
    {
        $ledger = new CartDiscountLedger();
        $ledger->nextTotal(1, 5.0, 10.0);

        self::assertSame(5.0, $ledger->totalWithoutRule(1, 15.0));
        self::assertNull($ledger->totalWithoutRule(1, 5.0), 'forgotten once taken back');
    }

    #[Test]
    public function aColumnRewrittenSinceHoldsNothingOfTheRule(): void
    {
        $ledger = new CartDiscountLedger();
        $ledger->nextTotal(1, 5.0, 10.0);

        self::assertNull($ledger->totalWithoutRule(1, 5.0), 'the core rewrote the coupons alone');
        self::assertNull($ledger->totalWithoutRule(2, 7.0), 'nothing was ever written for this cart');
    }

    /**
     * Known limit, kept on purpose: coupons rewritten to exactly the total written last
     * cannot be told from an untouched column, and the rule amount is taken off them once.
     */
    #[Test]
    public function couponsRewrittenToTheLastTotalAreReadAsAnUntouchedColumn(): void
    {
        $ledger = new CartDiscountLedger();
        $ledger->nextTotal(1, 10.0, 5.0);

        //A 15 coupon replaced the 10 one: the truth would be 20
        self::assertSame(15.0, $ledger->nextTotal(1, 15.0, 5.0));
    }

    #[Test]
    public function aMalformedSessionEntryIsIgnored(): void
    {
        $requestStack = $this->requestStackWithAStartedSession();
        $requestStack->getCurrentRequest()?->getSession()->set(CartDiscountLedger::SESSION_KEY, [1 => ['written' => 15.0], 2 => 'garbage']);
        $ledger = new CartDiscountLedger($requestStack);

        self::assertFalse($ledger->knows(1));
        self::assertNull($ledger->totalWithoutRule(1, 15.0));
        self::assertSame(25.0, $ledger->nextTotal(1, 15.0, 10.0), 'nothing known: the column is taken as it is');
    }

    #[Test]
    public function wholeAmountsReadBackAsIntegersAreStillKnown(): void
    {
        $requestStack = $this->requestStackWithAStartedSession();
        $requestStack->getCurrentRequest()?->getSession()->set(CartDiscountLedger::SESSION_KEY, [1 => ['written' => 15, 'applied' => 10]]);
        $ledger = new CartDiscountLedger($requestStack);

        self::assertTrue($ledger->knows(1));
        self::assertSame(15.0, $ledger->nextTotal(1, 15.0, 10.0));
    }

    #[Test]
    public function onlyTheCartWrittenLastIsRemembered(): void
    {
        $ledger = new CartDiscountLedger($this->requestStackWithAStartedSession());
        self::assertFalse($ledger->knows(1));

        $ledger->nextTotal(1, 5.0, 10.0);
        self::assertTrue($ledger->knows(1));

        //The session now holds another cart: the previous one is not kept
        $ledger->nextTotal(2, 0.0, 4.0);
        self::assertFalse($ledger->knows(1));
        self::assertTrue($ledger->knows(2));
    }

    private function requestStackWithAStartedSession(): RequestStack
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = new Request();
        $request->setSession($session);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return $requestStack;
    }
}
