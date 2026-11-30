<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1795424732FixGoogleProductExportTemplatePrice;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1795424732FixGoogleProductExportTemplatePrice::class)]
class Migration1795424732FixGoogleProductExportTemplatePriceTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const ADMIN_ROOT = __DIR__ . '/../../../../src/Administration/Resources/app/administration/src/module/sw-sales-channel/';

    private const FIXTURES = __DIR__ . '/../../../../src/Core/Migration/Fixtures/productComparison-export-profiles/';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1795424732, (new Migration1795424732FixGoogleProductExportTemplatePrice())->getCreationTimestamp());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function googleTemplateProvider(): iterable
    {
        yield 'google product comparison' => ['product-export-templates/google-product-search-de/body.xml.twig'];
        yield 'agentic commerce google' => ['agentic-product-export-templates/google/body.xml.twig'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shippedGoogleFixtureProvider(): iterable
    {
        yield 'old-template-google' => ['old-template-google.xml.twig'];
        yield 'new-template-google' => ['new-template-google.xml.twig'];
        yield 'next-19135 old' => ['next-19135/body_old.xml.twig'];
        yield 'next-19135 new' => ['next-19135/body_new.xml.twig'];
        yield 'next-39314 old' => ['next-39314/google_old.xml.twig'];
        yield 'next-39314 new' => ['next-39314/google_new.xml.twig'];
        yield 'issue-12852 old' => ['issue-12852/google_old.xml.twig'];
        yield 'issue-12852 new' => ['issue-12852/google_new.xml.twig'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherFeedTemplateProvider(): iterable
    {
        yield 'idealo' => ['product-export-templates/idealo/body.csv.twig'];
        yield 'billiger.de' => ['product-export-templates/billiger-de/body.csv.twig'];
        yield 'agentic commerce open-ai' => ['agentic-product-export-templates/open-ai/body.json.twig'];
    }

    #[DataProvider('googleTemplateProvider')]
    public function testMigrationFixesTheShippedGoogleTemplates(string $adminPath): void
    {
        $shipped = $this->readFile(self::ADMIN_ROOT . $adminPath);
        $beforeFix = str_replace('calculatedPrices.first', 'calculatedPrices.last', $shipped);
        static::assertNotSame($shipped, $beforeFix);

        $id = $this->insertProductExport($beforeFix);

        $migration = new Migration1795424732FixGoogleProductExportTemplatePrice();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $row = $this->fetchProductExport($id);
        static::assertSame($shipped, $row['body']);
        static::assertNotNull($row['updatedAt']);
    }

    #[DataProvider('shippedGoogleFixtureProvider')]
    public function testMigrationFixesOlderShippedGoogleTemplates(string $fixture): void
    {
        $older = $this->readFile(self::FIXTURES . $fixture);
        static::assertStringContainsString('{% set price = product.calculatedPrices.last %}', $older);

        $id = $this->insertProductExport($older);

        (new Migration1795424732FixGoogleProductExportTemplatePrice())->update($this->connection);

        static::assertSame(
            str_replace('calculatedPrices.last', 'calculatedPrices.first', $older),
            $this->fetchProductExport($id)['body'],
        );
    }

    public function testMigrationLeavesACustomizedGoogleTemplateAlone(): void
    {
        $shipped = $this->readFile(self::ADMIN_ROOT . 'product-export-templates/google-product-search-de/body.xml.twig');
        $customized = str_replace('calculatedPrices.first', 'calculatedPrices.last', $shipped) . "<!-- customized -->\n";

        $id = $this->insertProductExport($customized);

        (new Migration1795424732FixGoogleProductExportTemplatePrice())->update($this->connection);

        $row = $this->fetchProductExport($id);
        static::assertSame($customized, $row['body']);
        static::assertNull($row['updatedAt']);
    }

    #[DataProvider('otherFeedTemplateProvider')]
    public function testMigrationLeavesOtherFeedsAlone(string $adminPath): void
    {
        $template = $this->readFile(self::ADMIN_ROOT . $adminPath);
        static::assertStringContainsString('calculatedPrices.last', $template);

        $id = $this->insertProductExport($template);

        (new Migration1795424732FixGoogleProductExportTemplatePrice())->update($this->connection);

        $row = $this->fetchProductExport($id);
        static::assertSame($template, $row['body']);
        static::assertNull($row['updatedAt']);
    }

    /**
     * @return array{body: string, updatedAt: ?string}
     */
    private function fetchProductExport(string $id): array
    {
        /** @var array{body: string, updatedAt: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT body_template AS body, updated_at AS updatedAt FROM product_export WHERE id = ?',
            [$id],
        );
        static::assertIsArray($row);

        return $row;
    }

    private function insertProductExport(string $body): string
    {
        $id = Uuid::randomBytes();
        $productStreamId = Uuid::randomBytes();
        $now = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $this->connection->insert('product_stream', [
            'id' => $productStreamId,
            'created_at' => $now,
        ]);

        $this->connection->insert(
            'product_export',
            [
                'id' => $id,
                'product_stream_id' => $productStreamId,
                'sales_channel_id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL),
                'file_name' => Uuid::randomHex(),
                'access_key' => 'SWPERXF3DUTXS0JGRWRWWDHMTA',
                'encoding' => 'UTF-8',
                'file_format' => 'xml',
                '`interval`' => 86400,
                'body_template' => $body,
                'created_at' => $now,
                'currency_id' => Uuid::fromHexToBytes(Defaults::CURRENCY),
            ],
            [
                'id' => 'binary',
                'product_stream_id' => 'binary',
                'sales_channel_id' => 'binary',
                'currency_id' => 'binary',
            ],
        );

        return $id;
    }

    private function readFile(string $path): string
    {
        $content = file_get_contents($path);
        static::assertNotFalse($content);

        return $content;
    }
}
