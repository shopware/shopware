<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\App;

use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Validation\Error\Error;
use Shopware\Core\Framework\App\Validation\Error\Severity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal only for use by the app-system
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
class CmsMigrationMappingSchemaError implements Error
{
    public function __construct(private readonly string $reason)
    {
    }

    public function getMessage(): string
    {
        return $this->reason;
    }

    public function getErrorCode(): string
    {
        return AppException::VALIDATION_FAILED;
    }

    public function getParameters(): array
    {
        return [];
    }

    public function getSeverity(): Severity
    {
        return Severity::Fail;
    }
}
