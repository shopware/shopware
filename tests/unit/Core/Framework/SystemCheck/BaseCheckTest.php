<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\SystemCheck;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\BaseCheck;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Shopware\Core\Framework\SystemCheck\Check\Status;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(BaseCheck::class)]
class BaseCheckTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        static::assertSame(
            ['name' => 'MyCheck', 'category' => 'FEATURE', 'tags' => [], 'ttl' => 3600],
            (new MyCheck())->jsonSerialize(),
        );
    }
}

/**
 * @internal
 */
class MyCheck extends BaseCheck
{
    public function run(): Result
    {
        return new Result('MyCheck', Status::OK, 'fine', true);
    }

    public function category(): Category
    {
        return Category::FEATURE;
    }

    public function name(): string
    {
        return 'MyCheck';
    }

    protected function allowedSystemCheckExecutionContexts(): array
    {
        return [SystemCheckExecutionContext::CLI];
    }
}
