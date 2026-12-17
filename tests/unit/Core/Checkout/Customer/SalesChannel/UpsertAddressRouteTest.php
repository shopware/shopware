<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressDefinition;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CompanyAccountNameFields;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Extension\UpsertAddressRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\UpsertAddressRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\UpsertAddressRouteResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\BuildValidationEvent;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\DataValidationFactoryInterface;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\StoreApiCustomFieldMapper;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(UpsertAddressRoute::class)]
class UpsertAddressRouteTest extends TestCase
{
    #[DataProvider('storedIdentityProvider')]
    public function testItKeepsAStoredIdentityTheFormDidNotSubmit(string $firstName, string $lastName, ?string $company): void
    {
        $stored = new CustomerAddressEntity();
        $stored->setId('address-1');
        $stored->setFirstName($firstName);
        $stored->setLastName($lastName);
        $stored->assign(['company' => $company]);

        $written = null;
        $addressRepository = $this->createMock(EntityRepository::class);
        $addressRepository->method('searchIds')->willReturn(
            new IdSearchResult(1, ['address-1' => ['primaryKey' => 'address-1', 'data' => []]], new Criteria(), Context::createDefaultContext())
        );
        $addressRepository->method('search')->willReturn(
            new EntitySearchResult(
                CustomerAddressDefinition::ENTITY_NAME,
                1,
                new CustomerAddressCollection([$stored]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );
        $addressRepository
            ->expects($this->once())
            ->method('upsert')
            ->willReturnCallback(static function (array $data) use (&$written): EntityWrittenContainerEvent {
                $written = $data[0];

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $this->upsertWithOptionalNames($addressRepository, 'address-1', ['street' => 'New Street 1']);

        static::assertIsArray($written);
        static::assertSame($firstName, $written['firstName'], 'an unrelated edit must not erase the contact person');
        static::assertSame($lastName, $written['lastName']);
        static::assertSame($company, $written['company'], 'an unrelated edit must not erase the company');
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function storedIdentityProvider(): iterable
    {
        yield 'a contact person without a company' => ['Ada', 'Lovelace', null];
        yield 'a contact person with a company' => ['Ada', 'Lovelace', 'Acme GmbH'];
        yield 'a company without a contact person' => ['', '', 'Acme GmbH'];
    }

    public function testItFillsAnEmptyNameOnCreate(): void
    {
        $written = null;
        $addressRepository = $this->createMock(EntityRepository::class);
        $addressRepository
            ->expects($this->once())
            ->method('upsert')
            ->willReturnCallback(static function (array $data) use (&$written): EntityWrittenContainerEvent {
                $written = $data[0];

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $addressRepository->expects($this->never())->method('search');

        $this->upsertWithOptionalNames($addressRepository, null, ['street' => 'New Street 1']);

        static::assertIsArray($written);
        static::assertSame('', $written['firstName']);
        static::assertSame('', $written['lastName']);
    }

    public function testAnUnknownAccountTypeKeepsTheNamesRequired(): void
    {
        $written = null;
        $addressRepository = $this->createMock(EntityRepository::class);
        $addressRepository
            ->expects($this->once())
            ->method('upsert')
            ->willReturnCallback(static function (array $data) use (&$written): EntityWrittenContainerEvent {
                $written = $data[0];

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $this->upsertWithOptionalNames($addressRepository, null, ['accountType' => 'something-else']);

        static::assertIsArray($written);
        static::assertNull($written['firstName'], 'nothing may be normalized for a private request');
    }

    public function testCustomFields(): void
    {
        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService
            ->method('get')
            ->willReturn('1');

        $result = static::createStub(EntitySearchResult::class);
        $address = new CustomerAddressEntity();
        $address->setId(Uuid::randomHex());
        $result->method('getEntities')->willReturn(new CustomerAddressCollection([$address]));

        $salesChannelAddressRepository = static::createStub(SalesChannelRepository::class);
        $salesChannelAddressRepository->method('search')->willReturn($result);

        $addressRepository = $this->createMock(EntityRepository::class);
        $addressRepository
            ->expects($this->once())
            ->method('upsert')
            ->willReturnCallback(static function (array $data): EntityWrittenContainerEvent {
                static::assertSame(['mapped' => 1], $data[0]['customFields']);

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $customFieldMapper = new StoreApiCustomFieldMapper(static::createStub(Connection::class), [
            CustomerAddressDefinition::ENTITY_NAME => [
                ['name' => 'mapped', 'type' => 'int'],
            ],
        ]);

        $upsert = new UpsertAddressRoute(
            $addressRepository,
            $salesChannelAddressRepository,
            static::createStub(DataValidator::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidationFactoryInterface::class),
            $systemConfigService,
            $customFieldMapper,
            static::createStub(EntityRepository::class),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn(TestDefaults::SALES_CHANNEL);

        $customer = new CustomerEntity();
        $customer->setId('customer1');

        $data = new RequestDataBag([
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'salutationId' => '1',
            'customFields' => [
                'test' => '1',
                'mapped' => '1',
            ],
        ]);

        $upsert->upsert(null, $data, $salesChannelContext, $customer);
    }

    public function testAddressStringFieldsAreTrimmedBeforeUpsert(): void
    {
        $countryId = Uuid::randomHex();
        $salutationId = Uuid::randomHex();
        $customerId = Uuid::randomHex();

        $addressRepository = $this->createMock(EntityRepository::class);
        $addressRepository
            ->expects($this->once())
            ->method('upsert')
            ->willReturnCallback(static function (array $data) use ($countryId, $salutationId, $customerId): EntityWrittenContainerEvent {
                static::assertCount(1, $data);
                static::assertSame($salutationId, $data[0]['salutationId']);
                static::assertSame('Max', $data[0]['firstName']);
                static::assertSame('Mustermann', $data[0]['lastName']);
                static::assertSame('Main Street 1', $data[0]['street']);
                static::assertSame('12345', $data[0]['zipcode']);
                static::assertSame('Berlin', $data[0]['city']);
                static::assertSame('Shopware', $data[0]['company']);
                static::assertSame('Core', $data[0]['department']);
                static::assertSame('Dr.', $data[0]['title']);
                static::assertSame('123456', $data[0]['phoneNumber']);
                static::assertSame('Line 1', $data[0]['additionalAddressLine1']);
                static::assertSame('Line 2', $data[0]['additionalAddressLine2']);
                static::assertSame($countryId, $data[0]['countryId']);
                static::assertNull($data[0]['countryStateId']);
                static::assertSame(['note' => '  keep custom field whitespace  '], $data[0]['customFields']);
                static::assertSame($customerId, $data[0]['customerId']);

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $address = new CustomerAddressEntity();
        $address->setId(Uuid::randomHex());

        $salesChannelAddressRepository = static::createStub(SalesChannelRepository::class);
        $salesChannelAddressRepository->method('search')->willReturn(
            new EntitySearchResult(
                CustomerAddressDefinition::ENTITY_NAME,
                1,
                new CustomerAddressCollection([$address]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $addressValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $addressValidationFactory
            ->method('create')
            ->willReturn(new DataValidationDefinition('address.create'));

        $customFieldMapper = new StoreApiCustomFieldMapper(static::createStub(Connection::class), [
            CustomerAddressDefinition::ENTITY_NAME => [
                ['name' => 'note', 'type' => 'text'],
            ],
        ]);

        $upsert = new UpsertAddressRoute(
            $addressRepository,
            $salesChannelAddressRepository,
            static::createStub(DataValidator::class),
            new EventDispatcher(),
            $addressValidationFactory,
            static::createStub(SystemConfigService::class),
            $customFieldMapper,
            static::createStub(EntityRepository::class),
            new CompanyAccountNameFields(static::createStub(SystemConfigService::class)),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $customer = new CustomerEntity();
        $customer->setId($customerId);

        $data = new RequestDataBag([
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'salutationId' => $salutationId,
            'firstName' => "\nMax\t",
            'lastName' => "\rMustermann ",
            'street' => "\t Main Street 1 \n",
            'zipcode' => "    12345\t",
            'city' => "\rBerlin\n",
            'countryId' => $countryId,
            'countryStateId' => '',
            'company' => "\tShopware ",
            'department' => "\nCore    ",
            'title' => "\tDr.\n",
            'phoneNumber' => "\t123456\n",
            'additionalAddressLine1' => '        Line 1         ',
            'additionalAddressLine2' => "    Line 2\r",
            'customFields' => [
                'note' => '  keep custom field whitespace  ',
            ],
        ]);

        $upsert->upsert(null, $data, Generator::generateSalesChannelContext(), $customer);
    }

    public function testSalutationIdIsAssignedDefaultValue(): void
    {
        $salutationId = Uuid::randomHex();

        $addressRepository = $this->createMock(EntityRepository::class);
        $addressRepository
            ->expects($this->once())
            ->method('upsert')
            ->with(static::callback(static function (array $data) use ($salutationId): bool {
                static::assertCount(1, $data);
                static::assertIsArray($data[0]);
                static::assertSame($data[0]['salutationId'], $salutationId);

                return true;
            }));

        $address = new CustomerAddressEntity();
        $address->setId(Uuid::randomHex());
        $address->setSalutationId($salutationId);

        $salesChannelAddressRepository = $this->createMock(SalesChannelRepository::class);
        $salesChannelAddressRepository->expects($this->once())->method('search')->willReturn(
            new EntitySearchResult(
                'customer_address',
                1,
                new EntityCollection([$address]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $idSearchResult = new IdSearchResult(
            1,
            [$salutationId => ['data' => [], 'primaryKey' => $salutationId]],
            new Criteria(),
            Context::createDefaultContext(),
        );

        $salutationRepository = static::createStub(EntityRepository::class);
        $salutationRepository->method('searchIds')->willReturn($idSearchResult);

        $systemConfigService = static::createStub(SystemConfigService::class);

        $upsert = new UpsertAddressRoute(
            $addressRepository,
            $salesChannelAddressRepository,
            static::createStub(DataValidator::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidationFactoryInterface::class),
            $systemConfigService,
            static::createStub(StoreApiCustomFieldMapper::class),
            $salutationRepository,
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher())
        );

        $customer = new CustomerEntity();
        $customer->setId('customer1');

        $data = new RequestDataBag([
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'salutationId' => '',
        ]);

        $upsert->upsert(null, $data, static::createStub(SalesChannelContext::class), $customer);
    }

    #[DataProvider('companyRequirementProvider')]
    public function testOptionalNamesRequireTheCompanyOnCreateOnly(bool $isCreate, bool $companyRequired): void
    {
        $definition = new DataValidationDefinition($isCreate ? 'address.create' : 'address.update');
        $definition->add('firstName', new NotBlank());
        $definition->add('lastName', new NotBlank());

        $addressValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $addressValidationFactory->method($isCreate ? 'create' : 'update')->willReturn($definition);

        $validated = null;
        $validator = static::createStub(DataValidator::class);
        $validator->method('validate')->willReturnCallback(static function (array $data, DataValidationDefinition $passed) use (&$validated): void {
            $validated = $passed;
        });

        $addressId = $isCreate ? null : 'address-1';
        $stored = new CustomerAddressEntity();
        $stored->setId('address-1');
        $stored->setFirstName('Ada');
        $stored->setLastName('Lovelace');

        $addressRepository = static::createStub(EntityRepository::class);
        $addressRepository->method('searchIds')->willReturn(
            new IdSearchResult(1, ['address-1' => ['primaryKey' => 'address-1', 'data' => []]], new Criteria(), Context::createDefaultContext())
        );
        $addressRepository->method('search')->willReturn(
            new EntitySearchResult(CustomerAddressDefinition::ENTITY_NAME, 1, new CustomerAddressCollection([$stored]), null, new Criteria(), Context::createDefaultContext())
        );
        $addressRepository->method('upsert')->willReturn(
            new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), [])
        );

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new CustomerAddressCollection([$stored]));
        $salesChannelAddressRepository = static::createStub(SalesChannelRepository::class);
        $salesChannelAddressRepository->method('search')->willReturn($result);

        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                CompanyAccountNameFields::CONFIG_REQUIRED => false,
            ],
        ]);

        $upsert = new UpsertAddressRoute(
            $addressRepository,
            $salesChannelAddressRepository,
            $validator,
            static::createStub(EventDispatcherInterface::class),
            $addressValidationFactory,
            $systemConfigService,
            new StoreApiCustomFieldMapper(static::createStub(Connection::class), []),
            static::createStub(EntityRepository::class),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn(TestDefaults::SALES_CHANNEL);

        $customer = new CustomerEntity();
        $customer->setId('customer1');
        $customer->setAccountType(CustomerEntity::ACCOUNT_TYPE_BUSINESS);

        $upsert->upsert($addressId, new RequestDataBag(['street' => 'New Street 1']), $salesChannelContext, $customer);

        static::assertInstanceOf(DataValidationDefinition::class, $validated);
        static::assertSame([], $validated->getProperty('firstName'), 'the blank check on the names has to be gone');
        static::assertCount($companyRequired ? 1 : 0, $validated->getProperty('company'));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function companyRequirementProvider(): iterable
    {
        yield 'a new address has to name someone' => [true, true];
        yield 'a stored address keeps its names, so the company stays optional' => [false, false];
    }

    public function testAddressIdFromTheUrlIsInTheValidationDataOnUpdate(): void
    {
        $events = [];
        $ids = [];
        $upsert = $this->createRouteCollectingValidationEvents('framework.validation.address.update', $events, $ids);

        $addressId = Uuid::randomHex();
        $data = new RequestDataBag([
            'id' => Uuid::randomHex(),
            'salutationId' => Uuid::randomHex(),
            'street' => 'Main Street 1',
        ]);

        $upsert->upsert($addressId, $data, Generator::generateSalesChannelContext(), $this->createCustomer());

        static::assertCount(1, $events);
        static::assertSame($data, $events[0]->getData());
        static::assertSame([$addressId], $ids);
    }

    public function testNoAddressIdIsAddedToTheValidationDataOnCreate(): void
    {
        $events = [];
        $ids = [];
        $upsert = $this->createRouteCollectingValidationEvents('framework.validation.address.create', $events, $ids);

        $data = new RequestDataBag([
            'salutationId' => Uuid::randomHex(),
            'street' => 'Main Street 1',
        ]);

        $upsert->upsert(null, $data, Generator::generateSalesChannelContext(), $this->createCustomer());

        static::assertCount(1, $events);
        static::assertSame($data, $events[0]->getData());
        static::assertSame([null], $ids);
        static::assertFalse($data->has('id'));
    }

    public function testPublishesExtension(): void
    {
        $addressId = Uuid::randomHex();
        $data = new RequestDataBag();
        $context = Generator::generateSalesChannelContext();
        $customer = new CustomerEntity();
        $response = new UpsertAddressRouteResponse(new CustomerAddressEntity());

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('upsert-address-route.upsert.pre', static function (UpsertAddressRouteExtension $extension) use ($addressId, $data, $context, $customer, $response): void {
            static::assertSame(['addressId' => $addressId, 'data' => $data, 'context' => $context, 'customer' => $customer], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new UpsertAddressRoute(
            static::createStub(EntityRepository::class),
            static::createStub(SalesChannelRepository::class),
            static::createStub(DataValidator::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidationFactoryInterface::class),
            static::createStub(SystemConfigService::class),
            static::createStub(StoreApiCustomFieldMapper::class),
            static::createStub(EntityRepository::class),
            new CompanyAccountNameFields(static::createStub(SystemConfigService::class)),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->upsert($addressId, $data, $context, $customer));
    }

    /**
     * @param EntityRepository<CustomerAddressCollection> $addressRepository
     * @param array<string, mixed> $payload
     */
    private function upsertWithOptionalNames(EntityRepository $addressRepository, ?string $addressId, array $payload): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                CompanyAccountNameFields::CONFIG_REQUIRED => false,
            ],
        ]);

        $result = static::createStub(EntitySearchResult::class);
        $address = new CustomerAddressEntity();
        $address->setId($addressId ?? Uuid::randomHex());
        $result->method('getEntities')->willReturn(new CustomerAddressCollection([$address]));

        $salesChannelAddressRepository = static::createStub(SalesChannelRepository::class);
        $salesChannelAddressRepository->method('search')->willReturn($result);

        $upsert = new UpsertAddressRoute(
            $addressRepository,
            $salesChannelAddressRepository,
            static::createStub(DataValidator::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidationFactoryInterface::class),
            $systemConfigService,
            new StoreApiCustomFieldMapper(static::createStub(Connection::class), []),
            static::createStub(EntityRepository::class),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn(TestDefaults::SALES_CHANNEL);

        $customer = new CustomerEntity();
        $customer->setId('customer1');
        $customer->setAccountType(CustomerEntity::ACCOUNT_TYPE_BUSINESS);

        $upsert->upsert($addressId, new RequestDataBag($payload), $salesChannelContext, $customer);
    }

    /**
     * @param list<BuildValidationEvent> $events
     * @param list<mixed> $ids the address id each event carried while it was dispatched
     */
    private function createRouteCollectingValidationEvents(string $eventName, array &$events, array &$ids): UpsertAddressRoute
    {
        $address = new CustomerAddressEntity();
        $address->setId(Uuid::randomHex());

        $salesChannelAddressRepository = static::createStub(SalesChannelRepository::class);
        $salesChannelAddressRepository->method('search')->willReturn(
            new EntitySearchResult(
                CustomerAddressDefinition::ENTITY_NAME,
                1,
                new CustomerAddressCollection([$address]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $addressRepository = static::createStub(EntityRepository::class);
        $addressRepository->method('searchIds')->willReturn(
            new IdSearchResult(1, [], new Criteria(), Context::createDefaultContext())
        );

        $addressValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $addressValidationFactory->method('create')->willReturn(new DataValidationDefinition('address.create'));
        $addressValidationFactory->method('update')->willReturn(new DataValidationDefinition('address.update'));

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener($eventName, static function (BuildValidationEvent $event) use (&$events, &$ids): void {
            $events[] = $event;
            $ids[] = $event->getData()->get('id');
        });

        return new UpsertAddressRoute(
            $addressRepository,
            $salesChannelAddressRepository,
            static::createStub(DataValidator::class),
            $eventDispatcher,
            $addressValidationFactory,
            static::createStub(SystemConfigService::class),
            static::createStub(StoreApiCustomFieldMapper::class),
            static::createStub(EntityRepository::class),
            new CompanyAccountNameFields(static::createStub(SystemConfigService::class)),
            new ExtensionDispatcher(new EventDispatcher()),
        );
    }

    private function createCustomer(): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());

        return $customer;
    }
}
