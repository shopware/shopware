<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesDatasetFile;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesMigrationGenerator;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\Framework\Util\InMemoryUtilFilesystem;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DefaultTaxRatesDatasetFile::class)]
class DefaultTaxRatesDatasetFileTest extends TestCase
{
    private const DATASET = '/project/' . DefaultTaxRatesMigrationGenerator::DATASET_PATH;

    public function testReadsTheDataset(): void
    {
        $file = new DefaultTaxRatesDatasetFile('/project', new InMemoryUtilFilesystem([self::DATASET => '{"DE": {}}']));

        static::assertSame('{"DE": {}}', $file->read());
    }

    public function testReadFailsWithoutDataset(): void
    {
        $file = new DefaultTaxRatesDatasetFile('/project', new InMemoryUtilFilesystem());

        try {
            $file->read();
            static::fail('Expected a TaxException');
        } catch (TaxException $e) {
            static::assertSame(TaxException::DATASET_NOT_FOUND, $e->getErrorCode());
            static::assertSame(DefaultTaxRatesMigrationGenerator::DATASET_PATH, $e->getParameter('path'));
        }
    }

    public function testWritesTheDataset(): void
    {
        $filesystem = new InMemoryUtilFilesystem();

        (new DefaultTaxRatesDatasetFile('/project', $filesystem))->write('{"AT": {}}');

        static::assertSame([self::DATASET => '{"AT": {}}'], $filesystem->dumpedFiles());
    }

    public function testDecodesTheDataset(): void
    {
        $file = new DefaultTaxRatesDatasetFile('/project', new InMemoryUtilFilesystem());

        static::assertSame(['DE' => ['standard_rate' => 19]], $file->decode('{"DE": {"standard_rate": 19}}'));
    }

    public function testDecodeFailsOnInvalidJson(): void
    {
        $file = new DefaultTaxRatesDatasetFile('/project', new InMemoryUtilFilesystem());

        try {
            $file->decode('{not json');
            static::fail('Expected a TaxException');
        } catch (TaxException $e) {
            static::assertSame(TaxException::DATASET_INVALID, $e->getErrorCode());
        }
    }

    public function testDecodeFailsOnScalarJson(): void
    {
        $file = new DefaultTaxRatesDatasetFile('/project', new InMemoryUtilFilesystem());

        try {
            $file->decode('42');
            static::fail('Expected a TaxException');
        } catch (TaxException $e) {
            static::assertSame(TaxException::DATASET_INVALID, $e->getErrorCode());
            static::assertSame('The dataset is not a JSON object.', $e->getParameter('reason'));
        }
    }
}
