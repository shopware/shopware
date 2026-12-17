<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Preset;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\ContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Validation\LayoutGate;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Every preset the registry serves must be storable as it is inserted: its compiled payload is decoded the way the
 * insert-preset action decodes it and then written as a `content_layout`, which runs the stored-tree field
 * constraints, the property-type conformance pass among them.
 *
 * The write skips the resolvability gate, because a preset names no root source and so cannot be judged against
 * one; whether the inserted elements resolve is the layout's concern once a preset lands in it.
 *
 * The write accepts any slot name, so the slots each preset fills are checked against the element types separately:
 * a child in a slot its type does not declare is stored, but never rendered.
 *
 * @internal
 */
#[Package('framework')]
class ShippedPresetsConformanceTest extends TestCase
{
    use IntegrationTestBehaviour;

    #[TestDox('writes the compiled payload of every registered preset without a constraint violation')]
    #[Group('spec:ES-PRESETS-008')]
    public function testEveryRegisteredPresetPayloadPassesTheStoredTreeWritePath(): void
    {
        $registry = static::getContainer()->get(ContentSystemLayoutPresetRegistry::class);
        static::assertInstanceOf(AbstractContentSystemLayoutPresetRegistry::class, $registry);

        $presets = $registry->all();
        static::assertArrayHasKey('Sw:TabPanel', $presets, 'The shipped presets must be registered.');
        static::assertArrayHasKey('Sw:CategoryPage', $presets);
        static::assertArrayHasKey('Sw:ProductReviews', $presets);

        $decoder = static::getContainer()->get(DraftLayoutDecoder::class);
        $layoutRepository = static::getContainer()->get('content_layout.repository');

        $context = Context::createDefaultContext();
        $context->addState(LayoutGate::SKIP_VALIDATION_STATE);

        $rejected = [];

        foreach ($presets as $presetId => $preset) {
            $decoder->decode($preset->payload);

            try {
                $layoutRepository->create([[
                    'id' => Uuid::randomHex(),
                    'name' => 'preset-conformance-' . $presetId,
                    'version' => '1.0.0',
                    'rootSource' => 'none',
                    'rootAssociations' => [],
                    'layout' => $preset->payload,
                ]], $context);
            } catch (WriteException $exception) {
                $rejected[$presetId] = $exception->getMessage();
            }
        }

        static::assertSame([], $rejected, 'Every registered preset must write without a constraint violation.');
    }

    #[TestDox('places elements only into slots their element type declares')]
    public function testEveryRegisteredPresetPlacesElementsOnlyIntoDeclaredSlots(): void
    {
        $registry = static::getContainer()->get(ContentSystemLayoutPresetRegistry::class);
        static::assertInstanceOf(AbstractContentSystemLayoutPresetRegistry::class, $registry);

        $types = static::getContainer()->get(ContentSystemElementTypeRegistry::class);
        static::assertInstanceOf(AbstractContentSystemElementTypeRegistry::class, $types);

        $undeclared = [];
        $checked = [];

        foreach ($registry->all() as $presetId => $preset) {
            foreach ($this->slotPlacements($preset->payload) as [$component, $slot]) {
                $checked[] = \sprintf('%s: %s.%s', $presetId, $component, $slot);
                $declaredSlots = array_map(
                    static fn (SlotSpecification $declaredSlot): string => $declaredSlot->name(),
                    $types->get($component)->slots(),
                );

                if (!\in_array($slot, $declaredSlots, true)) {
                    $undeclared[] = \sprintf('%s: %s declares no slot "%s"', $presetId, $component, $slot);
                }
            }
        }

        // The buy box fills the `content` slot of its outer and of its nested grid container. Without them, a change of
        // the payload shape that hides every placement would leave nothing to check.
        static::assertCount(2, array_keys($checked, 'Sw:BuyBox: Sw:Grid:Container.content', true));
        static::assertSame([], $undeclared, 'Every registered preset must place its elements into declared slots.');
    }

    /**
     * @param array<array-key, mixed> $nodes
     *
     * @return \Generator<int, array{string, string}>
     */
    private function slotPlacements(array $nodes): \Generator
    {
        foreach ($nodes as $node) {
            if (!\is_array($node) || !\is_string($node['component'] ?? null) || !\is_array($node['slots'] ?? null)) {
                continue;
            }

            foreach ($node['slots'] as $slot => $children) {
                yield [$node['component'], (string) $slot];

                if (\is_array($children)) {
                    yield from $this->slotPlacements($children);
                }
            }
        }
    }
}
