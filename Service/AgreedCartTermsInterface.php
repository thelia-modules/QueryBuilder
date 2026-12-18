<?php

declare(strict_types=1);

namespace QueryBuilder\Service;

use Thelia\Model\Cart;

/**
 * The carts whose discount or postage was agreed before the order and is no longer priced:
 * the core leaves them alone, and so do the rules.
 */
interface AgreedCartTermsInterface
{
    public function coverTheDiscountOf(Cart $cart): bool;

    public function coverThePostageOf(Cart $cart): bool;
}
