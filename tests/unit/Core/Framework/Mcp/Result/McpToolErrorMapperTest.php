<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Result;

use Doctrine\DBAL\Driver\PDO\Exception as PdoException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Checkout\Shipping\ShippingException;
use Shopware\Core\Content\ImportExport\ImportExportException;
use Shopware\Core\Content\Product\Exception\DuplicateProductNumberException;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidForeignKeyReferenceException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\UnexpectedFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolation;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolationException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException as RequestConstraintViolationException;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\System\Currency\CurrencyException;
use Shopware\Core\System\CustomField\CustomFieldDefinition;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpToolErrorMapper::class)]
class McpToolErrorMapperTest extends TestCase
{
    public function testAValidationFailureNamesTheRecordAndTheField(): void
    {
        $error = $this->mapper()->map($this->writeException($this->violation('/1/price/0/gross', 'This value should be positive.')));

        static::assertSame(McpToolError::VALIDATION_FAILED, $error->code);
        static::assertSame('/price/0/gross', $error->pointer);
        static::assertSame(1, $error->recordIndex);
        static::assertSame('record 1, /price/0/gross: This value should be positive.', $error->message);
        static::assertSame([], $error->details);
    }

    public function testABlankValueIsAMissingRequiredField(): void
    {
        $error = $this->mapper()->map($this->writeException($this->violation('/0/name', 'This value should not be blank.', NotBlank::IS_BLANK_ERROR)));

        static::assertSame(McpToolError::REQUIRED_FIELD_MISSING, $error->code);
        static::assertSame('/name', $error->pointer);
        static::assertSame(0, $error->recordIndex);
    }

    public function testAPathWithoutARecordIndexIsAPointerOnly(): void
    {
        $error = $this->mapper()->map($this->violation('/customFields/foo', 'Invalid.'));

        static::assertSame('/customFields/foo', $error->pointer);
        static::assertNull($error->recordIndex);
    }

    public function testAViolationOfTheWholeRecordHasNoPointer(): void
    {
        $error = $this->mapper()->map($this->violation('/2', 'Invalid record.'));

        static::assertNull($error->pointer);
        static::assertSame(2, $error->recordIndex);
        static::assertSame('record 2: Invalid record.', $error->message);
    }

    public function testAnUnexpectedFieldIsLocatedByItsPath(): void
    {
        $error = $this->mapper()->map((new WriteException())->add(new UnexpectedFieldException('/0/customFields/foo', 'foo')));

        static::assertSame(McpToolError::VALIDATION_FAILED, $error->code);
        static::assertSame('/customFields/foo', $error->pointer);
        static::assertSame(0, $error->recordIndex);
    }

