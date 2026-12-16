<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Seo;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandler;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Database\MySQLFactory;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Telemetry\Doctrine\QueryCounter;
use Shopware\Core\Framework\Telemetry\Doctrine\QueryCountMiddleware;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('inventory')]
class SeoUrlPlaceholderHandlerTest extends TestCase
{
    private Connection $connection;

    private QueryCounter $queryCounter;

    protected function setUp(): void
    {
        $this->queryCounter = new QueryCounter();
        $this->connection = MySQLFactory::create([new QueryCountMiddleware($this->queryCounter)]);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->connection->close();
    }

    #[DataProvider('batchSizeProvider')]
    public function testReplaceBatchesUniquePathsAndPrefersSalesChannelUrls(int $pathCount, int $queryCount): void
    {
        $connection = $this->connection;
        $context = Generator::generateSalesChannelContext();
        $handler = new SeoUrlPlaceholderHandler(new RequestStack(), static::createStub(RouterInterface::class), $connection);
        $placeholders = [];
        $expected = [];
        $paths = [];

        for ($i = 0; $i < $pathCount; ++$i) {
            $id = Uuid::randomHex();
            $path = '/detail/' . $id;
            $paths[] = $path;
            $placeholders[] = SeoUrlPlaceholderHandler::DOMAIN_PLACEHOLDER . $path . '#';
            $seoPath = $path;

            if ($i === 0 || $i === 1 || $i === $pathCount - 1) {
                $seoPath = 'default-' . $id;
                $row = [
                    'id' => Uuid::randomBytes(),
                    'language_id' => Uuid::fromHexToBytes($context->getLanguageId()),
                    'sales_channel_id' => null,
                    'foreign_key' => Uuid::fromHexToBytes($id),
                    'route_name' => 'frontend.detail.page',
                    'path_info' => $path,
                    'seo_path_info' => $seoPath,
                    'is_canonical' => 1,
                    'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                ];
                $connection->insert('seo_url', $row);

                if ($i !== 1) {
                    $seoPath = 'specific-' . $id;
                    $row['id'] = Uuid::randomBytes();
                    $row['sales_channel_id'] = Uuid::fromHexToBytes($context->getSalesChannelId());
                    $row['seo_path_info'] = $seoPath;
                    $connection->insert('seo_url', $row);
                }
            }

            $expected[] = 'https://example.com/' . ltrim($seoPath, '/');
        }

        $placeholders[] = $placeholders[0];
        $expected[] = $expected[0];
        $placeholders[] = SeoUrlPlaceholderHandler::DOMAIN_PLACEHOLDER . str_replace('/', '\\/', $paths[2]) . '#';
        $expected[] = 'https://example.com' . $paths[2];

        $queriesBefore = $this->queryCounter->count();

        $actual = $handler->replace(implode(' ', $placeholders), 'https://example.com', $context);

        static::assertSame($queryCount, $this->queryCounter->count() - $queriesBefore);
        static::assertSame(implode(' ', $expected), $actual);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function batchSizeProvider(): iterable
    {
        yield 'duplicate paths do not overflow a full batch' => [1000, 1];
        yield 'one additional unique path starts a second batch' => [1001, 2];
    }
}
