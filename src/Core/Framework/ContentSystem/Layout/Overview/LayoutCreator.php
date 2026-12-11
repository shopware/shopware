<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutCollection;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutDefinition;
use Shopware\Core\Content\LandingPage\LandingPageCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableWriteTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Creates what the Layout overview of the Experience Studio creates: a template, or a page with the landing page
 * that shows it. A page is all or nothing: the layout, the landing page and the assignment between them commit in one
 * transaction.
 *
 * The write gate admits no empty tree, so a new layout starts with one empty root {@see ROOT_COMPONENT}.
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
        'landing_page:create',
        'landing_page_sales_channel:create',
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
    ) {
    }

    /**
     * @return string the id of the new layout
     */
    public function createTemplate(string $name, string $rootSource, Context $context): string
    {
        return $this->createLayout($name, $rootSource, $context);
    }

    /**
     * Creates a page and an inactive landing page that shows it in every one of `$salesChannelIds`. The landing page
     * gets `$name` and `$url` in the system language, which every other language inherits.
     *
     * The caller's privileges are checked before anything is written: the DAL writes below check the same ones, but
     * only one entity at a time. The transaction is opened here and its first
     * statement is the lock of {@see LayoutRevisionService::write()}, which finds no row for the new id, so that
     * write reads no snapshot older than its lock.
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

        return RetryableWriteTransaction::retryable($this->connection, function () use ($name, $url, $salesChannelIds, $context): array {
            $layoutId = $this->createLayout($name, LandingPageContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE, $context);
            $landingPageId = Uuid::randomHex();

            $this->landingPageRepository->create([[
                'id' => $landingPageId,
                'active' => false,
                'translations' => [Defaults::LANGUAGE_SYSTEM => ['name' => $name, 'url' => $url]],
                'salesChannels' => array_map(static fn (string $salesChannelId): array => ['id' => $salesChannelId], $salesChannelIds),
            ]], $context);

            $this->landingPageContentLayoutRepository->create([[
                'landingPageId' => $landingPageId,
                'contentLayoutId' => $layoutId,
            ]], $context);

            return ['id' => $layoutId, 'landingPageId' => $landingPageId];
        });
    }

    private function createLayout(string $name, string $rootSource, Context $context): string
    {
        $layoutId = Uuid::randomHex();

        $this->revisionService->write([[
            'id' => $layoutId,
            'expectedHeadRevisionId' => null,
            'layout' => new StoredTree([new StoredElement(Uuid::randomHex(), self::ROOT_COMPONENT)]),
            'fields' => ['name' => $name, 'version' => self::INITIAL_VERSION, 'rootSource' => $rootSource],
        ]], $context);

        return $layoutId;
    }
}
