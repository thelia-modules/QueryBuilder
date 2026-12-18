<?php

declare(strict_types=1);

namespace QueryBuilder\Service;

use QueryBuilder\Discount\AppliedCartDiscount;
use Thelia\Model\Cart;

/**
 * Resolves the ApplyCartDiscount rules for a cart and values them: the single
 * source of the rule discount amount for the cart listener, the API addon and
 * the theme hook, so the three always agree.
 *
 * A rule grants nothing that was agreed before the order (AgreedCartTermsInterface):
 * neither a discount nor the shipping on the cart of a quote, and no discount on a cart
 * rebuilt from an accepted approval request, whose shipping a rule can still offer, as
 * a coupon of the core can.
 */
final readonly class CartDiscountCalculator
{
    public function __construct(
        private CartDiscountResolutionService $cartDiscountResolutionService,
        private RuntimeContextFactory $runtimeContextFactory,
        private DeliveryCountryResolver $deliveryCountryResolver,
        private AgreedCartTermsInterface $agreedCartTerms,
    ) {
    }

    public function resolve(Cart $cart): ?AppliedCartDiscount
    {
        if ($this->agreedCartTerms->coverThePostageOf($cart)) {
            return null;
        }

        $cartDiscount = $this->cartDiscountResolutionService->getCartDiscount(
            $this->runtimeContextFactory->forCart($cart)
        );

        if ($cartDiscount === null) {
            return null;
        }

        $rate = $this->agreedCartTerms->coverTheDiscountOf($cart) ? null : $cartDiscount->rate;

        if ($rate === null && !$cartDiscount->freeShipping) {
            return null;
        }

        $amount = null;

        if ($rate !== null) {
            $productsTotal = $cart->getTaxedAmount($this->deliveryCountryResolver->resolve($cart), false);
            $amount = round($productsTotal * $rate / 100, 2);
        }

        return new AppliedCartDiscount(
            rate: $rate,
            label: $cartDiscount->label,
            freeShipping: $cartDiscount->freeShipping,
            amount: $amount,
            currencyCode: $cart->getCurrency()?->getCode(),
        );
    }
}