    public function testAMissingReferenceNamesTheFieldWithoutTheSqlMessage(): void
    {
        $sql = 'SQLSTATE[23000]: Integrity constraint violation: 1452 Cannot add or update a child row: a foreign key constraint fails (`shopware`.`country_state`, CONSTRAINT `fk.country_state.country_id`)';
        $template = 'The field "{{ field }}" on "{{ entity }}" references a missing "{{ reference }}" entity or version. Original error: {{ originalMessage }}';
        $violation = new ConstraintViolation(
            'The field "countryId" on "country_state" references a missing "country" entity or version. Original error: ' . $sql,
            $template,
            ['{{ field }}' => 'countryId', '{{ entity }}' => 'country_state', '{{ reference }}' => 'country', '{{ originalMessage }}' => $sql],
            null,
            '/countryId',
            null,
            null,
            InvalidForeignKeyReferenceException::ERROR_CODE,
        );
        $exception = (new WriteException())->add(new InvalidForeignKeyReferenceException(new ConstraintViolationList([$violation]), '/0'));

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::REFERENCE_NOT_FOUND, $error->code);
        static::assertNull($error->pointer);
        static::assertNull($error->recordIndex);
        static::assertSame('The field "countryId" on "country_state" references a missing "country" entity or version.', $error->message);
        static::assertStringNotContainsString('SQLSTATE', $error->message);
    }

    public function testAMissingReferenceWithoutItsParametersHasAGenericMessage(): void
    {
        $violation = new ConstraintViolation('Original error: SQLSTATE[23000]', null, [], null, '/countryId', null, null, InvalidForeignKeyReferenceException::ERROR_CODE);
        $exception = (new WriteException())->add(new InvalidForeignKeyReferenceException(new ConstraintViolationList([$violation]), '/0'));

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::REFERENCE_NOT_FOUND, $error->code);
        static::assertSame('A referenced entity or version does not exist.', $error->message);
    }

    #[DataProvider('databaseConstraints')]
    public function testADatabaseConstraintIsDescribedByItsKindNotByTheSqlMessage(\Throwable $exception, string $code, ?string $pointer, string $message): void
    {
        $error = $this->mapper()->map((new WriteException())->add($exception));

        static::assertSame($code, $error->code);
        static::assertSame($pointer, $error->pointer);
        static::assertSame($message, $error->message);
    }

    /**
     * @return iterable<string, array{\Throwable, string, string|null, string}>
     */
    public static function databaseConstraints(): iterable
    {
        yield 'not null' => [
            new NotNullConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1048 Column \'product_number\' cannot be null', '23000', 1048), null),
            McpToolError::REQUIRED_FIELD_MISSING,
            null,
            'A value is required for the field "productNumber".',
        ];

        yield 'no default value' => [
            new NotNullConstraintViolationException(new PdoException('SQLSTATE[HY000]: General error: 1364 Field \'name\' doesn\'t have a default value', 'HY000', 1364), null),
            McpToolError::REQUIRED_FIELD_MISSING,
            null,
            'A value is required for the field "name".',
        ];

        yield 'not null without a column' => [
            new NotNullConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1048 unknown', '23000', 1048), null),
            McpToolError::REQUIRED_FIELD_MISSING,
            null,
            'A value is required.',
        ];

        yield 'unique key of MariaDB' => [
            new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'uniq.custom_field.name\'', '23000', 1062), null),
            McpToolError::DUPLICATE_VALUE,
            null,
            'A record with the same value of the field "name" on "custom_field" already exists.',
        ];

        yield 'unique key of MySQL' => [
            new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'custom_field.uniq.custom_field.name\'', '23000', 1062), null),
            McpToolError::DUPLICATE_VALUE,
            null,
            'A record with the same value of the field "name" on "custom_field" already exists.',
        ];

        yield 'unique key that names a column of no field' => [
            new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'uniq.custom_field.no_such_column\'', '23000', 1062), null),
            McpToolError::DUPLICATE_VALUE,
            null,
            'A record with the same value already exists.',
        ];

        yield 'unique key of an unknown entity' => [
            new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'uniq.no_such_entity.name\'', '23000', 1062), null),
            McpToolError::DUPLICATE_VALUE,
            null,
            'A record with the same value already exists.',
        ];

        yield 'unique key without a table' => [
            new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'uniq.technical_name\'', '23000', 1062), null),
            McpToolError::DUPLICATE_VALUE,
            null,
            'A record with the same value already exists.',
        ];

        yield 'unique key that names no field' => [
            new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'PRIMARY\'', '23000', 1062), null),
            McpToolError::DUPLICATE_VALUE,
            null,
            'A record with the same value already exists.',
        ];

        yield 'foreign key on write' => [
            new ForeignKeyConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1452 Cannot add or update a child row', '23000', 1452), null),
            McpToolError::REFERENCE_NOT_FOUND,
            null,
            'A referenced record does not exist.',
        ];

        yield 'foreign key on delete' => [
            new ForeignKeyConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1451 Cannot delete or update a parent row', '23000', 1451), null),
            McpToolError::DELETE_RESTRICTED,
            null,
            'The record is still referenced by other records.',
        ];

        yield 'other constraint' => [
            new ConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 3819 Check constraint \'secret\' is violated', '23000', 3819), null),
            McpToolError::WRITE_FAILED,
            null,
            'A database constraint was violated.',
        ];
    }

    public function testADuplicateValueOfANestedRecordHasNoPointerIntoTheWrittenRecord(): void
    {
        // A custom field set written with a custom field whose name exists already: the pointer would be `/name`
        // of the set, not `/customFields/0/name`, so the field is only named in the message.
        $exception = new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'uniq.custom_field.name\'', '23000', 1062), null);

        $error = $this->mapper()->map((new WriteException())->add($exception));

        static::assertSame(McpToolError::DUPLICATE_VALUE, $error->code);
        static::assertNull($error->pointer);
        static::assertNull($error->recordIndex);
        static::assertSame('A record with the same value of the field "name" on "custom_field" already exists.', $error->message);
    }

    #[DataProvider('databaseConstraintExceptions')]
    public function testADatabaseConstraintIsLoggedWithItsSqlMessage(\Throwable $exception): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(static::anything(), ['exception' => $exception]);

        $this->mapper($logger)->map((new WriteException())->add($exception));
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function databaseConstraintExceptions(): iterable
    {
        foreach (self::databaseConstraints() as $name => [$exception]) {
            yield $name => [$exception];
        }
    }

    public function testAMissingReferenceIsLoggedWithItsSqlMessage(): void
    {
        $violation = new ConstraintViolation('Original error: SQLSTATE[23000]', null, [], null, '/countryId', null, null, InvalidForeignKeyReferenceException::ERROR_CODE);
        $exception = new InvalidForeignKeyReferenceException(new ConstraintViolationList([$violation, $violation]), '/0');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(static::anything(), [
            'violations' => ['Original error: SQLSTATE[23000]', 'Original error: SQLSTATE[23000]'],
            'exception' => $exception,
        ]);

        $this->mapper($logger)->map((new WriteException())->add($exception));
    }

    public function testTheLogNamesTheToolThatFailed(): void
    {
        $exception = new \RuntimeException('Broken');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(static::anything(), ['name' => 'shopware-entity-upsert', 'exception' => $exception]);

        $this->mapper($logger)->map($exception, 'shopware-entity-upsert');
    }

    public function testTheLogOfADatabaseConstraintNamesTheToolThatFailed(): void
    {
        $exception = new UniqueConstraintViolationException(new PdoException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret\' for key \'PRIMARY\'', '23000', 1062), null);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(static::anything(), ['name' => 'shopware-entity-upsert', 'exception' => $exception]);

        $this->mapper($logger)->map((new WriteException())->add($exception), 'shopware-entity-upsert');
    }

    public function testAWriteProtectedEntityIsAMissingPrivilege(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method(static::anything());

        $error = $this->mapper($logger)->map(new AccessDeniedHttpException('Write access to entity "notification" are not allowed in scope "user".'));

        static::assertSame(McpToolError::MISSING_PRIVILEGE, $error->code);
        static::assertSame('Write access to entity "notification" are not allowed in scope "user".', $error->message);
        static::assertSame([], $error->details);
    }

    public function testAPrivilegeMissingForSeveralCommandsIsListedOnce(): void
    {
        $error = $this->mapper()->map(ApiException::missingPrivileges(['product_manufacturer:create', 'product_manufacturer:create', 'product:update']));

        static::assertSame('Missing privilege: product_manufacturer:create, product:update', $error->message);
        static::assertSame(['privileges' => ['product_manufacturer:create', 'product:update']], $error->details);
    }

    #[DataProvider('duplicatesOfTheDomain')]
    public function testADuplicateTheDalTurnsIntoAnExceptionOfItsDomainIsADuplicateValue(ShopwareHttpException $exception, string $message): void
    {
        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::DUPLICATE_VALUE, $error->code);
        static::assertSame($message, $error->message);
        static::assertSame(['errorCode' => $exception->getErrorCode()], $error->details);
    }

    /**
     * @return iterable<string, array{ShopwareHttpException, string}>
     */
    public static function duplicatesOfTheDomain(): iterable
    {
        $unique = static fn (string $key): UniqueConstraintViolationException => new UniqueConstraintViolationException(
            new PdoException(\sprintf('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'x\' for key \'%s\'', $key), '23000', 1062),
            null,
        );

        yield 'product number' => [new DuplicateProductNumberException('SW-1', $unique('uniq.product.product_number__version_id')), 'Product with number "SW-1" already exists.'];

        yield 'currency ISO code' => [CurrencyException::isoCodeNotUnique('EUR', $unique('currency.uniq.currency.iso_code')), 'The ISO code "EUR" is already in use.'];

        yield 'payment method technical name' => [PaymentException::duplicateTechnicalName('payment_cash'), 'The technical name "payment_cash" is not unique.'];

        yield 'shipping method technical name' => [ShippingException::duplicateTechnicalName('shipping_standard'), 'The technical name "shipping_standard" is not unique.'];

        yield 'import export profile technical name' => [ImportExportException::duplicateTechnicalName('default_product'), 'The technical name "default_product" is not unique.'];
    }

    public function testAViolationOfARecordNamedByItsIdHasNoPointer(): void
    {
        // The language validator runs after the write and names the language by its id, not by its index.
        $id = Uuid::randomHex();
        $exception = (new WriteException())->add(new WriteConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation('Root language ' . $id . ' requires a translation code', null, [], null, '/' . $id . '/translationCodeId', $id),
        ])));

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::VALIDATION_FAILED, $error->code);
        static::assertNull($error->pointer);
        static::assertNull($error->recordIndex);
        static::assertSame('Root language ' . $id . ' requires a translation code', $error->message);
    }

    public function testAPointerInsideARecordKeepsAnIdInItsPath(): void
    {
        $languageId = Uuid::randomHex();

        $error = $this->mapper()->map($this->violation('/0/translations/' . $languageId . '/name', 'Invalid.'));

        static::assertSame('/translations/' . $languageId . '/name', $error->pointer);
        static::assertSame(0, $error->recordIndex);
    }

    public function testAViolationOfARequestIsLocatedByItsPath(): void
    {
        $exception = new RequestConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, '/email', null, null, NotBlank::IS_BLANK_ERROR, new NotBlank()),
        ]), []);

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::REQUIRED_FIELD_MISSING, $error->code);
        static::assertSame('/email', $error->pointer);
        static::assertNull($error->recordIndex);
        static::assertSame('/email: This value should not be blank.', $error->message);
    }

    public function testSeveralViolationsOfARequestAreListed(): void
    {
        $exception = new RequestConstraintViolationException(new ConstraintViolationList([
            // A violation with its constraint is moved to the end, see RequestConstraintViolationException::mapErrorCodes().
            new ConstraintViolation('This value is not a valid email address.', null, [], null, '/email', null, null, Email::INVALID_FORMAT_ERROR, new Email()),
            new ConstraintViolation('Invalid request.', null, [], null, '', null),
        ]), []);

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::WRITE_FAILED, $error->code);
        static::assertSame([
            ['code' => McpToolError::VALIDATION_FAILED, 'message' => 'Invalid request.'],
            ['code' => McpToolError::VALIDATION_FAILED, 'message' => '/email: This value is not a valid email address.', 'pointer' => '/email'],
        ], $error->details['violations']);
    }

    public function testAValidationFailureIsNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method(static::anything());

        $this->mapper($logger)->map($this->writeException($this->violation('/0/name', 'This value should not be blank.', NotBlank::IS_BLANK_ERROR)));
    }

    public function testADeleteRestrictedByTheDalKeepsItsUsages(): void
    {
        $restriction = new RestrictDeleteViolation(['product' => [['id' => 'a'], ['id' => 'b']]]);

        $error = $this->mapper()->map(new RestrictDeleteViolationException(new TaxDefinition(), [$restriction]));

        static::assertSame(McpToolError::DELETE_RESTRICTED, $error->code);
        static::assertSame([['entityName' => 'product', 'count' => 2]], $error->details['usages']);
    }

    public function testSeveralFailuresAreListedWithTheirOwnCodes(): void
    {
        $exception = (new WriteException())
            ->add($this->violation('/0/name', 'This value should not be blank.', NotBlank::IS_BLANK_ERROR))
            ->add($this->violation('/2/taxRate', 'This value should be of type float.'));

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::WRITE_FAILED, $error->code);
        static::assertNull($error->pointer);
        static::assertNull($error->recordIndex);
        static::assertSame('2 errors while writing: 1. record 0, /name: This value should not be blank. 2. record 2, /taxRate: This value should be of type float.', $error->message);
        static::assertSame([
            ['code' => McpToolError::REQUIRED_FIELD_MISSING, 'message' => 'record 0, /name: This value should not be blank.', 'pointer' => '/name', 'recordIndex' => 0],
            ['code' => McpToolError::VALIDATION_FAILED, 'message' => 'record 2, /taxRate: This value should be of type float.', 'pointer' => '/taxRate', 'recordIndex' => 2],
        ], $error->details['violations']);
    }

    public function testSeveralFailuresKeepTheDetailsOfEachOne(): void
    {
        $exception = (new WriteException())
            ->add(new RestrictDeleteViolationException(new TaxDefinition(), [new RestrictDeleteViolation(['product' => [['id' => 'a']]])]))
            ->add($this->violation('/1/name', 'Invalid.'));

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::WRITE_FAILED, $error->code);
        static::assertArrayHasKey('usages', $error->details['violations'][0]);
        static::assertArrayNotHasKey('usages', $error->details['violations'][1]);
    }

    public function testABatchWithManyFailuresIsCapped(): void
    {
        $exception = new WriteException();
        for ($index = 0; $index < McpToolErrorMapper::MAX_VIOLATIONS + 5; ++$index) {
            $exception->add($this->violation('/' . $index . '/name', 'Invalid.'));
        }

        $error = $this->mapper()->map($exception);

        static::assertCount(McpToolErrorMapper::MAX_VIOLATIONS, $error->details['violations']);
        static::assertSame(McpToolErrorMapper::MAX_VIOLATIONS + 5, $error->details['totalViolations']);
    }

    public function testAClientErrorOfShopwareKeepsItsMessageAndErrorCode(): void
    {
        $exception = new class('The state "x" is not available.') extends ShopwareHttpException {
            public function getErrorCode(): string
            {
                return 'TEST__CLIENT_ERROR';
            }

            public function getStatusCode(): int
            {
                return Response::HTTP_CONFLICT;
            }
        };

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::TOOL_ERROR, $error->code);
        static::assertSame('The state "x" is not available.', $error->message);
        static::assertSame(['errorCode' => 'TEST__CLIENT_ERROR'], $error->details);
    }

    public function testAMissingPrivilegeOfTheDalIsAMissingPrivilegeWithoutTheRawJson(): void
    {
        $error = $this->mapper()->map(ApiException::missingPrivileges(['product:create', 'product:update']));

        static::assertSame(McpToolError::MISSING_PRIVILEGE, $error->code);
        static::assertSame('Missing privilege: product:create, product:update', $error->message);
        static::assertSame(['privileges' => ['product:create', 'product:update']], $error->details);
    }

    #[DataProvider('missingPrivilegesWithoutNames')]
    public function testAMissingPrivilegeWithoutNamedPrivilegesHasAGenericMessage(MissingPrivilegeException $exception): void
    {
        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::MISSING_PRIVILEGE, $error->code);
        static::assertSame('Missing privilege.', $error->message);
        static::assertSame([], $error->details);
    }

    /**
     * @return iterable<string, array{MissingPrivilegeException}>
     */
    public static function missingPrivilegesWithoutNames(): iterable
    {
        yield 'empty list' => [new MissingPrivilegeException([])];

        yield 'message that is no JSON' => [new class extends MissingPrivilegeException {
            public function __construct()
            {
                ShopwareHttpException::__construct('Missing privilege');
            }
        }];
    }

    public function testAFailedDryRunRollbackKeepsItsMessageAndLogsTheCause(): void
    {
        $cause = new \RuntimeException('SQLSTATE[HY000]: rollback failed on secret_table');
        $exception = McpException::dryRunRollbackFailed($cause, null);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(static::anything(), ['exception' => $exception]);

        $error = $this->mapper($logger)->map($exception);

        static::assertSame(McpToolError::INTERNAL_ERROR, $error->code);
        static::assertSame('Dry-run rollback failed: data may have been persisted.', $error->message);
        static::assertStringNotContainsString('secret_table', $error->message);
    }

    public function testAFailedDryRunRollbackAfterAFailedOperationLogsBothExceptions(): void
    {
        $operationException = new \RuntimeException('SQLSTATE[23000]: operation failed on secret_table');
        $exception = McpException::dryRunRollbackFailed(new \RuntimeException('SQLSTATE[HY000]: rollback failed'), $operationException);
        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error')->willReturnCallback(
            static function (string $message, array $context) use (&$logged): void {
                $logged[] = $context;
            }
        );

        $error = $this->mapper($logger)->map($exception, 'shopware-entity-upsert');

        static::assertSame([
            ['name' => 'shopware-entity-upsert', 'exception' => $exception],
            ['name' => 'shopware-entity-upsert', 'exception' => $operationException],
        ], $logged);
        static::assertSame(McpToolError::INTERNAL_ERROR, $error->code);
        static::assertSame('Dry-run rollback failed: data may have been persisted.', $error->message);
        static::assertStringNotContainsString('secret_table', $error->message);
    }

    public function testAnUnexpectedExceptionIsGenericAndLogged(): void
    {
        $exception = new ConnectionException(new PdoException('SQLSTATE[HY000] [2002] Connection refused to db.internal:3306', 'HY000', 2002), null);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(static::anything(), ['exception' => $exception]);

        $error = $this->mapper($logger)->map($exception);

        static::assertSame(McpToolError::INTERNAL_ERROR, $error->code);
        static::assertStringNotContainsString('db.internal', $error->message);
        static::assertStringNotContainsString('SQLSTATE', $error->message);
        static::assertSame([], $error->details);
    }

    public function testAnUnknownExceptionInsideAWriteIsGenericAndLogged(): void
    {
        $inner = new \RuntimeException('SQLSTATE[HY000]: secret table name');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $error = $this->mapper($logger)->map((new WriteException())->add($inner));

        static::assertSame(McpToolError::INTERNAL_ERROR, $error->code);
        static::assertStringNotContainsString('secret', $error->message);
    }

    public function testAShopwareExceptionWithSqlInItsMessageIsNotPassedThrough(): void
    {
        $exception = new class('Failed: SQLSTATE[42S02]: Base table or view not found') extends ShopwareHttpException {
            public function getErrorCode(): string
            {
                return 'TEST__SQL';
            }

            public function getStatusCode(): int
            {
                return Response::HTTP_BAD_REQUEST;
            }
        };

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::INTERNAL_ERROR, $error->code);
        static::assertStringNotContainsString('SQLSTATE', $error->message);
    }

    public function testAServerErrorOfShopwareIsGeneric(): void
    {
        $exception = new class('Broken invariant') extends ShopwareHttpException {
            public function getErrorCode(): string
            {
                return 'TEST__SERVER_ERROR';
            }
        };

        $error = $this->mapper()->map($exception);

        static::assertSame(McpToolError::INTERNAL_ERROR, $error->code);
        static::assertStringNotContainsString('Broken invariant', $error->message);
    }

    public function testCombineKeepsASingleErrorAndListsSeveral(): void
    {
        $mapper = $this->mapper();
        $single = $mapper->located('Unknown field.', McpToolError::UNKNOWN_FIELD, '/a', 2, ['suggestion' => 'b']);

        static::assertSame($single, $mapper->combine([$single]));
        static::assertSame('record 2, /a: Unknown field.', $single->message);
        static::assertSame(['suggestion' => 'b'], $single->details);

        $combined = $mapper->combine([$single, $mapper->located('Read-only.', McpToolError::READ_ONLY_FIELD, '/c', 3, ['reason' => 'timestamp', 'nested' => ['a' => 1]])]);

        static::assertSame(McpToolError::WRITE_FAILED, $combined->code);
        static::assertSame(
            [
                ['code' => 'unknown_field', 'message' => 'record 2, /a: Unknown field.', 'pointer' => '/a', 'recordIndex' => 2, 'suggestion' => 'b'],
                ['code' => 'read_only_field', 'message' => 'record 3, /c: Read-only.', 'pointer' => '/c', 'recordIndex' => 3, 'reason' => 'timestamp', 'nested' => ['a' => 1]],
            ],
            $combined->details['violations'],
        );
    }

    public function testAWriteThatHasItsOwnPathSchemeSuppliesWhereTheErrorHappened(): void
    {
        $error = $this->mapper()->map(
            $this->writeException(new WriteConstraintViolationException(new ConstraintViolationList([
                new ConstraintViolation('This value is not valid.', null, [], null, '/name', null, null, 'x'),
            ]), '/products/2')),
            locate: static fn (string $path): array => $path === '/products/2/name' ? [7, '/name', ['operation' => 'products']] : [null, $path, []],
        );

        static::assertSame(McpToolError::VALIDATION_FAILED, $error->code);
        static::assertSame('/name', $error->pointer);
        static::assertSame(7, $error->recordIndex);
        static::assertSame(['operation' => 'products'], $error->details);
        static::assertSame('operation "products", record 7, /name: This value is not valid.', $error->message);
    }

    public function testAnOperationOfAnErrorIsKeptInTheViolationsOfSeveralErrors(): void
    {
        $mapper = $this->mapper();

        $error = $mapper->combine([
            $mapper->located('is wrong', McpToolError::VALIDATION_FAILED, '/a', 1, ['operation' => 'first']),
            $mapper->located('is wrong too', McpToolError::VALIDATION_FAILED, '/b', 2),
        ]);

        static::assertSame(McpToolError::WRITE_FAILED, $error->code);
        static::assertSame([
            ['code' => 'validation_failed', 'message' => 'operation "first", record 1, /a: is wrong', 'pointer' => '/a', 'recordIndex' => 1, 'operation' => 'first'],
            ['code' => 'validation_failed', 'message' => 'record 2, /b: is wrong too', 'pointer' => '/b', 'recordIndex' => 2],
        ], $error->details['violations']);
    }

    private function mapper(?LoggerInterface $logger = null): McpToolErrorMapper
    {
        return new McpToolErrorMapper($logger ?? static::createStub(LoggerInterface::class), $this->registry());
    }

    private function registry(): StaticDefinitionInstanceRegistry
    {
        return new StaticDefinitionInstanceRegistry(
            [CustomFieldDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );
    }

    private function violation(string $path, string $message, ?string $code = null): WriteConstraintViolationException
    {
        return new WriteConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation($message, $message, [], null, $path, null, null, $code),
        ]));
    }

    private function writeException(\Throwable $inner): WriteException
    {
        return (new WriteException())->add($inner);
    }
}
