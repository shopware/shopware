<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TaxException::class)]
class TaxExceptionTest extends TestCase
{
    public function testDatasetNotFound(): void
    {
        $exception = TaxException::datasetNotFound('path/to/dataset.json');

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
        static::assertSame(TaxException::DATASET_NOT_FOUND, $exception->getErrorCode());
        static::assertSame('The default tax rates dataset "path/to/dataset.json" does not exist.', $exception->getMessage());
        static::assertSame(['path' => 'path/to/dataset.json'], $exception->getParameters());
    }

    public function testDatasetInvalid(): void
    {
        $exception = TaxException::datasetInvalid('Syntax error');

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
        static::assertSame(TaxException::DATASET_INVALID, $exception->getErrorCode());
        static::assertSame('The default tax rates dataset is invalid: Syntax error', $exception->getMessage());
        static::assertSame(['reason' => 'Syntax error'], $exception->getParameters());
    }

    public function testBaseUnreadable(): void
    {
        $exception = TaxException::baseUnreadable('trunk', 'not a valid ref.');

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
        static::assertSame(TaxException::BASE_UNREADABLE, $exception->getErrorCode());
        static::assertSame('The base "trunk" cannot be read with git: not a valid ref.', $exception->getMessage());
        static::assertSame(['base' => 'trunk', 'reason' => 'not a valid ref.'], $exception->getParameters());
    }

    public function testPublishedRatesUnusable(): void
    {
        $exception = TaxException::publishedRatesUnusable('TEDB', 'no rates');

        static::assertSame(Response::HTTP_BAD_GATEWAY, $exception->getStatusCode());
        static::assertSame(TaxException::PUBLISHED_RATES_UNUSABLE, $exception->getErrorCode());
        static::assertSame('The rates published by TEDB cannot be used: no rates', $exception->getMessage());
        static::assertSame(['source' => 'TEDB', 'reason' => 'no rates'], $exception->getParameters());
    }
}
