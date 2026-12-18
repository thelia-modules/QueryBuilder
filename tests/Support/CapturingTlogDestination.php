<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Support;

use Thelia\Log\AbstractTlogDestination;

/**
 * A Tlog destination that keeps the lines it is given, for a test to read them.
 */
final class CapturingTlogDestination extends AbstractTlogDestination
{
    /** @var list<string> */
    public static array $lines = [];

    public function add($string): void
    {
        self::$lines[] = (string) $string;
    }

    public function write(&$res): void
    {
    }

    public function getTitle(): string
    {
        return 'Captured lines';
    }

    public function getDescription(): string
    {
        return 'Keeps the log lines in memory for the tests.';
    }
}
