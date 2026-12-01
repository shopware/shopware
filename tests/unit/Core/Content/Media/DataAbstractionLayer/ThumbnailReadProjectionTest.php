<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailDefinition;
use Shopware\Core\Content\Media\DataAbstractionLayer\ThumbnailReadProjection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThumbnailReadProjection::class)]
class ThumbnailReadProjectionTest extends TestCase
{
    private MediaDefinition $definition;

    private MediaThumbnailDefinition $thumbnailDefinition;

    private ThumbnailReadProjection $projection;

    protected function setUp(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [MediaDefinition::class, MediaThumbnailDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );
        $definition = $registry->get(MediaDefinition::class);
        $thumbnailDefinition = $registry->get(MediaThumbnailDefinition::class);
        static::assertInstanceOf(MediaDefinition::class, $definition);
        static::assertInstanceOf(MediaThumbnailDefinition::class, $thumbnailDefinition);
        $this->definition = $definition;
        $this->thumbnailDefinition = $thumbnailDefinition;
        $this->projection = new ThumbnailReadProjection($this->thumbnailDefinition);
    }

    public function testNestedProjectionUsesMediaAlias(): void
    {
        $query = new QueryBuilder(static::createStub(Connection::class));
        $this->projection->project(null, $this->definition, new JsonField('thumbnails_ro', 'thumbnailsRo'), 'product.cover.media', $query);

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

        $this->projection->project($criteria, $this->definition, new JsonField('thumbnails_ro', 'thumbnailsRo'), 'media', $query);

        static::assertSame($before, $query->getSelectParts());
    }

    public function testRemoteThumbnailsLeaveTheQueryUntouched(): void
    {
        $query = new QueryBuilder(static::createStub(Connection::class));
        $projection = new ThumbnailReadProjection($this->thumbnailDefinition, remoteThumbnailsEnabled: true);

        $projection->project(null, $this->definition, new JsonField('thumbnails_ro', 'thumbnailsRo'), 'media', $query);

        static::assertSame([], $query->getSelectParts());
    }

    public function testSelectsAdditionalStoredFieldsFromTheDefinition(): void
    {
        $this->thumbnailDefinition->getFields()->addNewField(new StringField('caption', 'caption'));
        $this->thumbnailDefinition->getFields()->addNewField((new StringField('derived', 'derived'))->addFlags(new Computed()));
        $query = new QueryBuilder(static::createStub(Connection::class));

        $this->projection->project(null, $this->definition, new JsonField('thumbnails_ro', 'thumbnailsRo'), 'media', $query);

        $select = implode(', ', $query->getSelectParts());
        static::assertStringContainsString('t.`caption`', $select);
        static::assertStringNotContainsString('t.`url`', $select);
        static::assertStringNotContainsString('t.`derived`', $select);
        static::assertStringNotContainsString('t.`media`', $select);
        static::assertContains('caption', $query->getParameters());
    }
}
