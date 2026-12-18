<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use QueryBuilder\QueryBuilder;

final class QueryBuilderTest extends TestCase
{
    #[Test]
    public function aThelia2CoreIsRefusedAtPreActivationWithAnExplicitMessage(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Thelia 3.4.0 or later');
        $this->expectExceptionMessage('2.5.4');

        QueryBuilder::assertSupportedCoreVersion('2.5.4');
    }

    /**
     * The bound of Config/module.xml: Thelia 3.2 and 3.3 stay on the 2.2 line of the module.
     */
    #[Test]
    public function aThelia3CoreOlderThanTheOneOfModuleXmlIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Thelia 3.4.0 or later');
        $this->expectExceptionMessage('3.3.2');

        QueryBuilder::assertSupportedCoreVersion('3.3.2');
    }

    #[Test]
    public function theCoreOfModuleXmlAndTheLaterOnesAreAccepted(): void
    {
        QueryBuilder::assertSupportedCoreVersion('3.4.0');
        QueryBuilder::assertSupportedCoreVersion('3.5.0-beta1');

        $this->addToAssertionCount(2);
    }

    #[Test]
    public function theMinimumCoreIsTheOneOfModuleXml(): void
    {
        $moduleXml = simplexml_load_file(\dirname(__DIR__, 2) . '/Config/module.xml');

        self::assertNotFalse($moduleXml);
        self::assertSame((string) $moduleXml->thelia, QueryBuilder::MINIMUM_CORE_VERSION);
    }

    #[Test]
    public function anUnknownCoreVersionIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryBuilder::assertSupportedCoreVersion(null);
    }
}
