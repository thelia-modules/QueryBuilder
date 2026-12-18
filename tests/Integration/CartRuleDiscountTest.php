<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use Propel\Runtime\Propel;
use QueryBuilder\Action\ActionInterface;
use QueryBuilder\Action\ApplyCartDiscountAction;
use QueryBuilder\Enum\Context;
use QueryBuilder\EventListener\CartDiscountListener;
use QueryBuilder\Model\QueryBuilderAction;
use QueryBuilder\Model\QueryBuilderActionQuery;
use QueryBuilder\Model\QueryBuilderCartDiscountQuery;
use QueryBuilder\Model\QueryBuilderRule;
use QueryBuilder\QueryBuilder;
use QueryBuilder\Service\AgreedCartTermsInterface;
use QueryBuilder\Service\CartDiscountCalculator;
use QueryBuilder\Service\CartDiscountLedger;
use QueryBuilder\Service\CartDiscountResolutionService;
use QueryBuilder\Service\DeliveryCountryResolver;
use QueryBuilder\Service\DeliveryModuleOptionPostageClearer;
use QueryBuilder\Service\RuntimeContextFactory;
use QueryBuilder\Tests\Support\CapturingTlogDestination;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Action\Coupon as CouponAction;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\Cart\CartCreateEvent;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartItemQuantityAdjustedEvent;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\DTO\CheckoutPlacementRequest;
use Thelia\Domain\Checkout\Service\CheckoutPlacementService;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Catalog\Quantity\QuantityAdjustment;
use Thelia\Domain\Catalog\Quantity\QuantityDecision;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Model\CartItemQuery;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Domain\Shipping\Service\PostageHandler;
use Thelia\Log\Tlog;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\ConsentQuery;
use Thelia\Model\CountryArea;
use Thelia\Model\Coupon;
use Thelia\Model\CouponQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Event\CartEvent as CartModelEvent;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Quote;
use Thelia\Model\QuoteRevision;
use Thelia\Module\BaseModule;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The cart discount of an ApplyCartDiscount rule stays on the cart wherever the core
 * prices the discount of the coupons again: the core writes `cart.discount` as an
 * absolute value (the coupons alone) on every cart change, checkout selection, repricing
 * and before the order is created, and the rule amount has to be added back each time,
 * never twice.
 *
 * Prerequisites: a shop test database (bin/test-prepare) where the module is
 * activated (module:activate QueryBuilder).
 */
final class CartRuleDiscountTest extends ActionIntegrationTestCase
{
    private const CATALOG_PRICE = 100.0;

    private const CART_DISCOUNT_RATE = 10.0;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        $module = ModuleQuery::create()->findOneByCode(QueryBuilder::getModuleCode());

        if ($module === null || (int) $module->getActivate() !== BaseModule::IS_ACTIVATED) {
            self::markTestSkipped('The QueryBuilder module is not activated in the test database.');
        }

        $this->currency = $this->factory->currency();

        // Each test starts on a session without coupon.
        $this->session()->setConsumedCoupons([]);
        $this->getService(CouponManager::class)->invalidateCurrentCoupons();

