<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\EventListener;

use League\Flysystem\FilesystemOperator;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportDefinition;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\ChangeSetAware;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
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
        private readonly FilesystemOperator $fileSystem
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
        $commands = [];
        foreach ($event->getCommandsForEntity(ProductExportDefinition::ENTITY_NAME) as $command) {
            if ($command instanceof ChangeSetAware) {
                $command->requestChangeSet();
                $commands[] = $command;
            }
        }

        $event->addSuccess(fn () => $this->mergeChangeSets($commands));
    }

    public function afterWrite(EntityWrittenEvent $event): void
    {
        foreach ($event->getResults()->only(EntityWriteResult::OPERATION_INSERT, EntityWriteResult::OPERATION_UPDATE) as $writeResult) {
            if (!$this->productExportWritten($writeResult)) {
                continue;
            }

            $primaryKey = $writeResult->getPrimaryKey();
            $primaryKey = \is_array($primaryKey) ? $primaryKey['id'] : $primaryKey;

            $update = [
                'id' => $primaryKey,
                'generatedAt' => null,
                'nextGenerationAt' => null,
            ];
            if ($this->hasChanges($writeResult)) {
                // Reset stuck runs when a user/admin edits the export
                $update['isRunning'] = false;
            }

            $this->productExportRepository->update([$update], $event->getContext());

            $productExport = $this->productExportRepository->search(new Criteria([$primaryKey]), $event->getContext())->getEntities()->first();
            if (!$productExport || $this->keepsFile($writeResult, $productExport)) {
                continue;
            }

            $filePath = $this->productExportFileHandler->getFilePath($productExport);
            if ($this->fileSystem->fileExists($filePath)) {
                $this->fileSystem->delete($filePath);
            }
        }
    }

    /**
     * The write result of an export only carries the change set of its last update.
     *
     * @param list<WriteCommand&ChangeSetAware> $commands
     */
    private function mergeChangeSets(array $commands): void
    {
        $changeSets = [];
        foreach ($commands as $command) {
            $changeSet = $command->getChangeSet();
            if ($changeSet === null) {
                continue;
            }

            $id = $command->getPrimaryKey()['id'];
            if (isset($changeSets[$id])) {
                $changeSet->merge($changeSets[$id]);
            }
            $changeSets[$id] = $changeSet;
        }
    }

    private function hasChanges(EntityWriteResult $writeResult): bool
    {
        $changes = $writeResult->getChangeSet()?->getAfter(null);

        return $writeResult->getOperation() !== EntityWriteResult::OPERATION_UPDATE
            || !\is_array($changes)
            || array_diff_key($changes, ['updated_at' => true]) !== [];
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
