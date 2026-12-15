<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressDefinition;
use Shopware\Core\Checkout\Customer\CompanyAccountNameFields;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Event\CustomerDoubleOptInRegistrationEvent;
use Shopware\Core\Checkout\Customer\Extension\RegisterRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\CustomerResponse;
use Shopware\Core\Checkout\Customer\SalesChannel\RegisterRoute;
use Shopware\Core\Checkout\Customer\Service\DoubleOptInService;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerVatIdentification;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerZipCode;
use Shopware\Core\Content\Newsletter\DataAbstractionLayer\Indexing\CustomerNewsletterSalesChannelsUpdater;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\BuildValidationEvent;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\DataValidationFactoryInterface;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryDefinition;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\StoreApiCustomFieldMapper;
use Shopware\Core\System\Salutation\SalutationCollection;
use Shopware\Core\System\Salutation\SalutationDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(RegisterRoute::class)]
class RegisterRouteTest extends TestCase
{
    public function testAccountType(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $result = static::createStub(EntitySearchResult::class);
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $result->method('getEntities')->willReturn(new CustomerCollection([$customerEntity]));

        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->method('search')->willReturn($result);
        $customerRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $create): EntityWrittenContainerEvent {
                static::assertCount(1, $create);
                static::assertArrayHasKey('accountType', $create[0]);
                static::assertSame(CustomerEntity::ACCOUNT_TYPE_PRIVATE, $create[0]['accountType']);

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $register = $this->createRegisterRoute(
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'shippingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testValidateShippingAddressWithBusinessAccount(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition()
        );

        $definition = new DataValidationDefinition('address.create');

        $addressValidation = static::createStub(DataValidationFactoryInterface::class);
        $addressValidation->method('create')->willReturn($definition);

        $dispatcher = static::createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (Event $event, ?string $eventName = null) use ($definition): Event {
            if ($event instanceof BuildValidationEvent && $eventName === 'framework.validation.address.create') {
                $definition->add('company', CompanyAccountNameFields::companyNotBlank());
                $definition->set('zipcode', new CustomerZipCode(countryId: '123'));

                static::assertSame($event->getDefinition()->getProperties(), $definition->getProperties());
            }

            return $event;
        });

        $register = $this->createRegisterRoute(
            dataValidator: new DataValidator(Validation::createValidatorBuilder()->getValidator()),
            eventDispatcher: $dispatcher,
            addressValidationFactory: $addressValidation,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'id' => Uuid::randomHex(),
            ],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'shippingAddress' => [
                'id' => Uuid::randomHex(),
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            ],
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testValidateBillingAddressWithBusinessAccount(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition()
        );

        $definition = new DataValidationDefinition('address.create');

        $addressValidation = static::createStub(DataValidationFactoryInterface::class);
        $addressValidation->method('create')->willReturn($definition);

