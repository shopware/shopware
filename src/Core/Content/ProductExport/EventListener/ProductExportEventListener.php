<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\EventListener;

use League\Flysystem\FilesystemOperator;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportDefinition;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\Service\PartialProductExportStorage;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\ChangeSetAware;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('inventory')]
class ProductExportEventListener implements EventSubscriberInterface
{
    /**
     * @internal
     *
     * @param EntityRepository<ProductExportCollection> $productExportRepository
     */
    public function __construct(
        private readonly EntityRepository $productExportRepository,
        private readonly ProductExportFileHandlerInterface $productExportFileHandler,
        private readonly FilesystemOperator $fileSystem,
        private readonly PartialProductExportStorage $partialStorage,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EntityWriteEvent::class => 'requestChangeSet',
            'product_export.written' => 'afterWrite',
        ];
    }

    public function requestChangeSet(EntityWriteEvent $event): void
    {
        foreach ($event->getCommandsForEntity(ProductExportDefinition::ENTITY_NAME) as $command) {
            if ($command instanceof ChangeSetAware) {
                $command->requestChangeSet();
            }
        }
    }

    public function afterWrite(EntityWrittenEvent $event): void
    {
        foreach ($event->getResults()->only(EntityWriteResult::OPERATION_INSERT, EntityWriteResult::OPERATION_UPDATE) as $writeResult) {
            if (!$this->productExportWritten($writeResult)) {
                continue;
            }

            $primaryKey = $writeResult->getPrimaryKey();
            $primaryKey = \is_array($primaryKey) ? $primaryKey['id'] : $primaryKey;

            $this->productExportRepository->update(
                [
                    [
                        'id' => $primaryKey,
                        'generatedAt' => null,
                        'nextGenerationAt' => null,
                        // Reset stuck runs when a user/admin edits the export
                        'isRunning' => false,
                    ],
                ],
                $event->getContext()
            );

            $productExport = $this->productExportRepository->search(new Criteria([$primaryKey]), $event->getContext())->getEntities()->first();
            if (!$productExport) {
                continue;
            }

            // Discard the chunks of a run that was interrupted by the edit
            $this->partialStorage->reset($productExport);

            if ($this->keepsFile($writeResult, $productExport)) {
                continue;
            }

            $filePath = $this->productExportFileHandler->getFilePath($productExport);
            if ($this->fileSystem->fileExists($filePath)) {
                $this->fileSystem->delete($filePath);
            }
        }
    }

    private function keepsFile(EntityWriteResult $writeResult, ProductExportEntity $productExport): bool
    {
        $changeSet = $writeResult->getChangeSet();

        return $writeResult->getOperation() === EntityWriteResult::OPERATION_UPDATE
            && $changeSet?->getBefore('file_name') === $productExport->getFileName()
            && $changeSet->getBefore('access_key') === $productExport->getAccessKey()
            && $changeSet->getBefore('encoding') === $productExport->getEncoding()
            && $changeSet->getBefore('file_format') === $productExport->getFileFormat()
            && $productExport->isGenerateByCronjob()
            && $productExport->getInterval() !== 0;
    }

    private function productExportWritten(EntityWriteResult $writeResult): bool
    {
        return $writeResult->getEntityName() === ProductExportDefinition::ENTITY_NAME
            && !\array_key_exists('generatedAt', $writeResult->getPayload())
            && !\array_key_exists('nextGenerationAt', $writeResult->getPayload())
            && !\array_key_exists('isRunning', $writeResult->getPayload());
    }
}
