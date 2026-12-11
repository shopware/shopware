<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderDefinition;
use Shopware\Core\Content\Media\Aggregate\MediaTranslation\MediaTranslationDefinition;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaHydrator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Command\CreateHydratorCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CustomFields;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Projected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\CustomFieldsSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldSerializerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\Util\InMemoryUtilFilesystem;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CreateHydratorCommand::class)]
class CreateHydratorCommandTest extends TestCase
{
    private const ROOT_DIR = '/app';

    private const COMMAND_DIR = self::ROOT_DIR . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command';

    private string $rootDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir() . '/' . uniqid('create-hydrator-command-test', true);
        $this->filesystem = new Filesystem();

        // the command reads the definition source files to add getHydratorClass() when missing
        $fixtureDir = $this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command';
        $this->filesystem->dumpFile($fixtureDir . '/HydratorCommandTestDefinition.php', '<?php // contains getHydratorClass already');
        $this->filesystem->dumpFile($fixtureDir . '/AaaHydratorCommandTestDefinition.php', '<?php // contains getHydratorClass already');
        $this->filesystem->dumpFile($fixtureDir . '/SinglePassHydratorTestDefinition.php', '<?php // contains getHydratorClass already');
        $this->filesystem->dumpFile($fixtureDir . '/NullableValuesHydratorTestDefinition.php', '<?php // contains getHydratorClass already');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->rootDir);
    }

    /**
     * @param array<string, string|null> $translations
     * @param array<string, mixed>|null $expectedRaw
     * @param array<string, mixed> $expectedTranslated
     */
    #[DataProvider('customFieldValuesProvider')]
    public function testGeneratedHydratorPreservesCustomFieldDefaultsAndFallbacks(bool $inheritance, array $translations, ?array $expectedRaw, array $expectedTranslated): void
    {
        $registry = $this->createCustomFieldRegistry();
        $hydratorClass = $this->generateCustomFieldHydrator($registry);
        $definition = $registry->get(SinglePassHydratorTestDefinition::class);
        $container = new ContainerBuilder();
        $hydrator = new $hydratorClass($container);
        $container->set(EntityHydrator::class, $hydrator);
        $context = new Context(new SystemSource(), languageIdChain: [str_repeat('1', 32), Defaults::LANGUAGE_SYSTEM], considerInheritance: $inheritance);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.customFields' => null,
            ...$translations,
        ]], 'test', $context);

        $entity = $entities->first();
        static::assertInstanceOf(SinglePassHydratorTestEntity::class, $entity);
        static::assertSame($expectedRaw, $entity->customFields);
        static::assertSame($expectedTranslated, $entity->getTranslation('customFields'));
    }

    /**
     * @return iterable<string, array{bool, array<string, string|null>, array<string, mixed>|null, array<string, mixed>}>
     */
    public static function customFieldValuesProvider(): iterable
    {
        yield 'null current value uses field default rather than constructor default' => [false, [], ['default' => 'value'], []];
        yield 'inherited null values use the empty merge result' => [true, [], [], []];
        yield 'populated current language replaces constructor default' => [false, [
            'test.customFields' => '{"foo":1}',
            'test.translation.override_1.customFields' => '{"foo":1}',
        ], ['foo' => 1], ['foo' => 1]];
        yield 'empty object stays empty' => [false, ['test.translation.override_1.customFields' => '{}'], [], []];
        yield 'fallback fills missing current language' => [false, ['test.translation.customFields' => '{"foo":2}'], ['default' => 'value'], ['foo' => 2]];
        yield 'parent current language fills missing child' => [true, ['test.parent.translation.override_1.customFields' => '{"foo":3}'], ['foo' => 3], ['foo' => 3]];
    }

    #[DataProvider('customFieldTranslationProvider')]
    public function testGeneratedHydratorOnlyDecodesCustomFieldsInTheDedicatedHandler(bool $translated): void
    {
        $registry = $this->createCustomFieldRegistry();
        $definition = $registry->get(SinglePassHydratorTestDefinition::class);
        $serializer = $registry->getSerializer(CustomFieldsSerializer::class);
        static::assertInstanceOf(CustomFieldsSerializer::class, $serializer);
        $spy = $this->createMock(CustomFieldsSerializer::class);
        $spy->expects($this->exactly($translated ? 2 : 1))->method('decode')->willReturnCallback(static fn (Field $field, mixed $value): array|object|null => $serializer->decode($field, $value));
        $field = new class($spy) extends CustomFields {
            public function __construct(private readonly FieldSerializerInterface $fieldSerializer)
            {
                parent::__construct();
            }

            public function getSerializer(): FieldSerializerInterface
            {
                return $this->fieldSerializer;
            }
        };
        if ($translated) {
            $translationDefinition = $definition->getTranslationDefinition();
            static::assertNotNull($translationDefinition);
            $translationDefinition->getFields()->addNewField($field);
        } else {
            $definition->getFields()->addNewField($field);
        }
        $hydratorClass = $this->generateCustomFieldHydrator($registry);
        $container = new ContainerBuilder();
        $hydrator = new $hydratorClass($container);
        $container->set(EntityHydrator::class, $hydrator);
        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.customFields' => '{"foo":1}',
            'test.translation.customFields' => '{"foo":1}',
        ]], 'test', Context::createDefaultContext());

        $entity = $entities->first();
        static::assertInstanceOf(SinglePassHydratorTestEntity::class, $entity);
        static::assertSame(['foo' => 1], $entity->customFields);
        if ($translated) {
            static::assertSame(['foo' => 1], $entity->getTranslation('customFields'));
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function customFieldTranslationProvider(): iterable
    {
        yield 'translated custom fields use only the dedicated handler' => [true];
        yield 'untranslated custom fields are decoded once' => [false];
    }

    public function testGeneratedHydratorHydratesExtensionsAndCustomFields(): void
    {
        $registry = $this->createCustomFieldRegistry();
        $hydratorClass = $this->generateCustomFieldHydrator($registry);
        $definition = $registry->get(SinglePassHydratorTestDefinition::class);
        $definition->getFields()->addNewField((new ManyToOneAssociationField('linked', 'linked_id', HydratorCommandTestDefinition::class, 'id'))->addFlags(new Extension()));
        $container = new ContainerBuilder();
        $hydrator = new $hydratorClass($container);
        $container->set(EntityHydrator::class, $hydrator);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.customFields' => null,
            'test.linked.id' => Uuid::randomBytes(),
            'test.linked.name' => 'linked',
        ]], 'test', Context::createDefaultContext());

        $entity = $entities->first();
        static::assertInstanceOf(SinglePassHydratorTestEntity::class, $entity);
        static::assertSame(['default' => 'value'], $entity->customFields);
        static::assertInstanceOf(ArrayEntity::class, $entity->getExtension('linked'));
    }

    public function testArrayEntityGenerationUsesSharedHydration(): void
    {
        $registry = $this->createCustomFieldRegistry(new SinglePassHydratorTestDefinition(arrayEntity: true));
        $hydratorClass = $this->generateCustomFieldHydrator($registry);
        $definition = $registry->get(SinglePassHydratorTestDefinition::class);
        $container = new ContainerBuilder();
        $hydrator = new $hydratorClass($container);
        $container->set(EntityHydrator::class, $hydrator);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.translation.customFields' => '{"foo":1}',
        ]], 'test', Context::createDefaultContext());

        $entity = $entities->first();
        static::assertInstanceOf(ArrayEntity::class, $entity);
        static::assertSame(['foo' => 1], $entity->get('customFields'));
        static::assertSame(['foo' => 1], $entity->getTranslation('customFields'));
    }

    public function testGeneratedHydratorPreservesNonNullableDefaultsAndClearsNullableValues(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [NullableValuesHydratorTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $tester = new CommandTester(new CreateHydratorCommand($registry, $this->filesystem, $this->rootDir));
        $tester->execute(['whitelist' => ['nullable_values_hydrator_test']]);
        $tester->assertCommandIsSuccessful();
        require $this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command/NullableValuesHydratorTestHydrator.php';
        $hydratorClass = __NAMESPACE__ . '\\NullableValuesHydratorTestHydrator';
        static::assertTrue(is_subclass_of($hydratorClass, EntityHydrator::class));
        $definition = $registry->get(NullableValuesHydratorTestDefinition::class);
        $container = new ContainerBuilder();
        $hydrator = new $hydratorClass($container);
        $container->set(EntityHydrator::class, $hydrator);

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.values' => null,
            'test.nullableValues' => null,
            'test.jsonDefault' => null,
        ]], 'test', Context::createDefaultContext());

        $entity = $entities->first();
        static::assertInstanceOf(NullableValuesHydratorTestEntity::class, $entity);
        static::assertSame(['default'], $entity->values);
        static::assertNull($entity->nullableValues);
        static::assertSame([], $entity->jsonDefault);
    }

    public function testExecuteGeneratesPhpServiceDefinitionFile(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [HydratorCommandTestDefinition::class, AaaHydratorCommandTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        // the command reads the definition source files to add getHydratorClass() when missing
        $filesystem = new InMemoryUtilFilesystem([
            self::COMMAND_DIR . '/HydratorCommandTestDefinition.php' => '<?php // contains getHydratorClass already',
            self::COMMAND_DIR . '/AaaHydratorCommandTestDefinition.php' => '<?php // contains getHydratorClass already',
        ]);

        $command = new CreateHydratorCommand($registry, $filesystem, self::ROOT_DIR);

        $commandTester = new CommandTester($command);
        $commandTester->execute(['whitelist' => ['hydrator_command_test', 'aaa_hydrator_command_test']]);

        $commandTester->assertCommandIsSuccessful();

        $written = $filesystem->dumpedFiles();
        static::assertSame([
            self::COMMAND_DIR . '/HydratorCommandTestDefinition.php',
            self::COMMAND_DIR . '/AaaHydratorCommandTestDefinition.php',
            self::COMMAND_DIR . '/HydratorCommandTestHydrator.php',
            self::COMMAND_DIR . '/AaaHydratorCommandTestHydrator.php',
            self::ROOT_DIR . '/src/Core/Framework/DependencyInjection/hydrator.php',
        ], array_keys($written));
        static::assertSame('<?php // contains getHydratorClass already', $written[self::COMMAND_DIR . '/HydratorCommandTestDefinition.php']);

        $expected = <<<'EOF'
<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection;

use Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Command\AaaHydratorCommandTestHydrator;
use Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Command\HydratorCommandTestHydrator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set(HydratorCommandTestHydrator::class)
        ->public()
        ->args([
            service('service_container'),
        ]);

    $services->set(AaaHydratorCommandTestHydrator::class)
        ->public()
        ->args([
            service('service_container'),
        ]);
};

EOF;

        static::assertSame($expected, $written[self::ROOT_DIR . '/src/Core/Framework/DependencyInjection/hydrator.php'] ?? null);
        $hydrator = $written[self::COMMAND_DIR . '/HydratorCommandTestHydrator.php'];
        static::assertStringContainsString('.name', $hydrator);
        static::assertStringContainsString('.projected', $hydrator);
        static::assertStringContainsString('#[Package(\'framework\')]', $hydrator);
    }

    public function testDefaultGenerationRegistersMediaHydrator(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [MediaDefinition::class, MediaTranslationDefinition::class, MediaFolderDefinition::class, UserDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $this->filesystem->copy(__DIR__ . '/../../../../../../src/Core/Content/Media/MediaDefinition.php', $this->rootDir . '/src/Core/Content/Media/MediaDefinition.php');
        $tester = new CommandTester(new CreateHydratorCommand($registry, $this->filesystem, $this->rootDir));

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        static::assertFileExists($this->rootDir . '/src/Core/Content/Media/MediaHydrator.php');
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator($this->rootDir . '/src/Core/Framework/DependencyInjection'));
        $loader->load('hydrator.php');
        $container->compile();

        static::assertInstanceOf(MediaHydrator::class, $container->get($registry->get(MediaDefinition::class)->getHydratorClass()));
    }

    public function testGeneratedHydratorIncludesSalesChannelFields(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [HydratorCommandTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $salesChannelDefinition = new SalesChannelHydratorCommandTestDefinition();
        $salesChannelDefinition->compile($registry);
        $salesChannelRegistry = static::createStub(SalesChannelDefinitionInstanceRegistry::class);
        $salesChannelRegistry->method('getDefinitions')->willReturn([$salesChannelDefinition]);
        $tester = new CommandTester(new CreateHydratorCommand($registry, $this->filesystem, $this->rootDir, $salesChannelRegistry));

        $tester->execute(['whitelist' => ['hydrator_command_test']]);

        $tester->assertCommandIsSuccessful();
        require $this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command/HydratorCommandTestHydrator.php';
        $hydratorClass = __NAMESPACE__ . '\\HydratorCommandTestHydrator';
        static::assertTrue(is_subclass_of($hydratorClass, EntityHydrator::class));
        $container = new ContainerBuilder();
        $hydrator = new $hydratorClass($container);
        $container->set(EntityHydrator::class, $hydrator);

        $entities = $hydrator->hydrate(new EntityCollection(), $salesChannelDefinition->getEntityClass(), $salesChannelDefinition, [[
            'test.id' => Uuid::randomBytes(),
            'test.name' => 'base field',
            'test.salesChannelValue' => 'sales-channel field',
        ]], 'test', Context::createDefaultContext());

        $entity = $entities->first();
        static::assertInstanceOf(ArrayEntity::class, $entity);
        static::assertSame('base field', $entity->get('name'));
        static::assertSame('sales-channel field', $entity->get('salesChannelValue'));
    }

    public function testDryRunReportsMissingFilesWithoutWriting(): void
    {
        $tester = new CommandTester(new CreateHydratorCommand($this->createCustomFieldRegistry(), $this->filesystem, $this->rootDir));

        $status = $tester->execute(['whitelist' => ['single_pass_hydrator_test'], '--dry-run' => true]);

        static::assertSame(1, $status);
        static::assertStringContainsString('SinglePassHydratorTestHydrator.php', $tester->getDisplay());
        static::assertStringContainsString('Core/Framework/DependencyInjection/hydrator.php', $tester->getDisplay());
        static::assertFileDoesNotExist($this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command/SinglePassHydratorTestHydrator.php');
        static::assertDirectoryDoesNotExist($this->rootDir . '/src/Core');
    }

    public function testDryRunSucceedsWhenGeneratedFilesAreCurrent(): void
    {
        $tester = new CommandTester(new CreateHydratorCommand($this->createCustomFieldRegistry(), $this->filesystem, $this->rootDir));
        $tester->execute(['whitelist' => ['single_pass_hydrator_test']]);
        $tester->assertCommandIsSuccessful();

        $tester->execute(['whitelist' => ['single_pass_hydrator_test'], '--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        static::assertStringContainsString('up to date', $tester->getDisplay());
    }

    #[DataProvider('outdatedFilesProvider')]
    public function testDryRunReportsOutdatedFilesWithoutChangingThem(string $file, string $content): void
    {
        $tester = new CommandTester(new CreateHydratorCommand($this->createCustomFieldRegistry(), $this->filesystem, $this->rootDir));
        $tester->execute(['whitelist' => ['single_pass_hydrator_test']]);
        $tester->assertCommandIsSuccessful();
        $path = $this->rootDir . '/src/' . $file;
        $this->filesystem->dumpFile($path, $content);

        $status = $tester->execute(['whitelist' => ['single_pass_hydrator_test'], '--dry-run' => true]);

        static::assertSame(1, $status);
        static::assertStringContainsString($file, $tester->getDisplay());
        static::assertStringContainsString('bin/console dal:create:hydrators', $tester->getDisplay());
        static::assertStringEqualsFile($path, $content);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function outdatedFilesProvider(): iterable
    {
        yield 'manually edited hydrator' => ['Tests/Unit/Core/Framework/DataAbstractionLayer/Command/SinglePassHydratorTestHydrator.php', '<?php // edited hydrator'];
        yield 'missing service registration' => ['Core/Framework/DependencyInjection/hydrator.php', '<?php // no services'];
        yield 'definition needs hydrator method' => ['Tests/Unit/Core/Framework/DataAbstractionLayer/Command/SinglePassHydratorTestDefinition.php', '<?php class SinglePassHydratorTestDefinition { protected function defineFields() {} }'];
    }

    private function createCustomFieldRegistry(?SinglePassHydratorTestDefinition $definition = null): StaticDefinitionInstanceRegistry
    {
        return new StaticDefinitionInstanceRegistry(
            [$definition ?? new SinglePassHydratorTestDefinition(), SinglePassHydratorTestTranslationDefinition::class, HydratorCommandTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }

    /**
     * @return class-string<EntityHydrator>
     */
    private function generateCustomFieldHydrator(StaticDefinitionInstanceRegistry $registry): string
    {
        $tester = new CommandTester(new CreateHydratorCommand($registry, $this->filesystem, $this->rootDir));
        $tester->execute(['whitelist' => ['single_pass_hydrator_test']]);
        $tester->assertCommandIsSuccessful();
        $class = __NAMESPACE__ . '\\SinglePassHydratorTestHydrator';
        if (!class_exists($class, false)) {
            require $this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command/SinglePassHydratorTestHydrator.php';
        }
        static::assertTrue(is_subclass_of($class, EntityHydrator::class));

        return $class;
    }
}

/**
 * @internal
 */
class AaaHydratorCommandTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'aaa_hydrator_command_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
        ]);
    }
}

/**
 * @internal
 */
#[Package('framework')]
class HydratorCommandTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'hydrator_command_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new StringField('name', 'name'),
            (new StringField('projected', 'projected'))->addFlags(new Computed(), new Projected('test.projection')),
        ]);
    }
}

