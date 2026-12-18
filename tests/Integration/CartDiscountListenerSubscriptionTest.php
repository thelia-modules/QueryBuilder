<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use QueryBuilder\EventListener\CartDiscountListener;
use Thelia\Action\Coupon as CouponAction;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Event\AddressEvent;
use Thelia\Model\Event\CartEvent as CartModelEvent;
use Thelia\Test\IntegrationTestCase;

/**
 * The points the listener answers and their priorities against the core: right after the
 * coupon action prices the coupons again (10, 128 on the coupon events), before the order
 * is created on ORDER_PAY (128) and after the last pricing of the coupons (200). Each
 * point is told from its first listener to its last, so the cart saved inside one is left
 * to its pass, and the cart saved outside any is followed on the save itself.
 *
 * In the integration suite: the subscriptions name a Propel event class generated with the
 * models, which only a booted kernel loads.
 */
final class CartDiscountListenerSubscriptionTest extends IntegrationTestCase
{
    #[Test]
    public function theRuleDiscountFollowsEveryPointWhereTheCorePricesTheCoupons(): void
    {
        $events = CartDiscountListener::getSubscribedEvents();

        foreach ([
            TheliaEvents::CART_ADDITEM,
            TheliaEvents::CART_UPDATEITEM,
            TheliaEvents::CART_DELETEITEM,
            TheliaEvents::CART_SALE_UNIT_SWITCHED,
            TheliaEvents::CART_LINES_REPRICED,
            TheliaEvents::CART_LINES_REMOVED,
            TheliaEvents::CUSTOMER_LOGIN,
            TheliaEvents::COUPON_CONSUME,
            TheliaEvents::COUPON_CLEAR_ALL,
            AddressEvent::POST_UPDATE,
            TheliaEvents::CART_SET_DELIVERY_MODULE,
            TheliaEvents::CART_SET_DELIVERY_ADDRESS,
            TheliaEvents::CART_SET_DELIVERY_ADDRESS_MANUAL,
            TheliaEvents::CART_SET_INVOICE_ADDRESS,
            TheliaEvents::CART_SET_INVOICE_ADDRESS_MANUAL,
            TheliaEvents::VAT_NUMBER_VERIFIED,
        ] as $eventName) {
            self::assertSame($this->pointWith(['updateCartDiscount', 1]), $events[$eventName] ?? null, $eventName);
        }

        self::assertSame($this->pointWith(['updateCartDiscount', 150]), $events[TheliaEvents::ORDER_PAY]);
        self::assertSame($this->pointWith(['updateDiscountOfAnAdjustedCart', 1]), $events[TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED]);
        self::assertSame(
            [['enterCartHandOut', 255], ['updateDiscountOfACartAdjustedWhileRestored', 1]],
            $events[TheliaEvents::CART_FOLLOW_SALE_UNIT],
        );
        self::assertSame(['followADiscountWrittenBySomethingElse', 0], $events[CartModelEvent::PRE_UPDATE]);
    }

    /**
     * @param array{string, int} $pass
     *
     * @return list<array{string, int}>
     */
    private function pointWith(array $pass): array
    {
        return [['enterDiscountPoint', 255], $pass, ['leaveDiscountPoint', -255]];
    }

    /**
     * Read off the core itself: a point the coupon action starts pricing the discount on
     * in a later version fails here until the module follows it.
     */
    #[Test]
    public function everyPointWhereTheCoreWritesTheDiscountIsFollowedAfterIt(): void
    {
        $writers = [
            'updateOrderDiscount',
            //Thelia 3.5: the switch of sale unit reads the coupon codes again, then prices them
            'resolveCouponsOnTheNewSaleUnit',
            'updateDiscountOfAnAdjustedCart',
            'priceACartAdjustedWhileRestored',
            'reconcileWithVatExemption',
            'reconcileBeforeOrder',
            'consume',
            'clearAllCoupons',
        ];
        $followed = 0;

        foreach (CouponAction::getSubscribedEvents() as $eventName => $subscription) {
            [$method, $corePriority] = $subscription;

            if (!\in_array($method, $writers, true)) {
                continue;
            }

            $priorities = $this->prioritiesOn($eventName);
            self::assertNotSame([], $priorities, $eventName.' is not followed');
            self::assertLessThan($corePriority, min($priorities), $eventName.' is not followed after the core');
            ++$followed;
        }

        self::assertGreaterThanOrEqual(19, $followed, 'the points of the core 3.4 were read');
    }

    /**
     * The priorities of the passes that price the cart on a point, not of the two listeners
     * that tell where the point starts and ends.
     *
     * @return list<int>
     */
    private function prioritiesOn(string $eventName): array
    {
        $subscription = CartDiscountListener::getSubscribedEvents()[$eventName] ?? null;

        if ($subscription === null) {
            return [];
        }

        $handlers = \is_array($subscription[0]) ? $subscription : [$subscription];
        $passes = array_filter($handlers, static fn (array $handler): bool => str_starts_with($handler[0], 'update'));

        return array_values(array_map(static fn (array $handler): int => (int) $handler[1], $passes));
    }

    #[Test]
    public function theFreeShippingPointsKeepTheirPriorities(): void
    {
        $events = CartDiscountListener::getSubscribedEvents();

        self::assertSame(['removeCartPostageWhenFreeShipping', 133], $events[TheliaEvents::CART_SET_POSTAGE]);
        self::assertSame(['removeOrderPostageWhenFreeShipping', 133], $events[TheliaEvents::ORDER_SET_POSTAGE]);
        self::assertSame(['removeDeliveryOptionsPostageWhenFreeShipping', -128], $events[TheliaEvents::MODULE_DELIVERY_GET_OPTIONS]);
    }
}
