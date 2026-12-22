<?php
declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\MappingEntityClassesException;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MappingEntityClassesException::class)]
#[CoversClass(MappingEntityDefinition::class)]
class MappingEntityClassesExceptionTest extends TestCase
{
    public function testDefaultConstructorKeepsMessageAndAnswersBadRequest(): void
    {
        $exception = new MappingEntityClassesException();

        static::assertSame('Mapping definition neither have entities nor collection.', $exception->getMessage());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame('FRAMEWORK__MAPPING_ENTITY_DEFINITION_CLASSES', $exception->getErrorCode());
    }

    public function testForEntityNamesTheEntity(): void
    {
        $exception = MappingEntityClassesException::forEntity('product_category');

        static::assertStringContainsString('"product_category"', $exception->getMessage());
        static::assertStringContainsString('association', $exception->getMessage());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame('FRAMEWORK__MAPPING_ENTITY_DEFINITION_CLASSES', $exception->getErrorCode());
    }

    public function testMappingDefinitionThrowsForCollectionAndEntityClass(): void
    {
        $definition = new ProductCategoryDefinition();

        foreach ([$definition->getCollectionClass(...), $definition->getEntityClass(...)] as $call) {
            try {
                $call();
                static::fail('Expected MappingEntityClassesException.');
            } catch (MappingEntityClassesException $e) {
                static::assertStringContainsString('"product_category"', $e->getMessage());
                static::assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
            }
        }
    }
}
