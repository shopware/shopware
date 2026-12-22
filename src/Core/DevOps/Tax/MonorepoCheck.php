<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('checkout')]
class MonorepoCheck
{
    public function __construct(
        private readonly string $projectDir,
        private readonly Filesystem $filesystem,
    ) {
    }

    public function isMonorepo(): bool
    {
        $composerPath = $this->projectDir . '/composer.json';
        if (!$this->filesystem->exists($composerPath)) {
            return false;
        }

        $composer = json_decode($this->filesystem->readFile($composerPath), true);

        return \is_array($composer) && ($composer['name'] ?? null) === 'shopware/platform';
    }
}
