<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Preset;

use Shopware\Core\Framework\ContentSystem\Adapter\Entity\AbstractContentLayoutAssignableDefinition;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElements;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 *
 * @final
 */
#[Package('framework')]
class ContentSystemLayoutProvisioner
{
    public function __construct(
        private readonly AbstractContentSystemLayoutPresetRegistry $presetRegistry,
        private readonly DraftLayoutDecoder $decoder,
        private readonly MutationPipeline $pipeline,
        private readonly AbstractContentSystemElementTypeRegistry $typeRegistry,
        private readonly AbstractContentSystemBindingSpecificationRegistry $bindingRegistry,
        private readonly BindingApplicator $bindingApplicator,
        private readonly RootSourceRegistry $rootSourceRegistry,
        private readonly LayoutRevisionService $revisions,
        private readonly DefinitionInstanceRegistry $definitionRegistry,
    ) {
    }

    public function provisionFromPreset(
        string $name,
        string $presetId,
        string $rootSource,
        Context $context,
        ?string $layoutId = null,
        ?string $entityId = null,
        string $version = '1.0.0',
    ): string {
        $definition = $entityId === null ? null : $this->assignmentDefinition($rootSource);
        $preset = $this->presetRegistry->get($presetId);

        $mutation = new AttachElements($this->typeRegistry, $this->decoder->decode($preset->payload), $preset->rootAssociations, $this->bindingRegistry, $this->bindingApplicator, isNewScaffold: true);
        $result = $this->pipeline->run($mutation, new StoredTree([], $rootSource, []), $this->rootSourceRegistry->resolveGated($rootSource, $context));

        $layoutId ??= Uuid::randomHex();

        $this->revisions->write([[
            'id' => $layoutId,
            'expectedHeadRevisionId' => $this->liveRevisionId($layoutId),
            'layout' => $result->layout,
            'fields' => ['name' => $name, 'version' => $version, 'rootSource' => $rootSource],
        ]], $context);

        if ($entityId !== null && $definition !== null) {
            $this->definitionRegistry->getRepository($definition->getEntityName())->create([[
                'id' => Uuid::randomHex(),
                $definition->getContentLayoutEntityIdField() => $entityId,
                'salesChannelId' => null,
                'contentLayoutId' => $layoutId,
            ]], $context);
        }

        return $layoutId;
    }

    /**
     * A provisioned layout replaces whatever is live.
     */
    private function liveRevisionId(string $layoutId): ?string
    {
        try {
            return $this->revisions->liveRevisionId($layoutId);
        } catch (ContentSystemException $exception) {
            if ($exception->getErrorCode() !== ContentSystemException::CONTENT_LAYOUT_NOT_FOUND) {
                throw $exception;
            }

            return null;
        }
    }

    private function assignmentDefinition(string $rootSource): AbstractContentLayoutAssignableDefinition
    {
        foreach ($this->definitionRegistry->getDefinitions() as $definition) {
            if ($definition instanceof AbstractContentLayoutAssignableDefinition && $definition->getContentLayoutEntityType() === $rootSource) {
                return $definition;
            }
        }

        throw ContentSystemException::unknownEntityType($rootSource);
    }
}
