<?php

declare(strict_types=1);

namespace QueryBuilder\Service;

use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Model\Cart;

/**
 * Asks the core, the way its coupon action does (Thelia\Action\Coupon::updateOrderDiscount()
 * and forceFreePostage()).
 *
 * The discount of the cart of a quote is the one that was agreed, and the discount of a cart
 * rebuilt from an accepted approval request is the one the approver saw, for as long as the
 * cart holds what was approved. The postage of the cart of a quote was agreed with it.
 *
 * Quotes and approval requests come with Thelia 3.5. On Thelia 3.4 neither class exists, the
 * container hands over nothing and no cart has agreed terms.
 */
final readonly class AgreedCartTerms implements AgreedCartTermsInterface
{
    public function __construct(
        private ?QuoteCartGuard $quoteCartGuard = null,
        private ?OrderApprovalPlacement $orderApprovalPlacement = null,
    ) {
    }

    public function coverTheDiscountOf(Cart $cart): bool
    {
        return $this->coverThePostageOf($cart)
            || $this->orderApprovalPlacement?->isStillApproved($cart) === true;
    }

    public function coverThePostageOf(Cart $cart): bool
    {
        return $this->quoteCartGuard?->isQuoteCart($cart) === true;
    }
}
