<?php

declare(strict_types=1);

namespace QueryBuilder\Service;

use QueryBuilder\Model\QueryBuilderCartDiscount;
use QueryBuilder\Model\QueryBuilderCartDiscountQuery;

/**
 * Anti-accumulation bookkeeping of the cart rule discount, per cart.
 *
 * The listener adds its amount on top of the current cart.discount. The core resets
 * the column to an absolute value (the coupons) on most cart events before it runs,
 * but not on all of them: on some it only prices the coupons again when they can
 * explain the discount, and the cart events may nest. So the current value may still
 * contain the amount added by an earlier pass, of this request or of a previous one:
 * when the column still holds exactly the total written last, that amount is
 * subtracted before the new one is added; any other value means an absolute write
 * already dropped it.
 *
 * What was written is kept in a row of the cart (query_builder_cart_discount), which
 * lives as long as the cart and goes with it: a visitor whose session expired and whose
 * cart came back from its cookie is known like any other. A cart without a row holds
 * nothing of the rule. A cart not saved yet has no row.
 *
 * The column is taken as untouched when it holds the total written last, to the cent:
 * coupons rewritten by the core to exactly that total (a 15 coupon replacing a 10 coupon
 * plus a 5 rule amount) are read as untouched, and the rule amount is taken off them.
 * The other way round, an amount something else added on top of that total is read as a
 * rewritten column, and the rule amount is added once more.
 */
final readonly class CartDiscountLedger
{
    /** Two discounts closer than this are the same amount. */
    public const TOLERANCE = 0.001;

    /** The total to write in cart.discount, given the current column value and the rule amount. */
    public function nextTotal(int $cartId, float $currentDiscount, float $ruleAmount): float
    {
        $entry = $this->entryOf($cartId);
        $baseDiscount = $this->withoutTheLastRuleAmount($entry, $currentDiscount) ?? $currentDiscount;
        $totalDiscount = round($baseDiscount + $ruleAmount, 2);

        if ($cartId > 0) {
            ($entry ?? (new QueryBuilderCartDiscount())->setCartId($cartId))
                ->setWritten((string) $totalDiscount)
                ->setApplied((string) $ruleAmount)
                ->save();
        }

        return $totalDiscount;
    }

    /**
     * The total to write in cart.discount once no rule discounts the cart any more, or
     * null when the column holds nothing of the rule (nothing to write).
     */
    public function totalWithoutRule(int $cartId, float $currentDiscount): ?float
    {
        $entry = $this->entryOf($cartId);

        if ($entry === null) {
            return null;
        }

        $totalDiscount = $this->withoutTheLastRuleAmount($entry, $currentDiscount);
        $entry->delete();

        return $totalDiscount;
    }

    private function withoutTheLastRuleAmount(?QueryBuilderCartDiscount $entry, float $currentDiscount): ?float
    {
        if ($entry === null || abs($currentDiscount - (float) $entry->getWritten()) >= self::TOLERANCE) {
            return null;
        }

        return round(max(0.0, $currentDiscount - (float) $entry->getApplied()), 2);
    }

    private function entryOf(int $cartId): ?QueryBuilderCartDiscount
    {
        return $cartId > 0 ? QueryBuilderCartDiscountQuery::create()->findPk($cartId) : null;
    }
}
