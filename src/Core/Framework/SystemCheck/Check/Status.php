<?php declare(strict_types=1);

namespace Shopware\Core\Framework\SystemCheck\Check;

use Shopware\Core\Framework\Log\Package;

/**
 * @codeCoverageIgnore
 */
#[Package('framework')]
enum Status: string implements \JsonSerializable
{
    case OK = 'OK';
    case UNKNOWN = 'UNKNOWN';
    case SKIPPED = 'SKIPPED';
    case WARNING = 'WARNING';
    case ERROR = 'ERROR';
    case FAILURE = 'FAILURE';

    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
