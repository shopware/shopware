<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\Snippet\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Snippet\DataTransfer\Language\LanguageCollection;
use Shopware\Core\System\Snippet\DataTransfer\PluginMapping\PluginMappingCollection;
use Shopware\Core\System\Snippet\Service\TranslationSourceResolver;
use Shopware\Core\System\Snippet\Struct\TranslationConfig;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(TranslationSourceResolver::class)]
class TranslationSourceResolverTest extends TestCase
{
    private const FILES_URL = 'https://example.com/files';

    /**
     * @var list<string>
     */
    private array $requests = [];

    private TagAwareAdapter $cache;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->requests = [];
        $this->clock = new MockClock();
        // Built like `cache.object`, whose default lifetime also applies to items without an own one
        $this->cache = new TagAwareAdapter(new ArrayAdapter(defaultLifetime: 172800, clock: $this->clock));
    }

    public function testReleaseReadsItsPackageByDefault(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [new Response(200)]);

        static::assertTrue($resolver->usesReleasePackage());
        static::assertSame('v6.7.16.2', $resolver->getPackage());
        static::assertSame('v6.7.16.2', $resolver->getReleasePackage());
        static::assertSame(self::FILES_URL . '/v6.7.16.2/translations', (string) $resolver->getRepositoryUrl());
        static::assertSame(self::FILES_URL . '/v6.7.16.2/crowdin-metadata.json', (string) $resolver->getMetadataUrl());
        static::assertSame(['HEAD ' . self::FILES_URL . '/v6.7.16.2/crowdin-metadata.json'], $this->requests);
    }

    public function testReleaseCanChooseTheNewestTranslations(): void
    {
        $systemConfigService = new StaticSystemConfigService();
        $resolver = $this->createResolver('6.7.16.2', [], systemConfigService: $systemConfigService);

        static::assertTrue($resolver->isSelectable());

        $resolver->useReleasePackage(false);

        static::assertFalse($resolver->usesReleasePackage());
        static::assertNull($resolver->getPackage());
        static::assertSame('v6.7.16.2', $resolver->getReleasePackage());
        static::assertSame('https://example.com/translations', (string) $resolver->getRepositoryUrl());
        static::assertSame('https://example.com/metadata.json', (string) $resolver->getMetadataUrl());
        static::assertSame([], $this->requests);
        static::assertFalse($systemConfigService->get(TranslationSourceResolver::USE_RELEASE_PACKAGE_CONFIG));
    }

    public function testReleaseCanChooseItsPackageAgain(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [new Response(200)]);

        $resolver->useReleasePackage(false);
        $resolver->useReleasePackage(true);

        static::assertTrue($resolver->usesReleasePackage());
        static::assertSame('v6.7.16.2', $resolver->getPackage());
    }

    public function testEnforcedReleasePackageIgnoresTheSystemConfig(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [new Response(200)], releasePackageEnforced: true);

        $resolver->useReleasePackage(false);

        static::assertTrue($resolver->usesReleasePackage());
        static::assertTrue($resolver->isReleasePackageEnforced());
        static::assertFalse($resolver->isSelectable());
        static::assertSame('v6.7.16.2', $resolver->getPackage());
    }

    public function testUnreadableSystemConfigReadsTheReleasePackage(): void
    {
        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService->method('get')->willThrowException(new \RuntimeException('No database'));

        $resolver = $this->createResolver('6.7.16.2', [new Response(200)], systemConfigService: $systemConfigService);

        static::assertTrue($resolver->usesReleasePackage());
        static::assertSame('v6.7.16.2', $resolver->getPackage());
    }

    #[DataProvider('provideVersionsWithoutPackage')]
    public function testVersionThatIsNoReleaseReadsTheNewestTranslations(string $shopwareVersion): void
    {
        $resolver = $this->createResolver($shopwareVersion, [], releasePackageEnforced: true);

        static::assertNull($resolver->getPackage());
        static::assertNull($resolver->getReleasePackage());
        static::assertFalse($resolver->isSelectable());
        static::assertSame('https://example.com/translations', (string) $resolver->getRepositoryUrl());
        static::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideVersionsWithoutPackage(): iterable
    {
        yield 'development version' => ['6.7.9999999.9999999-dev'];
        yield 'release candidate' => ['6.8.0.0-rc1'];
        yield 'three segments' => ['6.7.16'];
        yield 'trailing newline' => ["6.7.16.2\n"];
    }

    public function testNewestTranslationsAreReadWithoutPackageFilesUrl(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [], releasePackageEnforced: true, filesUrl: null);

        static::assertNull($resolver->getPackage());
        static::assertSame('https://example.com/metadata.json', (string) $resolver->getMetadataUrl());
        static::assertSame([], $this->requests);
    }

    /**
     * @param list<Response> $responses
     * @param list<string> $expectedProbes
     */
    #[DataProvider('provideUnpublishedReleasePackages')]
    public function testNewestPackageBelowTheReleaseStandsInForAnUnpublishedPackage(
        string $shopwareVersion,
        array $responses,
        ?string $expectedPackage,
        array $expectedProbes,
    ): void {
        $resolver = $this->createResolver($shopwareVersion, $responses);

        static::assertSame($expectedPackage, $resolver->getPackage());
        static::assertSame(
            array_map(static fn (string $package): string => 'HEAD ' . self::FILES_URL . '/' . $package . '/crowdin-metadata.json', $expectedProbes),
            $this->requests,
        );
    }

    /**
     * @return iterable<string, array{string, list<Response>, string|null, list<string>}>
     */
    public static function provideUnpublishedReleasePackages(): iterable
    {
        yield 'new patch release reads the first release of its minor' => [
            '6.7.16.3',
            [new Response(404), new Response(200)],
            'v6.7.16.0',
            ['v6.7.16.3', 'v6.7.16.0'],
        ];

        yield 'new minor release reads the first release of the minor before it' => [
            '6.7.17.0',
            [new Response(404), new Response(200)],
            'v6.7.16.0',
            ['v6.7.17.0', 'v6.7.16.0'],
        ];

        yield 'patch release of a new minor reads the minor before it' => [
            '6.7.17.1',
            [new Response(404), new Response(404), new Response(200)],
            'v6.7.16.0',
            ['v6.7.17.1', 'v6.7.17.0', 'v6.7.16.0'],
        ];

        yield 'release without any package below it reads the newest translations' => [
            '6.7.1.2',
            [new Response(404), new Response(404), new Response(404)],
            null,
            ['v6.7.1.2', 'v6.7.1.0', 'v6.7.0.0'],
        ];

        yield 'first release of a major has no minor before it' => [
            '6.8.0.0',
            [new Response(404)],
            null,
            ['v6.8.0.0'],
        ];
    }

    public function testPublishedReleasePackageIsNotAskedForAgainWithinADay(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [new Response(200)]);

        static::assertSame('v6.7.16.2', $resolver->getPackage());

        $this->clock->sleep(86399);

        static::assertSame('v6.7.16.2', $resolver->getPackage());
        static::assertCount(1, $this->requests);
    }

    public function testStandInIsReplacedOnceTheReleasePackageIsPublished(): void
    {
        $resolver = $this->createResolver('6.7.17.0', [new Response(404), new Response(200), new Response(200)]);

        static::assertSame('v6.7.16.0', $resolver->getPackage());
        static::assertSame('v6.7.16.0', $resolver->getPackage());
        static::assertCount(2, $this->requests);

        $this->clock->sleep(901);

        static::assertSame('v6.7.17.0', $resolver->getPackage());
    }

    public function testNewestTranslationsAsStandInAreAskedForAgainAfterAQuarterOfAnHour(): void
    {
        $resolver = $this->createResolver('6.8.0.0', [new Response(404), new Response(200)]);

        static::assertNull($resolver->getPackage());

        $this->clock->sleep(901);

        static::assertSame('v6.8.0.0', $resolver->getPackage());
    }

    /**
     * @param list<Response|\Throwable> $responses
     */
    #[DataProvider('provideFailingRequests')]
    public function testFailingRequestNeverReadsTheNewestTranslations(array $responses): void
    {
        $resolver = $this->createResolver('6.7.16.2', $responses);

        static::assertSame('v6.7.16.2', $resolver->getPackage());
        static::assertSame('v6.7.16.2', $resolver->getPackage());
        static::assertCount(1, $this->requests);
    }

    /**
     * @return iterable<string, array{list<Response|\Throwable>}>
     */
    public static function provideFailingRequests(): iterable
    {
        yield 'unreachable repository' => [[new ConnectException('Connection refused', new Request('HEAD', self::FILES_URL))]];
        yield 'server error' => [[new Response(500)]];
        yield 'forbidden' => [[new Response(403)]];
    }

    public function testFailingRequestReadsTheFirstPackageThatIsNotKnownToBeMissing(): void
    {
        $resolver = $this->createResolver('6.7.18.1', [
            new Response(404),
            new ConnectException('Connection timed out', new Request('HEAD', self::FILES_URL)),
        ]);

        static::assertSame('v6.7.18.0', $resolver->getPackage(), 'v6.7.18.1 answered 404, so its metadata cannot be read');
        static::assertSame([
            'HEAD ' . self::FILES_URL . '/v6.7.18.1/crowdin-metadata.json',
            'HEAD ' . self::FILES_URL . '/v6.7.18.0/crowdin-metadata.json',
        ], $this->requests);
    }

    public function testFailingRequestIsAskedAgainAfterAQuarterOfAnHour(): void
    {
        $resolver = $this->createResolver('6.7.17.0', [
            new ConnectException('Connection refused', new Request('HEAD', self::FILES_URL)),
            new Response(404),
            new Response(200),
        ]);

        static::assertSame('v6.7.17.0', $resolver->getPackage());

        $this->clock->sleep(901);

        static::assertSame('v6.7.16.0', $resolver->getPackage());
    }

    /**
     * @param list<Response|\Throwable> $responses
     */
    private function createResolver(
        string $shopwareVersion,
        array $responses,
        bool $releasePackageEnforced = false,
        ?string $filesUrl = self::FILES_URL,
        ?SystemConfigService $systemConfigService = null,
    ): TranslationSourceResolver {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::tap(function (Request $request): void {
            $this->requests[] = $request->getMethod() . ' ' . $request->getUri();
        }));

        return new TranslationSourceResolver(
            new TranslationConfig(
                new Uri('https://example.com/translations'),
                [],
                [],
                new LanguageCollection(),
                new PluginMappingCollection(),
                new Uri('https://example.com/metadata.json'),
                [],
                packageFilesUrl: $filesUrl === null ? null : new Uri($filesUrl),
            ),
            new Client(['handler' => $handler]),
            $this->cache,
            $shopwareVersion,
            $releasePackageEnforced,
            $systemConfigService ?? new StaticSystemConfigService(),
        );
    }
}
