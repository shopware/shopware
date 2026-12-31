<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Subscriber;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Media\Event\UnusedMediaSearchEvent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Cms\Subscriber\UnusedMediaSubscriberTest
 */
#[Package('discovery')]
class UnusedMediaSubscriber implements EventSubscriberInterface
{
    /**
     * Fields of the CMS elements containing a media id, elements of extensions using the same fields are covered as well
     */
    private const MEDIA_FIELDS = ['media', 'previewMedia'];

    /**
     * Columns containing the layout overrides, by their table
     */
    private const OVERRIDE_COLUMNS = [
        'category_translation' => 'slot_config',
        'product_translation' => 'slot_config',
        'landing_page_translation' => 'slot_config',
        'sales_channel_translation' => 'home_slot_config',
    ];

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            UnusedMediaSearchEvent::class => 'removeUsedMedia',
        ];
    }

    public function removeUsedMedia(UnusedMediaSearchEvent $event): void
    {
        if ($event->getUnusedIds() === []) {
            return;
        }

        $event->markAsUsed($this->findMediaIdsInImageGalleries($event));

        foreach (self::MEDIA_FIELDS as $field) {
            $event->markAsUsed($this->findMediaIdsInField($field, $event));
        }

        foreach (self::OVERRIDE_COLUMNS as $table => $column) {
            $event->markAsUsed($this->findMediaIdsInImageGalleriesInOverridesTable($table, $column, $event));

            foreach (self::MEDIA_FIELDS as $field) {
                $event->markAsUsed($this->findMediaIdsInFieldInOverridesTable($table, $column, $field, $event));
            }
        }
    }

    /**
     * @return array<string>
     */
    private function findMediaIdsInImageGalleriesInOverridesTable(string $table, string $column, UnusedMediaSearchEvent $event): array
    {
        $sql = <<<'SQL'
        SELECT JSON_EXTRACT($column, "$.*.sliderItems.value[*].mediaId") as mediaId
        FROM `$table`
        WHERE JSON_OVERLAPS(
            JSON_EXTRACT($column, "$.*.sliderItems.value[*].mediaId"),
            JSON_ARRAY(%s)
        );
        SQL;

        $sql = str_replace(['$table', '$column'], [$table, $column], $sql);

        return $this->executeQueryWithIds($sql, $event);
    }

    /**
     * @return array<string>
     */
    private function findMediaIdsInFieldInOverridesTable(string $table, string $column, string $field, UnusedMediaSearchEvent $event): array
    {
        $sql = <<<'SQL'
        SELECT JSON_EXTRACT($column, "$.*.$field.value", "$.*.$field.value[*]") as mediaId
        FROM `$table`
        WHERE JSON_OVERLAPS(
            JSON_EXTRACT($column, "$.*.$field.value", "$.*.$field.value[*]"),
            JSON_ARRAY(%s)
        );
        SQL;

        $sql = str_replace(['$table', '$column', '$field'], [$table, $column, $field], $sql);

        return $this->executeQueryWithIds($sql, $event);
    }

    /**
     * @return array<string>
     */
    private function findMediaIdsInImageGalleries(UnusedMediaSearchEvent $event): array
    {
        $sql = <<<'SQL'
        SELECT JSON_EXTRACT(config, "$.sliderItems.value[*].mediaId") as mediaId
        FROM cms_slot_translation
        WHERE JSON_OVERLAPS(
            JSON_EXTRACT(config, "$.sliderItems.value[*].mediaId"),
            JSON_ARRAY(%s)
        );
        SQL;

        return $this->executeQueryWithIds($sql, $event);
    }

    /**
     * @return array<string>
     */
    private function findMediaIdsInField(string $field, UnusedMediaSearchEvent $event): array
    {
        $sql = <<<'SQL'
        SELECT JSON_ARRAY(JSON_EXTRACT(config, "$.$field.value")) as mediaId
        FROM cms_slot_translation
        WHERE JSON_OVERLAPS(
            JSON_EXTRACT(config, "$.$field.value"),
            JSON_ARRAY(%s)
        );
        SQL;

        $sql = str_replace('$field', $field, $sql);

        return $this->executeQueryWithIds($sql, $event);
    }

    /**
     * @return array<string>
     */
    private function executeQueryWithIds(string $sql, UnusedMediaSearchEvent $event): array
    {
        $result = $this->connection->fetchFirstColumn(
            \sprintf($sql, implode(',', array_map(static fn (string $id): string => \sprintf('"%s"', $id), $event->getUnusedIds())))
        );

        $mediaIds = [];
        foreach ($result as $row) {
            $values = json_decode($row, true, flags: \JSON_THROW_ON_ERROR);

            // extensions may store a list of ids in a field, so the depth of the values differs
            array_walk_recursive($values, static function (mixed $value) use (&$mediaIds): void {
                if (\is_string($value)) {
                    $mediaIds[] = $value;
                }
            });
        }

        return $mediaIds;
    }
}
