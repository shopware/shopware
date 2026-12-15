<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\AllowEmptyString;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\AllowHtml;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Choice;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Flag;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\StringFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\Constraints\Choice as ChoiceConstraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Context\ExecutionContextFactory;
use Symfony\Component\Validator\Mapping\Factory\BlackHoleMetadataFactory;
use Symfony\Component\Validator\Validator\RecursiveValidator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StringFieldSerializer::class)]
#[Group('FieldSerializer')]
#[Group('DAL')]
class StringFieldSerializerTest extends TestCase
{
    private StringFieldSerializer $serializer;

    private DefinitionInstanceRegistry $definitionInstanceRegistry;

    private RecursiveValidator $validator;

    protected function setUp(): void
    {
        $this->definitionInstanceRegistry = static::createStub(DefinitionInstanceRegistry::class);
        $this->validator = new RecursiveValidator(
            new ExecutionContextFactory(static::createStub(TranslatorInterface::class)),
            new BlackHoleMetadataFactory(),
            new ConstraintValidatorFactory()
        );

        $this->serializer = new StringFieldSerializer(
            $this->validator,
            $this->definitionInstanceRegistry,
            new HtmlSanitizer(cacheEnabled: false)
        );
    }

    public function testChoiceIsNonStrictByDefault(): void
    {
        $field = (new StringField('test', 'test'))->addFlags(new Choice(['a', 'b']));
        $field->compile($this->definitionInstanceRegistry);

        $existence = EntityExistence::createEmpty();
        $kv = new KeyValuePair('test', 'c', true);

        $encoded = iterator_to_array($this->serializer->encode($field, $existence, $kv, $this->createWriteParameterBag()));

        static::assertSame(['test' => 'c'], $encoded);
    }

    public function testChoiceStrictAcceptsValidValue(): void
    {
        $field = (new StringField('test', 'test'))->addFlags(new Choice(['a', 'b'], strict: true));
        $field->compile($this->definitionInstanceRegistry);

        $existence = EntityExistence::createEmpty();
        $kv = new KeyValuePair('test', 'a', true);

        $encoded = iterator_to_array($this->serializer->encode($field, $existence, $kv, $this->createWriteParameterBag()));

        static::assertSame(['test' => 'a'], $encoded);
    }

    public function testChoiceStrictRejectsInvalidValue(): void
    {
        $field = (new StringField('test', 'test'))->addFlags(new Choice(['a', 'b'], strict: true));
        $field->compile($this->definitionInstanceRegistry);

        $existence = EntityExistence::createEmpty();
        $kv = new KeyValuePair('test', 'c', true);

        WriteViolations::assertRejectedAt(['/test' => ChoiceConstraint::NO_SUCH_CHOICE_ERROR], fn (): array => iterator_to_array($this->serializer->encode($field, $existence, $kv, $this->createWriteParameterBag())));
    }

    /**
     * @param list<Flag> $flags
     */
    #[DataProvider('requiredValueProvider')]
    public function testRequiredFieldsRejectMissingAndBlankValues(?string $input, array $flags, string $expectedCode): void
    {
        $field = $this->createField($flags);

        // Create case
        WriteViolations::assertRejectedAt(['/name' => $expectedCode], fn (): array => $this->encodeValue($field, $input));

        // Update case
        WriteViolations::assertRejectedAt(['/name' => $expectedCode], fn (): array => $this->encodeValue($field, $input, exists: true));
    }

    /**
     * @return iterable<string, array{?string, list<Flag>, string}>
     */
    public static function requiredValueProvider(): iterable
    {
        yield 'required field rejects null' => [null, [new Required()], NotBlank::IS_BLANK_ERROR];
        yield 'required field rejects null even when empty string is allowed' => [null, [new Required(), new AllowEmptyString()], NotNull::IS_NULL_ERROR];
        yield 'required field rejects empty string' => ['', [new Required()], NotBlank::IS_BLANK_ERROR];
        yield 'required field rejects whitespace-only value' => [' ', [new Required()], NotBlank::IS_BLANK_ERROR];
        yield 'required field rejects HTML-only content after stripping tags' => ['<test>', [new Required()], NotBlank::IS_BLANK_ERROR];
    }

