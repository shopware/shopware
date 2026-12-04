<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Source;

use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[Package('framework')]
readonly class Local implements Source
{
    public function __construct(private string $projectRoot)
    {
    }

    public static function getName(): string
    {
        return 'local';
    }

    public function supports(Manifest|AppEntity $app): bool
    {
        if ($app->getSourceType() !== null && $app->getSourceType() !== self::getName()) {
            return false;
        }

        return match (true) {
            $app instanceof AppEntity => $app->getSourceType() === $this->getName(),
            $app instanceof Manifest => is_dir(\dirname($app->getPath())),
        };
    }

    public function getFilesystem(AppEntity|Manifest $app): Filesystem
    {
        return new Filesystem(
            match (true) {
                $app instanceof AppEntity => str_starts_with($app->getPath(), $this->projectRoot)
                        ? $app->getPath()
                        : Path::join($this->projectRoot, $app->getPath()),
                $app instanceof Manifest => $app->getPath(),
            }
        );
    }

    /**
     * @param array<Filesystem> $filesystems
     */
    public function reset(array $filesystems): void
    {
    }
}