/**
 * @internal
 */
class SalesChannelHydratorCommandTestDefinition extends HydratorCommandTestDefinition
{
    protected function defineFields(): FieldCollection
    {
        $fields = parent::defineFields();
        $fields->add(new StringField('sales_channel_value', 'salesChannelValue'));

        return $fields;
    }
}

/**
 * @internal
 */
class SinglePassHydratorTestEntity extends Entity
{
    public string $id;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $customFields = ['constructor' => 'value'];
}

/**
 * @internal
 */
class SinglePassHydratorTestDefinition extends EntityDefinition
{
    public function __construct(private readonly bool $arrayEntity = false)
    {
    }

    public function getEntityName(): string
    {
        return 'single_pass_hydrator_test';
    }

    public function getEntityClass(): string
    {
        return $this->arrayEntity ? ArrayEntity::class : SinglePassHydratorTestEntity::class;
    }

    public function getHydratorClass(): string
    {
        return EntityHydrator::class;
    }

    public function isInheritanceAware(): bool
    {
        return true;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new TranslatedField('customFields'))->addFlags(new Inherited()),
            new TranslationsAssociationField(SinglePassHydratorTestTranslationDefinition::class, 'single_pass_hydrator_test_id'),
        ]);
    }
}

/**
 * @internal
 */
class SinglePassHydratorTestTranslationDefinition extends EntityTranslationDefinition
{
    public function getEntityName(): string
    {
        return 'single_pass_hydrator_test_translation';
    }

    protected function getParentDefinitionClass(): string
    {
        return SinglePassHydratorTestDefinition::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([new class extends CustomFields {
            public function getDefault(): array
            {
                return ['default' => 'value'];
            }
        }]);
    }
}

/**
 * @internal
 */
class NullableValuesHydratorTestEntity extends Entity
{
    public string $id;

    /**
     * @var list<string>
     */
    public array $values = ['default'];

    /**
     * @var list<string>|null
     */
    public ?array $nullableValues = ['default'];

    /**
     * @var array<string, mixed>
     */
    public array $jsonDefault = ['constructor' => 'value'];
}

/**
 * @internal
 */
class NullableValuesHydratorTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'nullable_values_hydrator_test';
    }

    public function getEntityClass(): string
    {
        return NullableValuesHydratorTestEntity::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new ListField('values', 'values', StringField::class),
            new ListField('nullable_values', 'nullableValues', StringField::class),
            new JsonField('json_default', 'jsonDefault', default: []),
        ]);
    }
}
