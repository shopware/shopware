<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressDefinition;
use Shopware\Core\Checkout\Customer\Subscriber\AdminAddressZipCodeSubscriber;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerZipCode;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerZipCodeValidator;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\ContextSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\RowLoader;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AdminAddressZipCodeSubscriber::class)]
class AdminAddressZipCodeSubscriberTest extends TestCase
{
    private const COUNTRY_ID = '11111111111111111111111111111111';

    private StaticDefinitionInstanceRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new StaticDefinitionInstanceRegistry(
            [CustomerAddressDefinition::class, OrderAddressDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );
    }

    public function testSubscribedEvents(): void
    {
        static::assertSame(
            [PreWriteValidationEvent::class => 'validate'],
            AdminAddressZipCodeSubscriber::getSubscribedEvents(),
        );
    }

    public function testRejectsInvalidDefaultPatternForOrderAddress(): void
    {
        $event = $this->createEvent([
            $this->createInsert(OrderAddressDefinition::ENTITY_NAME, $this->createAddressPayload('123')),
        ]);

        $this->validate($this->createSubscriber(['checkPostalCodePattern' => true]), $event);

        $this->assertSingleZipViolation($event, CustomerZipCode::ZIP_CODE_INVALID, '/0/zipcode');
    }

    public function testRejectsInvalidAdvancedPatternForCustomerAddress(): void
    {
        $event = $this->createEvent([
            $this->createInsert(CustomerAddressDefinition::ENTITY_NAME, $this->createAddressPayload('12345'), path: '/2'),
        ]);

        $this->validate($this->createSubscriber([
            'checkPostalCodePattern' => true,
            'checkAdvancedPostalCodePattern' => true,
            'advancedPostalCodePattern' => '\\d{4}[A-Z]{2}',
        ]), $event);

        $this->assertSingleZipViolation($event, CustomerZipCode::ZIP_CODE_INVALID, '/2/zipcode');
    }

    /**
     * @param array<string, mixed> $countrySettings
     */
    #[DataProvider('acceptedPatternProvider')]
    public function testAcceptsValidAndDisabledPatterns(array $countrySettings, string $zipcode): void
    {
        $event = $this->createEvent([
            $this->createInsert(CustomerAddressDefinition::ENTITY_NAME, $this->createAddressPayload($zipcode)),
        ]);

        $this->validate($this->createSubscriber($countrySettings), $event);

        $this->assertNoViolations($event);
    }

    #[DataProvider('changedAddressProvider')]
    public function testValidatesResultingCountryAndZipcodeOnUpdate(string $changedField): void
    {
        $addressId = Uuid::randomHex();
        $countryId = Uuid::fromHexToBytes(self::COUNTRY_ID);
        $payload = $changedField === 'zipcode' ? ['zipcode' => '123'] : ['country_id' => $countryId];
        $storedZipcode = $changedField === 'zipcode' ? '12345' : '123';

        $event = $this->createEvent([
            $this->createUpdate(CustomerAddressDefinition::ENTITY_NAME, $addressId, $payload),
        ]);
        $subscriber = $this->createSubscriber(
            ['checkPostalCodePattern' => true],
            [[
                'id' => Uuid::fromHexToBytes($addressId),
                'country_id' => $countryId,
                'zipcode' => $storedZipcode,
            ]],
        );

        $this->validate($subscriber, $event);

        $this->assertSingleZipViolation($event, CustomerZipCode::ZIP_CODE_INVALID, '/0/zipcode');
    }

    public function testIgnoresUpdatesUnrelatedToCountryOrZipcode(): void
    {
        $addressId = Uuid::randomHex();
        $event = $this->createEvent([
            $this->createUpdate(CustomerAddressDefinition::ENTITY_NAME, $addressId, ['city' => 'New city']),
        ]);
        $subscriber = $this->createSubscriber(
            ['checkPostalCodePattern' => true],
            [[
                'id' => Uuid::fromHexToBytes($addressId),
                'country_id' => Uuid::fromHexToBytes(self::COUNTRY_ID),
                'zipcode' => 'invalid',
            ]],
        );

        $this->validate($subscriber, $event);

        $this->assertNoViolations($event);
    }

    public function testRejectsEmptyOptionalZipcodeWhenPatternIsEnabled(): void
    {
        $event = $this->createEvent([
            $this->createInsert(CustomerAddressDefinition::ENTITY_NAME, $this->createAddressPayload(null)),
        ]);

        $this->validate($this->createSubscriber(['checkPostalCodePattern' => true]), $event);

        $this->assertSingleZipViolation($event, CustomerZipCode::ZIP_CODE_INVALID, '/0/zipcode');
    }

    public function testRejectsBlankZipcodeWhenCountryRequiresIt(): void
    {
        $event = $this->createEvent([
            $this->createInsert(CustomerAddressDefinition::ENTITY_NAME, $this->createAddressPayload(null)),
        ]);

        $this->validate($this->createSubscriber(['postalCodeRequired' => true]), $event);

        $this->assertSingleZipViolation($event, NotBlank::IS_BLANK_ERROR, '/0/zipcode');
    }

    public function testIgnoresNonAdminApiWrites(): void
    {
        $event = $this->createEvent(
            [$this->createInsert(CustomerAddressDefinition::ENTITY_NAME, $this->createAddressPayload('123'))],
            new SystemSource(),
        );

        $this->validate($this->createSubscriber(['checkPostalCodePattern' => true]), $event);

        $this->assertNoViolations($event);
    }

