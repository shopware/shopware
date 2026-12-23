<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Command;

use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CustomFields;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ParentAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

#[Package('framework')]
#[AsCommand(
    name: 'dal:create:hydrators',
    description: 'Creates the hydrator classes',
)]
class CreateHydratorCommand extends Command
{
    private readonly string $dir;

    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly Filesystem $filesystem,
        string $rootDir,
        private readonly ?SalesChannelDefinitionInstanceRegistry $salesChannelRegistry = null,
    ) {
        parent::__construct();
        $this->dir = $rootDir . '/src';
    }

    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('whitelist', InputArgument::IS_ARRAY);
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Fail if generated files are outdated without changing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('DAL generate hydrators');

        if ($this->hasInactiveFeatureFlag()) {
            $io->info('Note that if definitions are dependent on feature flags, make sure to activate these feature flags, in order to consider them in the hydrators');
        }

        $entities = $this->registry->getDefinitions();
        $salesChannelDefinitions = [];
        foreach ($this->salesChannelRegistry?->getDefinitions() ?? [] as $definition) {
            $salesChannelDefinitions[$definition->getEntityName()] = $definition;
        }
        $classes = [];
        $services = [];
        $uses = [];

        $whitelist = $input->getArgument('whitelist');
        if ($whitelist === []) {
            $whitelist = ['media'];
            $startsWith = ['product', 'category', 'property'];

            foreach ($entities as $definition) {
                foreach ($startsWith as $prefix) {
                    if (str_starts_with($definition->getEntityName(), $prefix)) {
                        $whitelist[] = $definition->getEntityName();

                        break;
                    }
                }
            }
        }

        foreach ($entities as $entity) {
            if (!\in_array($entity->getEntityName(), $whitelist, true)) {
                continue;
            }
            if ($entity instanceof EntityTranslationDefinition) {
                continue;
            }
            if ($entity instanceof MappingEntityDefinition) {
                continue;
            }
            $classes[$this->getFile($entity)] = $this->generate($entity, $salesChannelDefinitions[$entity->getEntityName()] ?? $entity);

            $content = $this->updateDefinition($entity);
            if ($content !== null) {
                $classes[$this->getDefinitionFile($entity)] = $content;
            }

            // key by hydrator class: the registry can yield the same definition twice,
            // and a duplicated use statement would be a PHP fatal error
            $hydratorClass = $this->getNamespace($entity) . '\\' . $this->getClass($entity);
            $services[$hydratorClass] = $this->generateService($entity);
            $uses[$hydratorClass] = $hydratorClass;
        }

        $content = <<<'EOF'
<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection;

#uses#
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

#services#
};

