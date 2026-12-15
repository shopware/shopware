<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Customer\Subscriber;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerZipCode;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressCollection;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\Test\Integration\Builder\Customer\CustomerBuilder;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('checkout')]
class AdminAddressZipCodeSubscriberTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use OrderFixture;

    /**
     * @var EntityRepository<CountryCollection>
     */
    private EntityRepository $countryRepository;

    /**
     * @var EntityRepository<CustomerAddressCollection>
     */
    private EntityRepository $addressRepository;

    private Context $adminContext;

    private Context $systemContext;

    private string $countryId;

    private string $customerId;

    protected function setUp(): void
    {
        $this->countryRepository = static::getContainer()->get('country.repository');
        $this->addressRepository = static::getContainer()->get('customer_address.repository');
        $this->systemContext = Context::createDefaultContext();

        $adminSource = new AdminApiSource(Uuid::randomHex());
        $adminSource->setIsAdmin(true);

        $this->adminContext = Context::createDefaultContext($adminSource);
        $this->countryId = $this->getValidCountryId();

        /** @var EntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = static::getContainer()->get('customer.repository');

        $ids = new IdsCollection();
        $customer = (new CustomerBuilder($ids, 'zip-validation'))
            ->defaultBillingAddress('default-address', [
                'countryId' => $this->countryId,
                'zipcode' => '12345',
            ])
            ->build();

        $customerRepository->create([$customer], $this->systemContext);

        $this->customerId = $ids->get('zip-validation');
    }

    public function testRejectsInvalidCustomerAddressCreateAndReturnsZipcodePointer(): void
    {
        $this->enableDefaultPatternValidation();
        $address = $this->createAddressPayload('123');

        $exception = $this->captureRejectedWrite(
            fn (Context $context): EntityWrittenContainerEvent => $this->addressRepository->create([$address], $context),
        );

        $this->assertZipcodeViolation($exception);
        static::assertNull($this->addressRepository->search(new Criteria([$address['id']]), $this->systemContext)->getEntities()->first());
    }

    public function testRejectsInvalidAdvancedPatternForOrderAddress(): void
    {
        /** @var EntityRepository<OrderCollection> $orderRepository */
        $orderRepository = static::getContainer()->get('order.repository');

        /** @var EntityRepository<OrderAddressCollection> $orderAddressRepository */
        $orderAddressRepository = static::getContainer()->get('order_address.repository');

        $orderId = Uuid::randomHex();
        $orderData = $this->getOrderData($orderId, $this->systemContext);

        $orderRepository->create($orderData, $this->systemContext);

        $addressId = $orderData[0]['addresses'][0]['id'];
        $originalZipcode = $orderData[0]['addresses'][0]['zipcode'];

        $this->enableAdvancedPatternValidation();

        $exception = $this->captureRejectedWrite(
            fn (Context $context) => $orderAddressRepository->update([
                [
                    'id' => $addressId,
                    'zipcode' => '12345',
                ],
            ], $context),
        );

        $this->assertZipcodeViolation($exception);
        $address = $orderAddressRepository->search(new Criteria([$addressId]), $this->systemContext)->getEntities()->first();

        static::assertNotNull($address);
        static::assertSame($originalZipcode, $address->getZipcode());
    }

    public function testAllowsVersioningAnOrderWithAnAlreadyInvalidAddress(): void
    {
        /** @var EntityRepository<OrderCollection> $orderRepository */
        $orderRepository = static::getContainer()->get('order.repository');

        $orderId = Uuid::randomHex();
        $orderRepository->create($this->getOrderData($orderId, $this->systemContext), $this->systemContext);

        $this->enableAdvancedPatternValidation();

        $versionId = $this->adminContext->scope(
            Context::CRUD_API_SCOPE,
            static fn (Context $context): string => $orderRepository->createVersion($orderId, $context),
        );
        $order = $orderRepository->search(
            new Criteria([$orderId]),
            $this->systemContext->createWithVersionId($versionId),
        )->getEntities()->first();

        static::assertNotNull($order);
        static::assertSame($versionId, $order->getVersionId());
    }

    private function enableDefaultPatternValidation(): void
    {
        $this->countryRepository->update([
            [
                'id' => $this->countryId,
                'postalCodeRequired' => false,
                'checkPostalCodePattern' => true,
                'defaultPostalCodePattern' => '\\d{5}',
                'checkAdvancedPostalCodePattern' => false,
                'advancedPostalCodePattern' => null,
            ],
        ], $this->systemContext);
    }

    private function enableAdvancedPatternValidation(): void
    {
        $this->countryRepository->update([
            [
                'id' => $this->countryId,
                'postalCodeRequired' => false,
                'checkPostalCodePattern' => true,
                'defaultPostalCodePattern' => '\\d{5}',
                'checkAdvancedPostalCodePattern' => true,
                'advancedPostalCodePattern' => '\\d{4}[A-Z]{2}',
            ],
        ], $this->systemContext);
    }

    /**
     * @return array<string, string>
     */
    private function createAddressPayload(string $zipcode): array
    {
        return [
            'id' => Uuid::randomHex(),
            'customerId' => $this->customerId,
            'countryId' => $this->countryId,
            'salutationId' => $this->getValidSalutationId(),
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'street' => 'Musterstrasse 1',
            'city' => 'Musterstadt',
            'zipcode' => $zipcode,
        ];
    }

    /**
     * @param \Closure(Context): mixed $write
     */
    private function captureRejectedWrite(\Closure $write): WriteConstraintViolationException
    {
        try {
            $this->adminContext->scope(Context::CRUD_API_SCOPE, $write);
            static::fail('Expected the address write to be rejected.');
        } catch (WriteException $exception) {
            static::assertCount(1, $exception->getExceptions());
            $constraintException = $exception->getExceptions()[0];
            static::assertInstanceOf(WriteConstraintViolationException::class, $constraintException);

            return $constraintException;
        }
    }

    private function assertZipcodeViolation(WriteConstraintViolationException $exception): void
    {
        static::assertCount(1, $exception->getViolations());
        $violation = $exception->getViolations()->get(0);

        static::assertSame(CustomerZipCode::ZIP_CODE_INVALID, $violation->getCode());
        static::assertSame('/0/zipcode', $violation->getPropertyPath());
    }
}
