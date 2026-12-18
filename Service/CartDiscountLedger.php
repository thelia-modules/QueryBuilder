<?php

declare(strict_types=1);

namespace QueryBuilder\Service;

use Propel\Runtime\Connection\StatementInterface;
use Propel\Runtime\Propel;
use QueryBuilder\Model\Map\QueryBuilderCartDiscountTableMap;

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
 * The row stands for a column nobody else wrote since: the listener forgets it as soon as
 * it hears another write of the column (forget()). For a write it does not hear, the
 * column is taken as untouched when it holds the total written last, to the cent. The
 * ledger cannot tell that column from coupons rewritten to exactly that total: the
 * listener asks the coupons of the core, and forgets the row when they are worth the
 * column. An amount something else added on top of that total, or took off it, is read
 * as a rewritten column, and the rule amount is added once more.
 *
 * A cart priced by a version that kept what it wrote in the session has no row while its
 * column holds a rule amount: the listener hands that column over (adopt()) when it holds
 * exactly the amount of the rule and the coupons of the core do not account for it.
 *
 * Every read and write is one statement, never a model: the ledger is written inside the
 * save of the cart and inside the transactions of the core, where a model that fails rolls
 * back a nested transaction and so refuses the commit of its caller. One statement that
 * fails only fails. The row is inserted or updated in the same statement, so two requests
 * of one cart cannot collide on its creation.
 */
final readonly class CartDiscountLedger
{
    /** Two discounts closer than this are the same amount. */
    public const TOLERANCE = 0.001;

    /** The total to write in cart.discount, given the current column value and the rule amount. */
    public function nextTotal(int $cartId, float $currentDiscount, float $ruleAmount): float
    {
        $baseDiscount = $this->withoutTheLastRuleAmount($this->entryOf($cartId), $currentDiscount) ?? $currentDiscount;
        $totalDiscount = round($baseDiscount + $ruleAmount, 2);

        if ($cartId > 0) {
            $this->keep($cartId, $totalDiscount, $ruleAmount);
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

        $this->forget($cartId);

        return $this->withoutTheLastRuleAmount($entry, $currentDiscount);
    }

    /** The total the module wrote last in cart.discount, or null when nothing of the rule is known to be there. */
    public function writtenTotalOf(int $cartId): ?float
    {
        return $this->entryOf($cartId)['written'] ?? null;
    }

    /**
     * The column holds a rule amount the ledger has no row for (a cart priced before the
     * ledger existed): it is kept as written by the module.
     */
    public function adopt(int $cartId, float $written, float $applied): void
    {
        if ($cartId > 0) {
            $this->keep($cartId, $written, $applied);
        }
    }

    /** Something else wrote the column: what the module wrote there is not known to be in it any more. */
    public function forget(int $cartId): void
    {
        if ($cartId <= 0) {
            return;
        }

        $this->execute(
            sprintf('DELETE FROM `%s` WHERE `cart_id` = :cart_id', QueryBuilderCartDiscountTableMap::TABLE_NAME),
            [':cart_id' => $cartId],
        );
    }

    private function keep(int $cartId, float $written, float $applied): void
    {
        $now = date('Y-m-d H:i:s');
        $written = self::decimal($written);
        $applied = self::decimal($applied);

        $this->execute(
            sprintf(
                'INSERT INTO `%s` (`cart_id`, `written`, `applied`, `created_at`, `updated_at`)'
                . ' VALUES (:cart_id, :written, :applied, :created_at, :updated_at)'
                . ' ON DUPLICATE KEY UPDATE `written` = :written_again, `applied` = :applied_again, `updated_at` = :updated_again',
                QueryBuilderCartDiscountTableMap::TABLE_NAME,
            ),
            [
                ':cart_id' => $cartId,
                ':written' => $written,
                ':applied' => $applied,
                ':created_at' => $now,
                ':updated_at' => $now,
                ':written_again' => $written,
                ':applied_again' => $applied,
                ':updated_again' => $now,
            ],
        );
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
     * @return array{written: float, applied: float}|null
     */
    private function entryOf(int $cartId): ?array
    {
        if ($cartId <= 0) {
            return null;
        }

        $statement = $this->execute(
            sprintf('SELECT `written`, `applied` FROM `%s` WHERE `cart_id` = :cart_id', QueryBuilderCartDiscountTableMap::TABLE_NAME),
            [':cart_id' => $cartId],
        );
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return \is_array($row) ? ['written' => (float) $row['written'], 'applied' => (float) $row['applied']] : null;
    }

    /**
     * On the connection the cart is written with: the row is read and written in the
     * transaction that writes the column.
     *
     * @param array<string, int|string> $parameters
     */
    private function execute(string $sql, array $parameters): StatementInterface
    {
        $statement = Propel::getWriteConnection(QueryBuilderCartDiscountTableMap::DATABASE_NAME)->prepare($sql);

        if (!$statement instanceof StatementInterface) {
            throw new \RuntimeException('The cart discount ledger statement could not be prepared.');
        }

        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }

        $statement->execute();

        return $statement;
    }

    /** As the columns store it: a float printed by PHP may come in exponent notation. */
    private static function decimal(float $amount): string
    {
        return number_format($amount, 6, '.', '');
    }
}
