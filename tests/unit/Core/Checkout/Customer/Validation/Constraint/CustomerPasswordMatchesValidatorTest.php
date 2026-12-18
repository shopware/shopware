<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\Validation\Constraint;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerPasswordMatches;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerPasswordMatchesValidator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Test\Generator;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CustomerPasswordMatchesValidator::class)]
class CustomerPasswordMatchesValidatorTest extends TestCase
{
    public function testSuccessfulCheckResetsTheCustomerLimit(): void
    {
        $customer = new CustomerEntity();
        $customer->setId('customer');
        $customer->setEmail('customer@example.com');
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->once())->method('ensureAccepted')->with(RateLimiter::CUSTOMER_PASSWORD, $customer->getId());
        $limiter->expects($this->once())->method('reset')->with(RateLimiter::CUSTOMER_PASSWORD, $customer->getId());
        $service = static::createStub(AccountService::class);
        $service->method('getCustomerByLogin')->willReturn($customer);
        $validator = new CustomerPasswordMatchesValidator($service, $limiter);
        $validator->validate('password', new CustomerPasswordMatches(salesChannelContext: Generator::generateSalesChannelContext(customer: $customer)));
    }

    public function testThrottledCheckSkipsPasswordVerification(): void
    {
        $customer = new CustomerEntity();
        $customer->setId('customer');
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->once())->method('ensureAccepted')->willThrowException(new RateLimitExceededException(time() + 60));
        $limiter->expects($this->never())->method('reset');
        $service = $this->createMock(AccountService::class);
        $service->expects($this->never())->method('getCustomerByLogin');

        $this->expectException(RateLimitExceededException::class);
        (new CustomerPasswordMatchesValidator($service, $limiter))->validate('password', new CustomerPasswordMatches(salesChannelContext: Generator::generateSalesChannelContext(customer: $customer)));
    }
}
