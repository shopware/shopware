<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Cache;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\ContentSystem\Cache\EntityCacheTagResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * The parent lookup reads the live-version rows of the `product` table directly, so it finds the parent of a
 * variant the sales-channel lookup excludes, such as an inactive one, and ignores a parent set in another version.
 *
 * @internal
 */
#[Package('framework')]
class EntityCacheTagResolverTest extends TestCase
{
    use IntegrationTestBehaviour;

    private IdsCollection $ids;

    private EntityCacheTagResolver $resolver;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->resolver = static::getContainer()->get(EntityCacheTagResolver::class);

        $product = (new ProductBuilder($this->ids, 'parent'))
            ->price(100)
            ->variant((new ProductBuilder($this->ids, 'variant'))->active(false)->build())
            ->build();

        /** @var EntityRepository<ProductCollection> $repository */
        $repository = static::getContainer()->get('product.repository');
        $repository->create([$product], Context::createDefaultContext());
    }

    #[TestDox('resolves the parent product tag for an inactive variant id')]
    public function testResolvesTheParentTagOfAnInactiveVariant(): void
    {
        static::assertSame(
            [EntityCacheKeyGenerator::buildProductTag($this->ids->get('parent'))],
            $this->resolver->resolveParentTags(ProductDefinition::ENTITY_NAME, [$this->ids->get('variant')]),
        );
    }

    #[TestDox('resolves the shared parent product tag once and the second parent tag once when variants of two parents are requested together')]
    public function testResolvesEachParentTagOnceForVariantsOfTwoParents(): void
    {
        /** @var EntityRepository<ProductCollection> $repository */
        $repository = static::getContainer()->get('product.repository');
        $repository->create(
            [
                (new ProductBuilder($this->ids, 'second-variant'))->parent('parent')->price(100)->build(),
                (new ProductBuilder($this->ids, 'other-parent'))->price(100)
                    ->variant((new ProductBuilder($this->ids, 'other-variant'))->build())
                    ->build(),
            ],
            Context::createDefaultContext(),
        );

        // The query returns the distinct parent ids without an ORDER BY, so the result order is not part of the contract.
        static::assertEqualsCanonicalizing(
            [
                EntityCacheKeyGenerator::buildProductTag($this->ids->get('parent')),
                EntityCacheKeyGenerator::buildProductTag($this->ids->get('other-parent')),
            ],
            $this->resolver->resolveParentTags(
                ProductDefinition::ENTITY_NAME,
                [$this->ids->get('variant'), $this->ids->get('second-variant'), $this->ids->get('other-variant')],
            ),
        );
    }

    #[TestDox('resolves only the live version parent tag when a non-live version of the variant has another parent')]
    public function testResolvesOnlyTheLiveParentWhenANonLiveVersionHasAnotherParent(): void
    {
        $context = Context::createDefaultContext();

        /** @var EntityRepository<ProductCollection> $repository */
        $repository = static::getContainer()->get('product.repository');
        $repository->create([(new ProductBuilder($this->ids, 'other-parent'))->price(100)->build()], $context);

        $versionId = $repository->createVersion($this->ids->get('variant'), $context);
        $repository->update(
            [['id' => $this->ids->get('variant'), 'parentId' => $this->ids->get('other-parent')]],
            $context->createWithVersionId($versionId),
        );

        static::assertSame(
            [EntityCacheKeyGenerator::buildProductTag($this->ids->get('parent'))],
            $this->resolver->resolveParentTags(ProductDefinition::ENTITY_NAME, [$this->ids->get('variant')]),
        );
    }

    #[TestDox('resolves no parent tag for a product without a parent')]
    public function testResolvesNoTagForAParentProduct(): void
    {
        static::assertSame([], $this->resolver->resolveParentTags(ProductDefinition::ENTITY_NAME, [$this->ids->get('parent')]));
    }

    #[TestDox('resolves no parent tag for an id without a product row')]
    public function testResolvesNoTagForAnUnknownId(): void
    {
        static::assertSame([], $this->resolver->resolveParentTags(ProductDefinition::ENTITY_NAME, [Uuid::randomHex()]));
    }
}
