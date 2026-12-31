<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\CheckoutRuleScope;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Rule\BillingCityRule;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Exception\UnsupportedValueException;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\RuleScope;
use Shopware\Core\Framework\Struct\StructException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(BillingCityRule::class)]
#[Group('rules')]
class BillingCityRuleTest extends TestCase
{
    private BillingCityRule $rule;

    protected function setUp(): void
    {
        $this->rule = new BillingCityRule();
    }

    public function testName(): void
    {
        static::assertSame('customerBillingCity', $this->rule->getName());
    }

    public function testConstraints(): void
    {
        $constraints = $this->rule->getConstraints();

        static::assertArrayHasKey('cityName', $constraints, 'Constraint cityName not found in Rule');
        static::assertArrayHasKey('operator', $constraints, 'Constraint operator not found in Rule');

        static::assertEquals([new NotBlank(), new Choice(choices: [
            Rule::OPERATOR_EQ,
            Rule::OPERATOR_NEQ,
            Rule::OPERATOR_EMPTY,
        ])], $constraints['operator']);
        static::assertEquals([new NotBlank(), new Type('string')], $constraints['cityName']);
    }

    #[DataProvider('getMatchValues')]
    public function testRuleMatching(string $operator, bool $isMatching, string $billingCity): void
    {
        $cityName = 'kyln123';
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $customerAddress = new CustomerAddressEntity();
        $customerAddress->setCity($billingCity);

        $customer = new CustomerEntity();
        $customer->setActiveBillingAddress($customerAddress);
        $salesChannelContext->method('getCustomer')->willReturn($customer);
        $scope = new CheckoutRuleScope($salesChannelContext);
        $this->rule->assign(['cityName' => $cityName, 'operator' => $operator]);

        $match = $this->rule->match($scope);
        if ($isMatching) {
            static::assertTrue($match);
        } else {
            static::assertFalse($match);
        }
    }

    public function testValidationWithMissingCityName(): void
    {
        $customer = new CustomerEntity();
        $customer->setActiveBillingAddress(new CustomerAddressEntity());

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);
        $scope = new CheckoutRuleScope($context);

        $this->rule->assign(['operator' => Rule::OPERATOR_EQ]);
        if (!Feature::isActive('v6.8.0.0')) {
            $this->expectException(UnsupportedValueException::class);
        } else {
            $this->expectException(CustomerException::class);
        }
        static::assertFalse($this->rule->match($scope));
    }

    public function testValidationWithEmptyCityName(): void
    {
        $customer = new CustomerEntity();
        $address = new CustomerAddressEntity();
        $address->setCity('test');
        $customer->setActiveBillingAddress($address);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);
        $scope = new CheckoutRuleScope($context);

        $this->rule->assign(['cityName' => '', 'operator' => Rule::OPERATOR_EQ]);
        static::assertFalse($this->rule->match($scope));
    }

    #[DisabledFeatures(['v6.9.0.0'])]
    public function testValidateWithInvalidCityNameTypeDeprecated(): void
    {
        $customer = new CustomerEntity();
        $address = new CustomerAddressEntity();
        $address->setCity('test');
        $customer->setActiveBillingAddress($address);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);
        $scope = new CheckoutRuleScope($context);

        $this->rule->assign(['cityName' => true, 'operator' => Rule::OPERATOR_EQ]);
        $this->expectException(Feature::isActive('v6.8.0.0') ? CustomerException::class : UnsupportedValueException::class);
        $this->rule->match($scope);
    }

    public function testValidateWithInvalidCityNameType(): void
    {
        Feature::registerFeature('v6.9.0.0', ['default' => true]); // @deprecated tag:v6.8.0 - Remove feature registration

        $this->expectExceptionObject(StructException::assignTypeError(new \TypeError('Cannot assign int to property Shopware\Core\Checkout\Customer\Rule\BillingCityRule::$cityName of type ?string')));
        $this->rule->assign(['cityName' => 1, 'operator' => Rule::OPERATOR_EQ]);
    }

    public function testInvalidScope(): void
    {
        $invalidScope = static::createStub(RuleScope::class);
        $this->rule->assign(['cityName' => 'test', 'operator' => Rule::OPERATOR_EQ]);
        static::assertFalse($this->rule->match($invalidScope));
    }

    public function testMissingCustomer(): void
    {
        $context = static::createStub(SalesChannelContext::class);
        $scope = new CheckoutRuleScope($context);

        $this->rule->assign(['cityName' => 'test', 'operator' => Rule::OPERATOR_EQ]);
        static::assertFalse($this->rule->match($scope));
    }

    public function testMissingCustomerActiveAddress(): void
    {
        $customer = new CustomerEntity();
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);
        $scope = new CheckoutRuleScope($context);

        $this->rule->assign(['cityName' => 'test', 'operator' => Rule::OPERATOR_EQ]);
        static::assertFalse($this->rule->match($scope));
    }

    public function testMatchThrowsException(): void
    {
        if (!Feature::isActive('v6.8.0.0')) {
            $this->expectException(UnsupportedValueException::class);
        } else {
            $this->expectException(CustomerException::class);
        }
        $customer = new CustomerEntity();
        $customer->setActiveBillingAddress(new CustomerAddressEntity());
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);

        (new BillingCityRule())->match(
            new CheckoutRuleScope($context)
        );
    }

    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function getMatchValues(): array
    {
        return [
            'operator_oq / not match / city' => [Rule::OPERATOR_EQ, false, 'kyln000'],
            'operator_oq / match / city' => [Rule::OPERATOR_EQ, true, 'kyln123'],
            'operator_neq / match / city' => [Rule::OPERATOR_NEQ, true, 'kyln000'],
            'operator_neq / not match / city' => [Rule::OPERATOR_NEQ, false, 'kyln123'],
            'operator_empty / not match / city' => [Rule::OPERATOR_NEQ, false, 'kyln123'],
            'operator_empty / match / city' => [Rule::OPERATOR_EMPTY, true, ' '],
        ];
    }
}
