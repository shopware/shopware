<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Twig\Extension;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinderInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\StorefrontFrameworkException;
use Shopware\Storefront\Framework\Twig\Extension\CmsTemplateExtension;
use Twig\Error\LoaderError;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsTemplateExtension::class)]
class CmsTemplateExtensionTest extends TestCase
{
    private const MISSING_TEMPLATE = '@Storefront/storefront/section/cms-section-deactivated-plugin.html.twig';

    private TestHandler $logHandler;

    protected function setUp(): void
    {
        $this->logHandler = new TestHandler();
    }

    public function testRegistersTheTwigFunction(): void
    {
        $extension = $this->createExtension(environment: 'prod', enforceThrow: false);

        $functionNames = array_map(static fn ($function) => $function->getName(), $extension->getFunctions());

        static::assertSame(['sw_has_cms_template'], $functionNames);
    }

    public function testExistingTemplateIsReportedWithoutLogging(): void
    {
        $extension = $this->createExtension(environment: 'prod', enforceThrow: false);

        static::assertTrue($extension->hasCmsTemplate('@Storefront/storefront/section/cms-section-default.html.twig'));
        static::assertFalse($this->logHandler->hasRecords(Level::Error));
    }

    public function testMissingTemplateIsSkippedAndLoggedInProduction(): void
    {
        $extension = $this->createExtension(environment: 'prod', enforceThrow: false);

        static::assertFalse($extension->hasCmsTemplate(self::MISSING_TEMPLATE));

        $records = $this->logHandler->getRecords();
        static::assertCount(1, $records);
        static::assertSame(Level::Error, $records[0]->level);

        $exception = $records[0]->context['exception'] ?? null;
        static::assertInstanceOf(StorefrontFrameworkException::class, $exception);
        static::assertSame(StorefrontFrameworkException::CMS_TEMPLATE_NOT_FOUND, $exception->getErrorCode());
        static::assertSame($exception->getMessage(), $records[0]->message);
        static::assertStringContainsString(self::MISSING_TEMPLATE, $exception->getMessage());
    }

    #[DataProvider('strictModeProvider')]
    public function testMissingTemplateThrowsInStrictMode(string $environment, bool $enforceThrow): void
    {
        $extension = $this->createExtension($environment, $enforceThrow);

        try {
            $extension->hasCmsTemplate(self::MISSING_TEMPLATE);
            static::fail('A missing CMS template must throw in strict mode');
        } catch (StorefrontFrameworkException $exception) {
            static::assertSame(StorefrontFrameworkException::CMS_TEMPLATE_NOT_FOUND, $exception->getErrorCode());
            static::assertInstanceOf(LoaderError::class, $exception->getPrevious());
        }

        static::assertFalse($this->logHandler->hasRecords(Level::Error));
    }

    public static function strictModeProvider(): \Generator
    {
        yield 'development environment throws for developer feedback' => ['dev', false];
        yield 'test environment throws for developer feedback' => ['test', false];
        yield 'production throws when throwing is enforced' => ['prod', true];
    }

    private function createExtension(string $environment, bool $enforceThrow): CmsTemplateExtension
    {
        $templateFinder = static::createStub(TemplateFinderInterface::class);
        $templateFinder->method('find')->willReturnCallback(static function (string $template): string {
            if ($template === self::MISSING_TEMPLATE) {
                throw new LoaderError(\sprintf('Unable to load template "%s".', $template));
            }

            return $template;
        });

        return new CmsTemplateExtension(
            $templateFinder,
            new Logger('test', [$this->logHandler]),
            $environment,
            $enforceThrow,
        );
    }
}
