<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\DataAbstractionLayer\ThumbnailReadProjection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThumbnailReadProjection::class)]
class ThumbnailReadProjectionTest extends TestCase
{
    private MediaDefinition $definition;

    private ThumbnailReadProjection $projection;

    protected function setUp(): void
    {
        $this->definition = new MediaDefinition();
        $this->projection = new ThumbnailReadProjection();
    }

    public function testNestedProjectionUsesMediaAlias(): void
    {
        $query = new QueryBuilder(static::createStub(Connection::class));
        $this->projection->project(null, $this->definition, new JsonField('thumbnails_ro', 'thumbnailsRo'), 'product.cover.media', $query, Context::createDefaultContext());

        $select = array_values($query->getSelectParts());
        static::assertCount(1, $select);
        static::assertStringContainsString('t.media_id = `product.cover.media`.id', $select[0]);
        static::assertStringEndsWith('AS `product.cover.media.thumbnailsRo`', $select[0]);
    }

    public function testExplicitAssociationLeavesTheQueryUntouched(): void
    {
        $query = new QueryBuilder(static::createStub(Connection::class));
        $query->addSelect('media.id');
        $before = $query->getSelectParts();
        $criteria = (new Criteria())->addAssociation('thumbnails');

        $this->projection->project($criteria, $this->definition, new JsonField('thumbnails_ro', 'thumbnailsRo'), 'media', $query, Context::createDefaultContext());

        static::assertSame($before, $query->getSelectParts());
    }

    public function testRemoteThumbnailsLeaveTheQueryUntouched(): void
    {
        $query = new QueryBuilder(static::createStub(Connection::class));
        $projection = new ThumbnailReadProjection(remoteThumbnailsEnabled: true);

        $projection->project(null, $this->definition, new JsonField('thumbnails_ro', 'thumbnailsRo'), 'media', $query, Context::createDefaultContext());

        static::assertSame([], $query->getSelectParts());
    }
}