        $dispatcher = static::createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (Event $event, ?string $eventName = null): Event {
            if ($event instanceof BuildValidationEvent && $eventName === 'framework.validation.address.create') {
                $definition = new DataValidationDefinition('address.create');

                $definition->add('company', CompanyAccountNameFields::companyNotBlank());
                $definition->set('zipcode', new CustomerZipCode(countryId: null));
                $definition->add('zipcode', new Length(max: CustomerAddressDefinition::MAX_LENGTH_ZIPCODE));

                static::assertNull($event->getData()->get('shippingAddress'));
                static::assertSame(CustomerEntity::ACCOUNT_TYPE_BUSINESS, $event->getData()->get('accountType'));
                static::assertEquals($definition->getProperties(), $event->getDefinition()->getProperties());
            }

            return $event;
        });

        $register = $this->createRegisterRoute(
            eventDispatcher: $dispatcher,
            addressValidationFactory: $addressValidation,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'id' => Uuid::randomHex(),
            ],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testValidateBillingAddressVatIdsWithBusinessAccountThrowException(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition(),
        );

        $definition = new DataValidationDefinition('address.create');

        $addressValidation = static::createStub(DataValidationFactoryInterface::class);
        $addressValidation->method('create')->willReturn($definition);

        $dispatcher = static::createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (Event $event, ?string $eventName = null): Event {
            if ($event instanceof BuildValidationEvent && $eventName === 'framework.validation.address.create') {
                $definition = new DataValidationDefinition('address.create');

                $definition->add('company', CompanyAccountNameFields::companyNotBlank());
                $definition->set('zipcode', new CustomerZipCode(countryId: '123'));
                $definition->add('zipcode', new Length(max: CustomerAddressDefinition::MAX_LENGTH_ZIPCODE));

                static::assertNull($event->getData()->get('shippingAddress'));
                static::assertSame(CustomerEntity::ACCOUNT_TYPE_BUSINESS, $event->getData()->get('accountType'));
                static::assertEquals($definition->getProperties(), $event->getDefinition()->getProperties());
            }

            return $event;
        });

        $register = $this->createRegisterRoute(
            eventDispatcher: $dispatcher,
            addressValidationFactory: $addressValidation,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'id' => Uuid::randomHex(),
                'countryId' => '123',
            ],
            'vatIds' => ['123'],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        static::expectException(CustomerException::class);

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testCustomFields(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $result = static::createStub(EntitySearchResult::class);
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $result->method('getEntities')->willReturn(new CustomerCollection([$customerEntity]));

        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->method('search')->willReturn($result);
        $customerRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $create): EntityWrittenContainerEvent {
                static::assertSame(['mapped' => 1], $create[0]['customFields']);

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $customFieldMapper = new StoreApiCustomFieldMapper(static::createStub(Connection::class), [
            CustomerDefinition::ENTITY_NAME => [
                ['name' => 'mapped', 'type' => 'int'],
            ],
        ]);

        $register = $this->createRegisterRoute(
            customFieldMapper: $customFieldMapper,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
            'customFields' => [
                'test' => '1',
                'mapped' => '1',
            ],
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testSalutationIdIsAssignedDefaultValue(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $result = static::createStub(EntitySearchResult::class);
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $result->method('getEntities')->willReturn(new CustomerCollection([$customerEntity]));

        $salutationId = Uuid::randomHex();
        $salutationRepository = StaticEntityRepository::of(SalutationCollection::class, [[$salutationId]], new SalutationDefinition());

        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->method('search')->willReturn($result);
        $customerRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $create) use ($salutationId): EntityWrittenContainerEvent {
                static::assertCount(1, $create);
                static::assertArrayHasKey('salutationId', $create[0]);
                static::assertSame($create[0]['salutationId'], $salutationId);

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $register = $this->createRegisterRoute(
            salutationRepository: $salutationRepository,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'salutationId' => '',
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testSalutationIdIsAssignedToShippingAndBilling(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $result = static::createStub(EntitySearchResult::class);
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $result->method('getEntities')->willReturn(new CustomerCollection([$customerEntity]));

        $salutationId = Uuid::randomHex();
        $salutationRepository = StaticEntityRepository::of(SalutationCollection::class, [[$salutationId]], new SalutationDefinition());

        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->method('search')->willReturn($result);
        $customerRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $create) use ($salutationId): EntityWrittenContainerEvent {
                static::assertCount(1, $create);
                static::assertArrayHasKey('salutationId', $create[0]);
                static::assertSame($create[0]['salutationId'], $salutationId);
                static::assertIsArray($create[0]['addresses']);
                static::assertCount(2, $create[0]['addresses']);
                foreach ($create[0]['addresses'] as $address) {
                    static::assertArrayHasKey('salutationId', $address);
                    static::assertSame($address['salutationId'], $salutationId);
                }

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $register = $this->createRegisterRoute(
            salutationRepository: $salutationRepository,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
            'shippingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'salutationId' => '',
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testRedirectParameters(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.passwordMinLength' => '8',
                'core.loginRegistration.doubleOptInRegistration' => true,
                'core.cart.wishlistEnabled' => true,
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(true);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $customerEntity->setEmail('test@test.de');

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition(),
        );

        $eventDispatcher = $this->createMock(EventDispatcher::class);
        $eventDispatcher
            ->expects($this->atLeast(1))
            ->method('dispatch')
            ->with(
                static::callback(static function (Event $event): bool {
                    if ($event instanceof CustomerDoubleOptInRegistrationEvent) {
                        $query = [];
                        $queryString = \parse_url($event->getConfirmUrl(), \PHP_URL_QUERY);
                        self::assertIsString($queryString);
                        \parse_str($queryString, $query);
                        self::assertArrayHasKey('productId', $query);
                        self::assertSame('018b906b869273fea7926f161dd23911', $query['productId']);
                    }

                    return true;
                })
            );

        $register = $this->createRegisterRoute(
            eventDispatcher: $eventDispatcher,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
            'storefrontUrl' => 'http://localhost:8000',
            'redirectTo' => 'frontend.wishlist.add.after.login',
            'redirectParameters' => '{"productId":"018b906b869273fea7926f161dd23911"}',
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testInvalidRedirectParameters(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.passwordMinLength' => '8',
                'core.loginRegistration.doubleOptInRegistration' => true,
                'core.cart.wishlistEnabled' => true,
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(true);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $customerEntity->setEmail('test@test.de');

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition(),
        );

        $eventDispatcher = $this->createMock(EventDispatcher::class);
        $eventDispatcher
            ->expects($this->atLeast(1))
            ->method('dispatch')
            ->with(
                static::callback(static function ($event): bool {
                    if ($event instanceof CustomerDoubleOptInRegistrationEvent) {
                        $query = [];
                        $queryString = \parse_url($event->getConfirmUrl(), \PHP_URL_QUERY);
                        self::assertIsString($queryString);
                        \parse_str($queryString, $query);
                        self::assertArrayHasKey('redirectTo', $query);
                        self::assertSame('frontend.wishlist.add.after.login', $query['redirectTo']);
                    }

                    return true;
                })
            );

        $register = $this->createRegisterRoute(
            eventDispatcher: $eventDispatcher,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository
        );

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'countryId' => Uuid::randomHex(),
            ],
            'storefrontUrl' => 'http://localhost:8000',
            'redirectTo' => 'frontend.wishlist.add.after.login',
            'redirectParameters' => 'thisisnotajson',
        ];

        $salesChannelContext = Generator::generateSalesChannelContext();

        $register->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testRegisterWithBillingAddressCountryViolation(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(true);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $customerEntity->setEmail('test@test.de');

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition(),
        );

        $countryId = Uuid::randomHex();

        $country = new CountryEntity();
        $country->setId($countryId);
        $country->setVatIdRequired(true);
        $country->setCheckVatIdPattern(false);

        $countryRepository = static::createStub(SalesChannelRepository::class);
        $countryRepository
            ->method('search')
            ->willReturn(
                new EntitySearchResult(
                    CountryDefinition::ENTITY_NAME,
                    1,
                    new CountryCollection([$country]),
                    null,
                    new Criteria(),
                    Context::createDefaultContext()
                )
            );

        $salutationId = Uuid::randomHex();

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'countryId' => $countryId,
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'salutationId' => $salutationId,
            ],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'shippingAddress' => [
                'countryId' => $countryId,
                'id' => Uuid::randomHex(),
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'salutationId' => $salutationId,
            ],
            'salutationId' => $salutationId,
            'lastName' => 'Mustermann',
            'firstName' => 'Max',
            'vatIds' => ['123'],
            'storefrontUrl' => 'foo',
        ];

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->with($data, static::callback(static function (DataValidationDefinition $definition): bool {
                $subs = $definition->getSubDefinitions();

                static::assertArrayHasKey('billingAddress', $subs);

                $billingAddressDefinition = $subs['billingAddress'];

                $properties = $billingAddressDefinition->getProperties();

                static::assertArrayHasKey('vatIds', $properties);
                static::assertCount(3, $properties['vatIds']);

                static::assertInstanceOf(NotBlank::class, $properties['vatIds'][0]);
                static::assertInstanceOf(Type::class, $properties['vatIds'][1]);
                static::assertInstanceOf(CustomerVatIdentification::class, $properties['vatIds'][2]);

                return true;
            }));

        $definitionFactory = static::createStub(DataValidationFactoryInterface::class);
        $definitionFactory
            ->method('create')
            ->willReturn(new DataValidationDefinition());

        $doubleOptInService = static::createStub(DoubleOptInService::class);
        $doubleOptInService->method('mapCustomerDoubleOptInData')->willReturnArgument(0);

        $registerRoute = new RegisterRoute(
            new EventDispatcher(),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $dataValidator,
            $definitionFactory,
            $definitionFactory,
            $systemConfigService,
            $customerRepository,
            static::createStub(SalesChannelContextPersister::class),
            $countryRepository,
            static::createStub(Connection::class),
            static::createStub(SalesChannelContextService::class),
            static::createStub(StoreApiCustomFieldMapper::class),
            static::createStub(EntityRepository::class),
            $definitionFactory,
            $doubleOptInService,
            static::createStub(CustomerNewsletterSalesChannelsUpdater::class),
            new NativeClock(),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $salesChannelContext = Generator::generateSalesChannelContext();

        $registerRoute->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    public function testVatIdConstraintsAreAddedBeforeCustomerCreateValidationEvent(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
            ],
        ]);

        $countryId = Uuid::randomHex();

        $country = new CountryEntity();
        $country->setId($countryId);
        $country->setVatIdRequired(true);
        $country->setCheckVatIdPattern(false);

        $countryRepository = static::createStub(SalesChannelRepository::class);
        $countryRepository
            ->method('search')
            ->willReturn(
                new EntitySearchResult(
                    CountryDefinition::ENTITY_NAME,
                    1,
                    new CountryCollection([$country]),
                    null,
                    new Criteria(),
                    Context::createDefaultContext()
                )
            );

        $vatIdConstraintsOnDispatch = null;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener('framework.validation.customer.create', static function (BuildValidationEvent $event) use (&$vatIdConstraintsOnDispatch): void {
            $vatIdConstraintsOnDispatch = $event->getDefinition()->getProperty('vatIds');
        });

        $dataValidator = static::createStub(DataValidator::class);
        $dataValidator
            ->method('getViolations')
            ->willReturn(new ConstraintViolationList([
                new ConstraintViolation('Stop after validation', null, [], null, '/email', null),
            ]));

        $customerDefinitionFactory = static::createStub(DataValidationFactoryInterface::class);
        $customerDefinitionFactory
            ->method('create')
            ->willReturnCallback(static fn (): DataValidationDefinition => new DataValidationDefinition('customer.create'));

        $addressDefinitionFactory = static::createStub(DataValidationFactoryInterface::class);
        $addressDefinitionFactory
            ->method('create')
            ->willReturnCallback(static fn (): DataValidationDefinition => new DataValidationDefinition('address.create'));

        $doubleOptInService = static::createStub(DoubleOptInService::class);
        $doubleOptInService->method('mapCustomerDoubleOptInData')->willReturnArgument(0);

        $registerRoute = new RegisterRoute(
            $eventDispatcher,
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $dataValidator,
            $customerDefinitionFactory,
            $addressDefinitionFactory,
            $systemConfigService,
            static::createStub(EntityRepository::class),
            static::createStub(SalesChannelContextPersister::class),
            $countryRepository,
            static::createStub(Connection::class),
            static::createStub(SalesChannelContextService::class),
            static::createStub(StoreApiCustomFieldMapper::class),
            static::createStub(EntityRepository::class),
            $customerDefinitionFactory,
            $doubleOptInService,
            static::createStub(CustomerNewsletterSalesChannelsUpdater::class),
            new NativeClock(),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $salutationId = Uuid::randomHex();

        $data = [
            'email' => 'test@test.de',
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'billingAddress' => [
                'countryId' => $countryId,
                'salutationId' => $salutationId,
            ],
            'salutationId' => $salutationId,
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
        ];

        try {
            $registerRoute->register(new RequestDataBag($data), Generator::generateSalesChannelContext(), false);
            static::fail('The stubbed violation should stop the registration.');
        } catch (ConstraintViolationException) {
        }

        static::assertIsArray($vatIdConstraintsOnDispatch);
        static::assertCount(3, $vatIdConstraintsOnDispatch);
        static::assertInstanceOf(NotBlank::class, $vatIdConstraintsOnDispatch[0]);
        static::assertInstanceOf(Type::class, $vatIdConstraintsOnDispatch[1]);
        static::assertInstanceOf(CustomerVatIdentification::class, $vatIdConstraintsOnDispatch[2]);
    }

    public function testAddressValidationIsDispatchedPerAddressType(): void
    {
        $events = $this->registerCollectingAddressValidationEvents($this->createRegistrationData([
            'billingAddress' => [
                'street' => 'Billing Street 1',
                'countryId' => Uuid::randomHex(),
            ],
            'shippingAddress' => [
                'street' => 'Shipping Street 2',
                'countryId' => Uuid::randomHex(),
            ],
        ]));

        static::assertCount(2, $events['framework.validation.address.create']);
        foreach ($events['framework.validation.address.create'] as $event) {
            static::assertSame('test@example.com', $event->getData()->get('email'));
        }

        static::assertCount(1, $events['framework.validation.address.create.billing']);
        $billing = $events['framework.validation.address.create.billing'][0];
        static::assertSame('Billing Street 1', $billing->getData()->get('street'));
        static::assertSame($events['framework.validation.address.create'][0]->getDefinition(), $billing->getDefinition());

        static::assertCount(1, $events['framework.validation.address.create.shipping']);
        $shipping = $events['framework.validation.address.create.shipping'][0];
        static::assertSame('Shipping Street 2', $shipping->getData()->get('street'));
        static::assertSame($events['framework.validation.address.create'][1]->getDefinition(), $shipping->getDefinition());
    }

    public function testBillingAddressWithoutShippingAddressIsValidatedForBothTypes(): void
    {
        $events = $this->registerCollectingAddressValidationEvents($this->createRegistrationData([
            'billingAddress' => [
                'street' => 'Billing Street 1',
                'countryId' => Uuid::randomHex(),
            ],
        ]));

        static::assertCount(1, $events['framework.validation.address.create']);
        $definition = $events['framework.validation.address.create'][0]->getDefinition();

        foreach (['billing', 'shipping'] as $addressType) {
            static::assertCount(1, $events['framework.validation.address.create.' . $addressType]);
            $event = $events['framework.validation.address.create.' . $addressType][0];
            static::assertSame('Billing Street 1', $event->getData()->get('street'));
            static::assertSame($definition, $event->getDefinition());
        }
    }

    public function testShippingAddressWithoutBillingAddressIsValidatedForBothTypes(): void
    {
        $events = $this->registerCollectingAddressValidationEvents($this->createRegistrationData([
            'billingAddress' => null,
            'shippingAddress' => [
                'street' => 'Shipping Street 2',
                'countryId' => Uuid::randomHex(),
            ],
        ]));

        static::assertCount(1, $events['framework.validation.address.create']);
        $definition = $events['framework.validation.address.create'][0]->getDefinition();

        foreach (['billing', 'shipping'] as $addressType) {
            static::assertCount(1, $events['framework.validation.address.create.' . $addressType]);
            $event = $events['framework.validation.address.create.' . $addressType][0];
            static::assertSame('Shipping Street 2', $event->getData()->get('street'));
            static::assertSame($definition, $event->getDefinition());
        }
    }

    public function testRegisterWithoutBillingAddressCountryViolation(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(true);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $customerEntity->setEmail('test@test.de');

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition(),
        );

        $countryId = Uuid::randomHex();

        $country = new CountryEntity();
        $country->setId($countryId);

        $countryRepository = static::createStub(SalesChannelRepository::class);
        $countryRepository
            ->method('search')
            ->willReturn(
                new EntitySearchResult(
                    CountryDefinition::ENTITY_NAME,
                    1,
                    new CountryCollection([$country]),
                    null,
                    new Criteria(),
                    Context::createDefaultContext()
                )
            );

        $salutationId = Uuid::randomHex();

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => [
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'salutationId' => $salutationId,
            ],
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'shippingAddress' => [
                'id' => Uuid::randomHex(),
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'salutationId' => $salutationId,
            ],
            'salutationId' => $salutationId,
            'lastName' => 'Mustermann',
            'firstName' => 'Max',
            'storefrontUrl' => 'foo',
        ];

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->with($data, static::callback(static function (DataValidationDefinition $definition): bool {
                $subs = $definition->getSubDefinitions();

                static::assertArrayHasKey('billingAddress', $subs);

                $billingAddressDefinition = $subs['billingAddress'];

                static::assertCount(6, $billingAddressDefinition->getProperties());
                static::assertArrayNotHasKey('vatIds', $billingAddressDefinition->getProperties());

                return true;
            }));

        $definitionFactory = static::createStub(DataValidationFactoryInterface::class);
        $definitionFactory
            ->method('create')
            ->willReturn(new DataValidationDefinition());

        $doubleOptInService = static::createStub(DoubleOptInService::class);
        $doubleOptInService->method('mapCustomerDoubleOptInData')->willReturnArgument(0);

        $registerRoute = new RegisterRoute(
            new EventDispatcher(),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $dataValidator,
            $definitionFactory,
            $definitionFactory,
            $systemConfigService,
            $customerRepository,
            static::createStub(SalesChannelContextPersister::class),
            $countryRepository,
            static::createStub(Connection::class),
            static::createStub(SalesChannelContextService::class),
            static::createStub(StoreApiCustomFieldMapper::class),
            static::createStub(EntityRepository::class),
            $definitionFactory,
            $doubleOptInService,
            static::createStub(CustomerNewsletterSalesChannelsUpdater::class),
            new NativeClock(),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $salesChannelContext = Generator::generateSalesChannelContext();

        $registerRoute->register(new RequestDataBag($data), $salesChannelContext, false);
    }

    #[TestDox('A lone shipping address becomes the billing address and has to carry the company')]
    public function testShippingOnlyRegistrationOfACompanyAccountStillNeedsTheCompany(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.nameFieldsRequiredForCompanyAccounts' => false,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $customerEntity->setEmail('test@test.de');

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition(),
        );

        $salutationId = Uuid::randomHex();

        $data = [
            'email' => 'test@test.de',
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'salutationId' => $salutationId,
            'storefrontUrl' => 'foo',
            'shippingAddress' => [
                'id' => Uuid::randomHex(),
                'salutationId' => $salutationId,
            ],
        ];

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->with(static::anything(), static::callback(static function (DataValidationDefinition $definition): bool {
                $subs = $definition->getSubDefinitions();

                static::assertArrayNotHasKey('billingAddress', $subs);
                static::assertArrayHasKey('shippingAddress', $subs);

                $company = $subs['shippingAddress']->getProperties()['company'] ?? [];

                static::assertContainsEquals(CompanyAccountNameFields::companyNotBlank(), $company);
                static::assertContainsOnlyInstancesOf(NotBlank::class, $company);

                return true;
            }));

        $definitionFactory = static::createStub(DataValidationFactoryInterface::class);
        $definitionFactory
            ->method('create')
            ->willReturnCallback(static fn (): DataValidationDefinition => new DataValidationDefinition());

        $registerRoute = $this->createRegisterRoute(
            dataValidator: $dataValidator,
            addressValidationFactory: $definitionFactory,
            accountValidationFactory: $definitionFactory,
            systemConfigService: $systemConfigService,
            customerRepository: $customerRepository,
        );

        $registerRoute->register(new RequestDataBag($data), Generator::generateSalesChannelContext(), false);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('companyRequirementWithoutAccountTypeSelectionProvider')]
    public function testCompanyRequirementWithoutAccountTypeSelection(array $data, string $address, bool $requiresCompany): void
    {
        $definition = $this->captureRegistrationValidation($data);

        static::assertEquals(
            $requiresCompany ? [CompanyAccountNameFields::companyNotBlank()] : [],
            $definition->getSubDefinitions()[$address]->getProperties()['company'] ?? [],
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, bool}>
     */
    public static function companyRequirementWithoutAccountTypeSelectionProvider(): iterable
    {
        yield 'company account needs the company on its billing address' => [
            ['accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS],
            'billingAddress',
            true,
        ];

        yield 'lone shipping address of a company account becomes the billing address and needs the company' => [
            ['accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS, 'billingAddress' => null, 'shippingAddress' => ['firstName' => 'Jane', 'lastName' => 'Doe']],
            'shippingAddress',
            true,
        ];

        yield 'separate company shipping address keeps following the account type selection' => [
            ['accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS, 'shippingAddress' => ['firstName' => 'Jane', 'lastName' => 'Doe', 'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS]],
            'shippingAddress',
            false,
        ];

        yield 'private account needs no company' => [
            ['accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE],
            'billingAddress',
            false,
        ];
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the v6.8.0.0 flag
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCompanyAccountNeedsTheCompanyOnlyWithAccountTypeSelectionBeforeTheMajor(): void
    {
        $definition = $this->captureRegistrationValidation(['accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS]);

        static::assertSame([], $definition->getSubDefinitions()['billingAddress']->getProperties()['company'] ?? []);
    }

    #[TestDox('Rejects registration when billing address is not an associative array')]
    public function testRegisterWithNonArrayBillingAddressViolation(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.showAccountTypeSelection' => true,
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(true);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);
        $customerEntity->setEmail('test@test.de');

        $customerRepository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition(),
        );

        $countryId = Uuid::randomHex();

        $country = new CountryEntity();
        $country->setId($countryId);
        $country->setVatIdRequired(true);

        /** @var StaticSalesChannelRepository<CountryCollection> $countryRepository */
        $countryRepository = new StaticSalesChannelRepository([new CountryCollection([$country])]);

        $salutationId = Uuid::randomHex();

        $data = [
            'email' => 'test@test.de',
            'billingAddress' => 'Max Mustermanns Address',
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'salutationId' => $salutationId,
            'lastName' => 'Mustermann',
            'firstName' => 'Max',
            'vatIds' => ['123'],
            'storefrontUrl' => 'foo',
        ];

        $dataValidator = $this->createMock(DataValidator::class);

        $violations = new ConstraintViolationList([
            new ConstraintViolation(
                'This value should be of type associative_array.',
                'This value should be of type {{ type }}.',
                ['{{ type }}' => 'associative_array'],
                'billingAddress',
                'billingAddress',
                'Max Mustermanns Address'
            ),
        ]);

        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->with($data, static::callback(static function (DataValidationDefinition $definition): bool {
                $subs = $definition->getSubDefinitions();

                static::assertArrayNotHasKey('billingAddress', $subs);

                $billingAddressConstraints = $definition->getProperty('billingAddress');
                static::assertCount(1, $billingAddressConstraints);

                $billingAddressConstraint = $billingAddressConstraints[0];
                static::assertInstanceOf(Type::class, $billingAddressConstraint);
                static::assertSame('associative_array', $billingAddressConstraint->type);

                return true;
            }))
            ->willReturn($violations);

        $definitionFactory = static::createStub(DataValidationFactoryInterface::class);
        $definitionFactory
            ->method('create')
            ->willReturn(new DataValidationDefinition());

        $registerRoute = new RegisterRoute(
            new EventDispatcher(),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $dataValidator,
            $definitionFactory,
            $definitionFactory,
            $systemConfigService,
            $customerRepository,
            static::createStub(SalesChannelContextPersister::class),
            $countryRepository,
            static::createStub(Connection::class),
            static::createStub(SalesChannelContextService::class),
            static::createStub(StoreApiCustomFieldMapper::class),
            static::createStub(EntityRepository::class),
            $definitionFactory,
            static::createStub(DoubleOptInService::class),
            static::createStub(CustomerNewsletterSalesChannelsUpdater::class),
            new NativeClock(),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $salesChannelContext = Generator::generateSalesChannelContext();

        try {
            $registerRoute->register(new RequestDataBag($data), $salesChannelContext, false);
            static::fail('Expected ConstraintViolationException to be thrown');
        } catch (ConstraintViolationException $e) {
            static::assertCount(1, $e->getViolations());
            $violation = $e->getViolations()->get(0);
            static::assertSame('billingAddress', $violation->getPropertyPath());
            static::assertNotSame('', $violation->getMessage());
        }
    }

    public function testRegisterNormalizesVatIdsBeforeValidation(): void
    {
        $countryId = Uuid::randomHex();
        $country = new CountryEntity();
        $country->setId($countryId);
        $country->setVatIdRequired(false);
        $country->setCheckVatIdPattern(true);

        $countryRepository = static::createStub(SalesChannelRepository::class);
        $countryRepository
            ->method('search')
            ->willReturn(
                new EntitySearchResult(
                    CountryDefinition::ENTITY_NAME,
                    1,
                    new CountryCollection([$country]),
                    null,
                    new Criteria(),
                    Context::createDefaultContext()
                )
            );

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->with(
                static::callback(static function (array $data): bool {
                    static::assertSame(['DE123456789', 123456789], $data['vatIds']);

                    return true;
                }),
                static::isInstanceOf(DataValidationDefinition::class)
            )
            ->willReturn(new ConstraintViolationList());

        $register = $this->createRegisterRoute(
            countryRepository: $countryRepository,
            dataValidator: $dataValidator,
        );

        $data = $this->createRegistrationData();
        $data['accountType'] = CustomerEntity::ACCOUNT_TYPE_BUSINESS;
        $data['billingAddress']['countryId'] = $countryId;
        $data['company'] = 'Test Company';
        $data['vatIds'] = ['de 123456789', 123456789];

        $register->register(
            new RequestDataBag($data),
            Generator::generateSalesChannelContext(),
            false
        );
    }

    /**
     * @param list<string> $vatIds
     * @param list<string> $expected
     */
    #[DataProvider('businessVatIdsProvider')]
    public function testRegisterWritesTheVatIdsOfABusinessCustomer(array $vatIds, array $expected): void
    {
        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setVatIdRequired(false);

        $countryRepository = static::createStub(SalesChannelRepository::class);
        $countryRepository->method('search')->willReturn(
            new EntitySearchResult(
                CountryDefinition::ENTITY_NAME,
                1,
                new CountryCollection([$country]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $customerRepository = $this->createCustomerRepository();
        $register = $this->createRegisterRoute(customerRepository: $customerRepository, countryRepository: $countryRepository);

        $data = $this->createRegistrationData([
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'vatIds' => $vatIds,
        ]);
        $data['billingAddress']['countryId'] = $country->getId();
        $data['billingAddress']['company'] = 'Test Company';

        $register->register(new RequestDataBag($data), Generator::generateSalesChannelContext(), false);

        $customer = $customerRepository->creates[0][0];
        static::assertIsArray($customer);
        static::assertSame('Test Company', $customer['company']);
        static::assertSame($expected, $customer['vatIds']);
    }

    public static function businessVatIdsProvider(): \Generator
    {
        yield 'VAT IDs are written as a list' => [['DE123456789'], ['DE123456789']];
        yield 'an empty VAT ID list is written as an empty list' => [[], []];
    }

    #[TestDox('Accepts customer names with the maximum allowed length of 255 characters')]
    public function testRegisterAcceptsMaximumNameLengths(): void
    {
        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->willReturn(new ConstraintViolationList());

        $registerRoute = $this->createRegisterRoute(dataValidator: $dataValidator);

        $maxLengthFirstName = str_repeat('M', CustomerDefinition::MAX_LENGTH_FIRST_NAME);
        $maxLengthLastName = str_repeat('L', CustomerDefinition::MAX_LENGTH_LAST_NAME);

        $data = $this->createRegistrationData([
            'firstName' => $maxLengthFirstName,
            'lastName' => $maxLengthLastName,
            'billingAddress' => [
                'firstName' => $maxLengthFirstName,
                'lastName' => $maxLengthLastName,
                'countryId' => Uuid::randomHex(),
            ],
        ]);

        $registerRoute->register(
            new RequestDataBag($data),
            Generator::generateSalesChannelContext(),
            false
        );
    }

    #[TestDox('Rejects customer names exceeding the maximum allowed length of 255 characters')]
    public function testRegisterRejectsExcessiveNameLengths(): void
    {
        $violations = new ConstraintViolationList();
        $violations->add(new ConstraintViolation(
            'This value is too long. It should have 255 characters or less.',
            null,
            [],
            'root',
            'firstName',
            str_repeat('T', 256)
        ));

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->willReturn($violations);

        $registerRoute = $this->createRegisterRoute(dataValidator: $dataValidator);

        $tooLongFirstName = str_repeat('T', CustomerDefinition::MAX_LENGTH_FIRST_NAME + 1);
        $tooLongLastName = str_repeat('L', CustomerDefinition::MAX_LENGTH_LAST_NAME + 1);

        $data = $this->createRegistrationData([
            'firstName' => $tooLongFirstName,
            'lastName' => $tooLongLastName,
            'billingAddress' => [
                'firstName' => $tooLongFirstName,
                'lastName' => $tooLongLastName,
                'countryId' => Uuid::randomHex(),
            ],
        ]);

        static::expectException(ConstraintViolationException::class);
        $registerRoute->register(
            new RequestDataBag($data),
            Generator::generateSalesChannelContext(),
            false
        );
    }

    public function testRegisterPreservesShippingAddressSalutation(): void
    {
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new CustomerCollection([$customerEntity]));

        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->method('getDefinition')->willReturn(new CustomerDefinition());
        $customerRepository->method('search')->willReturn($result);
        $customerRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $create): EntityWrittenContainerEvent {
                static::assertCount(1, $create);
                static::assertCount(2, $create[0]['addresses']);
                $billingAddress = array_values(array_filter(
                    $create[0]['addresses'],
                    static fn (array $address): bool => $address['firstName'] === 'John'
                ))[0];
                $shippingAddress = array_values(array_filter(
                    $create[0]['addresses'],
                    static fn (array $address): bool => $address['firstName'] === 'Jane'
                ))[0];

                static::assertSame('billing-salutation', $billingAddress['salutationId']);
                static::assertSame('shipping-salutation', $shippingAddress['salutationId']);

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->willReturn(new ConstraintViolationList());

        $registerRoute = $this->createRegisterRoute(
            dataValidator: $dataValidator,
            customerRepository: $customerRepository
        );

        $registerRoute->register(
            new RequestDataBag($this->createRegistrationData([
                'salutationId' => 'billing-salutation',
                'shippingAddress' => [
                    'firstName' => 'Jane',
                    'lastName' => 'Doe',
                    'countryId' => Uuid::randomHex(),
                    'salutationId' => 'shipping-salutation',
                ],
            ])),
            Generator::generateSalesChannelContext(),
            false
        );
    }

    public function testRegisterTrimsMappedAddressStringFields(): void
    {
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(true);

        $result = new EntitySearchResult(
            CustomerDefinition::ENTITY_NAME,
            1,
            new CustomerCollection([$customerEntity]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->method('getDefinition')->willReturn(new CustomerDefinition());
        $customerRepository->method('search')->willReturn($result);
        $customerRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $create): EntityWrittenContainerEvent {
                static::assertCount(1, $create);
                static::assertCount(2, $create[0]['addresses']);

                $billingAddress = array_values(array_filter(
                    $create[0]['addresses'],
                    static fn (array $address): bool => $address['city'] === 'Berlin'
                ))[0];
                $shippingAddress = array_values(array_filter(
                    $create[0]['addresses'],
                    static fn (array $address): bool => $address['city'] === 'Hamburg'
                ))[0];

                static::assertSame('Dr.', $billingAddress['title']);
                static::assertSame('Max', $billingAddress['firstName']);
                static::assertSame('Mustermann', $billingAddress['lastName']);
                static::assertSame('Main Street 1', $billingAddress['street']);
                static::assertSame('12345', $billingAddress['zipcode']);
                static::assertSame('Shopware', $billingAddress['company']);
                static::assertSame('Core', $billingAddress['department']);
                static::assertSame('123456', $billingAddress['phoneNumber']);
                static::assertSame('Line 1', $billingAddress['additionalAddressLine1']);
                static::assertSame('Line 2', $billingAddress['additionalAddressLine2']);
                static::assertSame(['note' => '  keep custom field whitespace  '], $billingAddress['customFields']);

                static::assertSame('Ms.', $shippingAddress['title']);
                static::assertSame('Jane', $shippingAddress['firstName']);
                static::assertSame('Doe', $shippingAddress['lastName']);
                static::assertSame('Side Street 2', $shippingAddress['street']);
                static::assertSame('54321', $shippingAddress['zipcode']);
                static::assertSame('Shopware Storefront', $shippingAddress['company']);
                static::assertSame('Design', $shippingAddress['department']);
                static::assertSame('654321', $shippingAddress['phoneNumber']);
                static::assertSame('Shipping Line 1', $shippingAddress['additionalAddressLine1']);
                static::assertSame('Shipping Line 2', $shippingAddress['additionalAddressLine2']);

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });

        $dataValidator = static::createStub(DataValidator::class);
        $dataValidator
            ->method('getViolations')
            ->willReturn(new ConstraintViolationList());

        $addressValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $addressValidationFactory
            ->method('create')
            ->willReturnCallback(static fn (): DataValidationDefinition => new DataValidationDefinition('address.create'));

        $customFieldMapper = new StoreApiCustomFieldMapper(static::createStub(Connection::class), [
            CustomerAddressDefinition::ENTITY_NAME => [
                ['name' => 'note', 'type' => 'text'],
            ],
        ]);

        $registerRoute = $this->createRegisterRoute(
            dataValidator: $dataValidator,
            addressValidationFactory: $addressValidationFactory,
            customFieldMapper: $customFieldMapper,
            customerRepository: $customerRepository
        );

        $registerRoute->register(
            new RequestDataBag($this->createRegistrationData([
                'guest' => true,
                'title' => '  Dr.  ',
                'firstName' => "\nMax\t",
                'lastName' => "\rMustermann ",
                'billingAddress' => [
                    'countryId' => Uuid::randomHex(),
                    'street' => "\t Main Street 1 \n",
                    'zipcode' => '  12345  ',
                    'city' => "\rBerlin\n",
                    'company' => "\tShopware ",
                    'department' => "\nCore        ",
                    'phoneNumber' => "\t123456\n",
                    'additionalAddressLine1' => "\nLine 1 ",
                    'additionalAddressLine2' => "\tLine 2\r",
                    'customFields' => [
                        'note' => '  keep custom field whitespace  ',
                    ],
                ],
                'shippingAddress' => [
                    'title' => "\nMs.\t",
                    'firstName' => "\tJane ",
                    'lastName' => "          Doe\n",
                    'countryId' => Uuid::randomHex(),
                    'street' => "\nSide Street 2           ",
                    'zipcode' => "\t54321\n",
                    'city' => "\nHamburg\r",
                    'company' => "\tShopware Storefront\n",
                    'department' => '    Design    ',
                    'phoneNumber' => "\n654321 ",
                    'additionalAddressLine1' => " Shipping Line 1\n",
                    'additionalAddressLine2' => "\rShipping Line 2 ",
                ],
            ])),
            Generator::generateSalesChannelContext(),
            false
        );
    }

    public function testUpdatesNewsletterSalesChannelIdsBeforeCustomerIsLoaded(): void
    {
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);

        $result = new EntitySearchResult(
            CustomerDefinition::ENTITY_NAME,
            1,
            new CustomerCollection([$customerEntity]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $createdCustomerId = null;
        $calls = [];

        $customerRepository = $this->createMock(EntityRepository::class);
        $customerRepository->method('getDefinition')->willReturn(new CustomerDefinition());
        $customerRepository
            ->expects($this->once())
            ->method('create')
            ->willReturnCallback(static function (array $create) use (&$createdCustomerId, &$calls): EntityWrittenContainerEvent {
                $calls[] = 'create';
                $createdCustomerId = $create[0]['id'];

                return new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([]), []);
            });
        $customerRepository
            ->expects($this->once())
            ->method('search')
            ->willReturnCallback(static function () use (&$calls, $result): EntitySearchResult {
                static::assertSame(['create', 'update'], $calls);

                return $result;
            });

        $customerNewsletterSalesChannelsUpdater = $this->createMock(CustomerNewsletterSalesChannelsUpdater::class);
        $customerNewsletterSalesChannelsUpdater
            ->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (array $ids, bool $reverseUpdate) use (&$createdCustomerId, &$calls): void {
                $calls[] = 'update';

                static::assertNotNull($createdCustomerId);
                static::assertSame([$createdCustomerId], $ids);
                static::assertTrue($reverseUpdate);
            });

        $registerRoute = $this->createRegisterRoute(
            customerRepository: $customerRepository,
            customerNewsletterSalesChannelsUpdater: $customerNewsletterSalesChannelsUpdater
        );

        $registerRoute->register(
            new RequestDataBag($this->createRegistrationData()),
            Generator::generateSalesChannelContext(),
            false
        );
    }

    /**
     * @param array<string, bool> $doubleOptInConfig
     */
    #[DataProvider('storefrontUrlValidationProvider')]
    public function testStorefrontUrlIsOnlyValidatedWhenDoubleOptInIsEnabled(
        array $doubleOptInConfig,
        bool $isGuest,
        bool $expectedToBeValidated
    ): void {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => array_merge([
                'core.loginRegistration.passwordMinLength' => '8',
            ], $doubleOptInConfig),
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $properties = $this->captureValidatedProperties($systemConfigService, $isGuest);

        static::assertSame($expectedToBeValidated, \array_key_exists('storefrontUrl', $properties));
    }

    /**
     * @return iterable<string, array{array<string, bool>, bool, bool}>
     */
    public static function storefrontUrlValidationProvider(): iterable
    {
        yield 'customer, double opt-in disabled' => [[], false, false];
        yield 'customer, double opt-in enabled' => [['core.loginRegistration.doubleOptInRegistration' => true], false, true];
        yield 'customer, only guest order double opt-in enabled' => [['core.loginRegistration.doubleOptInGuestOrder' => true], false, false];
        yield 'guest, double opt-in disabled' => [[], true, false];
        yield 'guest, guest order double opt-in enabled' => [['core.loginRegistration.doubleOptInGuestOrder' => true], true, true];
        yield 'guest, only registration double opt-in enabled' => [['core.loginRegistration.doubleOptInRegistration' => true], true, false];
    }

    #[TestDox('storefrontUrl stays unvalidated for callers opting out, even with double opt-in enabled')]
    public function testStorefrontUrlValidationCanStillBeSkippedByCaller(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.passwordMinLength' => '8',
                'core.loginRegistration.doubleOptInRegistration' => true,
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $properties = $this->captureValidatedProperties($systemConfigService, false, false);

        static::assertArrayNotHasKey('storefrontUrl', $properties);
    }

    #[TestDox('a sales channel without domains offers no valid choice, which is why the constraint must be conditional')]
    public function testStorefrontUrlChoicesAreEmptyWithoutSalesChannelDomains(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.passwordMinLength' => '8',
                'core.loginRegistration.doubleOptInRegistration' => true,
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);

        $properties = $this->captureValidatedProperties($systemConfigService, false);

        static::assertArrayHasKey('storefrontUrl', $properties);
        static::assertInstanceOf(NotBlank::class, $properties['storefrontUrl'][0]);
        static::assertInstanceOf(Choice::class, $properties['storefrontUrl'][1]);
        static::assertSame([], $properties['storefrontUrl'][1]->choices);
    }

    public function testPublishesExtension(): void
    {
        $data = new RequestDataBag();
        $context = Generator::generateSalesChannelContext();
        $additionalValidationDefinitions = new DataValidationDefinition();
        $response = new CustomerResponse(new CustomerEntity());

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('register-route.register.pre', static function (RegisterRouteExtension $extension) use ($data, $context, $additionalValidationDefinitions, $response): void {
            static::assertSame(['data' => $data, 'context' => $context, 'validateStorefrontUrl' => true, 'additionalValidationDefinitions' => $additionalValidationDefinitions], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new RegisterRoute(
            static::createStub(EventDispatcherInterface::class),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            static::createStub(DataValidator::class),
            static::createStub(DataValidationFactoryInterface::class),
            static::createStub(DataValidationFactoryInterface::class),
            static::createStub(SystemConfigService::class),
            static::createStub(EntityRepository::class),
            static::createStub(SalesChannelContextPersister::class),
            static::createStub(SalesChannelRepository::class),
            static::createStub(Connection::class),
            static::createStub(SalesChannelContextService::class),
            static::createStub(StoreApiCustomFieldMapper::class),
            static::createStub(EntityRepository::class),
            static::createStub(DataValidationFactoryInterface::class),
            static::createStub(DoubleOptInService::class),
            static::createStub(CustomerNewsletterSalesChannelsUpdater::class),
            static::createStub(ClockInterface::class),
            new CompanyAccountNameFields(static::createStub(SystemConfigService::class)),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->register($data, $context, true, $additionalValidationDefinitions));
    }

    /**
     * @return array<string, array<Constraint>>
     */
    private function captureValidatedProperties(
        StaticSystemConfigService $systemConfigService,
        bool $isGuest,
        bool $validateStorefrontUrl = true
    ): array {
        $definition = null;

        $dataValidator = $this->createMock(DataValidator::class);
        $dataValidator
            ->expects($this->once())
            ->method('getViolations')
            ->willReturnCallback(static function (array $data, DataValidationDefinition $used) use (&$definition): ConstraintViolationList {
                $definition = $used;

                return new ConstraintViolationList();
            });

        $accountValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $accountValidationFactory->method('create')->willReturnCallback(static fn (): DataValidationDefinition => new DataValidationDefinition());

        $registerRoute = $this->createRegisterRoute(
            dataValidator: $dataValidator,
            systemConfigService: $systemConfigService,
            accountValidationFactory: $accountValidationFactory,
            doubleOptInService: new DoubleOptInService(
                static::createStub(EntityRepository::class),
                new EventDispatcher(),
                $systemConfigService,
                static::createStub(EntityRepository::class),
                new NativeClock(),
            ),
        );

        $salesChannelContext = Generator::generateSalesChannelContext();
        $salesChannelContext->getSalesChannel()->setDomains(new SalesChannelDomainCollection());

        $registerRoute->register(
            new RequestDataBag($this->createRegistrationData([
                'guest' => $isGuest,
                'storefrontUrl' => 'https://example.com',
            ])),
            $salesChannelContext,
            $validateStorefrontUrl
        );

        static::assertInstanceOf(DataValidationDefinition::class, $definition);

        return $definition->getProperties();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, list<BuildValidationEvent>>
     */
    private function registerCollectingAddressValidationEvents(array $data): array
    {
        $addressValidationFactory = static::createStub(DataValidationFactoryInterface::class);
        $addressValidationFactory
            ->method('create')
            ->willReturnCallback(static fn (): DataValidationDefinition => new DataValidationDefinition('address.create'));

        $events = [
            'framework.validation.address.create' => [],
            'framework.validation.address.create.billing' => [],
            'framework.validation.address.create.shipping' => [],
        ];

        $eventDispatcher = new EventDispatcher();
        foreach (array_keys($events) as $eventName) {
            $eventDispatcher->addListener($eventName, static function (BuildValidationEvent $event) use (&$events, $eventName): void {
                $events[$eventName][] = $event;
            });
        }

        $register = $this->createRegisterRoute(
            eventDispatcher: $eventDispatcher,
            addressValidationFactory: $addressValidationFactory,
        );

        $register->register(new RequestDataBag($data), Generator::generateSalesChannelContext(), false);

        return $events;
    }

    /**
     * @return StaticEntityRepository<CustomerCollection>
     */
    private function createCustomerRepository(): StaticEntityRepository
    {
        $customerEntity = new CustomerEntity();
        $customerEntity->setDoubleOptInRegistration(false);
        $customerEntity->setId('customer-1');
        $customerEntity->setGuest(false);

        $repository = StaticEntityRepository::of(
            CustomerCollection::class,
            [new CustomerCollection([$customerEntity])],
            new CustomerDefinition()
        );

        return $repository;
    }

    /**
     * @param EntityRepository<SalutationCollection>|null $salutationRepository
     * @param EntityRepository<CustomerCollection>|StaticEntityRepository<CustomerCollection>|null $customerRepository
     * @param SalesChannelRepository<CountryCollection>|null $countryRepository
     */
    private function createRegisterRoute(
        ?DataValidator $dataValidator = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?DataValidationFactoryInterface $addressValidationFactory = null,
        ?StoreApiCustomFieldMapper $customFieldMapper = null,
        ?EntityRepository $salutationRepository = null,
        ?StaticSystemConfigService $systemConfigService = null,
        EntityRepository|StaticEntityRepository|null $customerRepository = null,
        ?DataValidationFactoryInterface $accountValidationFactory = null,
        ?CustomerNewsletterSalesChannelsUpdater $customerNewsletterSalesChannelsUpdater = null,
        ?DoubleOptInService $doubleOptInService = null,
        ?SalesChannelRepository $countryRepository = null,
    ): RegisterRoute {
        $dataValidator ??= static::createStub(DataValidator::class);
        $eventDispatcher ??= new EventDispatcher();
        $accountValidationFactory ??= static::createStub(DataValidationFactoryInterface::class);
        $addressValidationFactory ??= static::createStub(DataValidationFactoryInterface::class);
        $customFieldMapper ??= static::createStub(StoreApiCustomFieldMapper::class);
        $salutationRepository ??= static::createStub(EntityRepository::class);
        $systemConfigService ??= new StaticSystemConfigService([
            TestDefaults::SALES_CHANNEL => [
                'core.loginRegistration.passwordMinLength' => '8',
            ],
            'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel' => true,
        ]);
        $customerRepository ??= $this->createCustomerRepository();
        $customerNewsletterSalesChannelsUpdater ??= static::createStub(CustomerNewsletterSalesChannelsUpdater::class);
        $countryRepository ??= static::createStub(SalesChannelRepository::class);

        if ($doubleOptInService === null) {
            $doubleOptInService = static::createStub(DoubleOptInService::class);
            $doubleOptInService->method('mapCustomerDoubleOptInData')->willReturnArgument(0);
        }

        return new RegisterRoute(
            $eventDispatcher,
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $dataValidator,
            $accountValidationFactory,
            $addressValidationFactory,
            $systemConfigService,
            $customerRepository,
            static::createStub(SalesChannelContextPersister::class),
            $countryRepository,
            static::createStub(Connection::class),
            static::createStub(SalesChannelContextService::class),
            $customFieldMapper,
            $salutationRepository,
            static::createStub(DataValidationFactoryInterface::class),
            $doubleOptInService,
            $customerNewsletterSalesChannelsUpdater,
            new NativeClock(),
            new CompanyAccountNameFields($systemConfigService),
            new ExtensionDispatcher(new EventDispatcher()),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function captureRegistrationValidation(array $data): DataValidationDefinition
    {
        $captured = null;
        $dataValidator = static::createStub(DataValidator::class);
        $dataValidator
            ->method('getViolations')
            ->willReturnCallback(static function (array $input, DataValidationDefinition $definition) use (&$captured): ConstraintViolationList {
                $captured = $definition;

                return new ConstraintViolationList([
                    new ConstraintViolation('Stop after validation', null, [], null, '/email', null),
                ]);
            });

        $definitionFactory = static::createStub(DataValidationFactoryInterface::class);
        $definitionFactory
            ->method('create')
            ->willReturnCallback(static fn (): DataValidationDefinition => new DataValidationDefinition());

        $registerRoute = $this->createRegisterRoute(
            dataValidator: $dataValidator,
            addressValidationFactory: $definitionFactory,
            accountValidationFactory: $definitionFactory,
            systemConfigService: new StaticSystemConfigService([
                TestDefaults::SALES_CHANNEL => [
                    'core.loginRegistration.showAccountTypeSelection' => false,
                    'core.loginRegistration.passwordMinLength' => '8',
                ],
            ]),
        );

        // without a country the VAT ID check of company accounts stays out of the way
        $data = $this->createRegistrationData([...['billingAddress' => ['firstName' => 'John', 'lastName' => 'Doe']], ...$data]);

        try {
            $registerRoute->register(new RequestDataBag($data), Generator::generateSalesChannelContext(), false);
            static::fail('The stubbed violation should stop the registration.');
        } catch (ConstraintViolationException) {
        }

        static::assertInstanceOf(DataValidationDefinition::class, $captured);

        return $captured;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function createRegistrationData(array $overrides = []): array
    {
        return array_merge([
            'email' => 'test@example.com',
            'firstName' => 'John',
            'lastName' => 'Doe',
            'salutationId' => Uuid::randomHex(),
            'billingAddress' => [
                'firstName' => 'John',
                'lastName' => 'Doe',
                'countryId' => Uuid::randomHex(),
            ],
        ], $overrides);
    }
}
