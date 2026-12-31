<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\ScheduledTask;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ProductExportException;
use Shopware\Core\Content\ProductExport\Service\PartialProductExportStorage;
use Shopware\Core\Content\ProductExport\Service\ProductExportGeneratorInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportRendererInterface;
use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[AsMessageHandler]
final readonly class ProductExportPartialGenerationHandler
{
    /**
     * @internal
     *
     * @param EntityRepository<ProductExportCollection> $productExportRepository
     */
    public function __construct(
        private ProductExportGeneratorInterface $productExportGenerator,
        private AbstractSalesChannelContextFactory $salesChannelContextFactory,
        private EntityRepository $productExportRepository,
        private PartialProductExportStorage $partialStorage,
        private MessageBusInterface $messageBus,
        private ProductExportRendererInterface $productExportRender,
        private AbstractTranslator $translator,
        private SalesChannelContextServiceInterface $salesChannelContextService,
        private SalesChannelContextPersister $contextPersister,
        private Connection $connection,
        private LanguageLocaleCodeProvider $languageLocaleProvider,
        private ClockInterface $clock,
        private int $workUnitSeconds,
    ) {
    }

    public function __invoke(ProductExportPartialGeneration $productExportPartialGeneration): void
    {
        $context = $this->getContext($productExportPartialGeneration);
        $productExport = $this->fetchProductExport($productExportPartialGeneration, $context);

        if (!$productExport) {
            return;
        }

        $startOffset = $productExportPartialGeneration->getOffset();
        $runId = $productExportPartialGeneration->getRunId();

        if ($startOffset === 0) {
            $runId = $this->startRun($productExport, $context);
            $this->partialStorage->reset($productExport);
        } elseif (!$this->refreshHeartbeat($productExport, $runId)) {
            $this->partialStorage->discard($productExport, $runId);

            return;
        }

        $buffer = $this->partialStorage->createBuffer();

        try {
            $nextOffset = $this->runWorkUnit($productExport, $runId, $startOffset, $buffer);

            if ($nextOffset === null) {
                $this->finalizeExport($productExport, $runId, $startOffset, $buffer);

                return;
            }

            $this->partialStorage->writeChunk($productExport, $runId, $startOffset, $nextOffset, $buffer);
        } finally {
            if (\is_resource($buffer)) {
                fclose($buffer);
            }
        }

        $this->messageBus->dispatch(
            new ProductExportPartialGeneration(
                productExportId: $productExportPartialGeneration->getProductExportId(),
                salesChannelId: $productExportPartialGeneration->getSalesChannelId(),
                offset: $nextOffset,
                runId: $runId
            )
        );
    }

    private function getContext(ProductExportPartialGeneration $productExportPartialGeneration): Context
    {
        $context = $this->salesChannelContextFactory->create(
            Uuid::randomHex(),
            $productExportPartialGeneration->getSalesChannelId()
        );

        if (!\in_array($context->getSalesChannel()->getTypeId(), ProductExportEntity::ALLOWED_SALES_CHANNEL_TYPE_IDS, true)) {
            throw ProductExportException::salesChannelNotFound();
        }

        return $context->getContext();
    }

    private function fetchProductExport(
        ProductExportPartialGeneration $productExportPartialGeneration,
        Context $context
    ): ?ProductExportEntity {
        $criteria = new Criteria([$productExportPartialGeneration->getProductExportId()]);
        $criteria
            ->addAssociation('salesChannel')
            ->addAssociation('salesChannelDomain.salesChannel')
            ->addAssociation('salesChannelDomain.language.locale')
            ->addAssociation('productStream.filters.queries')
            ->setLimit(1);

        return $this->productExportRepository->search($criteria, $context)->getEntities()->first();
    }

    /**
     * @return string the ID of the new run, which ends any run that is still active
     */
    private function startRun(ProductExportEntity $productExport, Context $context): string
    {
        $runId = Uuid::randomHex();
        $this->connection->update(
            'product_export',
            [
                'run_id' => Uuid::fromHexToBytes($runId),
                'run_heartbeat_at' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
            ['id' => Uuid::fromHexToBytes($productExport->getId())]
        );

        $this->productExportRepository->update([
            [
                'id' => $productExport->getId(),
                'isRunning' => true,
                'nextGenerationAt' => $this->clock->now()->modify(\sprintf('+%d seconds', $productExport->getInterval())),
            ],
        ], $context);

        return $runId;
    }

    /**
     * Refreshes product_export.run_heartbeat_at, which ProductExportGenerateTaskHandler::isStale() relies on to detect a
     * stuck export. Without it, long exports would look stale and get re-dispatched while still running.
     *
     * @phpstan-impure
     *
     * @return bool false when the run has ended in the meantime, because the export was edited or another run was started
     */
    private function refreshHeartbeat(ProductExportEntity $productExport, ?string $runId): bool
    {
        $run = [
            'id' => Uuid::fromHexToBytes($productExport->getId()),
            'runId' => $runId === null ? null : Uuid::fromHexToBytes($runId),
        ];

        $this->connection->executeStatement(
            'UPDATE `product_export` SET `run_heartbeat_at` = :now WHERE `id` = :id AND `is_running` = 1 AND `run_id` <=> :runId',
            ['now' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT), ...$run]
        );

        return (bool) $this->connection->fetchOne('SELECT `is_running` FROM `product_export` WHERE `id` = :id AND `run_id` <=> :runId', $run);
    }

    /**
     * Renders batches into the buffer until the export is complete, the time budget of the work unit is used up or the run has ended.
     * The budget is only checked between batches, so a work unit always renders at least one batch.
     *
     * @param resource $buffer
     *
     * @return int|null the offset to continue from, or null when the export is complete
     */
    private function runWorkUnit(ProductExportEntity $productExport, ?string $runId, int $offset, $buffer): ?int
    {
        $deadline = $this->clock->now()->getTimestamp() + $this->workUnitSeconds;

        do {
            $exportResult = $this->productExportGenerator->generate(
                $productExport,
                new ExportBehavior(
                    batchMode: true,
                    generateHeader: false,
                    generateFooter: false,
                    offset: $offset,
                    allowEmpty: true
                )
            );

            if ($exportResult === null) {
                return null;
            }

            $this->partialStorage->append($productExport, $buffer, $exportResult->getContent());
            $offset = $exportResult->getOffset();

            if (!$exportResult->hasNextBatch()) {
                return null;
            }
        } while ($this->clock->now()->getTimestamp() < $deadline && $this->refreshHeartbeat($productExport, $runId));

        return $offset;
    }

    /**
     * @param resource $lastContent
     */
    private function finalizeExport(ProductExportEntity $productExport, ?string $runId, int $lastStartOffset, $lastContent): void
    {
        if (!$this->refreshHeartbeat($productExport, $runId)) {
            $this->partialStorage->discard($productExport, $runId);

            return;
        }

        $domain = $productExport->getSalesChannelDomain();

        if ($domain === null) {
            throw ProductExportException::salesChannelDomainNotFound($productExport->getId());
        }

        $contextToken = Uuid::randomHex();
        $this->contextPersister->save(
            $contextToken,
            [
                SalesChannelContextService::CURRENCY_ID => $productExport->getCurrencyId(),
            ],
            $productExport->getSalesChannelId()
        );

        $context = $this->salesChannelContextService->get(
            new SalesChannelContextServiceParameters(
                $productExport->getStorefrontSalesChannelId(),
                $contextToken,
                $domain->getLanguageId(),
                $domain->getCurrencyId() ?? $productExport->getCurrencyId()
            )
        );

        $this->translator->injectSettings(
            $productExport->getStorefrontSalesChannelId(),
            $domain->getLanguageId(),
            $this->languageLocaleProvider->getLocaleForLanguageId($domain->getLanguageId()),
            $context->getContext()
        );

        try {
            $headerContent = $this->productExportRender->renderHeader($productExport, $context);
            $footerContent = $this->productExportRender->renderFooter($productExport, $context);
        } finally {
            $this->translator->resetInjection();
            $this->connection->delete('sales_channel_api_context', ['token' => $contextToken]);
        }

        $isRunActive = fn (): bool => $this->refreshHeartbeat($productExport, $runId);
        if (!$this->partialStorage->finalize($productExport, $runId, $headerContent, $lastStartOffset, $lastContent, $footerContent, $isRunActive)) {
            return;
        }

        RetryableTransaction::retryable($this->connection, function () use ($productExport, $context, $isRunActive): void {
            if (!$isRunActive()) {
                return;
            }

            $this->productExportRepository->update(
                [
                    [
                        'id' => $productExport->getId(),
                        'generatedAt' => $this->clock->now(),
                        'isRunning' => false,
                    ],
                ],
                $context->getContext()
            );
        });
    }
}
