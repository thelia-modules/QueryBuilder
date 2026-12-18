<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use QueryBuilder\Service\AgreedCartTerms;
use QueryBuilder\Service\AgreedCartTermsInterface;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Model\Cart;
use Thelia\Test\IntegrationTestCase;

final class AgreedCartTermsTest extends IntegrationTestCase
{
    /**
     * Thelia 3.4 has neither quotes nor approval requests: nothing is handed over to the
     * service, and every cart is priced.
     */
    #[Test]
    public function aCoreWithoutQuotesNorApprovalRequestsAgreesNothing(): void
    {
        $agreedCartTerms = new AgreedCartTerms();
        $cart = new Cart();

        self::assertFalse($agreedCartTerms->coverTheDiscountOf($cart));
        self::assertFalse($agreedCartTerms->coverThePostageOf($cart));
    }

    /** The container builds the service on a core that has the classes of Thelia 3.5 and on one that does not. */
    #[Test]
    public function theContainerHandsTheServiceOverWhateverTheCore(): void
    {
        $agreedCartTerms = $this->getService(AgreedCartTermsInterface::class);
        $ordinaryCart = new Cart();

        self::assertInstanceOf(AgreedCartTerms::class, $agreedCartTerms);
        self::assertFalse($agreedCartTerms->coverTheDiscountOf($ordinaryCart), 'a cart that names neither a quote nor an approval request');
        self::assertFalse($agreedCartTerms->coverThePostageOf($ordinaryCart));

        if (!class_exists(QuoteCartGuard::class)) {
            return;
        }

        self::assertNotNull(
            (new \ReflectionProperty(AgreedCartTerms::class, 'quoteCartGuard'))->getValue($agreedCartTerms),
            'on a core that has quotes, its guard is the one asked',
        );
    }
}
