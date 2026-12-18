<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Makes a template of the Layout overview of the Experience Studio the default of its kind for all sales channels.
 *
 * The default for all sales channels is the value of the default config key of the kind without a sales channel, so
 * the previous default is no longer the default. A sales channel with a value of its own keeps it, and the change does
 * not touch it. Before the change, {@see self::loadKeptDefaults()} names these sales channels with their defaults, so
 * the merchant knows which sales channels the change leaves as they are.
 *
 * The value is written through the {@see SystemConfigService}, which invalidates the caches of the default. The
 * default config key of a kind comes from its assignment definition in {@see ContentLayoutAssignableIndex}, and the
 * defaults of the sales channels from {@see ContentLayoutDefaultReader}.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutDefaultChangerTest
 *
 * @phpstan-type KeptDefault array{salesChannelId: string, salesChannelName: string|null, layoutId: string, layoutName: string}
 */
#[Package('framework')]
readonly class LayoutDefaultChanger
{
    private const SALES_CHANNEL_READ_PRIVILEGE = SalesChannelDefinition::ENTITY_NAME . ':read';

    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private Connection $connection,
        private SystemConfigService $systemConfigService,
        private EntityRepository $salesChannelRepository,
        private ContentLayoutAssignableIndex $assignableIndex,
        private ContentLayoutDefaultReader $defaultReader,
        private LayoutRowLock $rowLock,
    ) {
    }

    /**
     * @return list<KeptDefault> each sales channel whose own default of the kind is a different template that exists,
     *                           ordered by the name of the sales channel and then by its id. The name is `null` for a
     *                           caller who may not read the sales channels.
     */
    public function loadKeptDefaults(string $layoutId, Context $context): array
    {
        [$kind] = $this->fetchKind($layoutId);
        $layoutIds = array_filter(
            $this->defaultReader->getSalesChannelDefaultLayoutIds($kind),
            static fn (string $defaultId): bool => $defaultId !== $layoutId,
        );
        $layoutNames = $this->fetchLayoutNames(array_values(array_unique($layoutIds)), $kind);
        $layoutIds = array_filter($layoutIds, static fn (string $defaultId): bool => isset($layoutNames[$defaultId]));

        if ($layoutIds === []) {
            return [];
        }

        // Only the sales channels that exist keep a default. The system scope finds them also for a caller who may not
        // read them, and the list leaves out the names such a caller may not read.
        $withNames = $context->isAllowed(self::SALES_CHANNEL_READ_PRIVILEGE);
        $salesChannels = $context->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $context): SalesChannelCollection => $this->salesChannelRepository->search(new Criteria(array_keys($layoutIds)), $context)->getEntities(),
        );

        $kept = [];
        foreach ($salesChannels as $salesChannel) {
            $name = $salesChannel->getTranslation('name');
            $defaultId = $layoutIds[$salesChannel->getId()];

            $kept[] = [
                'salesChannelId' => $salesChannel->getId(),
                'salesChannelName' => $withNames ? (\is_string($name) ? $name : '') : null,
                'layoutId' => $defaultId,
                'layoutName' => $layoutNames[$defaultId],
            ];
        }

        usort($kept, static fn (array $a, array $b): int => strnatcasecmp((string) $a['salesChannelName'], (string) $b['salesChannelName'])
            ?: strcmp($a['salesChannelId'], $b['salesChannelId']));

        return $kept;
    }

    /**
     * Runs under the {@see LayoutRowLock} of the layout, as {@see LayoutDeleter::delete()} does: a template that a
     * different request deletes at the same moment is either deleted before, and is not found here, or after, and the
     * delete then refuses it as the default.
     */
    public function makeDefault(string $layoutId): void
    {
        $this->rowLock->run($layoutId, function () use ($layoutId): void {
            [, $configKey] = $this->fetchKind($layoutId);

            $this->systemConfigService->set($configKey, $layoutId);
        });
    }

    /**
     * @return array{string, string} the template kind of the layout and the default config key of the kind
     */
    private function fetchKind(string $layoutId): array
    {
        $rootSource = $this->connection->fetchOne(
            'SELECT `root_source` FROM `content_layout` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );

        if ($rootSource === false) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        $rootSource = (string) $rootSource;
        $configKey = LayoutOverviewKind::tryFrom($rootSource)?->isTemplate() === true
            ? $this->assignableIndex->getDefinition($rootSource)?->getContentLayoutDefaultConfigKey()
            : null;

        if ($configKey === null) {
            throw ContentSystemException::layoutCannotBeDefault($layoutId, $rootSource);
        }

        return [$rootSource, $configKey];
    }

    /**
     * @param list<string> $layoutIds
     *
     * @return array<string, string> the name of each layout of the kind that exists, keyed by its id
     */
    private function fetchLayoutNames(array $layoutIds, string $kind): array
    {
        if ($layoutIds === []) {
            return [];
        }

        /** @var array<string, string> $names */
        $names = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(`id`)), `name` FROM `content_layout` WHERE `id` IN (:ids) AND `root_source` = :kind',
            ['ids' => Uuid::fromHexToBytesList($layoutIds), 'kind' => $kind],
            ['ids' => ArrayParameterType::BINARY],
        );

        return $names;
    }
}