        // The core prices the coupons again before the order only when one can explain the
        // discount, automatic promotions included: the cases without a coupon rely on none.
        self::assertSame(0, CouponQuery::create()->filterByTriggerMode(Coupon::TRIGGER_MODE_AUTOMATIC)->count(), 'the test database holds no automatic promotion');
    }

    #[Test]
    public function theRuleDiscountIsAddedWhenAProductIsAdded(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();

        self::assertEqualsWithDelta($this->ruleAmount($cart), $this->discountOf($cart), 0.001);
        // Worked out apart from the calculator: 10 % of the products total taxes included,
        // the catalog price (100) and the 20 % tax of the fixture tax rule (120).
        self::assertEqualsWithDelta(12.0, $this->discountOf($cart), 0.001);
    }

    #[Test]
    public function theRuleDiscountSurvivesTheChoiceOfTheDeliveryModule(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = $this->ruleAmount($cart);

        $event = new CartCheckoutEvent($cart);
        $event->setDeliveryModuleId($this->anyModuleId());
        $this->dispatch($event, TheliaEvents::CART_SET_DELIVERY_MODULE);

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001, 'the core priced the coupons again, the rule amount is back');
    }

    #[Test]
    public function theRuleDiscountSurvivesTheRepricingOfTheLines(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = $this->ruleAmount($cart);

        // As CartDiscountReconciler::reconcile(): the lines were just written, the cart must
        // not answer with the ones it held.
        $cart->clearCartItems();
        $this->dispatch(new CartEvent($cart), TheliaEvents::CART_LINES_REPRICED);

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001);
    }

    #[Test]
    public function theOrderIsCreatedWithTheRuleDiscountOnTopOfTheCoupons(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = 5.0 + $this->ruleAmount($cart);

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001, 'the coupon and the rule add up on the cart');
        self::assertEqualsWithDelta($expected, $this->discountWhenTheOrderIsCreated(), 0.001, 'the core priced the coupons again before the order, the rule amount is back');
    }

    #[Test]
    public function theRuleDiscountIsNotCountedTwiceByALaterRequest(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = $this->ruleAmount($cart);

        // No coupon can explain the discount: the core leaves the cart as it is on ORDER_PAY.
        $this->newRequest();

        self::assertEqualsWithDelta($expected, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * The session expired, the cart came back with its discount (persistent cart cookie):
     * what the module wrote is known from the cart, where the core leaves the column as it is.
     */
    #[Test]
    public function theRuleDiscountIsNotCountedTwiceOnceTheSessionIsLost(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = $this->ruleAmount($cart);

        $this->sessionLost();

        self::assertEqualsWithDelta($expected, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    #[Test]
    public function theRuleDiscountIsNotCountedTwiceByTheVatNumberCheckOnceTheSessionIsLost(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = $this->ruleAmount($cart);

        $this->sessionLost();
        // The point as the module hears it: the core check itself needs an address and a verifier.
        $this->getService(CartDiscountListener::class)->updateCartDiscount(new Event());

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001);
    }

    /**
     * Like the core, which leaves a discount no coupon explains, the module takes back
     * only what it wrote: a shop without a cart rule keeps the discount another module put.
     */
    #[Test]
    public function aDiscountPutBySomethingElseIsKeptAtPaymentWhenNoRuleApplies(): void
    {
        $cart = $this->cartWithAProduct();
        $this->reloaded($cart)->setDiscount('10')->save();

        $this->sessionLost();

        self::assertEqualsWithDelta(10.0, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    #[Test]
    public function theRuleDiscountSurvivesALineAdjustedToItsCombination(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = $this->ruleAmount($cart);

        $this->dispatch($this->quantityAdjusted($cart), TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED);

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001);
    }

    /**
     * A cart read back from its cookie is adjusted before the session holds it: the core
     * and the module price it once the session hands it out.
     */
    #[Test]
    public function theRuleDiscountSurvivesALineAdjustedWhileTheCartIsRestored(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = $this->ruleAmount($cart);

        $this->session()->set(Session::SESSION_CART_ID_NAME, 0);
        $this->dispatch($this->quantityAdjusted($cart), TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED);
        $this->session()->set(Session::SESSION_CART_ID_NAME, $cart->getId());

        $this->dispatch(new CartEvent($this->reloaded($cart)), TheliaEvents::CART_FOLLOW_SALE_UNIT);

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001);
    }

    #[Test]
    public function aCartFlaggedByAnEarlierRequestOfTheProcessIsForgotten(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $listener = $this->getService(CartDiscountListener::class);
        $flagged = new \ReflectionProperty(CartDiscountListener::class, 'adjustedWhileRestored');

        $this->session()->set(Session::SESSION_CART_ID_NAME, 0);
        $this->dispatch($this->quantityAdjusted($cart), TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED);
        $this->session()->set(Session::SESSION_CART_ID_NAME, $cart->getId());
        self::assertSame([(int) $cart->getId() => true], $flagged->getValue($listener));

        $depth = new \ReflectionProperty(CartDiscountListener::class, 'cartHandOutDepth');
        $listener->enterCartHandOut();
        self::assertSame(1, $depth->getValue($listener), 'a hand-out the dispatch never closed');

        $listener->reset();

        self::assertSame([], $flagged->getValue($listener));
        self::assertSame(0, $depth->getValue($listener));
    }

    /**
     * Session lost, a rule applies, the core priced the coupons again: nothing but the
     * coupons in the column.
     */
    #[Test]
    public function onceTheSessionIsLostTheRuleIsAddedToTheCouponsTheCoreWrote(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = 5.0 + $this->ruleAmount($cart);

        $this->sessionLost();

        self::assertEqualsWithDelta($expected, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * Session lost, another module rewrote the column with less than the rule amount: its
     * discount is kept and the rule is added.
     */
    #[Test]
    public function onceTheSessionIsLostASmallerForeignDiscountIsKept(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->reloaded($cart)->setDiscount('8')->save();
        $this->sessionLost();

        self::assertEqualsWithDelta(8.0 + $ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * Session lost, another module rewrote the column with more than the rule amount: what
     * the module wrote is known from the cart, so that discount is not taken for an old rule
     * amount.
     */
    #[Test]
    public function onceTheSessionIsLostAForeignDiscountAtLeastTheRuleAmountIsKeptAndTheRuleAdded(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->reloaded($cart)->setDiscount('30')->save();
        $this->sessionLost();

        self::assertEqualsWithDelta(30.0 + $ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    #[Test]
    public function onceTheSessionIsLostARuleAmountThatGrewReplacesTheOldOne(): void
    {
        $rule = $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $oldAmount = $this->ruleAmount($cart);

        $this->changeTheRateOf($rule, 2 * self::CART_DISCOUNT_RATE);
        $this->sessionLost();

        self::assertEqualsWithDelta(2 * $oldAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    #[Test]
    public function onceTheSessionIsLostARuleAmountThatShrankReplacesTheOldOne(): void
    {
        $rule = $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $oldAmount = $this->ruleAmount($cart);

        $this->changeTheRateOf($rule, self::CART_DISCOUNT_RATE / 2);
        $this->sessionLost();

        self::assertEqualsWithDelta($oldAmount / 2, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    #[Test]
    public function onceTheSessionIsLostARuleTurnedOffTakesItsAmountBack(): void
    {
        $rule = $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        self::assertGreaterThan(0.0, $this->discountOf($cart));

        $rule->setActivate(0)->save();
        $this->sessionLost();

        self::assertEqualsWithDelta(0.0, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * Known limit, kept on purpose: an amount something else added on top of the total the
     * module wrote, on a point the module does not hear, cannot be told from a column the
     * core rewrote, and the rule amount is added once more where the core leaves the column
     * as it is.
     */
    #[Test]
    public function anAmountAddedOnTopOfTheTotalWrittenIsReadAsARewrittenColumn(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->reloaded($cart)->setDiscount((string) ($ruleAmount + 8.0))->save();
        $this->newRequest();

        self::assertEqualsWithDelta(8.0 + 2 * $ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    #[Test]
    public function whatWasWrittenIsKeptWithTheCart(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $entry = QueryBuilderCartDiscountQuery::create()->findPk($cart->getId());

        self::assertNotNull($entry);
        self::assertEqualsWithDelta(5.0 + $ruleAmount, (float) $entry->getWritten(), 0.001);
        self::assertEqualsWithDelta($ruleAmount, (float) $entry->getApplied(), 0.001);
    }

    #[Test]
    public function aRuleThatNoLongerAppliesLeavesNothingWithTheCart(): void
    {
        $rule = $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        self::assertNotNull(QueryBuilderCartDiscountQuery::create()->findPk($cart->getId()));

        $rule->setActivate(0)->save();
        $this->newRequest();
        $this->discountWhenTheOrderIsCreated();

        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cart->getId()));
    }

    /**
     * The core copies a cart at sign-in and deletes the one it copied: the copy starts
     * without a discount, and without anything of the rule.
     */
    #[Test]
    public function aDuplicatedCartIsDiscountedOnce(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $cartId = $cart->getId();
        self::assertNotNull(QueryBuilderCartDiscountQuery::create()->findPk($cartId));

        $copy = $this->reloaded($cart)->duplicate('token-of-the-copy', null, $this->currency, $this->dispatcher);

        self::assertInstanceOf(Cart::class, $copy);
        self::assertNull(CartQuery::create()->findPk($cartId), 'the core deleted the cart it copied');
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cartId), 'what was written on it went with it');
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($copy->getId()));
        self::assertEqualsWithDelta(0.0, $this->discountOf($copy), 0.001);

        $this->session()->setSessionCart($copy);
        $copy->clearCartItems();
        $this->dispatch(new CartEvent($copy), TheliaEvents::CART_LINES_REPRICED);

        self::assertEqualsWithDelta($this->ruleAmount($copy), $this->discountOf($copy), 0.001);
    }

    /**
     * A visitor back with the cookie of the cart alone has no session started when the cart
     * is restored: the core flags the cart all the same, and so does the module.
     */
    #[Test]
    public function aCartAdjustedWhileRestoredIsFlaggedBeforeTheSessionIsStarted(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $adjusted = $this->quantityAdjusted($cart);
        $listener = $this->getService(CartDiscountListener::class);
        $flagged = new \ReflectionProperty(CartDiscountListener::class, 'adjustedWhileRestored');
        $requestStack = $this->getService(RequestStack::class);

        $requestStack->push($this->requestWithASessionNotStarted(usable: true));

        try {
            $listener->updateDiscountOfAnAdjustedCart($adjusted);
        } finally {
            $requestStack->pop();
        }

        self::assertSame([(int) $cart->getId() => true], $flagged->getValue($listener));
    }

    #[Test]
    public function aRequestThatMayNotUseItsSessionIsLeftAlone(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $adjusted = $this->quantityAdjusted($cart);
        $listener = $this->getService(CartDiscountListener::class);
        $flagged = new \ReflectionProperty(CartDiscountListener::class, 'adjustedWhileRestored');
        $requestStack = $this->getService(RequestStack::class);

        $requestStack->push($this->requestWithASessionNotStarted(usable: false));

        try {
            $listener->updateDiscountOfAnAdjustedCart($adjusted);
        } finally {
            $requestStack->pop();
        }

        self::assertSame([], $flagged->getValue($listener));
    }

    #[Test]
    public function aFailureIsLoggedWithItsCauseAndLeavesTheCartAlone(): void
    {
        $failingCart = new class extends Cart {
            public function getId(): ?int
            {
                throw new \RuntimeException('the cart cannot be read');
            }
        };
        $log = Tlog::getInstance();
        $log->setLevel(Tlog::ERROR)->setFiles('*')->setDestinations(CapturingTlogDestination::class);
        CapturingTlogDestination::$lines = [];

        try {
            $this->getService(CartDiscountListener::class)->updateCartDiscount(new CartEvent($failingCart));
            $lines = CapturingTlogDestination::$lines;
        } finally {
            // The next reader gets a logger configured from the shop again.
            (new \ReflectionProperty(Tlog::class, 'instance'))->setValue(null, null);
        }

        self::assertCount(1, $lines);
        self::assertStringContainsString('QueryBuilder: cart discount not applied: the cart cannot be read', $lines[0]);
    }

    /**
     * Outside any event the module works inside the save of the cart: a discount that
     * cannot be priced never takes that save with it.
     */
    #[Test]
    public function aFailureOutsideAnyEventIsLoggedAndTheCartIsSavedAsWritten(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $failingCart = new class extends Cart {
            public function getCustomerId(): ?int
            {
                throw new \RuntimeException('the cart cannot be priced');
            }
        };
        $failingCart->fromArray($this->reloaded($cart)->toArray());
        $failingCart->setNew(false);
        $failingCart->resetModified();
        $log = Tlog::getInstance();
        $log->setLevel(Tlog::ERROR)->setFiles('*')->setDestinations(CapturingTlogDestination::class);
        CapturingTlogDestination::$lines = [];

        try {
            // The coupons alone, as the core writes them: the rule is priced for that write.
            $failingCart->setDiscount('0')->save();
            $lines = CapturingTlogDestination::$lines;
        } finally {
            (new \ReflectionProperty(Tlog::class, 'instance'))->setValue(null, null);
        }

        self::assertCount(1, $lines);
        self::assertStringContainsString('QueryBuilder: cart discount not applied on a cart written outside any event: the cart cannot be priced', $lines[0]);
        self::assertEqualsWithDelta(0.0, $this->discountOf($cart), 0.001);
    }

    #[Test]
    public function aRuleThatNoLongerAppliesTakesItsAmountBack(): void
    {
        $rule = $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        self::assertGreaterThan(0.0, $this->discountOf($cart));

        $rule->setActivate(0)->save();
        $this->newRequest();

        self::assertEqualsWithDelta(0.0, $this->discountWhenTheOrderIsCreated(), 0.001, 'no order is billed with the discount of a rule turned off');
    }

    #[Test]
    public function anAmountAnotherModuleAddsAfterTheCoreIsKept(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $expected = 3.0 + $this->ruleAmount($cart);

        // Reads the discount the core just wrote: the test suite pools no Propel instances.
        $addThree = function (CartCheckoutEvent $event): void {
            $cart = $this->reloaded($event->getCart());
            $cart->setDiscount((string) ((float) $cart->getDiscount() + 3.0))->save();
        };
        $this->dispatcher->addListener(TheliaEvents::CART_SET_DELIVERY_MODULE, $addThree, 5);

        try {
            $event = new CartCheckoutEvent($cart);
            $event->setDeliveryModuleId($this->anyModuleId());
            $this->dispatch($event, TheliaEvents::CART_SET_DELIVERY_MODULE);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::CART_SET_DELIVERY_MODULE, $addThree);
        }

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001);
    }

    /**
     * The checkout summary of the theme asks the core to price the coupons again outside any
     * event (Coupon::reconcileWithVatExemption(): a new session, a VAT exemption that
     * changed). The rule amount goes back in the same write.
     */
    #[Test]
    public function theRuleDiscountSurvivesTheCouponsPricedOutsideAnyEvent(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->sessionLost();
        $this->getService(CouponAction::class)->reconcileWithVatExemption();

        self::assertEqualsWithDelta(5.0 + $ruleAmount, $this->discountOf($cart), 0.001);
        $this->assertKeptWithTheCart($cart, 5.0 + $ruleAmount, $ruleAmount);
    }

    #[Test]
    public function aRuleTurnedOffLeavesNothingWhenTheCouponsArePricedOutsideAnyEvent(): void
    {
        $this->automaticPromotion(5.0);
        $rule = $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();

        $rule->setActivate(0)->save();
        $this->sessionLost();
        $this->getService(CouponAction::class)->reconcileWithVatExemption();

        self::assertEqualsWithDelta(5.0, $this->discountOf($cart), 0.001);
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cart->getId()));
    }

    /**
     * The coupons written straight on the cart of the session, outside any event, as the core
     * writes them: the rule amount is added in that write, not in a second one.
     */
    #[Test]
    public function theCouponsWrittenOutsideAnyEventGetTheRuleAmountInTheSameWrite(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $updates = 0;
        $countTheUpdates = static function () use (&$updates): void {
            ++$updates;
        };
        $this->dispatcher->addListener(CartModelEvent::POST_UPDATE, $countTheUpdates);

        try {
            $this->reloaded($cart)->setDiscount('5')->save();
        } finally {
            $this->dispatcher->removeListener(CartModelEvent::POST_UPDATE, $countTheUpdates);
        }

        self::assertSame(1, $updates);
        self::assertEqualsWithDelta(5.0 + $ruleAmount, $this->discountOf($cart), 0.001);
        $this->assertKeptWithTheCart($cart, 5.0 + $ruleAmount, $ruleAmount);
    }

    /**
     * Known from a customer credit module: its amount and the coupons written outside any
     * event as an absolute value, then that amount taken off what the column holds. Only the
     * coupons of the core are followed outside the events: anything else is left as written,
     * and the rule amount comes back with the coupons alone, once.
     */
    #[Test]
    public function anAmountAnotherModuleWritesThenTakesBackOutsideAnyEventLeavesTheRuleOnce(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $coupons = $this->getService(CouponManager::class)->getDiscount();

        $this->sessionCart()->setDiscount((string) (20.0 + $coupons))->save();

        self::assertEqualsWithDelta(20.0 + $coupons, $this->discountOf($cart), 0.001, 'written by something else: left as it is');
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cart->getId()), 'nothing of the rule is known to be in the column any more');

        $sessionCart = $this->sessionCart();
        $sessionCart->setDiscount((string) ((float) $sessionCart->getDiscount() - 20.0))->save();

        self::assertEqualsWithDelta($coupons + $ruleAmount, $this->discountOf($cart), 0.001, 'the coupons alone: the rule amount is back');
        self::assertEqualsWithDelta($coupons + $ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001, 'the order carries the rule amount once');
    }

    /**
     * An amount another module leaves on the cart outside any event gets the rule amount on
     * the next point, the payment included.
     */
    #[Test]
    public function anAmountAnotherModuleWritesOutsideAnyEventGetsTheRuleAmountAtPayment(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->sessionCart()->setDiscount('20')->save();

        self::assertEqualsWithDelta(20.0, $this->discountOf($cart), 0.001);
        self::assertEqualsWithDelta(20.0 + $ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * The coupons the core prices again may come to exactly the total the module wrote last
     * (a new promotion worth the rule amount). The write of the core is heard: the column is
     * not taken for an untouched one, and the rule amount is added to the new coupons.
     */
    #[Test]
    public function couponsRewrittenToTheTotalWrittenLastStillGetTheRuleAmount(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $this->assertKeptWithTheCart($cart, 5.0 + $ruleAmount, $ruleAmount);

        $this->automaticPromotion($ruleAmount);
        $this->newRequest();
        $event = new CartCheckoutEvent($cart);
        $event->setDeliveryModuleId($this->anyModuleId());
        $this->dispatch($event, TheliaEvents::CART_SET_DELIVERY_MODULE);

        self::assertEqualsWithDelta(5.0 + 2 * $ruleAmount, $this->discountOf($cart), 0.001);
    }

    #[Test]
    public function couponsRewrittenToTheTotalWrittenLastOutsideAnyEventStillGetTheRuleAmount(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->automaticPromotion($ruleAmount);
        $this->sessionLost();
        $this->getService(CouponAction::class)->reconcileWithVatExemption();

        self::assertEqualsWithDelta(5.0 + 2 * $ruleAmount, $this->discountOf($cart), 0.001);
    }

    /**
     * A web request pools the Propel instances: the core writes the coupons on the instance
     * the module wrote its total on, and a value that is the same to the cent changes nothing
     * there. No write is heard, and the coupons tell the column from an untouched one.
     */
    #[Test]
    public function couponsRewrittenToTheTotalWrittenLastOnTheSameInstanceStillGetTheRuleAmount(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        Propel::enableInstancePooling();
        CartTableMap::clearInstancePool();

        try {
            $cart = $this->cartWithAProduct();
            // The rule amount, 10 % of 120: reading it from the calculator would hydrate the cart again.
            $this->automaticPromotion(12.0);
            $this->newRequest();
            $event = new CartCheckoutEvent($this->sessionCart());
            $event->setDeliveryModuleId($this->anyModuleId());
            $this->dispatch($event, TheliaEvents::CART_SET_DELIVERY_MODULE);
        } finally {
            Propel::disableInstancePooling();
        }

        self::assertEqualsWithDelta(12.0, $this->ruleAmount($cart), 0.001);
        self::assertEqualsWithDelta(5.0 + 2 * 12.0, $this->discountOf($cart), 0.001);
        $this->assertKeptWithTheCart($cart, 5.0 + 2 * 12.0, 12.0);
    }

    /**
     * A cart priced by 2.3.0 or 2.4.0 holds the rule amount in its column, and what was
     * written was kept in the session, which this version does not read: the ledger has no
     * row. A column worth exactly the rule amount, which no coupon accounts for, is taken as
     * written by the module wherever the core leaves the column as it is.
     */
    #[Test]
    public function aRuleAmountWrittenBeforeTheLedgerIsNotAddedASecondTimeAtPayment(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $this->asWrittenBeforeTheLedger($cart);

        self::assertEqualsWithDelta($ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
        $this->assertKeptWithTheCart($cart, $ruleAmount, $ruleAmount);
    }

    #[Test]
    public function aRuleAmountWrittenBeforeTheLedgerIsKnownFromTheFirstPointThatLeavesTheColumn(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $this->asWrittenBeforeTheLedger($cart);

        // The pass of a point without a cart event, as the VAT number check: no coupon explains
        // the discount, the core left the column.
        $this->getService(CartDiscountListener::class)->updateCartDiscount(new Event());

        self::assertEqualsWithDelta($ruleAmount, $this->discountOf($cart), 0.001);
        self::assertEqualsWithDelta($ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    #[Test]
    public function couponsWorthTheRuleAmountAreNotTakenForARuleAmountWrittenBeforeTheLedger(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $this->automaticPromotion($ruleAmount);
        // The column as the core leaves it: the coupons alone.
        CartQuery::create()->filterById($cart->getId())->update(['Discount' => (string) $ruleAmount]);
        $this->asWrittenBeforeTheLedger($cart);

        $this->getService(CartDiscountListener::class)->updateCartDiscount(new Event());

        self::assertEqualsWithDelta(2 * $ruleAmount, $this->discountOf($cart), 0.001);
    }

    /**
     * The coupons the core prices are those of the cart of the session: they say nothing of
     * another cart, whose column is read by the ledger alone.
     */
    #[Test]
    public function aCartThatIsNotTheOneOfTheSessionIsNotSettledWithTheCouponsOfTheSession(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $this->asWrittenBeforeTheLedger($cart);
        $this->session()->set(Session::SESSION_CART_ID_NAME, 0);

        try {
            $this->getService(CartDiscountListener::class)->updateCartDiscount(new CartEvent($this->reloaded($cart)));
        } finally {
            $this->session()->set(Session::SESSION_CART_ID_NAME, $cart->getId());
        }

        self::assertEqualsWithDelta(2 * $ruleAmount, $this->discountOf($cart), 0.001);
    }

    /**
     * Known limit, kept on purpose: with no row of the ledger, an amount another module wrote
     * that comes to exactly the rule amount cannot be told from one written before the ledger.
     */
    #[Test]
    public function anAmountAnotherModuleWroteWorthTheRuleAmountIsTakenForOneWrittenBeforeTheLedger(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        // Heard outside any event as something else than the total of the module: the row is forgotten.
        $this->sessionCart()->setDiscount('30')->save();
        $this->sessionCart()->setDiscount((string) $ruleAmount)->save();
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cart->getId()));

        // The truth would be twice the amount: the credit and the rule.
        self::assertEqualsWithDelta($ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * Known limit, kept on purpose: an amount another module writes that comes to exactly
     * the total the module wrote last (a credit worth the rule amount on a cart without
     * coupon) changes nothing in the column, and is read as the rule amount still there.
     */
    #[Test]
    public function anAmountAnotherModuleWritesToTheTotalWrittenLastIsReadAsAnUntouchedColumn(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->sessionCart()->setDiscount((string) $ruleAmount)->save();

        // The truth would be twice the amount: the credit and the rule.
        self::assertEqualsWithDelta($ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * Pricing the coupons hands the cart of the session out, where a listener may write its
     * discount: what is written while the module follows a write is not followed in turn.
     */
    #[Test]
    public function aDiscountWrittenWhileAWriteIsFollowedIsNotFollowedInTurn(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $writes = 0;
        // Stops by itself: a loop is read from the count, not from a process that never ends.
        $writeTheCoupons = function (CartEvent $event) use (&$writes): void {
            if ($writes >= 30) {
                return;
            }

            ++$writes;
            $this->reloaded($event->getCart())->setDiscount('5')->save();
        };
        $this->dispatcher->addListener(TheliaEvents::CART_FOLLOW_SALE_UNIT, $writeTheCoupons);

        try {
            $this->reloaded($cart)->setDiscount('5')->save();
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::CART_FOLLOW_SALE_UNIT, $writeTheCoupons);
        }

        self::assertGreaterThan(0, $writes, 'the cart was handed out while the write was followed');
        self::assertLessThan(30, $writes);
        self::assertEqualsWithDelta(5.0 + $ruleAmount, $this->discountOf($cart), 0.001);
    }

    /**
     * A shop without a cart rule pays one read on each point: whether the module left an
     * amount to take back. The cart is not read and no transaction is opened.
     */
    #[Test]
    public function withoutARuleNorAnAmountToTakeBackThePassCostsOneRead(): void
    {
        $cart = $this->cartWithAProduct();
        $calculator = $this->getService(CartDiscountCalculator::class);
        $listener = $this->getService(CartDiscountListener::class);
        $cartToResolve = $this->reloaded($cart);
        $cartOfTheEvent = $this->reloaded($cart);
        $connection = Propel::getWriteConnection(CartTableMap::DATABASE_NAME);
        $wasInDebugMode = $connection->isInDebugMode();
        $connection->useDebug(true);

        try {
            $this->newRequest();
            $before = $connection->getQueryCount();
            self::assertNull($calculator->resolve($cartToResolve));
            $resolving = $connection->getQueryCount() - $before;

            $this->newRequest();
            $before = $connection->getQueryCount();
            $listener->updateCartDiscount(new CartEvent($cartOfTheEvent));
            $pass = $connection->getQueryCount() - $before;
        } finally {
            $connection->useDebug($wasInDebugMode);
        }

        self::assertSame($resolving + 1, $pass);
    }

    #[Test]
    public function aCartThatIsNotTheOneOfTheSessionIsLeftAsWritten(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        self::assertGreaterThan(0.0, $this->discountOf($cart));

        $this->session()->set(Session::SESSION_CART_ID_NAME, 0);
        // The coupons alone: on the cart of the session the rule amount would be added.
        $this->reloaded($cart)->setDiscount('0')->save();

        self::assertEqualsWithDelta(0.0, $this->discountOf($cart), 0.001);
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cart->getId()), 'the column was rewritten: nothing of the rule is in it');
    }

    #[Test]
    public function aCartWrittenByARequestThatMayNotUseItsSessionIsLeftAsWritten(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $request = $this->requestWithASessionNotStarted(usable: false);
        $request->getSession()->set(Session::SESSION_CART_ID_NAME, $cart->getId());
        $requestStack = $this->getService(RequestStack::class);

        $requestStack->push($request);

        try {
            $this->reloaded($cart)->setDiscount('0')->save();
        } finally {
            $requestStack->pop();
        }

        self::assertEqualsWithDelta(0.0, $this->discountOf($cart), 0.001);
    }

    /**
     * A module that subscribes without a priority runs after this one (0 against 1): what it
     * adds on top of the total stays on the cart.
     *
     * Known limit, kept on purpose: that write cannot be told from an absolute one, so the
     * rule amount is no longer known to be in the column and is added once more on the next
     * point where the core leaves the column as it is. Without a coupon to price again, that
     * point is the payment, and the gap ends on the order.
     */
    #[Test]
    public function anAmountAnotherModuleAddsAfterTheRuleIsKept(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $expected = 3.0 + $ruleAmount;

        $addThree = function (CartCheckoutEvent $event): void {
            $cart = $this->reloaded($event->getCart());
            $cart->setDiscount((string) ((float) $cart->getDiscount() + 3.0))->save();
        };
        $this->dispatcher->addListener(TheliaEvents::CART_SET_DELIVERY_MODULE, $addThree, 0);

        try {
            $event = new CartCheckoutEvent($cart);
            $event->setDeliveryModuleId($this->anyModuleId());
            $this->dispatch($event, TheliaEvents::CART_SET_DELIVERY_MODULE);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::CART_SET_DELIVERY_MODULE, $addThree);
        }

        self::assertEqualsWithDelta($expected, $this->discountOf($cart), 0.001);

        $this->newRequest();

        self::assertEqualsWithDelta($expected + $ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * Only a write of the discount is followed: a cart saved for something else keeps what
     * its column holds, were it the coupons alone, and what is kept with it.
     */
    #[Test]
    public function aCartSavedForSomethingElseKeepsItsDiscount(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        // Without a model event: the value the module follows when the cart writes it.
        CartQuery::create()->filterById($cart->getId())->update(['Discount' => '0']);

        $this->reloaded($cart)->setToken('another-token')->save();

        self::assertEqualsWithDelta(0.0, $this->discountOf($cart), 0.001);
        $this->assertKeptWithTheCart($cart, $ruleAmount, $ruleAmount);
    }

    /**
     * A point a listener interrupted never tells it is over: the writes made outside any
     * event are left alone for the rest of the request, as they were before 2.5.0.
     */
    #[Test]
    public function anInterruptedPointLeavesTheWritesOutsideAnyEventAloneUntilTheNextRequest(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $listener = $this->getService(CartDiscountListener::class);
        $depth = new \ReflectionProperty(CartDiscountListener::class, 'discountPointDepth');
        self::assertSame(0, $depth->getValue($listener), 'every point dispatched so far is over');

        $interrupt = static function (CartCheckoutEvent $event): void {
            $event->stopPropagation();
        };
        $this->dispatcher->addListener(TheliaEvents::CART_SET_DELIVERY_MODULE, $interrupt, 100);

        try {
            $event = new CartCheckoutEvent($cart);
            $event->setDeliveryModuleId($this->anyModuleId());
            $this->dispatch($event, TheliaEvents::CART_SET_DELIVERY_MODULE);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::CART_SET_DELIVERY_MODULE, $interrupt);
        }

        self::assertSame(1, $depth->getValue($listener));
        // The coupons alone, as the core writes them outside any event.
        $this->reloaded($cart)->setDiscount('0')->save();
        self::assertEqualsWithDelta(0.0, $this->discountOf($cart), 0.001);

        $listener->reset();

        self::assertSame(0, $depth->getValue($listener));
        $this->reloaded($cart)->setDiscount('0')->save();
        self::assertEqualsWithDelta($ruleAmount, $this->discountOf($cart), 0.001);
    }

    /**
     * The pass of the module writes what it priced, once: its own write is not followed on
     * its way to the database, and the coupons are not priced a second time for it (pricing
     * them hands the cart of the session out).
     */
    #[Test]
    public function aWriteOfTheModuleIsNotFollowed(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        // Without a model event: the column as the core leaves it, the coupons alone.
        CartQuery::create()->filterById($cart->getId())->update(['Discount' => '5']);
        $cartOfTheEvent = $this->reloaded($cart);
        $handOuts = 0;
        $countTheHandOuts = static function () use (&$handOuts): void {
            ++$handOuts;
        };
        $this->dispatcher->addListener(TheliaEvents::CART_FOLLOW_SALE_UNIT, $countTheHandOuts);

        try {
            $this->getService(CartDiscountListener::class)->updateCartDiscount(new CartEvent($cartOfTheEvent));
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::CART_FOLLOW_SALE_UNIT, $countTheHandOuts);
        }

        self::assertSame(0, $handOuts);
        self::assertEqualsWithDelta(5.0 + $ruleAmount, $this->discountOf($cart), 0.001);
        $this->assertKeptWithTheCart($cart, 5.0 + $ruleAmount, $ruleAmount);
    }

    /**
     * The order the checkout really creates, down the path the theme and the API take
     * (ORDER_PAY to its end): it carries the coupons and the rule amount, once.
     */
    #[Test]
    public function theOrderTheCheckoutCreatesCarriesTheCouponsAndTheRuleAmountOnce(): void
    {
        $this->automaticPromotion(5.0);
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $customer = $this->readyToPay($cart);
        $ruleAmount = $this->ruleAmount($cart);
        $this->newRequest();
        $answerForTheModules = $this->deliveryAndPaymentModulesAnswering();

        try {
            // The delivery step of the checkout: the postage the carrier quotes goes on the cart.
            $this->getService(PostageHandler::class)->handlePostageOnCart($this->reloaded($cart));

            $result = $this->getService(CheckoutPlacementService::class)->place(
                new CheckoutPlacementRequest($this->reloaded($cart), $customer, $this->currency, $this->factory->lang()),
            );
        } finally {
            foreach ($answerForTheModules as $eventName => $listener) {
                $this->dispatcher->removeListener($eventName, $listener);
            }

            $this->getService(ConsentProvider::class)->forgetCache();
        }

        $order = OrderQuery::create()->findPk($result->orderId);
        self::assertNotNull($order);
        self::assertEqualsWithDelta(5.0 + $ruleAmount, (float) $order->getDiscount(), 0.001);
        self::assertEqualsWithDelta(5.0 + $ruleAmount, $this->discountOf($cart), 0.001);
    }

    /**
     * The cart of a quote: its discount and its postage were agreed, and the core prices
     * neither again. The rules grant nothing there, wherever their amount is read.
     */
    #[Test]
    public function aRuleGrantsNothingToACartWhoseDiscountAndPostageWereAgreed(): void
    {
        $this->cartDiscountRule(freeShipping: true);
        $cart = $this->cartWithAProduct();
        $onAnOrdinaryCart = $this->getService(CartDiscountCalculator::class)->resolve($this->reloaded($cart));
        self::assertTrue($onAnOrdinaryCart?->freeShipping);
        self::assertGreaterThan(0.0, $onAnOrdinaryCart->amount);

        $calculator = $this->calculatorWith($this->agreedTerms(discount: true, postage: true));

        self::assertNull($calculator->resolve($this->reloaded($cart)));
    }

    /**
     * A cart rebuilt from an accepted approval request: the discount is the one the approver
     * saw, and the shipping can still be offered, as a coupon of the core offers it.
     */
    #[Test]
    public function aRuleStillOffersTheShippingOfACartWhoseDiscountAloneWasAgreed(): void
    {
        $this->cartDiscountRule(freeShipping: true);
        $cart = $this->cartWithAProduct();

        $applied = $this->calculatorWith($this->agreedTerms(discount: true, postage: false))->resolve($this->reloaded($cart));

        self::assertNotNull($applied);
        self::assertTrue($applied->freeShipping);
        self::assertNull($applied->rate);
        self::assertNull($applied->amount);
    }

    #[Test]
    public function aRuleThatOnlyDiscountsGrantsNothingToACartWhoseDiscountWasAgreed(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();

        self::assertNull($this->calculatorWith($this->agreedTerms(discount: true, postage: false))->resolve($this->reloaded($cart)));
    }

    #[Test]
    public function aDiscountAgreedBeforeTheOrderIsLeftAsItIs(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        // The agreed discount, as the core writes it when a quote becomes a cart.
        CartQuery::create()->filterById($cart->getId())->update(['Discount' => '40']);
        $this->newRequest();

        $this->listenerWith($this->agreedTerms(discount: true, postage: true))
            ->updateCartDiscount(new CartEvent($this->reloaded($cart)));

        self::assertEqualsWithDelta(40.0, $this->discountOf($cart), 0.001, 'nothing is added to an agreed discount');
        $this->assertKeptWithTheCart($cart, $ruleAmount, $ruleAmount);
    }

    #[Test]
    public function aRuleTurnedOffTakesNothingBackFromADiscountAgreedBeforeTheOrder(): void
    {
        $rule = $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);
        $rule->setActivate(0)->save();
        $this->newRequest();

        $this->listenerWith($this->agreedTerms(discount: true, postage: false))
            ->updateCartDiscount(new CartEvent($this->reloaded($cart)));

        self::assertEqualsWithDelta($ruleAmount, $this->discountOf($cart), 0.001);
        $this->assertKeptWithTheCart($cart, $ruleAmount, $ruleAmount);
    }

    /**
     * On the core that has quotes (Thelia 3.5), with its own guard and down the payment it
     * dispatches: the rule amount is not added on top of the discount agreed in the quote.
     */
    #[Test]
    public function theRuleAmountIsNotAddedAtPaymentToTheDiscountAgreedInAQuote(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartOfAnAcceptedQuote(discount: '30', postage: '15');
        self::assertSame($cart->getId(), $this->sessionCart()->getId(), 'the session holds the cart of the quote');

        self::assertEqualsWithDelta(30.0, $this->discountWhenTheOrderIsCreated(), 0.001);
        self::assertEqualsWithDelta(30.0, $this->discountOf($cart), 0.001);
        self::assertNull(QueryBuilderCartDiscountQuery::create()->findPk($cart->getId()), 'nothing of a rule is kept with the cart of a quote');
    }

    /**
     * Same core: a rule that offers the shipping announces nothing on the cart of a quote, and
     * leaves the postage that was agreed.
     */
    #[Test]
    public function aRuleThatOffersTheShippingLeavesThePostageAgreedInAQuote(): void
    {
        $this->cartDiscountRule(freeShipping: true);
        $cart = $this->cartOfAnAcceptedQuote(discount: '30', postage: '15');

        self::assertNull($this->getService(CartDiscountCalculator::class)->resolve($this->reloaded($cart)));

        $postage = new CartCheckoutEvent($this->reloaded($cart));
        $this->getService(CartDiscountListener::class)->removeCartPostageWhenFreeShipping($postage);
        self::assertFalse($postage->isPropagationStopped());
        self::assertEqualsWithDelta(15.0, (float) $this->reloaded($cart)->getPostage(), 0.001);
    }

    /**
     * The cart of the session, turned into the cart of a quote its buyer accepted at its second
     * revision, as the core builds one: it names the quote and the revision, and carries their
     * discount and their postage. The buyer is signed in, or the session would hand another
     * cart out. Skipped on a core without quotes.
     */
    private function cartOfAnAcceptedQuote(string $discount, string $postage): Cart
    {
        if (!class_exists(QuoteCartGuard::class)) {
            self::markTestSkipped('Quotes come with Thelia 3.5.');
        }

        $cart = $this->cartWithAProduct();
        $buyer = $this->factory->customer($this->factory->customerTitle());
        $this->session()->setCustomerUser($buyer);

        $quote = (new Quote())
            ->setRef('QUO' . random_int(10_000_000, 99_999_999))
            ->setCustomerId($buyer->getId())
            ->setState('accepted')
            ->setCurrentRevision(2)
            ->setCurrencyId($this->currency->getId());
        $quote->save();
        (new QuoteRevision())
            ->setQuoteId($quote->getId())
            ->setNumber(2)
            ->setAuthor('admin')
            ->setState('sent')
            ->setDiscount($discount)
            ->setPostage($postage)
            ->save();

        $this->sessionCart()
            ->setCustomerId($buyer->getId())
            ->setQuoteId($quote->getId())
            ->setQuoteRevision(2)
            ->setDiscount($discount)
            ->setPostage($postage)
            ->save();
        $this->newRequest();

        return $this->reloaded($cart);
    }

    /**
     * What the checkout asks of a cart before it takes its payment, as the placement tests
     * of the core set it up: a buyer, two addresses in a country a carrier serves, a carrier
     * and a payment module, and no consent to answer.
     */
    private function readyToPay(Cart $cart): Customer
    {
        $country = $this->factory->country();
        $deliveryModule = ModuleQuery::create()->findOneByCode('CustomDelivery');
        $paymentModule = ModuleQuery::create()->findOneByCode('Cheque');
        self::assertNotNull($deliveryModule, 'the test database has the CustomDelivery module (bin/test-prepare)');
        self::assertNotNull($paymentModule, 'the test database has the Cheque module (bin/test-prepare)');

        $area = (new Area())->setName('Cart rule discount test area ' . uniqid());
        $area->save();
        (new CountryArea())->setAreaId($area->getId())->setCountryId($country->getId())->save();
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($deliveryModule->getId())->save();

        $customer = $this->factory->customer($this->factory->customerTitle());
        $this->factory->address($customer, $country);

        // The buyer is signed in, and the cart is theirs: the session hands another cart out
        // for one that belongs to somebody else.
        $sessionCart = $this->sessionCart();
        self::assertSame($cart->getId(), $sessionCart->getId());
        $this->session()->setCustomerUser($customer);
        $sessionCart
            ->setCustomerId($customer->getId())
            ->setAddressDeliveryId($this->factory->cartAddress(null, $country)->getId())
            ->setAddressInvoiceId($this->factory->cartAddress(null, $country)->getId())
            ->setDeliveryModuleId($deliveryModule->getId())
            ->setPaymentModuleId($paymentModule->getId())
            ->save();

        foreach (ConsentQuery::create()->filterByMandatory(1)->find() as $consent) {
            $consent->setActive(0)->save();
        }

        $this->getService(ConsentProvider::class)->forgetCache();

        return $customer;
    }

    /**
     * The carrier quotes a free delivery and the payment module accepts the cart, whatever
     * the modules of the test database would answer.
     *
     * @return array<string, callable> the listeners to remove, by event name
     */
    private function deliveryAndPaymentModulesAnswering(): array
    {
        $listeners = [
            TheliaEvents::MODULE_DELIVERY_GET_POSTAGE => static function (DeliveryPostageEvent $event): void {
                $event->setValidModule(true);
                $event->setPostage(new OrderPostage(0.0, 0.0, 'VAT'));
                $event->stopPropagation();
            },
            TheliaEvents::MODULE_PAYMENT_IS_VALID => static function (IsValidPaymentEvent $event): void {
                $event->setValidModule(true);
                $event->stopPropagation();
            },
        ];

        foreach ($listeners as $eventName => $listener) {
            $this->dispatcher->addListener($eventName, $listener, 512);
        }

        return $listeners;
    }

    private function agreedTerms(bool $discount, bool $postage): AgreedCartTermsInterface
    {
        return new class($discount, $postage) implements AgreedCartTermsInterface {
            public function __construct(private readonly bool $discount, private readonly bool $postage)
            {
            }

            public function coverTheDiscountOf(Cart $cart): bool
            {
                return $this->discount;
            }

            public function coverThePostageOf(Cart $cart): bool
            {
                return $this->postage;
            }
        };
    }

    private function calculatorWith(AgreedCartTermsInterface $agreedCartTerms): CartDiscountCalculator
    {
        return new CartDiscountCalculator(
            $this->getService(CartDiscountResolutionService::class),
            $this->getService(RuntimeContextFactory::class),
            $this->getService(DeliveryCountryResolver::class),
            $agreedCartTerms,
        );
    }

    /** A listener of its own, called straight: the one of the container knows no agreed terms on Thelia 3.4. */
    private function listenerWith(AgreedCartTermsInterface $agreedCartTerms): CartDiscountListener
    {
        return new CartDiscountListener(
            $this->getService(RequestStack::class),
            $this->dispatcher,
            $this->getService(CartDiscountCalculator::class),
            new CartDiscountLedger(),
            new DeliveryModuleOptionPostageClearer(),
            $this->getService(CouponManager::class),
            $agreedCartTerms,
        );
    }

    /**
     * What a new request of the same visitor starts from: the session is kept, every
     * memory of the previous request is forgotten.
     */
    private function newRequest(): void
    {
        $this->getService(CartDiscountResolutionService::class)->reset();
        $this->getService(CouponManager::class)->invalidateCurrentCoupons();
    }

    /**
     * A new request in a new session: nothing is left of the old one, and the cart came back
     * from its cookie.
     */
    private function sessionLost(): void
    {
        $session = $this->session();
        $cartId = $session->get(Session::SESSION_CART_ID_NAME);
        self::assertNotNull($cartId);

        $session->clear();
        $session->set(Session::SESSION_CART_ID_NAME, $cartId);
        $this->newRequest();
    }

    /**
     * The cart as 2.3.0 and 2.4.0 left it, in a new request: the column as it is, and no
     * row of the ledger.
     */
    private function asWrittenBeforeTheLedger(Cart $cart): void
    {
        QueryBuilderCartDiscountQuery::create()->filterByCartId($cart->getId())->delete();
        $this->sessionLost();
    }

    /**
     * A request whose session answers isUsable() as the core does once it starts a session
     * at its first write only: not started yet, usable or not.
     */
    private function requestWithASessionNotStarted(bool $usable): Request
    {
        $session = new class(new MockArraySessionStorage()) extends Session {
            public bool $usableForTheTest = false;

            public function isUsable(): bool
            {
                return $this->usableForTheTest;
            }
        };
        $session->usableForTheTest = $usable;
        self::assertFalse($session->isStarted());

        $request = new Request();
        $request->setSession($session);

        return $request;
    }

    /**
     * The cart discount at the moment the core would create the order: a listener right
     * above Action\Order::create (128) reads it and stops the payment there.
     */
    private function discountWhenTheOrderIsCreated(): float
    {
        $discount = null;
        $readTheDiscount = function (OrderEvent $event) use (&$discount): void {
            $discount = $this->discountOf($this->sessionCart());
            $event->stopPropagation();
        };
        $this->dispatcher->addListener(TheliaEvents::ORDER_PAY, $readTheDiscount, 129);

        try {
            $this->dispatch(new OrderEvent(new Order()), TheliaEvents::ORDER_PAY);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::ORDER_PAY, $readTheDiscount);
        }

        self::assertNotNull($discount, 'the payment reached the creation of the order');

        return $discount;
    }

    private function cartWithAProduct(): Cart
    {
        $createEvent = new CartCreateEvent();
        $this->dispatch($createEvent, TheliaEvents::CART_CREATE_NEW);
        $cart = $createEvent->getCart();
        self::assertInstanceOf(Cart::class, $cart);
        self::assertSame($cart->getId(), $this->sessionCart()->getId(), 'the new cart is the cart of the session');

        $product = $this->catalogProduct();
        $addEvent = new CartEvent($cart);
        $addEvent
            ->setProductId($product->getId())
            ->setProductSaleElementsId($this->defaultPseFor($product)->getId())
            ->setQuantity(1)
            ->setNewness(true)
            ->setAppend(false);
        $this->dispatch($addEvent, TheliaEvents::CART_ADDITEM);

        return $cart;
    }

    /**
     * The only line of the cart, brought down by the rules of its combination.
     */
    private function quantityAdjusted(Cart $cart): CartItemQuantityAdjustedEvent
    {
        $line = CartItemQuery::create()->findOneByCartId($cart->getId());
        self::assertNotNull($line);

        return new CartItemQuantityAdjustedEvent(
            $line,
            new QuantityDecision(2.0, 1.0, QuantityAdjustment::OffStep, new QuantityRule()),
        );
    }

    private function ruleAmount(Cart $cart): float
    {
        $amount = $this->getService(CartDiscountCalculator::class)->resolve($this->reloaded($cart))?->amount;
        self::assertNotNull($amount);
        self::assertGreaterThan(0.0, $amount);

        return $amount;
    }

    private function assertKeptWithTheCart(Cart $cart, float $written, float $applied): void
    {
        $entry = QueryBuilderCartDiscountQuery::create()->findPk($cart->getId());

        self::assertNotNull($entry);
        self::assertEqualsWithDelta($written, (float) $entry->getWritten(), 0.001);
        self::assertEqualsWithDelta($applied, (float) $entry->getApplied(), 0.001);
    }

    private function discountOf(Cart $cart): float
    {
        return (float) $this->reloaded($cart)->getDiscount();
    }

    private function reloaded(Cart $cart): Cart
    {
        $reloaded = CartQuery::create()->findPk($cart->getId());
        self::assertNotNull($reloaded);
        $reloaded->reload();

        return $reloaded;
    }

    private function sessionCart(): Cart
    {
        $cart = $this->session()->getSessionCart($this->dispatcher);
        self::assertInstanceOf(Cart::class, $cart);

        return $cart;
    }

    private function session(): Session
    {
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }

    private function anyModuleId(): int
    {
        $module = ModuleQuery::create()->findOne();
        self::assertNotNull($module);

        return (int) $module->getId();
    }

    /**
     * A turned-on GLOBAL rule without conditions (always eligible), carrying one
     * ApplyCartDiscount action.
     */
    private function cartDiscountRule(bool $freeShipping = false): QueryBuilderRule
    {
        $rule = (new QueryBuilderRule())
            ->setName('Cart discount rule under test')
            ->setContext(Context::GLOBAL_SCOPE->value)
            ->setActivate(1);
        $rule->save();

        $action = (new QueryBuilderAction())
            ->setRuleId($rule->getId())
            ->setName('Cart discount action under test')
            ->setCode(ApplyCartDiscountAction::CODE)
            ->setType(ActionInterface::TYPE_ACTION)
            ->setParameters(json_encode(
                ['cart_discount_rate' => self::CART_DISCOUNT_RATE, 'cart_discount_free_shipping' => $freeShipping],
                \JSON_THROW_ON_ERROR,
            ))
            ->setActivate(1);
        $action->save();

        return $rule;
    }

    private function changeTheRateOf(QueryBuilderRule $rule, float $rate): void
    {
        $action = QueryBuilderActionQuery::create()->findOneByRuleId($rule->getId());
        self::assertNotNull($action);
        $action->setParameters(json_encode(['cart_discount_rate' => $rate], \JSON_THROW_ON_ERROR))->save();
    }

    private function automaticPromotion(float $amount): Coupon
    {
        return $this->factory->coupon([
            'code' => null,
            'triggerMode' => Coupon::TRIGGER_MODE_AUTOMATIC,
            'type' => 'thelia.coupon.type.remove_x_amount',
            'effects' => ['amount' => $amount],
            'conditions' => $this->alwaysMatching(),
            'title' => 'Automatic promotion under test',
            'isCumulative' => true,
        ]);
    }

    /**
     * An automatic promotion without any condition is skipped by the core.
     */
    private function alwaysMatching(): string
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(MatchForEveryone::class);

        return $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions);
    }

    private function catalogProduct(): Product
    {
        return $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->currency,
            ['baseQuantity' => 100, 'basePrice' => self::CATALOG_PRICE],
        );
    }

    private function defaultPseFor(Product $product): ProductSaleElements
    {
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->findOne();
        self::assertNotNull($pse);

        return $pse;
    }
}
