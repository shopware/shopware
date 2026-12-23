<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Script\Execution;

use Shopware\Core\Framework\Log\Package;
use Twig\Error\LoaderError;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * @internal only for use by the app-system
 */
#[Package('framework')]
class ScriptTwigLoader implements LoaderInterface
{
    public function __construct(private readonly Script $script)
    {
    }

    public function getSourceContext(string $name): Source
    {
        $script = $this->get($name);

        if ($script === null) {
            throw new LoaderError(\sprintf('Template "%s" is not defined.', $name));
        }

        return new Source($script->getScript(), $name);
    }

    public function getCacheKey(string $name): string
    {
        $parts = [
            $name, $this->script->getName(),
        ];

        if ($this->script->getScriptAppInformation()) {
            $parts[] = $this->script->getScriptAppInformation()->getAppId();
        }

        return implode('-', $parts);
    }

    public function isFresh(string $name, int $time): bool
    {
        $script = $this->get($name);

        if ($script === null) {
            return false;
        }

        return $script->getLastModified()->getTimestamp() < $time;
    }

    /**
     * @return bool
     */
    public function exists(string $name)
    {
        return $this->get($name) !== null;
    }

    private function get(string $name): ?Script
    {
        if ($this->script->getName() === $name) {
            return $this->script;
        }

        foreach ($this->script->getIncludes() as $include) {
            // lifecycle scripts also run while the app is inactive, then its includes are inactive too
            if ($include->getName() === $name && ($include->isActive() || !$this->script->isActive())) {
                return $include;
            }
        }

        return null;
    }
}
