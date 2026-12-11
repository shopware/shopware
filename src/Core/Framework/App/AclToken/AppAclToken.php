<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\AclToken;

use Shopware\Core\Framework\JWT\Struct\JWTStruct;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal only for use by the app-system
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
class AppAclToken extends JWTStruct
{
    public string $shopId;

    public string $shopUrl;

    public string $appName;

    public string $appVersion;

    public string $integrationId;

    /**
     * @var list<string>
     */
    public array $permissions = [];
}
