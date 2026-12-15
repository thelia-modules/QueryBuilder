<?php

declare(strict_types=1);

namespace QueryBuilder\EventListener;

use QueryBuilder\Service\CartDiscountCalculator;
use QueryBuilder\Service\CartDiscountLedger;
use QueryBuilder\Service\DeliveryModuleOptionPostageClearer;
use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Api\Bridge\Propel\Event\DeliveryModuleOptionEvent;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartItemQuantityAdjustedEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Log\Tlog;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Event\AddressEvent;
use Thelia\Model\Map\CartTableMap;

/**
 * Applies the ApplyCartDiscount rule discounts on the core Thelia discount
 * channel (cart.discount / order.discount), without applying any coupon: coupons
 * remain a separate channel and both amounts simply add up in the column.
 *
 * Anti-accumulation: the listener adds its amount on top of the current
 * cart.discount, owned by whoever wrote it before us. The core coupon action
 * prices the coupons again and writes them as an absolute value at priority 10
 * (128 on COUPON_CONSUME / COUPON_CLEAR_ALL) on every point listed in
 * getSubscribedEvents(), and the listener runs right after it: at priority 1,
 * and at 150 on ORDER_PAY, between the last pricing of the coupons (200) and
 * the creation of the order (128). On some of these points the core only prices
 * the coupons when they can explain the discount, and cart events may nest, so
 * the current value may still contain the amount added by an earlier pass:
 * CartDiscountLedger keeps, with the cart, what was written last, and never adds
 * it twice, whether the session that wrote it is still there or not. When no rule
 * discounts the cart any more, the amount it added is taken back; a discount put
 * by something else is left alone.
 *
 * Not readonly: the carts adjusted while restored are remembered until the
 * session holds them, and forgotten between two requests of a long-running
 * process (reset()).
 *
 * The listener answers the requests of the shop, as the core coupon action does: a
 * session the request may use, started or not (a visitor back with the cookie of
 * the cart alone gets a session from the first write), never an API call or a
 * command.
 *
 * The current discount is read from the cart as the core wrote it: on the cart
 * of the session, which is not the instance the event carries when Propel pools
 * no instances (a worker, the test suite).
 *
 * Free shipping follows the coupon path of the core: CART_SET_POSTAGE at
 * priority 133, right before the core coupon check (132) and the core postage
 * setter (128), clearing the cart postage and stopping the propagation exactly
 * like Coupon::forceFreePostage. The legacy ORDER_SET_POSTAGE point is kept for
 * a Smarty front still going through the order session.
 *
 * The delivery options listed on the delivery step (MODULE_DELIVERY_GET_OPTIONS,
 * one event per module, the module answers at 128/129) carry the price each
 * module computed: once every module has answered, a rule offering the shipping
 * zeroes them so the card and the summary announce the same free delivery.
 */
final class CartDiscountListener implements EventSubscriberInterface, ResetInterface
{
    /** @var array<int, true> carts whose lines were adjusted while restored, priced once the session holds them */
    private array $adjustedWhileRestored = [];

