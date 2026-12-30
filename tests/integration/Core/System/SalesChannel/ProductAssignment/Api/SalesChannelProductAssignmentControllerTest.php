<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\SalesChannel\ProductAssignment\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityCollection;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\ProductAssignment\Api\SalesChannelProductAssignmentRequest;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
class SalesChannelProductAssignmentControllerTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private const URL = '/api/_action/sales-channel/' . TestDefaults::SALES_CHANNEL . '/product-assignment';

    private IdsCollection $ids;

    private Context $context;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->context = Context::createDefaultContext();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'explicit'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'already-visible'))->price(10)->visibility()->build(),
            (new ProductBuilder($this->ids, 'in-category'))->price(10)->category('assignment-category')->build(),
            (new ProductBuilder($this->ids, 'STREAM-match'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'STREAM-already-visible'))->price(10)->visibility()->build(),
            (new ProductBuilder($this->ids, 'untouched'))->price(10)->build(),
        ], $this->context);

        static::getContainer()->get('product_stream.repository')->create([[
            'id' => $this->ids->create('stream'),
            'name' => 'Stream products',
            'filters' => [['type' => 'contains', 'field' => 'productNumber', 'value' => 'STREAM-']],
        ]], $this->context);
    }

    public function testItAssignsProductsFromIdsCategoriesAndProductGroupsOnce(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::URL, [
            'productIds' => [$this->ids->get('explicit'), $this->ids->get('already-visible')],
            'productStreamIds' => [$this->ids->get('stream')],
            'categoryIds' => [$this->ids->get('assignment-category')],
        ]);

        static::assertSame(Response::HTTP_OK, $this->getBrowser()->getResponse()->getStatusCode(), (string) $this->getBrowser()->getResponse()->getContent());
        static::assertSame(['assigned' => 3, 'complete' => true], $this->decodeResponse($this->getBrowser()));

        static::assertSame([
            'STREAM-already-visible' => ProductVisibilityDefinition::VISIBILITY_ALL,
            'STREAM-match' => ProductVisibilityDefinition::VISIBILITY_ALL,
            'already-visible' => ProductVisibilityDefinition::VISIBILITY_ALL,
            'explicit' => ProductVisibilityDefinition::VISIBILITY_ALL,
            'in-category' => ProductVisibilityDefinition::VISIBILITY_ALL,
        ], $this->visibilitiesOfSalesChannel());
    }

    public function testAssigningAVariantKeepsItsInheritedVisibilityInOtherChannels(): void
    {
        $original = $this->ids->create('original');
        $this->createSalesChannel(['id' => $original, 'domains' => [['url' => 'https://original.test']]]);
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))
                ->price(10)
                ->visibility($original, ProductVisibilityDefinition::VISIBILITY_LINK)
                ->build(),
            (new ProductBuilder($this->ids, 'STREAM-variant'))->parent('parent')->build(),
        ], $this->context);

        $this->getBrowser()->jsonRequest('POST', self::URL, [
            'productStreamIds' => [$this->ids->get('stream')],
        ]);

        static::assertSame(['assigned' => 2, 'complete' => true], $this->decodeResponse($this->getBrowser()));
        static::assertSame(ProductVisibilityDefinition::VISIBILITY_ALL, $this->visibilitiesOfSalesChannel()['STREAM-variant']);
        static::assertSame([
            'STREAM-variant' => ProductVisibilityDefinition::VISIBILITY_LINK,
            'parent' => ProductVisibilityDefinition::VISIBILITY_LINK,
        ], $this->visibilitiesOfSalesChannel($original));

        $this->getBrowser()->jsonRequest('POST', self::URL, ['productIds' => [$this->ids->get('STREAM-variant')]]);
        static::assertSame(['assigned' => 0, 'complete' => true], $this->decodeResponse($this->getBrowser()));
    }

    public function testSkipsAVariantAlreadyVisibleThroughItsParent(): void
    {
        $other = $this->ids->create('other');
        $this->createSalesChannel(['id' => $other, 'domains' => [['url' => 'https://other.test']]]);
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))->price(10)->visibility()->visibility($other)->build(),
            (new ProductBuilder($this->ids, 'variant'))->parent('parent')->build(),
        ], $this->context);

        $this->getBrowser()->jsonRequest('POST', self::URL, ['productIds' => [$this->ids->get('variant')]]);

        static::assertSame(['assigned' => 0, 'complete' => true], $this->decodeResponse($this->getBrowser()));
        static::assertArrayNotHasKey('variant', $this->visibilitiesOfSalesChannel());
        static::assertArrayNotHasKey('variant', $this->visibilitiesOfSalesChannel($other));
    }

    public function testAssigningAVariantWithItsOwnChannelsIgnoresParentVisibilities(): void
    {
        $original = $this->ids->create('original');
        $this->createSalesChannel(['id' => $original, 'domains' => [['url' => 'https://original.test']]]);
        $parentOnly = $this->ids->create('parent-only');
        $this->createSalesChannel(['id' => $parentOnly, 'domains' => [['url' => 'https://parent.test']]]);
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))->price(10)->visibility()->visibility($parentOnly)->build(),
            (new ProductBuilder($this->ids, 'variant'))->parent('parent')->visibility($original)->build(),
        ], $this->context);

        $this->getBrowser()->jsonRequest('POST', self::URL, [
            'productIds' => [$this->ids->get('variant')],
            'visibility' => ProductVisibilityDefinition::VISIBILITY_SEARCH,
        ]);

        static::assertSame(['assigned' => 1, 'complete' => true], $this->decodeResponse($this->getBrowser()));
        static::assertSame(ProductVisibilityDefinition::VISIBILITY_SEARCH, $this->visibilitiesOfSalesChannel()['variant']);
        static::assertSame(['variant' => ProductVisibilityDefinition::VISIBILITY_ALL], $this->visibilitiesOfSalesChannel($original));
        static::assertArrayNotHasKey('variant', $this->visibilitiesOfSalesChannel($parentOnly));
    }

    public function testAssigningAVariantDoesNotCopyDraftVisibilities(): void
    {
        $draftChannel = $this->ids->create('draft-channel');
        $this->createSalesChannel(['id' => $draftChannel, 'domains' => [['url' => 'https://draft.test']]]);
        $products = static::getContainer()->get('product.repository');
        $products->create([
            (new ProductBuilder($this->ids, 'variant'))->parent('explicit')->build(),
        ], $this->context);
        $parentId = $this->ids->get('explicit');
        $version = $products->createVersion($parentId, $this->context);
        $products->update([[
            'id' => $parentId,
            'visibilities' => [['salesChannelId' => $draftChannel, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]], $this->context->createWithVersionId($version));

        $this->getBrowser()->jsonRequest('POST', self::URL, ['productIds' => [$this->ids->get('variant')]]);

        static::assertSame(['assigned' => 1, 'complete' => true], $this->decodeResponse($this->getBrowser()));
        static::assertArrayNotHasKey('variant', $this->visibilitiesOfSalesChannel($draftChannel));
    }

    public function testItRejectsInvalidIdsAndVisibility(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::URL, [
            'productIds' => ['not-a-uuid'],
            'categoryIds' => ['first' => $this->ids->get('assignment-category')],
            'visibility' => 15,
        ]);

        static::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->getBrowser()->getResponse()->getStatusCode());

        $detail = $this->decodeResponse($this->getBrowser())['errors'][0]['detail'];
        static::assertIsString($detail);
        static::assertStringContainsString('"not-a-uuid" is not a valid uuid', $detail);
        static::assertStringContainsString('This value should be of type list.', $detail);
        static::assertStringContainsString('not a valid choice', $detail);
        static::assertSame(['STREAM-already-visible', 'already-visible'], array_keys($this->visibilitiesOfSalesChannel()));
    }

    public function testItRejectsMoreProductGroupsThanTheLimitAllows(): void
    {
        $streamIds = array_map(
            static fn (): string => Uuid::randomHex(),
            range(1, SalesChannelProductAssignmentRequest::MAX_PRODUCT_STREAM_IDS + 1),
        );

        $this->getBrowser()->jsonRequest('POST', self::URL, ['productStreamIds' => $streamIds]);

        static::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->getBrowser()->getResponse()->getStatusCode());

        $detail = $this->decodeResponse($this->getBrowser())['errors'][0]['detail'];
        static::assertIsString($detail);
        static::assertSame(
            \sprintf('This collection should contain %d elements or less.', SalesChannelProductAssignmentRequest::MAX_PRODUCT_STREAM_IDS),
            $detail,
        );
        static::assertSame(['STREAM-already-visible', 'already-visible'], array_keys($this->visibilitiesOfSalesChannel()));
    }

    /**
     * @param list<string> $privileges
     */
    #[DataProvider('missingPrivilegeProvider')]
    public function testItRejectsCallersWithoutTheRequiredPrivilege(array $privileges, string $source, string $idKey): void
    {
        $browser = $this->getBrowser(true, [], $privileges);
        $browser->jsonRequest('POST', self::URL, [$source => [$this->ids->get($idKey)]]);

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $this->decodeResponse($browser)['errors'][0]['code']);
        static::assertSame(['STREAM-already-visible', 'already-visible'], array_keys($this->visibilitiesOfSalesChannel()));
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function missingPrivilegeProvider(): iterable
    {
        yield 'without product_visibility:create nothing is assigned' => [['product:read', 'sales_channel:update'], 'productIds', 'explicit'];
        yield 'without product:read even explicit ids are rejected' => [['product_visibility:create'], 'productIds', 'explicit'];
        yield 'without product_stream:read a product group is not resolved' => [['product_visibility:create', 'product:read', 'category:read'], 'productStreamIds', 'stream'];
    }

    /**
     * @return array<string, int> visibility per product number, sorted by product number
     */
    private function visibilitiesOfSalesChannel(string $salesChannelId = TestDefaults::SALES_CHANNEL): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelId));
        $criteria->addFilter(new EqualsAnyFilter('productId', array_values($this->ids->all())));

        /** @var EntityRepository<ProductVisibilityCollection> $visibilityRepository */
        $visibilityRepository = static::getContainer()->get('product_visibility.repository');

        $visibilities = [];
        foreach ($visibilityRepository->search($criteria, $this->context)->getEntities() as $visibility) {
            $visibilities[(string) $this->ids->getKey($visibility->getProductId())] = $visibility->getVisibility();
        }
        ksort($visibilities);

        return $visibilities;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponse(TestBrowser $browser): array
    {
        $content = $browser->getResponse()->getContent();
        static::assertIsString($content);

        return json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }
}
