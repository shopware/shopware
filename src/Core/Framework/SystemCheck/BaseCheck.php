<?php declare(strict_types=1);

namespace Shopware\Core\Framework\SystemCheck;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;
use Shopware\Core\Framework\Util\TimeUnit;

#[Package('framework')]
abstract class BaseCheck implements \JsonSerializable
{
    abstract public function run(): Result;

    abstract public function category(): Category;

    abstract public function name(): string;

    /**
     * How long a result of this check stays current, in seconds.
     */
    public function ttl(): int
    {
        return TimeUnit::HOUR_IN_SECONDS;
    }

    /**
     * Topics the check is about, for example "apps", so checks can be filtered by them.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        return [];
    }

    /**
     * @return array{name: string, category: string, tags: list<string>, ttl: int}
     */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name(),
            'category' => $this->category()->name,
            'tags' => $this->tags(),
            'ttl' => $this->ttl(),
        ];
    }

    public function allowedToRunIn(SystemCheckExecutionContext $context): bool
    {
        return \in_array($context, $this->allowedSystemCheckExecutionContexts(), true);
    }

    /**
     * @return list<SystemCheckExecutionContext>
     */
    abstract protected function allowedSystemCheckExecutionContexts(): array;
}
