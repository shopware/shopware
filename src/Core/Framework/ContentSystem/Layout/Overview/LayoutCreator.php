<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutCollection;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutDefinition;
use Shopware\Core\Content\LandingPage\LandingPageCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableWriteTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Creates what the Layout overview of the Experience Studio creates: a template, or a page with the landing page
 * that shows it. A page is all or nothing: the layout, the landing page and the assignment between them commit in one
 * transaction, together with the row of `content_layout_landing_page` that records the landing page as created with
 * the page, see {@see LayoutDeleter}.
 *
 * The write gate admits no empty tree, so a new layout starts with one empty root {@see ROOT_COMPONENT}.
 *
 * The name, and the URL of the landing page of a page, are stored without the spaces around them, as the merchant
 * reads them, so " Summer sale " is the name "Summer sale".
 *
 * A name that a layout has already is rejected, regardless of case and of the version of that layout, and of the
 * spaces around the new name. The unique index of `content_layout` on the name and the version stays the guard for
 * two requests at the same time.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutCreatorTest
 */
#[Package('framework')]
readonly class LayoutCreator
{
    public const ROOT_COMPONENT = 'Sw:Grid:Container';

    private const INITIAL_VERSION = '1.0.0';

    private const PAGE_PRIVILEGES = [
        ContentLayoutDefinition::ENTITY_NAME . ':create',
        LandingPageContentLayoutDefinition::ENTITY_NAME . ':create',
    ];

    /**
     * @param EntityRepository<LandingPageCollection> $landingPageRepository
     * @param EntityRepository<LandingPageContentLayoutCollection> $landingPageContentLayoutRepository
     */
    public function __construct(
        private Connection $connection,
        private LayoutRevisionService $revisionService,
        private EntityRepository $landingPageRepository,
        private EntityRepository $landingPageContentLayoutRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return string the id of the new layout
     */
    public function createTemplate(string $name, string $rootSource, Context $context): string
    {
        return $this->createLayout(trim($name), $rootSource, $context);
    }

    /**
     * Creates a page and an inactive landing page that shows it in every one of `$salesChannelIds`. The landing page
     * gets `$name` and `$url` in the system language, which every other language inherits.
     *
     * The caller's privileges are checked before anything is written: the DAL writes below check the same ones, but
     * only one entity at a time. The landing page needs no privilege of its own: it is created in the system scope, as
     * part of its page. The roles of the Experience Studio allow the landing page of a new page, but they grant no
     * `landing_page:create`, which would allow any landing page through the generic API, also an active one with any
     * URL. The landing page created here is always inactive.
     *
     * The transaction is opened here. The check of the name reads before the lock of
     * {@see LayoutRevisionService::write()}, so the write may read an older snapshot. That is safe only because the
     * layout is new: no other request can write to it. A transaction that changes an existing layout has to take the
     * lock first.
     *
     * @param list<string> $salesChannelIds
     *
     * @return array{id: string, landingPageId: string}
     */
    public function createPage(string $name, string $url, array $salesChannelIds, Context $context): array
    {
        $missing = array_values(array_filter(self::PAGE_PRIVILEGES, static fn (string $privilege): bool => !$context->isAllowed($privilege)));

        if ($missing !== []) {
            throw ContentSystemException::missingPrivileges($missing);
        }

        $name = trim($name);
        $url = trim($url);

        return RetryableWriteTransaction::retryable($this->connection, function () use ($name, $url, $salesChannelIds, $context): array {
            $layoutId = $this->createLayout($name, LayoutOverviewKind::Page->value, $context);
            $landingPageId = Uuid::randomHex();

            $context->scope(Context::SYSTEM_SCOPE, fn (Context $systemContext): EntityWrittenContainerEvent => $this->landingPageRepository->create([[
                'id' => $landingPageId,
                'active' => false,
                'translations' => [Defaults::LANGUAGE_SYSTEM => ['name' => $name, 'url' => $url]],
                'salesChannels' => array_map(static fn (string $salesChannelId): array => ['id' => $salesChannelId], $salesChannelIds),
            ]], $systemContext));

            $this->landingPageContentLayoutRepository->create([[
                'landingPageId' => $landingPageId,
                'contentLayoutId' => $layoutId,
            ]], $context);

            $this->connection->insert('content_layout_landing_page', [
                'content_layout_id' => Uuid::fromHexToBytes($layoutId),
                'landing_page_id' => Uuid::fromHexToBytes($landingPageId),
                'landing_page_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'created_at' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ]);

            return ['id' => $layoutId, 'landingPageId' => $landingPageId];
        });
    }

    private function createLayout(string $name, string $rootSource, Context $context): string
    {
        // The collation of the column compares without case, as the unique index does.
        if ($this->connection->fetchOne('SELECT 1 FROM `content_layout` WHERE `name` = :name LIMIT 1', ['name' => $name]) !== false) {
            throw ContentSystemException::layoutNameNotUnique($name);
        }

        $layoutId = Uuid::randomHex();

        try {
            $this->revisionService->write([[
                'id' => $layoutId,
                'expectedHeadRevisionId' => null,
                'layout' => new StoredTree([new StoredElement(Uuid::randomHex(), self::ROOT_COMPONENT)]),
                'fields' => ['name' => $name, 'version' => self::INITIAL_VERSION, 'rootSource' => $rootSource],
            ]], $context);
        } catch (UniqueConstraintViolationException) {
            // A different request created a layout with the name after the check above.
            throw ContentSystemException::layoutNameNotUnique($name);
        }

        return $layoutId;
    }
}
