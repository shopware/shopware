<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Test\Integration\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PasswordField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\PasswordFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Test\Integration\DataAbstractionLayer\LowCostPasswordFieldSerializer;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 *
 * Integration test helpers are excluded from the coverage source, so this test covers nothing.
 */
#[Package('framework')]
#[CoversNothing]
class LowCostPasswordFieldSerializerTest extends TestCase
{
    private LowCostPasswordFieldSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new LowCostPasswordFieldSerializer(new PasswordFieldSerializer(
            Validation::createValidator(),
            static::createStub(DefinitionInstanceRegistry::class),
            new StaticSystemConfigService(['core.loginRegistration.passwordMinLength' => 8]),
        ));
    }

    #[TestDox('A plain password is hashed at the lowest bcrypt cost')]
    public function testAPlainPasswordIsHashedAtTheLowestCost(): void
    {
        $hash = $this->encode(new PasswordField('password', 'password'), 'shopware');

        static::assertIsString($hash);
        static::assertSame(['cost' => 4], password_get_info($hash)['options']);
        static::assertTrue(password_verify('shopware', $hash));
    }

    #[TestDox('The hash options of a field are kept')]
    public function testTheHashOptionsOfAFieldAreKept(): void
    {
        // @phpstan-ignore argument.type (the declared type does not fit the named options of password_hash())
        $field = new PasswordField('password', 'password', \PASSWORD_BCRYPT, ['cost' => 5]);

        $hash = $this->encode($field, 'shopware');

        static::assertIsString($hash);
        static::assertSame(['cost' => 5], password_get_info($hash)['options']);
    }

    #[TestDox('The minimum length of the field still applies')]
    public function testTheMinimumLengthOfTheFieldStillApplies(): void
    {
        $field = new PasswordField('password', 'password', \PASSWORD_DEFAULT, [], PasswordField::FOR_CUSTOMER);

        try {
            $this->encode($field, 'short');

            static::fail(WriteConstraintViolationException::class . ' not thrown.');
        } catch (WriteConstraintViolationException $exception) {
            static::assertCount(1, $exception->getViolations()->findByCodes(Length::TOO_SHORT_ERROR));
        }
    }

    #[TestDox('A required password field stays required')]
    public function testARequiredPasswordFieldStaysRequired(): void
    {
        $field = (new PasswordField('password', 'password'))->addFlags(new Required());

        try {
            $this->encode($field, null);

            static::fail(WriteConstraintViolationException::class . ' not thrown.');
        } catch (WriteConstraintViolationException $exception) {
            static::assertCount(1, $exception->getViolations()->findByCodes(NotBlank::IS_BLANK_ERROR));
        }
    }

    #[TestDox('Another field type reaches the decorated serializer unchanged')]
    public function testAnotherFieldTypeReachesTheDecoratedSerializerUnchanged(): void
    {
        $this->expectException(DataAbstractionLayerException::class);

        $this->encode(new StringField('password', 'password'), 'shopware');
    }

    #[TestDox('Decoding returns the stored hash')]
    public function testDecodingReturnsTheStoredHash(): void
    {
        static::assertSame('hash', $this->serializer->decode(new PasswordField('password', 'password'), 'hash'));
    }

    private function encode(Field $field, ?string $value): mixed
    {
        $encoded = iterator_to_array($this->serializer->encode(
            $field,
            EntityExistence::createEmpty(),
            new KeyValuePair($field->getPropertyName(), $value, true),
            new WriteParameterBag(
                static::createStub(EntityDefinition::class),
                WriteContext::createFromContext(Context::createDefaultContext()),
                '',
                new WriteCommandQueue(),
            ),
        ));

        return $encoded['password'];
    }
}
