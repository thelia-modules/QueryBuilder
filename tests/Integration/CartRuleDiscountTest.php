<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use QueryBuilder\Action\ActionInterface;
use QueryBuilder\Action\ApplyCartDiscountAction;
use QueryBuilder\Enum\Context;
use QueryBuilder\EventListener\CartDiscountListener;
use QueryBuilder\Model\QueryBuilderAction;
use QueryBuilder\Model\QueryBuilderRule;
use QueryBuilder\QueryBuilder;
use QueryBuilder\Service\CartDiscountCalculator;
use QueryBuilder\Service\CartDiscountLedger;
use QueryBuilder\Service\CartDiscountResolutionService;
use QueryBuilder\Tests\Support\CapturingTlogDestination;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\Cart\CartCreateEvent;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartItemQuantityAdjustedEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Catalog\Quantity\QuantityAdjustment;
use Thelia\Domain\Catalog\Quantity\QuantityDecision;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Model\CartItemQuery;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Log\Tlog;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Coupon;
use Thelia\Model\CouponQuery;
use Thelia\Model\Currency;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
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

        // Each test starts on an empty session: no coupon, no cart discount bookkeeping.
        $this->session()->setConsumedCoupons([]);
        $this->session()->remove(CartDiscountLedger::SESSION_KEY);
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
     * The session that remembered the rule amount expired, the cart came back with its
     * discount (persistent cart cookie): the column cannot be trusted where the core may
     * leave it as it is.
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
        $this->getService(CartDiscountListener::class)->updateCartDiscount(new Event(), TheliaEvents::VAT_NUMBER_VERIFIED);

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
     * coupons in the column. Case (a).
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
     * Session lost, a rule applies, another module put less than the rule amount: it is
     * kept and the rule is added. Case (c), smaller than the rule.
     *
     * Known limit, kept on purpose: an old rule amount smaller than the current one (the
     * rate or the cart changed while the session was lost) reads the same, and stays under
     * the new amount.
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
     * Session lost, the column holds an old rule amount and a foreign discount: the old
     * amount is replaced, the foreign one kept. Case (d).
     */
    #[Test]
    public function onceTheSessionIsLostTheOldRuleAmountIsReplacedAndTheForeignDiscountKept(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();
        $ruleAmount = $this->ruleAmount($cart);

        $this->reloaded($cart)->setDiscount((string) ($ruleAmount + 8.0))->save();
        $this->sessionLost();

        self::assertEqualsWithDelta(8.0 + $ruleAmount, $this->discountWhenTheOrderIsCreated(), 0.001);
    }

    /**
     * Known limit, kept on purpose: once the session is lost, a foreign discount at least as
     * large as the rule amount cannot be told from an old rule amount, and the rule amount is
     * taken out of it. The foreign discount is kept, the rule is missing. An old rule amount
     * larger than the current one reads the same, and keeps its excess.
     */
    #[Test]
    public function onceTheSessionIsLostAForeignDiscountAtLeastTheRuleAmountIsReadAsAnOldRuleAmount(): void
    {
        $this->cartDiscountRule();
        $cart = $this->cartWithAProduct();

        $this->reloaded($cart)->setDiscount('30')->save();
        $this->sessionLost();

        self::assertEqualsWithDelta(30.0, $this->discountWhenTheOrderIsCreated(), 0.001);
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
            $this->getService(CartDiscountListener::class)->updateCartDiscount(new CartEvent($failingCart), TheliaEvents::CART_ADDITEM);
            $lines = CapturingTlogDestination::$lines;
        } finally {
            // The next reader gets a logger configured from the shop again.
            (new \ReflectionProperty(Tlog::class, 'instance'))->setValue(null, null);
        }

        self::assertCount(1, $lines);
        self::assertStringContainsString('QueryBuilder: cart discount not applied: the cart cannot be read', $lines[0]);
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
     * What a new request of the same visitor starts from: the session is kept, every
     * memory of the previous request is forgotten.
     */
    private function newRequest(): void
    {
        $this->getService(CartDiscountLedger::class)->reset();
        $this->getService(CartDiscountResolutionService::class)->reset();
        $this->getService(CouponManager::class)->invalidateCurrentCoupons();
    }

    /**
     * A new request in a new session that holds the same cart: nothing is left of what the
     * module wrote, but the discount column.
     */
    private function sessionLost(): void
    {
        $this->session()->remove(CartDiscountLedger::SESSION_KEY);
        $this->newRequest();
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
    private function cartDiscountRule(): QueryBuilderRule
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
            ->setParameters(json_encode(['cart_discount_rate' => self::CART_DISCOUNT_RATE], \JSON_THROW_ON_ERROR))
            ->setActivate(1);
        $action->save();

        return $rule;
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
