<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinderInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Storefront\Framework\Twig\IconExtension;
use Shopware\Storefront\Framework\Twig\NodeVisitor\IconOptimizerNodeVisitor;

/**
 * @internal
 *
 * @phpstan-import-type FeatureFlagConfig from Feature
 */
#[Package('discovery')]
#[CoversClass(IconExtension::class)]
class IconExtensionTest extends TestCase
{
    use EnvTestBehaviour;

    private const OPTIMIZATION_FLAG = 'TWIG_COMPILE_TIME_OPTIMIZATION';

    /**
     * @var array<string, FeatureFlagConfig>
     */
    private array $registeredFeaturesBackup;

    protected function setUp(): void
    {
        $this->registeredFeaturesBackup = Feature::getRegisteredFeatures();

        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            self::OPTIMIZATION_FLAG => ['default' => false],
        ]);

        $this->setEnvVars([
            'FEATURE_ALL' => 'false',
            self::OPTIMIZATION_FLAG => 'false',
        ]);
    }

    protected function tearDown(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures($this->registeredFeaturesBackup);
    }

    public function testRegistersIconTokenParser(): void
    {
        $tokenParsers = (new IconExtension())->getTokenParsers();

        static::assertCount(1, $tokenParsers);
        static::assertSame('sw_icon', $tokenParsers[0]->getTag());
    }

    public function testDoesNotRegisterVisitorWhenOptimizationIsInactive(): void
    {
        $extension = new IconExtension(static::createStub(TemplateFinderInterface::class));

        static::assertSame([], $extension->getNodeVisitors());
    }

    public function testDoesNotRegisterVisitorWithoutTemplateFinder(): void
    {
        $this->setEnvVars([self::OPTIMIZATION_FLAG => '1']);

        static::assertSame([], (new IconExtension())->getNodeVisitors());
    }

    public function testRegistersVisitorWhenOptimizationIsActiveAndTemplateFinderIsProvided(): void
    {
        $this->setEnvVars([self::OPTIMIZATION_FLAG => '1']);

        $nodeVisitors = (new IconExtension(static::createStub(TemplateFinderInterface::class)))->getNodeVisitors();

        static::assertCount(1, $nodeVisitors);
        static::assertInstanceOf(IconOptimizerNodeVisitor::class, $nodeVisitors[0]);
    }
}
