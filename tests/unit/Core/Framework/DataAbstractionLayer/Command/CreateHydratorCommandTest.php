<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CreateHydratorCommand::class)]
class CreateHydratorCommandTest extends TestCase
{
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

    public function testGeneratedHydratorOnlyDecodesCustomFieldsInTheDedicatedHandler(): void
    {
        $registry = $this->createCustomFieldRegistry();
        $definition = $registry->get(SinglePassHydratorTestDefinition::class);
        $serializer = $registry->getSerializer(CustomFieldsSerializer::class);
        static::assertInstanceOf(CustomFieldsSerializer::class, $serializer);
        $spy = $this->createMock(CustomFieldsSerializer::class);
        $spy->expects($this->exactly(2))->method('decode')->willReturnCallback(static fn (Field $field, mixed $value): array|object|null => $serializer->decode($field, $value));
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
        $translationDefinition = $definition->getTranslationDefinition();
        static::assertNotNull($translationDefinition);
        $translationDefinition->getFields()->addNewField($field);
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
        static::assertSame(['foo' => 1], $entity->getTranslation('customFields'));
    }

    public function testExtensionHydrationStillObservesTheLegacyIntermediateValue(): void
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
        static::assertTrue($entity->extensionObserved);
        static::assertNull($entity->extensionCustomFields);
        static::assertSame(['default' => 'value'], $entity->customFields);
        static::assertInstanceOf(ArrayEntity::class, $entity->getExtension('linked'));
    }

    public function testHydratorOverridesStillReceiveTheLegacyTranslationCall(): void
    {
        $registry = $this->createCustomFieldRegistry();
        $this->generateCustomFieldHydrator($registry);
        $definition = $registry->get(SinglePassHydratorTestDefinition::class);
        $container = new ContainerBuilder();
        $overrideFile = $this->rootDir . '/OverriddenHydrator.php';
        $this->filesystem->dumpFile($overrideFile, '<?php namespace ' . __NAMESPACE__ . '; class SinglePassOverriddenHydrator extends SinglePassHydratorTestHydrator implements TranslationObserver {
            private bool $translated = false;
            protected function translate(\Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition $definition, \Shopware\Core\Framework\DataAbstractionLayer\Entity $entity, array $row, string $root, \Shopware\Core\Framework\Context $context, array $fields): void {
                $this->translated = true;
                parent::translate($definition, $entity, $row, $root, $context, $fields);
            }
            public function wasTranslated(): bool { return $this->translated; }
        }');
        $overrideClass = __NAMESPACE__ . '\\SinglePassOverriddenHydrator';
        if (!class_exists($overrideClass, false)) {
            require $overrideFile;
        }
        static::assertTrue(is_subclass_of($overrideClass, EntityHydrator::class));
        $hydrator = new $overrideClass($container);
        $container->set(EntityHydrator::class, $hydrator);
        $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.customFields' => null,
        ]], 'test', Context::createDefaultContext());

        static::assertInstanceOf(TranslationObserver::class, $hydrator);
        static::assertTrue($hydrator->wasTranslated());
    }

    public function testArrayEntityGenerationKeepsLegacyAssignment(): void
    {
        $registry = $this->createCustomFieldRegistry(new SinglePassHydratorTestDefinition(arrayEntity: true));
        $this->generateCustomFieldHydrator($registry);

        $source = file_get_contents($this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command/SinglePassHydratorTestHydrator.php');
        static::assertIsString($source);
        static::assertStringNotContainsString('translateWithoutCustomFields', $source);
    }

    public function testExecuteGeneratesPhpServiceDefinitionFile(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [HydratorCommandTestDefinition::class, AaaHydratorCommandTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $command = new CreateHydratorCommand($registry, $this->filesystem, $this->rootDir);

        $commandTester = new CommandTester($command);
        $commandTester->execute(['whitelist' => ['hydrator_command_test', 'aaa_hydrator_command_test']]);

        $commandTester->assertCommandIsSuccessful();

        static::assertFileExists($this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command/HydratorCommandTestHydrator.php');
        static::assertFileDoesNotExist($this->rootDir . '/src/Core/Framework/DependencyInjection/hydrator.xml');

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

        static::assertStringEqualsFile($this->rootDir . '/src/Core/Framework/DependencyInjection/hydrator.php', $expected);
        $hydrator = file_get_contents($this->rootDir . '/src/Tests/Unit/Core/Framework/DataAbstractionLayer/Command/HydratorCommandTestHydrator.php');
        static::assertIsString($hydrator);
        static::assertStringContainsString('.name', $hydrator);
        static::assertStringContainsString('.projected', $hydrator);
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
        if ($registry->get(SinglePassHydratorTestDefinition::class)->getEntityClass() === ArrayEntity::class) {
            return EntityHydrator::class;
        }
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
interface TranslationObserver
{
    public function wasTranslated(): bool;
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

    public bool $extensionObserved = false;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $extensionCustomFields = [];

    public function addExtension(string $name, Struct $extension): void
    {
        if ($name === 'linked') {
            $this->extensionObserved = true;
            $this->extensionCustomFields = $this->customFields;
        }
        parent::addExtension($name, $extension);
    }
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
