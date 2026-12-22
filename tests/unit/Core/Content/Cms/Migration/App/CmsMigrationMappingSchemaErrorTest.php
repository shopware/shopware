<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\App;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingSchemaError;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Validation\Error\Severity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingSchemaError::class)]
class CmsMigrationMappingSchemaErrorTest extends TestCase
{
    public function testFailsTheAppValidationWithTheReason(): void
    {
        $error = new CmsMigrationMappingSchemaError('text.yaml: unknown key "plcuk"');

        static::assertSame('text.yaml: unknown key "plcuk"', $error->getMessage());
        static::assertSame(AppException::VALIDATION_FAILED, $error->getErrorCode());
        static::assertSame([], $error->getParameters());
        static::assertSame(Severity::Fail, $error->getSeverity());
    }
}