EOF;

        uksort($uses, strcasecmp(...));
        $useStatements = array_map(static fn (string $class): string => 'use ' . $class . ';', $uses);

        $classes['Core/Framework/DependencyInjection/hydrator.php'] = str_replace(
            ['#uses#', '#services#'],
            [implode("\n", $useStatements), implode("\n\n", $services)],
            $content
        );

        $dryRun = $input->getOption('dry-run');
        $outdated = [];
        foreach ($classes as $file => $content) {
            $path = $this->dir . '/' . $file;

            try {
                if ($dryRun) {
                    if (!$this->filesystem->exists($path) || $this->filesystem->readFile($path) !== $content) {
                        $outdated[] = $file;
                    }
                } else {
                    $this->filesystem->dumpFile($path, $content);
                }
            } catch (IOException $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }
        }

        if ($outdated !== []) {
            $io->listing($outdated);
            $io->error('Generated hydrators are outdated. Run bin/console dal:create:hydrators to regenerate them.');

            return Command::FAILURE;
        }

        $io->success($dryRun ? 'Generated hydrators are up to date.' : 'Created hydrators in ' . $this->dir);

        return Command::SUCCESS;
    }

    private function getDefinitionFile(EntityDefinition $definition): string
    {
        $class = $definition::class;

        $class = explode('\\', $class);

        array_shift($class);

        $class = implode('/', $class);

        return $class . '.php';
    }

    private function updateDefinition(EntityDefinition $definition): ?string
    {
        $file = $this->getDefinitionFile($definition);

        $file = rtrim($this->dir, '/') . '/' . $file;

        $content = $this->filesystem->readFile($file);

        if (str_contains($content, 'getHydratorClass')) {
            return null;
        }

        $find = 'protected function defineFields(';

        $class = $this->getClass($definition);

        $replace = <<<EOF
public function getHydratorClass(): string
    {
        return #class#::class;
    }

    protected function defineFields(
EOF;

        $replace = str_replace('#class#', $class, $replace);

        return str_replace($find, $replace, $content);
    }

    private function generateService(EntityDefinition $definition): string
    {
        $template = <<<'EOF'
    $services->set(#class#::class)
        ->public()
        ->args([
            service('service_container'),
        ]);
EOF;

        return str_replace('#class#', $this->getClass($definition), $template);
    }

    private function generate(EntityDefinition $definition, EntityDefinition $fieldDefinition): string
    {
        $order = array_merge(
            $fieldDefinition->getFields()->filterInstance(StorageAware::class)->getElements(),
            $fieldDefinition->getFields()->filterInstance(TranslatedField::class)->getElements(),
            $fieldDefinition->getFields()->filterInstance(ManyToOneAssociationField::class)->getElements(),
            $fieldDefinition->getFields()->filterInstance(OneToOneAssociationField::class)->getElements(),
            $fieldDefinition->getFields()->filterInstance(ManyToManyAssociationField::class)->getElements(),
            $fieldDefinition->getFields()->getElements(),
        );

        $fields = [];
        $calls = [];
        $customFields = [];

        $handled = [];
        foreach ($order as $field) {
            if (\in_array($field->getPropertyName(), $handled, true)) {
                continue;
            }

            if (!$this->hasProperty($fieldDefinition, $field)) {
                continue;
            }

            $handled[] = $field->getPropertyName();

            if ($field instanceof TranslatedField) {
                $typed = EntityDefinitionQueryHelper::getTranslatedField($fieldDefinition, $field);

                if ($typed instanceof CustomFields) {
                    $customFields[] = $field->getPropertyName();
                }

                continue;
            }
            if ($field instanceof ParentAssociationField) {
                continue;
            }
            if ($field instanceof OneToManyAssociationField) {
                continue;
            }
            if ($field instanceof JsonField && $field->getPropertyName() === 'translated') {
                continue;
            }
            if ($field->is(Runtime::class)) {
                continue;
            }
            if ($field instanceof CustomFields) {
                $customFields[] = $field->getPropertyName();

                continue;
            }
            if ($field instanceof ManyToOneAssociationField || $field instanceof OneToOneAssociationField) {
                $fields[] = $this->renderToOne($field);

                continue;
            }
            if ($field instanceof ManyToManyAssociationField) {
                $calls[] = $this->renderManyToMany($field);

                continue;
            }

            $fields[] = $this->renderField($field, $fieldDefinition->getEntityClass());
        }

        return $this->renderClass(
            $this->getNamespace($definition),
            $this->getClass($definition),
            $fields,
            $calls,
            $customFields,
            Package::getPackageName($definition::class)
        );
    }

    private function getNamespace(EntityDefinition $definition): string
    {
        $reflection = new \ReflectionClass($definition);

        return $reflection->getNamespaceName();
    }

    private function getClass(EntityDefinition $definition): string
    {
        $parts = explode('_', $definition->getEntityName());

        $parts = array_map(ucfirst(...), $parts);

        return implode('', $parts) . 'Hydrator';
    }

    /**
     * @param list<string> $fields
     * @param list<string> $calls
     * @param list<string> $customFields
     */
    private function renderClass(string $namespace, string $class, array $fields, array $calls, array $customFields, ?string $package): string
    {
        $template = <<<EOF
<?php declare(strict_types=1);

namespace #namespace#;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
#package_use#use Shopware\Core\Framework\Uuid\Uuid;

#package#class #class# extends EntityHydrator
{
    protected function assign(EntityDefinition \$definition, Entity \$entity, string \$root, array \$row, Context \$context): Entity
    {
        #fields#

        \$this->hydrateTranslationsAndExtensions(\$definition, \$entity, \$root, \$row, \$context#custom_fields#);#calls#

        return \$entity;
    }
}

EOF;

        $callTemplate = '';
        if ($calls !== []) {
            $callTemplate = "\n        " . implode("\n        ", $calls);
        }

        $vars = [
            '#namespace#' => $namespace,
            '#class#' => $class,
            '#package_use#' => $package === null ? '' : "use Shopware\\Core\\Framework\\Log\\Package;\n",
            '#package#' => $package === null ? '' : '#[Package(' . var_export($package, true) . ")]\n",
            '#fields#' => implode("\n        ", $fields),
            '#calls#' => $callTemplate,
            '#custom_fields#' => $customFields === [] ? '' : ', [' . implode(', ', array_map(static fn (string $property): string => var_export($property, true) . ' => true', $customFields)) . ']',
        ];

        return str_replace(array_keys($vars), array_values($vars), $template);
    }

    private function renderToOne(AssociationField $field): string
    {
        $template = <<<EOF
        \$entity->#property# = \$this->manyToOne(\$row, \$root, \$definition->getField('#property#'), \$context);
        EOF;

        return str_replace('#property#', $field->getPropertyName(), $template);
    }

    private function renderManyToMany(ManyToManyAssociationField $field): string
    {
        $template = <<<EOF
        \$this->manyToMany(\$row, \$root, \$entity, \$definition->getField('#property#'));
        EOF;

        return str_replace('#property#', $field->getPropertyName(), $template);
    }

    /**
     * @param class-string<Entity> $entityClass
     */
    private function renderField(Field $field, string $entityClass): string
    {
        $template = 'if (isset($row[$root . \'.#property#\'])) {
            #inner#
        }';
        $arrayKeyExists = "if (\array_key_exists(\$root . '.#property#', \$row)) {
            #inner#
        }";
        switch (true) {
            case $field instanceof IdField:
            case $field instanceof VersionField:
            case $field instanceof ReferenceVersionField:
            case $field instanceof FkField:
                $inner = str_replace('#property#', $field->getPropertyName(), '$entity->#property# = Uuid::fromBytesToHex($row[$root . \'.#property#\']);');

                break;
            case $field instanceof StringField:
                $inner = str_replace('#property#', $field->getPropertyName(), '$entity->#property# = $row[$root . \'.#property#\'];');

                break;
            case $field instanceof FloatField:
                $inner = str_replace('#property#', $field->getPropertyName(), '$entity->#property# = (float) $row[$root . \'.#property#\'];');

                break;
            case $field instanceof IntField:
                $inner = str_replace('#property#', $field->getPropertyName(), '$entity->#property# = (int) $row[$root . \'.#property#\'];');

                break;
            case $field instanceof DateField:
            case $field instanceof DateTimeField:
                $inner = str_replace('#property#', $field->getPropertyName(), "\$entity->#property# = new \DateTimeImmutable(\$row[\$root . '.#property#']);");

                break;
            case $field instanceof BoolField:
                $inner = str_replace('#property#', $field->getPropertyName(), '$entity->#property# = (bool) $row[$root . \'.#property#\'];');

                break;
            default:
                $template = $arrayKeyExists;
                $decode = '$definition->decode(\'#property#\', self::value($row, $root, \'#property#\'))';
                $inner = '$entity->#property# = ' . $decode . ';';
                if ($entityClass !== ArrayEntity::class && (new \ReflectionProperty($entityClass, $field->getPropertyName()))->getType()?->allowsNull() === false) {
                    $inner = '$decoded = ' . $decode . ';
            if ($decoded !== null) {
                $entity->#property# = $decoded;
            }';
                }
                $inner = str_replace('#property#', $field->getPropertyName(), $inner);

                return str_replace(['#property#', '#inner#'], [$field->getPropertyName(), $inner], $template);
        }

        return str_replace(['#property#', '#inner#'], [$field->getPropertyName(), $inner], $template);
    }

    private function getFile(EntityDefinition $definition): string
    {
        $namespace = $this->getNamespace($definition);

        $namespace = explode('\\', $namespace);

        array_shift($namespace);

        $namespace = implode('/', $namespace);

        return $namespace . '/' . $this->getClass($definition) . '.php';
    }

    private function hasProperty(EntityDefinition $definition, Field $field): bool
    {
        if ($definition->getEntityClass() === ArrayEntity::class) {
            return true;
        }

        return property_exists($definition->getEntityClass(), $field->getPropertyName());
    }

    private function hasInactiveFeatureFlag(): bool
    {
        return \in_array(false, Feature::getAll(), true);
    }
}
