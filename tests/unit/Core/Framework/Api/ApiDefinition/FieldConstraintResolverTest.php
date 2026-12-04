<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\FieldAllowedValues;
use Shopware\Core\Framework\Api\ApiDefinition\FieldConstraintResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Choice;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldEnumProviderInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(FieldConstraintResolver::class)]
#[CoversClass(FieldAllowedValues::class)]
class FieldConstraintResolverTest extends TestCase
{
    public function testFieldWithoutChoicesHasNoAllowedValues(): void
    {
        static::assertNull((new FieldConstraintResolver())->getAllowedValues('entity', new StringField('a', 'a')));
    }

    public function testChoiceFlagIsNotStrictByDefault(): void
    {
        $field = (new StringField('type', 'type'))->addFlags(new Choice(['page', 'link']));

        $allowed = (new FieldConstraintResolver())->getAllowedValues('entity', $field);

        static::assertEquals(new FieldAllowedValues(['page', 'link'], false), $allowed);
    }

    public function testStrictChoiceIsReportedAsStrict(): void
    {
        $field = (new StringField('type', 'type'))->addFlags(new Choice(['a'], strict: true));

        static::assertTrue((new FieldConstraintResolver())->getAllowedValues('entity', $field)?->strict);
    }

    public function testProviderValuesAreMergedDeduplicatedAndOnlyForSupportedFields(): void
    {
        $resolver = new FieldConstraintResolver([self::provider('entity', 'type', ['link', 'custom'])]);
        $field = (new StringField('type', 'type'))->addFlags(new Choice(['page', 'link'], strict: true));

        static::assertEquals(
            new FieldAllowedValues(['page', 'link', 'custom'], true),
            $resolver->getAllowedValues('entity', $field)
        );
        static::assertNull($resolver->getAllowedValues('entity', new StringField('other', 'other')));
        static::assertNull($resolver->getAllowedValues('other_entity', new StringField('type', 'type')));
    }

    public function testProviderAloneNeverMakesAListStrict(): void
    {
        $resolver = new FieldConstraintResolver([self::provider('entity', 'type', ['x'])]);

        static::assertEquals(new FieldAllowedValues(['x'], false), $resolver->getAllowedValues('entity', new StringField('type', 'type')));
    }

    public function testJsonFieldsHaveNoAllowedValues(): void
    {
        $field = (new JsonField('config', 'config'))->addFlags(new Choice(['a']));

        static::assertNull((new FieldConstraintResolver())->getAllowedValues('entity', $field));
    }

    public function testReadOnly(): void
    {
        $resolver = new FieldConstraintResolver();

        static::assertFalse($resolver->isReadOnly(new StringField('a', 'a')));
        static::assertTrue($resolver->isReadOnly(new CreatedAtField()));
        static::assertTrue($resolver->isReadOnly((new StringField('a', 'a'))->addFlags(new WriteProtected())));
        static::assertTrue($resolver->isReadOnly((new StringField('a', 'a'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE))));
        static::assertFalse($resolver->isReadOnly((new StringField('a', 'a'))->addFlags(new WriteProtected(Context::USER_SCOPE))));
        static::assertTrue($resolver->isReadOnly((new StringField('a', 'a'))->addFlags(new Computed())));
        static::assertTrue($resolver->isReadOnly((new StringField('a', 'a'))->addFlags(new Runtime())));
    }

    /**
     * @param list<string|bool|int|float> $choices
     */
    private static function provider(string $entity, string $field, array $choices): FieldEnumProviderInterface
    {
        return new class($entity, $field, $choices) implements FieldEnumProviderInterface {
            /**
             * @param list<string|bool|int|float> $choices
             */
            public function __construct(private readonly string $entity, private readonly string $field, private readonly array $choices)
            {
            }

            public function isSupported(string $entity, string $fieldName): bool
            {
                return $entity === $this->entity && $fieldName === $this->field;
            }

            public function getChoices(): array
            {
                return $this->choices;
            }
        };
    }
}