    #[DataProvider('optionalBlankValueProvider')]
    public function testOptionalFieldsNormalizeBlankValuesToNull(?string $input): void
    {
        $field = $this->createField();

        // Create case
        static::assertSame(['name' => null], $this->encodeValue($field, $input));

        // Update case
        static::assertSame(['name' => null], $this->encodeValue($field, $input, exists: true));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function optionalBlankValueProvider(): iterable
    {
        yield 'optional field normalizes null to null' => [null];
        yield 'optional field normalizes empty string to null' => [''];
        yield 'optional field normalizes whitespace-only value to null' => [' '];
    }

    /**
     * @param list<Flag> $flags
     */
    #[DataProvider('allowedEmptyValueProvider')]
    public function testAllowedEmptyValuesArePreserved(string $input, string $expected, array $flags): void
    {
        $field = $this->createField($flags);

        // Create case
        static::assertSame(['name' => $expected], $this->encodeValue($field, $input));

        // Update case
        static::assertSame(['name' => $expected], $this->encodeValue($field, $input, exists: true));
    }

    /**
     * @return iterable<string, array{string, string, list<Flag>}>
     */
    public static function allowedEmptyValueProvider(): iterable
    {
        yield 'allow empty preserves whitespace-only value' => [' ', ' ', [new AllowEmptyString()]];
        yield 'required field with allow empty preserves empty string' => ['', '', [new Required(), new AllowEmptyString()]];
    }

    public function testMaxLengthViolationThrowsConstraintViolation(): void
    {
        $field = $this->createField(maxLength: 5);

        // Create case
        WriteViolations::assertRejectedAt(['/name' => Length::TOO_LONG_ERROR], fn (): array => $this->encodeValue($field, '123456789'));

        // Update case
        WriteViolations::assertRejectedAt(['/name' => Length::TOO_LONG_ERROR], fn (): array => $this->encodeValue($field, '123456789', exists: true));
    }

    public function testNonStringValueThrowsConstraintViolation(): void
    {
        $field = $this->createField([new Required()]);

        // Create case
        WriteViolations::assertRejectedAt(['/name' => Type::INVALID_TYPE_ERROR], fn (): array => $this->encodeValue($field, true));

        // Update case
        WriteViolations::assertRejectedAt(['/name' => Type::INVALID_TYPE_ERROR], fn (): array => $this->encodeValue($field, true, exists: true));
    }

    /**
     * @param list<Flag> $flags
     */
    #[DataProvider('stringValueProvider')]
    public function testStringValuesAreEncoded(string $input, string $expected, array $flags): void
    {
        $field = $this->createField($flags);

        // Create case
        static::assertSame(['name' => $expected], $this->encodeValue($field, $input));

        // Update case
        static::assertSame(['name' => $expected], $this->encodeValue($field, $input, exists: true));
    }

    /**
     * @return iterable<string, array{string, string, list<Flag>}>
     */
    public static function stringValueProvider(): iterable
    {
        yield 'string is passed through' => ['test12-B', 'test12-B', [new Required()]];
        yield 'HTML is kept when sanitizing is disabled' => ['<test>', '<test>', [new Required(), new AllowHtml(false)]];
        yield 'sanitized HTML strips script tag' => ['<script></script>test12-B', 'test12-B', [new Required(), new AllowHtml()]];
        yield 'a "<" that does not start a tag survives on a plain text field' => ['I <3 Kisses', 'I <3 Kisses', [new Required()]];
        yield 'script content is dropped instead of leaking as text on a plain text field' => ['<script>alert(1)</script>x', 'x', [new Required()]];
    }

    /**
     * @param list<Flag> $flags
     */
    private function createField(array $flags = [], ?int $maxLength = null): StringField
    {
        $field = new StringField('name', 'name', $maxLength ?? 255);
        $field->addFlags(...$flags);

        return $field;
    }

    /**
     * @return array<string, string|null>
     */
    private function encodeValue(StringField $field, bool|string|null $value, bool $exists = false): array
    {
        $existence = new EntityExistence(null, [], $exists, false, false, []);
        $kv = new KeyValuePair('name', $value, true);

        return iterator_to_array($this->serializer->encode($field, $existence, $kv, $this->createWriteParameterBag()));
    }

    private function createWriteParameterBag(): WriteParameterBag
    {
        return new WriteParameterBag(
            new ProductDefinition(),
            WriteContext::createFromContext(Context::createDefaultContext()),
            '',
            new WriteCommandQueue()
        );
    }
}