    #[DataProvider('indirectWriteScopeProvider')]
    public function testIgnoresIndirectWritesOfAnAdminUser(string $scope): void
    {
        $event = $this->createEvent([
            $this->createInsert(OrderAddressDefinition::ENTITY_NAME, $this->createAddressPayload('123')),
        ]);

        $this->validate($this->createSubscriber(['checkPostalCodePattern' => true]), $event, $scope);

        $this->assertNoViolations($event);
    }

    public function testIgnoresCountryThatIsNotStoredYet(): void
    {
        $event = $this->createEvent([
            $this->createInsert(CustomerAddressDefinition::ENTITY_NAME, $this->createAddressPayload('123')),
        ]);

        $this->validate($this->createSubscriber(countries: new CountryCollection()), $event);

        $this->assertNoViolations($event);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function acceptedPatternProvider(): iterable
    {
        yield 'valid default pattern' => [['checkPostalCodePattern' => true], '12345'];
        yield 'valid advanced pattern' => [[
            'checkPostalCodePattern' => true,
            'checkAdvancedPostalCodePattern' => true,
            'advancedPostalCodePattern' => '\\d{4}[A-Z]{2}',
        ], '1234AB'];
        yield 'disabled pattern' => [['checkPostalCodePattern' => false], 'invalid'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changedAddressProvider(): iterable
    {
        yield 'changed ZIP uses stored country' => ['zipcode'];
        yield 'changed country uses stored ZIP' => ['country_id'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function indirectWriteScopeProvider(): iterable
    {
        yield 'order version' => [Context::SYSTEM_SCOPE];
        yield 'copied address or import' => [Context::USER_SCOPE];
    }

    private function validate(
        AdminAddressZipCodeSubscriber $subscriber,
        PreWriteValidationEvent $event,
        string $scope = Context::CRUD_API_SCOPE,
    ): void {
        $event->getContext()->scope($scope, static fn () => $subscriber->validate($event));
    }

    /**
     * @param array<string, mixed> $countrySettings
     * @param list<array<string, mixed>> $storedRows
     */
    private function createSubscriber(
        array $countrySettings = [],
        array $storedRows = [],
        ?CountryCollection $countries = null,
    ): AdminAddressZipCodeSubscriber {
        $country = new CountryEntity();
        $country->setId(self::COUNTRY_ID);
        $country->setIso('DE');
        $country->setDefaultPostalCodePattern('\\d{5}');
        $country->setPostalCodeRequired(false);
        $country->setCheckPostalCodePattern(false);
        $country->setCheckAdvancedPostalCodePattern(false);

        foreach ($countrySettings as $property => $value) {
            $country->assign([$property => $value]);
        }

        $countryRepository = new StaticEntityRepository([$countries ?? new CountryCollection([$country])]);
        $validatorFactory = new ConstraintValidatorFactory([
            CustomerZipCodeValidator::class => new CustomerZipCodeValidator($countryRepository),
        ]);
        $validator = Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory($validatorFactory)
            ->getValidator();

        $rowLoader = static::createStub(RowLoader::class);
        $rowLoader->method('load')->willReturn($storedRows);

        return new AdminAddressZipCodeSubscriber(new WriteOutcome($rowLoader), $validator);
    }

    /**
     * @param list<WriteCommand> $commands
     */
    private function createEvent(array $commands, ?ContextSource $source = null): PreWriteValidationEvent
    {
        $context = Context::createDefaultContext($source ?? new AdminApiSource(Uuid::randomHex()));

        return new PreWriteValidationEvent(WriteContext::createFromContext($context), $commands);
    }

    /**
     * @return array{country_id: string, zipcode: string|null}
     */
    private function createAddressPayload(?string $zipcode): array
    {
        return [
            'country_id' => Uuid::fromHexToBytes(self::COUNTRY_ID),
            'zipcode' => $zipcode,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createInsert(string $entityName, array $payload, string $path = '/0'): InsertCommand
    {
        $id = Uuid::randomBytes();

        return new InsertCommand(
            $this->getDefinition($entityName),
            $payload + ['id' => $id],
            ['id' => $id],
            new EntityExistence($entityName, ['id' => $id], false, false, false, []),
            $path,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createUpdate(string $entityName, string $id, array $payload): UpdateCommand
    {
        $primaryKey = ['id' => Uuid::fromHexToBytes($id)];

        return new UpdateCommand(
            $this->getDefinition($entityName),
            $payload,
            $primaryKey,
            new EntityExistence($entityName, $primaryKey, true, false, false, []),
            '/0',
        );
    }

    private function getDefinition(string $entityName): EntityDefinition
    {
        return $this->registry->getByEntityName($entityName);
    }

    private function assertSingleZipViolation(
        PreWriteValidationEvent $event,
        string $expectedCode,
        string $expectedPath,
    ): void {
        $exceptions = $event->getExceptions()->getExceptions();
        static::assertCount(1, $exceptions);
        $exception = $exceptions[0];
        static::assertInstanceOf(WriteConstraintViolationException::class, $exception);
        static::assertCount(1, $exception->getViolations());

        $violation = $exception->getViolations()->get(0);
        static::assertSame($expectedCode, $violation->getCode());
        static::assertSame($expectedPath, $violation->getPropertyPath());
    }

    private function assertNoViolations(PreWriteValidationEvent $event): void
    {
        static::assertCount(0, $event->getExceptions()->getExceptions());
    }
}
