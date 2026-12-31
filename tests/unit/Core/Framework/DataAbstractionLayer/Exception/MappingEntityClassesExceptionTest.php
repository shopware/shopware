<?php
declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\MappingEntityClassesException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MappingEntityClassesException::class)]
class MappingEntityClassesExceptionTest extends TestCase
{
    public function testDefaultConstructorKeepsMessageAndAnswersBadRequest(): void
    {
        $exception = new MappingEntityClassesException();

        static::assertSame('Mapping definition neither have entities nor collection.', $exception->getMessage());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame('FRAMEWORK__MAPPING_ENTITY_DEFINITION_CLASSES', $exception->getErrorCode());
    }

    public function testDefaultConstructorHasNoParameters(): void
    {
        static::assertSame([], (new MappingEntityClassesException())->getParameters());
    }

    public function testEntityNameIsInMessageAndParameters(): void
    {
        $exception = new MappingEntityClassesException('product_category');

        static::assertSame(
            'Entity "product_category" is a mapping entity and has no entities of its own. Read it through the many-to-many association of the entity it links, or write to it with a sync operation.',
            $exception->getMessage()
        );
        static::assertSame(['entity' => 'product_category'], $exception->getParameters());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame('FRAMEWORK__MAPPING_ENTITY_DEFINITION_CLASSES', $exception->getErrorCode());
    }
}
