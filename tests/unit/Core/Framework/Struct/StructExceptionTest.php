<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Struct;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\StructException;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StructException::class)]
class StructExceptionTest extends TestCase
{
    public function testNormalizeErrorReportsTheMessageAndErrorCode(): void
    {
        $exception = StructException::normalizeError('Unable to normalize the struct.');

        static::assertInstanceOf(StructException::class, $exception);
        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
        static::assertSame('FRAMEWORK__STRUCT__NORMALIZE_ERROR', $exception->getErrorCode());
        static::assertSame('Unable to normalize the struct.', $exception->getMessage());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testNormalizeErrorReturnsSymfonyExceptionBefore68(): void
    {
        $exception = StructException::normalizeError('Unable to normalize the struct.');

        static::assertInstanceOf(InvalidArgumentException::class, $exception);
        static::assertSame('Unable to normalize the struct.', $exception->getMessage());
    }
}