    /** How deep the current CART_FOLLOW_SALE_UNIT dispatches are nested */
    private int $cartHandOutDepth = 0;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly CartDiscountCalculator $cartDiscountCalculator,
        private readonly CartDiscountLedger $cartDiscountLedger,
        private readonly DeliveryModuleOptionPostageClearer $deliveryModuleOptionPostageClearer,
    ) {
    }

    /** A long-running process starts each request without the carts flagged by the previous one. */
    public function reset(): void
    {
        $this->adjustedWhileRestored = [];
        $this->cartHandOutDepth = 0;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::CART_ADDITEM => ['updateCartDiscount', 1],
            TheliaEvents::CART_UPDATEITEM => ['updateCartDiscount', 1],
            TheliaEvents::CART_DELETEITEM => ['updateCartDiscount', 1],
            TheliaEvents::CART_SALE_UNIT_SWITCHED => ['updateCartDiscount', 1],
            TheliaEvents::CART_LINES_REPRICED => ['updateCartDiscount', 1],
            TheliaEvents::CART_LINES_REMOVED => ['updateCartDiscount', 1],
            TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED => ['updateDiscountOfAnAdjustedCart', 1],
            TheliaEvents::CART_FOLLOW_SALE_UNIT => [
                ['enterCartHandOut', 255],
                ['updateDiscountOfACartAdjustedWhileRestored', 1],
            ],
            TheliaEvents::CUSTOMER_LOGIN => ['updateCartDiscount', 1],
            TheliaEvents::COUPON_CONSUME => ['updateCartDiscount', 1],
            TheliaEvents::COUPON_CLEAR_ALL => ['updateCartDiscount', 1],
            AddressEvent::POST_UPDATE => ['updateCartDiscount', 1],
            TheliaEvents::CART_SET_DELIVERY_MODULE => ['updateCartDiscount', 1],
            TheliaEvents::CART_SET_DELIVERY_ADDRESS => ['updateCartDiscount', 1],
            TheliaEvents::CART_SET_DELIVERY_ADDRESS_MANUAL => ['updateCartDiscount', 1],
            TheliaEvents::CART_SET_INVOICE_ADDRESS => ['updateCartDiscount', 1],
            TheliaEvents::CART_SET_INVOICE_ADDRESS_MANUAL => ['updateCartDiscount', 1],
            TheliaEvents::VAT_NUMBER_VERIFIED => ['updateCartDiscount', 1],
            TheliaEvents::ORDER_PAY => ['updateCartDiscount', 150],
            TheliaEvents::CART_SET_POSTAGE => ['removeCartPostageWhenFreeShipping', 133],
            TheliaEvents::ORDER_SET_POSTAGE => ['removeOrderPostageWhenFreeShipping', 133],
            TheliaEvents::MODULE_DELIVERY_GET_OPTIONS => ['removeDeliveryOptionsPostageWhenFreeShipping', -128],
        ];
    }

    public function updateCartDiscount(Event $event): void
    {
        try {
            $session = $this->getUsableSession();

            if ($session === null) {
                return;
            }

            //On the cart events the cart is carried by the event; elsewhere (sign-in,
            //address, checkout selections, payment) the core has just resolved the cart
            //of the session at a higher priority, so reading it again cannot restore it twice
            $cart = $event instanceof CartEvent
                ? $event->getCart()
                : $session->getSessionCart($this->eventDispatcher);

            if (!$cart instanceof Cart) {
                return;
            }

            $this->applyRuleDiscount($session, $cart);
        } catch (\Throwable $throwable) {
            //Never block the cart for a discount
            Tlog::getInstance()->error('QueryBuilder: cart discount not applied: {message}', ['message' => $throwable->getMessage()]);
        }
    }

    /**
     * A line the rules of its combination brought down or removed: the core prices the
     * discount of the cart of the session at once, and the one of a cart being restored
     * once the session holds it (updateDiscountOfACartAdjustedWhileRestored()).
     */
    public function updateDiscountOfAnAdjustedCart(CartItemQuantityAdjustedEvent $event): void
    {
        try {
            $session = $this->getUsableSession();

            if ($session === null) {
                return;
            }

            $cartId = (int) $event->getCartItem()->getCartId();

            if ((int) $session->get(Session::SESSION_CART_ID_NAME) !== $cartId) {
                $this->adjustedWhileRestored[$cartId] = true;

                return;
            }

            $cart = $session->getSessionCart($this->eventDispatcher);

            if ($cart instanceof Cart) {
                $this->applyRuleDiscount($session, $cart);
            }
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error('QueryBuilder: cart discount not applied on an adjusted cart: {message}', ['message' => $throwable->getMessage()]);
        }
    }

    public function enterCartHandOut(): void
    {
        ++$this->cartHandOutDepth;
    }

    /**
     * Session::getSessionCart() hands every cart out through CART_FOLLOW_SALE_UNIT: only
     * a cart adjusted while it was restored is priced here, never the others, which would
     * cost a rule evaluation on every read of the cart.
     *
     * The core prices that cart on the same event, and reads the cart of the session while
     * it does, which hands it out again: the nested dispatches run before the core writes
     * the column. The cart is priced on the outermost one only, once the core has written.
     * A dispatch interrupted between 255 and 1 (an exception, a listener stopping it) leaves
     * the depth above zero for the rest of the request: restored carts are then not priced
     * by the module until reset() (between two requests).
     */
    public function updateDiscountOfACartAdjustedWhileRestored(CartEvent $event): void
    {
        $this->cartHandOutDepth = max(0, $this->cartHandOutDepth - 1);
        $cartId = (int) $event->getCart()->getId();

        if ($this->cartHandOutDepth > 0 || !isset($this->adjustedWhileRestored[$cartId])) {
            return;
        }

        unset($this->adjustedWhileRestored[$cartId]);

        try {
            $session = $this->getUsableSession();

            if ($session !== null) {
                $this->applyRuleDiscount($session, $event->getCart());
            }
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error('QueryBuilder: cart discount not applied on a restored cart: {message}', ['message' => $throwable->getMessage()]);
        }
    }

    /**
     * Without a rule discount, only what the module knows it wrote is taken back: a discount
     * put on the cart by something else stays, as the core leaves it.
     *
     * The column and what the ledger keeps of it are written together.
     */
    private function applyRuleDiscount(Session $session, Cart $cart): void
    {
        $cartId = (int) $cart->getId();
        $ruleDiscountAmount = $this->cartDiscountCalculator->resolve($cart)?->amount;
        $totalDiscount = null;

        $this->inOneTransaction(function () use ($cart, $cartId, $ruleDiscountAmount, &$totalDiscount): void {
            $persistedCart = $this->persistedInstanceOf($cart);
            $columnDiscount = (float) $persistedCart->getDiscount();
            $totalDiscount = $ruleDiscountAmount === null || $ruleDiscountAmount <= 0
                ? $this->cartDiscountLedger->totalWithoutRule($cartId, $columnDiscount)
                : $this->cartDiscountLedger->nextTotal($cartId, $columnDiscount, $ruleDiscountAmount);

            //Propel decimal columns are typed string under Thelia 3
            if ($totalDiscount !== null && abs($columnDiscount - $totalDiscount) >= CartDiscountLedger::TOLERANCE) {
                $persistedCart->setDiscount((string) $totalDiscount)->save();
            }
        });

        if ($totalDiscount === null) {
            return;
        }

        $cart->setDiscount((string) $totalDiscount);
        $session->getOrder()?->setDiscount((string) $totalDiscount);
    }

    /**
     * Inside a transaction of the caller the writes already commit or roll back with it, and
     * rolling back a nested one would refuse the commit of the caller: a discount that fails
     * must not take the cart or the order with it.
     */
    private function inOneTransaction(callable $write): void
    {
        $connection = Propel::getWriteConnection(CartTableMap::DATABASE_NAME);

        if ($connection->inTransaction()) {
            $write();

            return;
        }

        $connection->beginTransaction();

        try {
            $write();
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }
    }

    /**
     * The cart as the core last wrote it. The core writes the discount on the cart of the
     * session: the instance the event carries when Propel pools its instances (a web
     * request), another one when it pools none (a worker, the test suite).
     */
    private function persistedInstanceOf(Cart $cart): Cart
    {
        return CartQuery::create()->findPk($cart->getId()) ?? $cart;
    }

    /** Thelia 3 checkout: the postage is computed on the cart (Flexy, API). */
    public function removeCartPostageWhenFreeShipping(CartCheckoutEvent $event): void
    {
        try {
            $cart = $event->getCart();

            if (!$this->cartDiscountCalculator->resolve($cart)?->freeShipping) {
                return;
            }

            //Same write as Coupon::forceFreePostage: a cleared postage is a free delivery
            $cart
                ->setPostage(null)
                ->setPostageTax(null)
                ->setPostageTaxRuleTitle(null)
                ->save();
            $event->stopPropagation();
        } catch (\Throwable $throwable) {
            //Never block the order for a free shipping
            Tlog::getInstance()->error('QueryBuilder: free shipping rule not applied on the cart: {message}', ['message' => $throwable->getMessage()]);
        }
    }

    /** Delivery step: the options a module lists are priced by the module, whatever the cart postage. */
    public function removeDeliveryOptionsPostageWhenFreeShipping(DeliveryModuleOptionEvent $event): void
    {
        try {
            $cart = $event->getCart();

            if (!$cart instanceof Cart || !$this->cartDiscountCalculator->resolve($cart)?->freeShipping) {
                return;
            }

            $this->deliveryModuleOptionPostageClearer->clear($event->getDeliveryModuleOptions());
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error('QueryBuilder: free shipping rule not applied on the delivery options: {message}', ['message' => $throwable->getMessage()]);
        }
    }

    /** Legacy checkout: the postage is set on the order carried by the session. */
    public function removeOrderPostageWhenFreeShipping(OrderEvent $event): void
    {
        try {
            $session = $this->getStartedSession();
            $cart = $session?->getSessionCart($this->eventDispatcher);

            if (!$cart instanceof Cart || !$this->cartDiscountCalculator->resolve($cart)?->freeShipping) {
                return;
            }

            $order = $event->getOrder();
            $order->setPostage('0');
            $event->setOrder($order);
            $event->stopPropagation();
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error('QueryBuilder: free shipping rule not applied on the order: {message}', ['message' => $throwable->getMessage()]);
        }
    }

    private function getStartedSession(): ?Session
    {
        $session = $this->getSession();

        return $session?->isStarted() ? $session : null;
    }

    /**
     * The session of a request of the shop. A core that starts it at its first write only
     * answers isUsable() for it, and asks that where it asked isStarted().
     */
    private function getUsableSession(): ?Session
    {
        $session = $this->getSession();

        if ($session === null) {
            return null;
        }

        return (method_exists($session, 'isUsable') ? $session->isUsable() : $session->isStarted()) ? $session : null;
    }

    private function getSession(): ?Session
    {
        $request = $this->requestStack->getCurrentRequest();
        $session = $request?->hasSession() ? $request->getSession() : null;

        return $session instanceof Session ? $session : null;
    }
}
