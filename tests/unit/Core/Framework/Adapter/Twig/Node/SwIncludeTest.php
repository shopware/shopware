<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig\Node;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Extension\NodeExtension;
use Shopware\Core\Framework\Adapter\Twig\Node\SwInclude;
use Shopware\Core\Framework\Log\Package;
use Twig\Compiler;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ConstantExpression;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SwInclude::class)]
class SwIncludeTest extends TestCase
{
    #[DataProvider('ignoreMissingProvider')]
    public function testCompileResolvesTheTemplateThroughTheFinder(bool $ignoreMissing, string $expectedStart): void
    {
        $node = new SwInclude(new ConstantExpression('@Storefront/storefront/base.html.twig', 1), null, false, $ignoreMissing, 1);

        $compiler = new Compiler(new Environment(new ArrayLoader()));
        $compiler->compile($node);
        $source = $compiler->getSource();

        static::assertStringContainsString($expectedStart, $source);
        static::assertStringContainsString('$finder = $this->env->getExtension(\'' . NodeExtension::class . '\')->getFinder();', $source);
        static::assertStringContainsString('$includeTemplate = $finder->find("@Storefront/storefront/base.html.twig");', $source);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function ignoreMissingProvider(): iterable
    {
        yield 'include' => [false, 'yield from ((function () use ($context, $blocks) {'];
        yield 'include with ignore missing' => [true, "try {\n"];
    }
}
