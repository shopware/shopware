<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Serialization;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\CopilotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\PropertySpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotRepeatSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotSpecificationDto;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @final
 */
#[Package('framework')]
class ElementTypeSpecificationSerializer
{
    /**
     * Falls back to element description as copilot summary when meta.copilot.summary is absent.
     *
     * @param array<string, mixed> $data Raw YAML/DB structure with meta/properties/slots top-level keys
     */
    public function denormalize(array $data): ElementTypeSpecificationDto
    {
        $meta = $data['meta'] ?? [];
        $description = $meta['description'] ?? '';

        $copilotData = $meta['copilot'] ?? [];
        $copilot = new CopilotSpecificationDto(
            summary: $copilotData['summary'] ?? $description,
            hints: $copilotData['hints'] ?? [],
        );

        $properties = [];
        foreach ($data['properties'] ?? [] as $propertyName => $propertyData) {
            if (!\is_array($propertyData)) {
                continue;
            }

            $properties[$propertyName] = $this->denormalizeProperty((string) $propertyName, $propertyData);
        }

        $slots = [];
        foreach ($data['slots'] ?? [] as $slotData) {
            $slots[] = new SlotSpecificationDto(
                name: $slotData['name'] ?? '',
                maxElements: $slotData['maxElements'] ?? null,
                allowList: $slotData['allowList'] ?? [],
                description: $slotData['description'] ?? '',
                repeat: isset($slotData['repeat']) ? new SlotRepeatSpecificationDto(
                    over: $slotData['repeat']['over'] ?? '',
                    as: $slotData['repeat']['as'] ?? '',
                ) : null,
                defaultContent: $slotData['defaultContent'] ?? [],
                title: $slotData['title'] ?? null,
                titleSnippet: $slotData['titleSnippet'] ?? null,
                descriptionSnippet: $slotData['descriptionSnippet'] ?? null,
            );
        }

        return new ElementTypeSpecificationDto(
            label: $meta['label'] ?? '',
            description: $description,
            icon: $meta['icon'] ?? null,
            category: $meta['category'] ?? null,
            copilot: $copilot,
            properties: $properties,
            slots: $slots,
            priority: \array_key_exists('priority', $meta) ? $meta['priority'] : 0,
            illustration: $meta['illustration'] ?? null,
            labelSnippet: $meta['labelSnippet'] ?? null,
            descriptionSnippet: $meta['descriptionSnippet'] ?? null,
            previewProperty: $meta['previewProperty'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function normalize(ElementTypeSpecificationDto $dto): array
    {
        $meta = [
            'label' => $dto->label,
            'description' => $dto->description,
        ];

        if ($dto->labelSnippet !== null) {
            $meta['labelSnippet'] = $dto->labelSnippet;
        }
        if ($dto->descriptionSnippet !== null) {
            $meta['descriptionSnippet'] = $dto->descriptionSnippet;
        }

        if ($dto->icon !== null) {
            $meta['icon'] = $dto->icon;
        }
        if ($dto->illustration !== null) {
            $meta['illustration'] = $dto->illustration;
        }
        if ($dto->category !== null) {
            $meta['category'] = $dto->category;
        }

        if ($dto->priority !== 0) {
            $meta['priority'] = $dto->priority;
        }

        if ($dto->previewProperty !== null) {
            $meta['previewProperty'] = $dto->previewProperty;
        }

        if ($dto->copilot->summary !== '' || $dto->copilot->hints !== []) {
            $copilot = [];
            if ($dto->copilot->summary !== '') {
                $copilot['summary'] = $dto->copilot->summary;
            }
            if ($dto->copilot->hints !== []) {
                $copilot['hints'] = $dto->copilot->hints;
            }
            $meta['copilot'] = $copilot;
        }

        $result = ['meta' => $meta];

        if ($dto->properties !== []) {
            $result['properties'] = $this->normalizeProperties($dto->properties);
        }

        if ($dto->slots !== []) {
            $slots = [];
            foreach ($dto->slots as $slot) {
                $slotData = ['name' => $slot->name];
                if ($slot->maxElements !== null) {
                    $slotData['maxElements'] = $slot->maxElements;
                }
                if ($slot->allowList !== []) {
                    $slotData['allowList'] = $slot->allowList;
                }
                if ($slot->title !== null) {
                    $slotData['title'] = $slot->title;
                }
                if ($slot->titleSnippet !== null) {
                    $slotData['titleSnippet'] = $slot->titleSnippet;
                }
                if ($slot->descriptionSnippet !== null) {
                    $slotData['descriptionSnippet'] = $slot->descriptionSnippet;
                }
                if ($slot->description !== '') {
                    $slotData['description'] = $slot->description;
                }
                if ($slot->repeat !== null) {
                    $slotData['repeat'] = ['over' => $slot->repeat->over, 'as' => $slot->repeat->as];
                }
                if ($slot->defaultContent !== []) {
                    $slotData['defaultContent'] = $slot->defaultContent;
                }
                $slots[] = $slotData;
            }
            $result['slots'] = $slots;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $propertyData
     */
    private function denormalizeProperty(string $propertyName, array $propertyData): PropertySpecificationDto
    {
        return new PropertySpecificationDto(
            name: $propertyName,
            type: $this->normalizeType($propertyData['type'] ?? ''),
            required: $propertyData['required'] ?? false,
            translatable: $propertyData['translatable'] ?? false,
            title: $propertyData['title'] ?? '',
            description: $propertyData['description'] ?? '',
            enum: $propertyData['enum'] ?? null,
            default: $propertyData['default'] ?? null,
            adminUI: $propertyData['adminUI'] ?? null,
            properties: $this->denormalizeProperties($propertyData['properties'] ?? null),
            mappable: $propertyData['mappable'] ?? false,
            inlineMappable: $propertyData['inlineMappable'] ?? false,
            defaultMapping: $propertyData['defaultMapping'] ?? null,
            titleSnippet: $propertyData['titleSnippet'] ?? null,
            descriptionSnippet: $propertyData['descriptionSnippet'] ?? null,
            items: isset($propertyData['items']) ? $this->denormalizeProperty('items', $propertyData['items']) : null,
        );
    }

    /**
     * @return string|list<string>
     */
    private function normalizeType(mixed $type): string|array
    {
        if (\is_string($type)) {
            return $type;
        }

        if (!\is_array($type)) {
            return '';
        }

        return array_values(array_map(
            static fn (mixed $entry): string => \is_string($entry) ? $entry : (string) $entry,
            $type
        ));
    }

    /**
     * @return array<string, PropertySpecificationDto>|null
     */
    private function denormalizeProperties(mixed $rawProperties): ?array
    {
        if (!\is_array($rawProperties)) {
            return null;
        }

        $properties = [];

        foreach ($rawProperties as $propertyName => $propertyData) {
            if (!\is_array($propertyData)) {
                continue;
            }

            $properties[(string) $propertyName] = $this->denormalizeProperty((string) $propertyName, $propertyData);
        }

        return $properties;
    }

    /**
     * @param array<string, PropertySpecificationDto> $properties
     *
     * @return array<string, array<string, mixed>>
     */
    private function normalizeProperties(array $properties): array
    {
        $normalized = [];

        foreach ($properties as $key => $prop) {
            $propData = ['type' => $prop->type];

            if ($prop->required) {
                $propData['required'] = true;
            }

            if ($prop->translatable) {
                $propData['translatable'] = true;
            }

            if ($prop->mappable) {
                $propData['mappable'] = true;
            }

            if ($prop->inlineMappable) {
                $propData['inlineMappable'] = true;
            }

            if ($prop->defaultMapping !== null) {
                $propData['defaultMapping'] = $prop->defaultMapping;
            }

            if ($prop->title !== '') {
                $propData['title'] = $prop->title;
            }

            if ($prop->description !== '') {
                $propData['description'] = $prop->description;
            }

            if ($prop->titleSnippet !== null) {
                $propData['titleSnippet'] = $prop->titleSnippet;
            }

            if ($prop->descriptionSnippet !== null) {
                $propData['descriptionSnippet'] = $prop->descriptionSnippet;
            }

            if ($prop->enum !== null) {
                $propData['enum'] = $prop->enum;
            }

            if ($prop->default !== null) {
                $propData['default'] = $prop->default;
            }

            if ($prop->adminUI !== null) {
                $propData['adminUI'] = $prop->adminUI;
            }

            if ($prop->properties !== null) {
                $propData['properties'] = $this->normalizeProperties($prop->properties);
            }

            if ($prop->items !== null) {
                $propData['items'] = $this->normalizeProperties(['items' => $prop->items])['items'];
            }

            $normalized[$key] = $propData;
        }

        return $normalized;
    }
}
