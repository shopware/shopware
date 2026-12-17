<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutDefaultChanger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('framework')]
class LayoutDefaultChangerTest extends TestCase
{
    use ClockSensitiveTrait;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use LayoutOverviewFixtureBehaviour;
    use SalesChannelApiTestBehaviour;

    private const PRODUCT_DEFAULT = ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT;

    private LayoutDefaultChanger $changer;

    protected function setUp(): void
    {
        $this->setUpOverviewFixtures();
        $this->changer = static::getContainer()->get(LayoutDefaultChanger::class);
    }

    protected function tearDown(): void
    {
        $this->unsetDefaults();
    }

    #[Group('spec:ES-MANAGE-008')]
    #[TestDox('makes a template the default for all sales channels, so the previous default is not the default')]
    public function testMakesATemplateTheDefaultForAllSalesChannels(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->setDefault(self::PRODUCT_DEFAULT, 'Product Detail');

        $this->changer->makeDefault($wideId);

        static::assertSame($wideId, static::getContainer()->get(SystemConfigService::class)->get(self::PRODUCT_DEFAULT));
        $defaults = array_column($this->loadPage()['items'], 'default', 'name');
        static::assertTrue($defaults['Product Detail Wide']);
        static::assertFalse($defaults['Product Detail']);
    }

    #[Group('spec:ES-MANAGE-040')]
    #[TestDox('names the sales channel that keeps its own default, and keeps it when the default for all sales channels changes')]
    public function testKeepsTheDefaultOfASalesChannel(): void
    {
        $madamePinselId = $this->createStorefront('Madame Pinsel');
        $b2bId = $this->createStorefront('Madame Pinsel B2B');
        $this->fixtures->createLayout('Product Detail', 'product');
        $b2bLayoutId = $this->fixtures->createLayout('Product Detail B2B', 'product');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->setDefault(self::PRODUCT_DEFAULT, 'Product Detail');
        $this->setDefault(self::PRODUCT_DEFAULT, 'Product Detail B2B', $b2bId);

        static::assertSame([[
            'salesChannelId' => $b2bId,
            'salesChannelName' => 'Madame Pinsel B2B',
            'layoutId' => $b2bLayoutId,
            'layoutName' => 'Product Detail B2B',
        ]], $this->changer->loadKeptDefaults($wideId, $this->context));

        $this->changer->makeDefault($wideId);

        $systemConfig = static::getContainer()->get(SystemConfigService::class);
        static::assertSame($wideId, $systemConfig->get(self::PRODUCT_DEFAULT, $madamePinselId));
        static::assertSame($b2bLayoutId, $systemConfig->get(self::PRODUCT_DEFAULT, $b2bId));
        $items = array_column($this->loadPage()['items'], null, 'name');
        static::assertSame([['id' => $b2bId, 'name' => 'Madame Pinsel B2B']], $items['Product Detail B2B']['defaultSalesChannels']);
    }

    #[TestDox('names only the sales channels that keep a different template of the kind, ordered by name')]
    public function testNamesOnlyTheSalesChannelsThatKeepADifferentTemplate(): void
    {
        $atelier = $this->createStorefront('Atelier');
        $zebra = $this->createStorefront('Zebra');
        $sameTemplate = $this->createStorefront('Same template');
        $categoryOnly = $this->createStorefront('Category only');
        $this->fixtures->createLayout('Product Detail Atelier', 'product');
        $this->fixtures->createLayout('Product Detail Zebra', 'product');
        $this->fixtures->createLayout('Sale category', 'category');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->setDefault(self::PRODUCT_DEFAULT, 'Product Detail Zebra', $zebra);
        $this->setDefault(self::PRODUCT_DEFAULT, 'Product Detail Atelier', $atelier);
        $this->setDefault(self::PRODUCT_DEFAULT, 'Product Detail Wide', $sameTemplate);
        $this->setDefault(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Sale category', $categoryOnly);

        $kept = $this->changer->loadKeptDefaults($wideId, $this->context);

        static::assertSame(
            ['Atelier' => 'Product Detail Atelier', 'Zebra' => 'Product Detail Zebra'],
            array_column($kept, 'layoutName', 'salesChannelName'),
        );
    }

    #[TestDox('does not make a template the default that a different request deleted while it waited for the lock of the layout')]
    public function testDoesNotMakeATemplateTheDefaultThatIsDeletedWhileItWaitsForTheLock(): void
    {
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $container = static::getContainer();
        $rowLock = $container->get(LayoutRowLock::class);
        $layoutRepository = $container->get('content_layout.repository');
        $waitingRowLock = static::createStub(LayoutRowLock::class);
        $waitingRowLock->method('run')->willReturnCallback(
            static function (string $layoutId, \Closure $operation) use ($rowLock, $layoutRepository): mixed {
                // The request that held the lock deleted the template.
                $layoutRepository->delete([['id' => $layoutId]], Context::createDefaultContext());

                return $rowLock->run($layoutId, static fn (): mixed => $operation());
            }
        );
        $changer = new LayoutDefaultChanger(
            $container->get(Connection::class),
            $container->get(SystemConfigService::class),
            $container->get('sales_channel.repository'),
            $container->get(ContentLayoutAssignableIndex::class),
            $container->get(ContentLayoutDefaultReader::class),
            $waitingRowLock,
        );

        try {
            $changer->makeDefault($wideId);
            static::fail('A deleted template became the default.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, $exception->getErrorCode());
        }

        static::assertNull($container->get(SystemConfigService::class)->get(self::PRODUCT_DEFAULT));
    }

    #[TestDox('rejects a page, because only products and categories use a default')]
    public function testRejectsAPage(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');

        $this->expectExceptionObject(ContentSystemException::layoutCannotBeDefault($pageId, 'landing_page'));

        $this->changer->makeDefault($pageId);
    }

    #[TestDox('answers a layout that does not exist with not found')]
    public function testRejectsAnUnknownLayout(): void
    {
        $layoutId = Uuid::randomHex();

        $this->expectExceptionObject(ContentSystemException::contentLayoutNotFound($layoutId));

        $this->changer->loadKeptDefaults($layoutId, $this->context);
    }
}
