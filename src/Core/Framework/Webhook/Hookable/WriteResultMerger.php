<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Hookable;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class WriteResultMerger
{
    /**
     * @internal
     */
    public function __construct(private readonly DefinitionInstanceRegistry $definitionRegistry)
    {
    }

    public function mergeWriteResults(
        EntityWrittenEvent $writtenEvent,
        ?EntityWrittenEvent $translationEvent
    ): ?EntityWrittenEvent {
        if ($writtenEvent instanceof EntityDeletedEvent) {
            return $writtenEvent;
        }

        $mergedWriteResults = [];
        foreach ($writtenEvent->getWriteResults() as $writeResult) {
            if ($translationEvent) {
                $mergedWriteResults[] = $this->getMergedWriteResult($translationEvent, $writeResult);

                continue;
            }

            if ($writeResult->getPayload() === []) {
                continue;
            }

            $mergedWriteResults[] = $writeResult;
        }

        $mergedWriteResults = array_values(array_filter($mergedWriteResults));

        if ($mergedWriteResults === []) {
            return null;
        }

        return new EntityWrittenEvent(
            $writtenEvent->getEntityName(),
            $mergedWriteResults,
            $writtenEvent->getContext(),
            $writtenEvent->getErrors()
        );
    }

    private function getMergedWriteResult(
        EntityWrittenEvent $translationEvent,
        EntityWriteResult $writeResult
    ): ?EntityWriteResult {
        $translationResults = $this->findWriteResultByPrimaryKey(
            $translationEvent->getWriteResults(),
            $writeResult->getPrimaryKey()
        );

        $payload = $writeResult->getPayload();
        foreach ($translationResults as $translationResult) {
            $translationPayload = $this->getMergeableTranslationPayload($translationResult);

            // live and draft can be written at once, the result has to stay visible for webhooks of the live version
            if (($payload['versionId'] ?? null) === Defaults::LIVE_VERSION) {
                unset($translationPayload['versionId']);
            }

            $payload = array_merge($payload, $translationPayload);
        }

        if ($payload === []) {
            return null;
        }

        return new EntityWriteResult(
            $writeResult->getPrimaryKey(),
            $payload,
            $writeResult->getEntityName(),
            $writeResult->getOperation(),
            $writeResult->getExistence(),
            $writeResult->getChangeSet()
        );
    }

    /**
     * @param EntityWriteResult[] $writeResults
     * @param string|array<string, string> $entityKey
     *
     * @return EntityWriteResult[]
     */
    private function findWriteResultByPrimaryKey(array $writeResults, array|string $entityKey): array
    {
        return array_filter($writeResults, static function (EntityWriteResult $result) use ($entityKey): bool {
            $primaryKey = $result->getPrimaryKey();

            if (\is_array($primaryKey)) {
                unset($primaryKey['languageId']);

                if (\count($primaryKey) === 1) {
                    $primaryKey = array_shift($primaryKey);
                }
            }

            return $primaryKey === $entityKey;
        });
    }

    /**
     * @return array<mixed>
     */
    private function getMergeableTranslationPayload(EntityWriteResult $translationResult): array
    {
        $definition = $this->definitionRegistry->getByEntityName($translationResult->getEntityName());

        // use PKs from definition because versionIds are removed from the writeResult
        $payload = array_diff_key(
            $translationResult->getPayload(),
            array_flip($definition->getPrimaryKeys()->getKeys())
        );

        // the payload of the entity is empty when only its translation was written, so the version is taken from the translation
        $versionField = $definition->getFields()->getByStorageName($definition->getParentDefinition()?->getEntityName() . '_version_id');
        $versionId = $versionField ? $translationResult->getPayload()[$versionField->getPropertyName()] ?? null : null;

        if ($payload !== [] && $versionId !== null) {
            $payload['versionId'] = $versionId;
        }

        return $payload;
    }
}
