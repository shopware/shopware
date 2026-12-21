<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\LayoutReference;
use Shopware\Core\Framework\ContentSystem\Rendering\NestedRepeatedSlotEmptier;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;

/**
 * `Sw:Listing` repeats `card` and renders `pagination` once.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(NestedRepeatedSlotEmptier::class)]
class NestedRepeatedSlotEmptierTest extends TestCase
{
    private RecordingLogger $logger;

    private NestedRepeatedSlotEmptier $emptier;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->emptier = new NestedRepeatedSlotEmptier(
            new RepeatedSlotResolver(TestElementTypeRegistry::of([
                'Sw:Listing' => new ContentSystemElementTypeSpecification('Sw:Listing', 'Sw:Listing', '', null, null, new CopilotSpecification('', []), [], [
                    new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('listing', 'product')),
                    new SlotSpecification('pagination', null, [], ''),
                ]),
            ])),
            $this->logger,
        );
    }

    #[TestDox('empties a filled repeated slot inside another, keeps the outer slot and slots rendered once, and logs the emptied slot')]
    public function testEmptiesTheInnerRepeatedSlotAndLogsIt(): void
    {
        $inner = StoredElementBuilder::create('Sw:Listing', 'inner')
            ->withSlot('card', [new StoredElement('inner-card', 'Sw:Card')])
            ->withSlot('pagination', [new StoredElement('pager', 'Sw:Pager')])
            ->build();
        $outer = StoredElementBuilder::create('Sw:Listing', 'outer')->withSlot('card', [$inner])->build();

        $forest = $this->emptier->emptyNestedRepeatedSlots([$outer], LayoutReference::create('layout-id', 'Category', null));

        $emptied = $forest[0]->slots['card'][0];
        static::assertSame('inner', $emptied->id);
        static::assertSame([], $emptied->slots['card']);
        static::assertSame('pager', $emptied->slots['pagination'][0]->id);
        static::assertSame([['warning', ['slot' => 'card', 'elementId' => 'inner', 'layoutId' => 'layout-id']]], $this->logger->records);
    }

    #[TestDox('logs only the outermost nested slot, because emptying it removes the slots nested deeper')]
    public function testLogsOnlyTheOutermostOfDoublyNestedSlots(): void
    {
        $deepest = StoredElementBuilder::create('Sw:Listing', 'deepest')->withSlot('card', [new StoredElement('card', 'Sw:Card')])->build();
        $middle = StoredElementBuilder::create('Sw:Listing', 'middle')->withSlot('card', [$deepest])->build();
        $outer = StoredElementBuilder::create('Sw:Listing', 'outer')->withSlot('card', [$middle])->build();

        $forest = $this->emptier->emptyNestedRepeatedSlots([$outer], LayoutReference::create('layout-id', 'Category', null));

        static::assertSame([], $forest[0]->slots['card'][0]->slots['card']);
        static::assertSame([['warning', ['slot' => 'card', 'elementId' => 'middle', 'layoutId' => 'layout-id']]], $this->logger->records);
    }

    #[TestDox('hands back a forest without nested repeated slots unchanged and logs nothing')]
    public function testLeavesAForestWithoutNestedRepeatedSlotsAlone(): void
    {
        $outer = StoredElementBuilder::create('Sw:Listing', 'outer')->withSlot('card', [new StoredElement('card', 'Sw:Card')])->build();

        static::assertSame([$outer], $this->emptier->emptyNestedRepeatedSlots([$outer], LayoutReference::create('layout-id', 'Category', null)));
        static::assertSame([], $this->logger->records);
    }
}

/**
 * @internal
 */
class RecordingLogger extends AbstractLogger
{
    /**
     * @var list<array{mixed, array<array-key, mixed>}>
     */
    public array $records = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, $context];
    }
}
