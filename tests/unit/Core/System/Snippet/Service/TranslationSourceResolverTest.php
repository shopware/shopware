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
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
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
    private const PACKAGES_URL = 'https://example.com/releases/download';

    private const FILES_URL = 'https://example.com/files';

    /**
     * @var list<string>
     */
    private array $requestedUrls = [];

    private TagAwareAdapter $cache;

    private MockClock $clock;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->requestedUrls = [];
        $this->clock = new MockClock();
        // Built like `cache.object`, whose default lifetime also applies to items without an own one
        $this->cache = new TagAwareAdapter(new ArrayAdapter(defaultLifetime: 172800, clock: $this->clock));
        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
    }

    public function testInstallationOnTheNewestMinorReadsTheNewestTranslations(): void
    {
        $resolver = $this->createResolver('6.7.16.1', [
            $this->manifest('6.7.16.2'),
            new Response(404),
        ]);

        static::assertNull($resolver->getPackage());
        static::assertTrue($resolver->isSelectable());
        static::assertSame('https://example.com/translations', (string) $resolver->getRepositoryUrl());
        static::assertSame('https://example.com/metadata.json', (string) $resolver->getMetadataUrl());
        static::assertSame(
            [
                self::PACKAGES_URL . '/v6.7/manifest.json',
                self::PACKAGES_URL . '/v6.8/manifest.json',
            ],
            $this->requestedUrls,
        );
    }

    public function testInstallationBehindTheNewestMinorReadsItsReleasePackage(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [$this->manifest('6.7.16.2')]);

        static::assertSame('v6.7.15.3', $resolver->getPackage());
        static::assertFalse($resolver->isSelectable());
        static::assertSame(self::FILES_URL . '/v6.7.15.3/translations', (string) $resolver->getRepositoryUrl());
        static::assertSame(self::FILES_URL . '/v6.7.15.3/crowdin-metadata.json', (string) $resolver->getMetadataUrl());
        static::assertSame([self::PACKAGES_URL . '/v6.7/manifest.json'], $this->requestedUrls);
    }

    public function testInstallationOfAnOlderMajorReadsItsReleasePackage(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [
            $this->manifest('6.7.16.2'),
            $this->manifest('6.8.0.0'),
        ]);

        static::assertSame('v6.7.16.2', $resolver->getPackage());
    }

    public function testInstallationWithoutAPackageOfItsMajorReadsTheNewestTranslations(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [new Response(404), new Response(404)]);

        static::assertNull($resolver->getPackage());
    }

    public function testManifestWithoutShopwareVersionIsNoNewerMinor(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [
            new Response(200, [], '{"commit":"abc"}'),
            new Response(404),
        ]);

        static::assertNull($resolver->getPackage());
    }

    public function testReleasePackageIsReadWithoutAskingForNewerReleasesWhenConfigured(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [], releasePackageEnforced: true);

        static::assertSame('v6.7.16.2', $resolver->getPackage());
        static::assertSame(self::FILES_URL . '/v6.7.16.2/translations', (string) $resolver->getRepositoryUrl());
        static::assertSame([], $this->requestedUrls);
    }

    public function testReleasePackageIsReadWhenChosenInTheSystemConfig(): void
    {
        $systemConfigService = new StaticSystemConfigService();
        $resolver = $this->createResolver('6.7.16.2', [], systemConfigService: $systemConfigService);

        $resolver->useReleasePackage(true);

        static::assertTrue($resolver->usesReleasePackage());
        static::assertFalse($resolver->isReleasePackageEnforced());
        static::assertSame('v6.7.16.2', $resolver->getPackage());
        static::assertSame('v6.7.16.2', $resolver->getReleasePackage());
        static::assertSame([], $this->requestedUrls);
        static::assertTrue($systemConfigService->get(TranslationSourceResolver::USE_RELEASE_PACKAGE_CONFIG));
    }

    public function testEnforcedReleasePackageIgnoresTheSystemConfig(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [], releasePackageEnforced: true);

        $resolver->useReleasePackage(false);

        static::assertTrue($resolver->usesReleasePackage());
        static::assertTrue($resolver->isReleasePackageEnforced());
        static::assertFalse($resolver->isSelectable());
        static::assertSame('v6.7.16.2', $resolver->getPackage());
    }

    public function testUnreadableSystemConfigReadsTheNewestTranslations(): void
    {
        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService->method('getBool')->willThrowException(new \RuntimeException('No database'));

        $resolver = $this->createResolver(
            '6.7.16.2',
            [$this->manifest('6.7.16.2'), new Response(404)],
            systemConfigService: $systemConfigService,
        );

        static::assertFalse($resolver->usesReleasePackage());
        static::assertNull($resolver->getPackage());
    }

    #[DataProvider('provideVersionsWithoutPackage')]
    public function testVersionThatIsNoReleaseReadsTheNewestTranslations(string $shopwareVersion): void
    {
        $resolver = $this->createResolver($shopwareVersion, [], releasePackageEnforced: true);

        static::assertNull($resolver->getPackage());
        static::assertSame('https://example.com/translations', (string) $resolver->getRepositoryUrl());
        static::assertSame([], $this->requestedUrls);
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
    }

    public function testNewestTranslationsAreReadWithoutArchivePackagesUrl(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [], packagesUrl: null);

        static::assertNull($resolver->getPackage());
        static::assertSame([], $this->requestedUrls);
    }

    public function testDecisionIsCached(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [$this->manifest('6.7.16.2')]);

        static::assertSame('v6.7.15.3', $resolver->getPackage());
        static::assertSame('v6.7.15.3', $resolver->getPackage());
        static::assertCount(1, $this->requestedUrls);
    }

    public function testDecisionForTheNewestTranslationsIsCached(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [$this->manifest('6.7.16.2'), new Response(404)]);

        static::assertNull($resolver->getPackage());
        static::assertNull($resolver->getPackage());
        static::assertCount(2, $this->requestedUrls);
    }

    public function testFailingRequestReadsTheNewestTranslationsForTheWholeOperation(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [
            new ConnectException('Connection refused', new Request('GET', self::PACKAGES_URL)),
            $this->manifest('6.7.16.2'),
        ]);

        static::assertNull($resolver->getPackage());
        static::assertNull($resolver->getPackage());
        static::assertCount(1, $this->requestedUrls);
    }

    public function testFailingRequestIsAskedAgainAfterAQuarterOfAnHour(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [
            new ConnectException('Connection refused', new Request('GET', self::PACKAGES_URL)),
            $this->manifest('6.7.16.2'),
        ]);

        static::assertNull($resolver->getPackage());

        $this->clock->sleep(901);

        static::assertSame('v6.7.15.3', $resolver->getPackage());
    }

    public function testInstallationOnTheNewestMinorIsAskedAgainAfterADay(): void
    {
        $resolver = $this->createResolver('6.7.16.2', [
            $this->manifest('6.7.16.2'),
            new Response(404),
            $this->manifest('6.7.17.0'),
        ]);

        static::assertNull($resolver->getPackage());

        $this->clock->sleep(86401);

        static::assertSame('v6.7.16.2', $resolver->getPackage());
    }

    public function testInstallationBehindTheNewestMinorIsNotAskedAgain(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [$this->manifest('6.7.16.2')]);

        static::assertSame('v6.7.15.3', $resolver->getPackage());

        $this->clock->sleep(86400 * 365);

        static::assertSame('v6.7.15.3', $resolver->getPackage());
        static::assertCount(1, $this->requestedUrls);
    }

    public function testInstallationBehindTheNewestMinorStaysBehindAfterACacheClearAndAFailingRequest(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [
            $this->manifest('6.7.16.2'),
            new ConnectException('Connection refused', new Request('GET', self::PACKAGES_URL)),
        ]);

        static::assertSame('v6.7.15.3', $resolver->getPackage());

        $this->cache->clear();

        static::assertSame('v6.7.15.3', $resolver->getPackage());
        static::assertFalse($resolver->isSelectable());
        static::assertCount(1, $this->requestedUrls);
    }

    public function testBeingBehindTheNewestMinorIsRememberedNextToTheTranslations(): void
    {
        $this->createResolver('6.7.15.3', [$this->manifest('6.7.16.2')])->getPackage();

        static::assertSame(
            ['shopwareVersion' => '6.7.15.3', 'package' => 'v6.7.15.3'],
            json_decode($this->filesystem->read('translation/translation-source.lock'), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    public function testInstallationOnTheNewestMinorRemembersNothing(): void
    {
        $this->createResolver('6.7.16.2', [$this->manifest('6.7.16.2'), new Response(404)])->getPackage();

        static::assertFalse($this->filesystem->fileExists('translation/translation-source.lock'));
    }

    public function testRememberedAnswerOfAnotherShopwareVersionIsIgnored(): void
    {
        $this->createResolver('6.7.15.3', [$this->manifest('6.7.16.2')])->getPackage();
        $this->cache->clear();

        $resolver = $this->createResolver('6.7.16.2', [$this->manifest('6.7.16.2'), new Response(404)]);

        static::assertNull($resolver->getPackage());
    }

    public function testUnreadableRememberedAnswerIsAskedForAgain(): void
    {
        $this->filesystem->write('translation/translation-source.lock', 'no json');

        $resolver = $this->createResolver('6.7.15.3', [$this->manifest('6.7.16.2')]);

        static::assertSame('v6.7.15.3', $resolver->getPackage());
        static::assertCount(1, $this->requestedUrls);
    }

    public function testFilesystemThatCannotBeWrittenDoesNotBlockTheReleasePackage(): void
    {
        $filesystem = static::createStub(FilesystemOperator::class);
        $filesystem->method('read')->willThrowException(UnableToReadFile::fromLocation('translation/translation-source.lock'));
        $filesystem->method('write')->willThrowException(UnableToWriteFile::atLocation('translation/translation-source.lock'));

        $resolver = $this->createResolver('6.7.15.3', [$this->manifest('6.7.16.2')], filesystem: $filesystem);

        static::assertSame('v6.7.15.3', $resolver->getPackage());
    }

    public function testServerErrorReadsTheNewestTranslations(): void
    {
        $resolver = $this->createResolver('6.7.15.3', [new Response(500)]);

        static::assertNull($resolver->getPackage());
    }

    private function manifest(string $shopwareVersion): Response
    {
        return new Response(200, [], json_encode(['shopwareVersion' => $shopwareVersion], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<Response|\Throwable> $responses
     */
    private function createResolver(
        string $shopwareVersion,
        array $responses,
        bool $releasePackageEnforced = false,
        ?string $packagesUrl = self::PACKAGES_URL,
        ?string $filesUrl = self::FILES_URL,
        ?SystemConfigService $systemConfigService = null,
        ?FilesystemOperator $filesystem = null,
    ): TranslationSourceResolver {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::tap(function (Request $request): void {
            $this->requestedUrls[] = (string) $request->getUri();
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
                archivePackagesUrl: $packagesUrl === null ? null : new Uri($packagesUrl),
                packageFilesUrl: $filesUrl === null ? null : new Uri($filesUrl),
            ),
            new Client(['handler' => $handler]),
            $this->cache,
            $shopwareVersion,
            $releasePackageEnforced,
            $systemConfigService ?? new StaticSystemConfigService(),
            $filesystem ?? $this->filesystem,
        );
    }
}
