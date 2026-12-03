<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\Acl\AclCriteriaValidator;
use Shopware\Core\Framework\Api\Serializer\JsonEntityEncoder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Tool\EntityAggregateTool;
use Shopware\Core\Framework\Mcp\Tool\EntityReadTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySearchTool;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntitySearchTool::class)]
#[CoversClass(EntityReadTool::class)]
#[CoversClass(EntityAggregateTool::class)]
#[CoversClass(EntityUpsertTool::class)]
class EntityReadToolsInheritanceTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function readTools(): iterable
    {
        yield 'search' => ['search'];
        yield 'read' => ['read'];
        yield 'aggregate' => ['aggregate'];
    }

    #[DataProvider('readTools')]
    public function testReadToolsSearchWithInheritanceOnACopyOfTheRequestContext(string $tool): void
    {
        $requestContext = Context::createDefaultContext();
        static::assertFalse($requestContext->considerInheritance());

        $searchContext = $this->invoke($tool, $requestContext);

        static::assertInstanceOf(Context::class, $searchContext);
        static::assertTrue($searchContext->considerInheritance());
        static::assertNotSame($requestContext, $searchContext);
        static::assertFalse($requestContext->considerInheritance(), 'The shared request context must not be mutated');
    }

    #[DataProvider('readTools')]
    public function testReadToolsKeepAnInheritingRequestContext(string $tool): void
    {
        $requestContext = Context::createDefaultContext();
        $requestContext->setConsiderInheritance(true);

        static::assertSame($requestContext, $this->invoke($tool, $requestContext));
    }

    public function testWriteToolsKeepTheRequestContext(): void
    {
        $requestContext = Context::createDefaultContext();
        $seen = [];

        $repository = static::createStub(EntityRepository::class);
        $repository->method('upsert')->willReturnCallback(static function (array $data, Context $context) use (&$seen): void {
            $seen[] = $context;

            throw new \RuntimeException('stop after capturing the context');
        });

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getByEntityName')->willReturn($this->productDefinition());

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($requestContext);

        $connection = static::createStub(Connection::class);

        try {
            (new EntityUpsertTool($registry, $contextProvider, $connection, new McpWritePayloadValidator(new McpToolErrorMapper(static::createStub(LoggerInterface::class), $registry), $registry)))('product', '{"name":"x"}', false);
        } catch (\RuntimeException) {
        }

        static::assertSame([$requestContext], $seen);
        static::assertFalse($requestContext->considerInheritance());
    }

    private function invoke(string $tool, Context $requestContext): ?Context
    {
        $id = Uuid::randomHex();
        $criteria = new Criteria([$id]);
        $criteria->setIncludes([]);

        $entity = new Entity();
        $entity->setUniqueIdentifier($id);

        $seen = null;
        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use (&$seen, $entity): EntitySearchResult {
                $seen = $context;

                return new EntitySearchResult('product', 1, new EntityCollection([$entity]), new AggregationResultCollection(), $criteria, $context);
            }
        );

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn(static::createStub(EntityDefinition::class));
        $registry->method('getRepository')->willReturn($repository);

        $criteriaBuilder = static::createStub(RequestCriteriaBuilder::class);
        $criteriaBuilder->method('fromArray')->willReturn($criteria);

        $encoder = static::createStub(JsonEntityEncoder::class);
        $encoder->method('encode')->willReturn([]);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($requestContext);

        $validator = static::createStub(AclCriteriaValidator::class);

        $result = match ($tool) {
            'search' => (new EntitySearchTool($registry, $criteriaBuilder, $contextProvider, $encoder, $validator))('product'),
            'read' => (new EntityReadTool($registry, $criteriaBuilder, $contextProvider, $encoder, $validator))('product', $id),
            'aggregate' => (new EntityAggregateTool($registry, $criteriaBuilder, $contextProvider, $validator))('product', '[{"name":"c","type":"count","field":"id"}]'),
            default => throw new \LogicException($tool),
        };

        static::assertFalse($result->isError(), (string) $result->error?->message);

        return $seen;
    }

    private function productDefinition(): EntityDefinition
    {
        /** @phpstan-ignore method.deprecated */
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
                    new StringField('name', 'name'),
                ]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
    }
}
