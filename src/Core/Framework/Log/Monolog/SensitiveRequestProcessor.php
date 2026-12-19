<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Log\Monolog;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class SensitiveRequestProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        if (($record->context['route_parameters'][PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST] ?? false) !== true) {
            return $record;
        }

        $requestUri = $record->context['request_uri'] ?? null;

        if (!\is_string($requestUri) || !str_contains($requestUri, '?')) {
            return $record;
        }

        // Symfony's matched-route log includes the full query string, which carries the credential.
        $context = $record->context;
        $context['request_uri'] = mb_strstr($requestUri, '?', true) . '?[redacted]';

        return $record->with(context: $context);
    }
}
