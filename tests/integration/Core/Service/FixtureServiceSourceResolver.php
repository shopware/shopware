<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Service;

use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;
use Shopware\Core\Service\AppInfo;
use Shopware\Core\Service\ServiceSourceResolver;

/**
 * Uses committed app files while retaining real service source selection.
 *
 * @internal
 */
#[Package('framework')]
class FixtureServiceSourceResolver extends ServiceSourceResolver
{
    public function __construct()
    {
    }

    public function filesystem(Manifest|AppEntity $app): Filesystem
    {
        return self::fixture($app instanceof Manifest ? $app->getMetadata()->getName() : $app->getName());
    }

    public function filesystemForVersion(AppInfo $appInfo): Filesystem
    {
        return self::fixture($appInfo->name);
    }

    private static function fixture(string $name): Filesystem
    {
        return new Filesystem(\sprintf('%s/_fixtures/%s', __DIR__, $name));
    }
}
