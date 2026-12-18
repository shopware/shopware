<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Exception;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;

/**
 * @internal
 *
 * A dry run whose rollback failed. The rollback exception is the previous one. When the operation failed as well,
 * its exception is kept next to it, as it is often the cause of the failed rollback.
 */
#[Package('framework')]
class McpDryRunRollbackFailedException extends McpException
{
    /**
     * @param array<string, mixed> $parameters
     */
    public function __construct(
        int $statusCode,
        string $errorCode,
        string $message,
        array $parameters,
        \Throwable $rollbackException,
        private readonly ?\Throwable $operationException,
    ) {
        parent::__construct($statusCode, $errorCode, $message, $parameters, $rollbackException);
    }

    public function getOperationException(): ?\Throwable
    {
        return $this->operationException;
    }
}
