<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Exception\CustomerRecoveryHashExpiredException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 *
 * Tests the constructor branching on the deprecated `$hash` parameter.
 * Remove with the parameter in 6.8 and restore `@codeCoverageIgnore` on the exception.
 */
#[Package('checkout')]
#[CoversClass(CustomerRecoveryHashExpiredException::class)]
class CustomerRecoveryHashExpiredExceptionTest extends TestCase
{
    /**
     * @deprecated tag:v6.8.0 - The $hash parameter is removed
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testDropsThePassedHash(): void
    {
        $exception = new CustomerRecoveryHashExpiredException('e9c8985e0b0f8ec20a16ac9ffd0m');

        static::assertSame(CustomerException::CUSTOMER_RECOVERY_HASH_EXPIRED, $exception->getErrorCode());
        static::assertStringNotContainsString('e9c8985e0b0f8ec20a16ac9ffd0m', $exception->getMessage());
        static::assertSame([], $exception->getParameters());
    }
}
