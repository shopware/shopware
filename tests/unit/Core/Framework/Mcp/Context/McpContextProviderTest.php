<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Context;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpContextProvider::class)]
class McpContextProviderTest extends TestCase
{
    public function testReturnsContextFromRequest(): void
    {
        $context = Context::createDefaultContext(new AdminApiSource(Uuid::randomHex()));

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $provider = new McpContextProvider($requestStack);

        static::assertSame($context, $provider->getContext());
    }

    public function testReturnsCLIContextWhenNoRequest(): void
    {
        $requestStack = new RequestStack();

        $provider = new McpContextProvider($requestStack);
        $context = $provider->getContext();

        static::assertSame(Context::createCLIContext()->getSource()::class, $context->getSource()::class);
    }

    public function testThrowsWhenRequestHasNoResolvedContext(): void
    {
        $request = new Request();

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $provider = new McpContextProvider($requestStack);

        $this->expectExceptionObject(McpException::missingAuthenticationContext());

        $provider->getContext();
    }

    /**
     * Context::isAllowed() grants every privilege to a source that is not an AdminApiSource,
     * so a request context with such a source must be refused like a missing one.
     */
    #[DataProvider('nonAdminSources')]
    public function testThrowsWhenRequestContextIsNotAnAdminApiContext(SystemSource|SalesChannelApiSource $source): void
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, Context::createDefaultContext($source));

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $provider = new McpContextProvider($requestStack);

        $this->expectExceptionObject(McpException::missingAuthenticationContext());

        $provider->getContext();
    }

    /**
     * @return iterable<string, array{SystemSource|SalesChannelApiSource}>
     */
    public static function nonAdminSources(): iterable
    {
        yield 'system source' => [new SystemSource()];
        yield 'sales channel source' => [new SalesChannelApiSource(Uuid::randomHex())];
    }
}
