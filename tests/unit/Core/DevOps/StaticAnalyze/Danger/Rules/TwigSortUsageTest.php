<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Rules;

use Danger\Config;
use Danger\Context;
use Danger\Struct\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\StaticAnalyze\Danger\Rules\TwigSortUsage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Stub\StubFile;
use Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Stub\StubPlatform;
use Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Stub\StubPullRequest;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigSortUsage::class)]
class TwigSortUsageTest extends TestCase
{
    public function testRuleIsRegisteredInDangerConfig(): void
    {
        $config = require \dirname(__DIR__, 7) . '/.danger.php';

        static::assertInstanceOf(Config::class, $config);
        static::assertCount(1, array_filter($config->getRules(), static fn (callable $rule): bool => $rule instanceof TwigSortUsage));
    }

    #[DataProvider('patches')]
    public function testRejectsAddedTwigSortFilters(string $name, string $status, string $patch, bool $expectFailure): void
    {
        $context = new Context(new StubPlatform(new StubPullRequest([
            new StubFile($name, $status, '', $patch),
        ])));

        (new TwigSortUsage())($context);

        static::assertSame($expectFailure, $context->hasFailures());
        static::assertFalse($context->hasWarnings());
        if ($expectFailure) {
            $message = $context->getFailures()[0];
            static::assertStringContainsString('Do not use the Twig `|sort` filter', $message);
            static::assertStringContainsString('every comparison', $message);
            static::assertStringContainsString('compares whole objects', $message);
            static::assertStringContainsString('Collection::sortBy($compute, $flags)', $message);
            static::assertStringContainsString($name, $message);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function patches(): iterable
    {
        $template = 'src/Storefront/Resources/views/storefront/example.html.twig';

        yield 'sort in a new template fails' => [$template, File::STATUS_ADDED, '+{{ products|sort }}', true];
        yield 'sort in a modified template fails' => [$template, File::STATUS_MODIFIED, '+{{ products|sort }}', true];
        yield 'sort with a comparator fails' => [$template, File::STATUS_MODIFIED, '+{{ products|sort((a, b) => a.name <=> b.name) }}', true];
        yield 'spaces around the filter name fail' => [$template, File::STATUS_MODIFIED, '+{{ products |  sort }}', true];
        yield 'sort before another filter fails' => [$template, File::STATUS_MODIFIED, '+{{ products|sort|reverse }}', true];
        yield 'multiline filter fails' => [$template, File::STATUS_MODIFIED, "+{{ products |\n+    sort }}", true];
        yield 'core document template fails too' => ['src/Core/Framework/Resources/views/documents/example.html.twig', File::STATUS_ADDED, '+{{ items|sort }}', true];
        yield 'removed sort is allowed' => [$template, File::STATUS_MODIFIED, '-{{ products|sort }}', false];
        yield 'existing sort in diff context is not newly introduced' => [$template, File::STATUS_MODIFIED, " {{ products|sort }}\n+<p>New text</p>", false];
        yield 'removed template is ignored' => [$template, File::STATUS_REMOVED, '+{{ products|sort }}', false];
        yield 'PHP files are ignored' => ['src/Example.php', File::STATUS_MODIFIED, '+// products|sort', false];
        yield 'collection method is allowed' => [$template, File::STATUS_MODIFIED, '+{{ products.sortByName() }}', false];
        yield 'other filter names are not confused with sort' => [$template, File::STATUS_MODIFIED, '+{{ products|sort_custom }}', false];
        yield 'text containing sort without a pipe is allowed' => [$template, File::STATUS_MODIFIED, '+{{ sort }}', false];
    }

    public function testReportsAllOffendingTemplatesInOneFailure(): void
    {
        $context = new Context(new StubPlatform(new StubPullRequest([
            new StubFile('first.html.twig', File::STATUS_ADDED, '', '+{{ first|sort }}'),
            new StubFile('second.html.twig', File::STATUS_MODIFIED, '', '+{{ second|sort }}'),
        ])));

        (new TwigSortUsage())($context);

        static::assertCount(1, $context->getFailures());
        static::assertStringContainsString('first.html.twig', $context->getFailures()[0]);
        static::assertStringContainsString('second.html.twig', $context->getFailures()[0]);
    }
}
