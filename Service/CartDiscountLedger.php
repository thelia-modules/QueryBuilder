<?php

declare(strict_types=1);

namespace QueryBuilder\Service;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\Service\ResetInterface;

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
 * What was written is kept in the session of the visitor, for the cart written last
 * only, so that the next request knows it too. Without a started session (a command,
 * a stateless call), it is kept for the request only. A session that expired takes it
 * along while the cart and its discount remain: knows() then says nothing is known.
 *
 * The column is taken as untouched when it holds the total written last, to the cent:
 * coupons rewritten by the core to exactly that total (a 15 coupon replacing a 10 coupon
 * plus a 5 rule amount) are read as untouched, and the rule amount is taken off them.
 */
final class CartDiscountLedger implements ResetInterface
{
    public const SESSION_KEY = 'query_builder.cart_discount_ledger';

    /** Two discounts closer than this are the same amount. */
    public const TOLERANCE = 0.001;

    /** @var array<int, array{written: float, applied: float}> what was written by cart id, when no session holds it */
    private array $entriesWithoutSession = [];

    public function __construct(
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    /** The total to write in cart.discount, given the current column value and the rule amount. */
    public function nextTotal(int $cartId, float $currentDiscount, float $ruleAmount): float
    {
        $entries = $this->entries();
        $baseDiscount = $this->withoutTheLastRuleAmount($entries[$cartId] ?? null, $currentDiscount) ?? $currentDiscount;
        $totalDiscount = round($baseDiscount + $ruleAmount, 2);

        //A session holds one cart at a time: the entries of the carts it held before go
        $this->store([$cartId => ['written' => $totalDiscount, 'applied' => $ruleAmount]]);

        return $totalDiscount;
    }

    /** Whether what was last written on this cart is known, by this request or by the session. */
    public function knows(int $cartId): bool
    {
        return isset($this->entries()[$cartId]);
    }

    /**
     * The total to write in cart.discount once no rule discounts the cart any more, or
     * null when the column holds nothing of the rule (nothing to write).
     */
    public function totalWithoutRule(int $cartId, float $currentDiscount): ?float
    {
        $entries = $this->entries();
        $entry = $entries[$cartId] ?? null;

        if ($entry === null) {
            return null;
        }

        unset($entries[$cartId]);
        $this->store($entries);

        return $this->withoutTheLastRuleAmount($entry, $currentDiscount);
    }

    /**
     * Forgets what this request wrote without a session. What the session holds belongs
     * to the visitor and outlives the request.
     */
    public function reset(): void
    {
        $this->entriesWithoutSession = [];
    }

    /**
     * @param array{written: float, applied: float}|null $entry
     */
    private function withoutTheLastRuleAmount(?array $entry, float $currentDiscount): ?float
    {
        if ($entry === null || abs($currentDiscount - $entry['written']) >= self::TOLERANCE) {
            return null;
        }

        return round(max(0.0, $currentDiscount - $entry['applied']), 2);
    }

    /**
     * @return array<int, array{written: float, applied: float}>
     */
    private function entries(): array
    {
        $session = $this->startedSession();

        if ($session === null) {
            return $this->entriesWithoutSession;
        }

        $entries = $session->get(self::SESSION_KEY, []);

        if (!\is_array($entries)) {
            return [];
        }

        //An entry of another shape (a format change, a tampered session) is no knowledge. A
        //session store that does not keep the number types hands a whole amount back as an integer.
        $known = [];

        foreach ($entries as $cartId => $entry) {
            $written = \is_array($entry) ? ($entry['written'] ?? null) : null;
            $applied = \is_array($entry) ? ($entry['applied'] ?? null) : null;

            if ((\is_int($written) || \is_float($written)) && (\is_int($applied) || \is_float($applied))) {
                $known[(int) $cartId] = ['written' => (float) $written, 'applied' => (float) $applied];
            }
        }

        return $known;
    }

    /**
     * @param array<int, array{written: float, applied: float}> $entries
     */
    private function store(array $entries): void
    {
        $session = $this->startedSession();

        if ($session === null) {
            $this->entriesWithoutSession = $entries;

            return;
        }

        $session->set(self::SESSION_KEY, $entries);
    }

    private function startedSession(): ?SessionInterface
    {
        $request = $this->requestStack?->getCurrentRequest();
        $session = $request?->hasSession() ? $request->getSession() : null;

        return $session?->isStarted() ? $session : null;
    }
}
