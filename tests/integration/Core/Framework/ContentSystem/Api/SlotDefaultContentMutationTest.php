<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\ContentSystemLayoutProvisioner;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the product card that a product listing and a product slider bring on creation through every creating path:
 * the card is stored in the `product-card` slot, its `product` is mapped to the current item, and a slot the author
 * empties is never refilled.
 *
 * @internal
 */
#[Package('framework')]
class SlotDefaultContentMutationTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('draftCreationPaths')]
    #[TestDox('brings a product card with an item mapping into the product-card slot of a $component created by $action')]
    public function testDraftCreationBringsAProductCard(string $action, array $payload, string $component, string $cardLayout): void
    {
        $body = $this->mutate($action, ['rootSource' => 'category', ...$payload]);

        $parent = $this->findElement($body['layout'], $component);
        static::assertIsArray($parent);
        static::assertCount(1, $parent['slots']['product-card']);

        $card = $parent['slots']['product-card'][0];
        static::assertSame('Sw:Product:Card', $card['component']);
        static::assertSame($cardLayout, $card['properties']['layout']);
        static::assertSame('item', $card['acceptsContext']['product']['scope']);
        static::assertSame(['type' => 'root', 'id' => 'product'], $card['acceptsContext']['product']['source']);
        static::assertContains($card['id'], $body['affectedElementIds']);
        static::assertArrayHasKey($card['id'], $body['resolutions']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string}>
     */
    public static function draftCreationPaths(): iterable
    {
        yield 'inserted listing' => ['insert-element', ['layout' => [], 'type' => 'Sw:Product:Listing'], 'Sw:Product:Listing', 'listing'];
        yield 'inserted slider' => ['insert-element', ['layout' => [], 'type' => 'Sw:Product:Slider'], 'Sw:Product:Slider', 'default'];
        yield 'replacement listing' => ['replace-element', [
            'layout' => [['id' => 'old-element', 'component' => 'Sw:Grid:Container']],
            'elementId' => 'old-element',
            'newType' => 'Sw:Product:Listing',
        ], 'Sw:Product:Listing', 'listing'];
        yield 'category page preset' => ['insert-preset', ['layout' => [], 'presetId' => 'Sw:CategoryPage'], 'Sw:Product:Listing', 'listing'];
        yield 'full-width category page preset' => ['insert-preset', ['layout' => [], 'presetId' => 'Sw:CategoryPageFullWidth'], 'Sw:Product:Listing', 'listing'];
    }

    #[TestDox('persists the brought card and never refills the slot after the author removed it')]
    public function testPersistedInsertionBringsACardThatStaysRemoved(): void
    {
        $id = Uuid::randomHex();
        $this->repository()->create([[
            'id' => $id,
            'name' => 'Slot default content',
            'version' => '1.0.0',
            'rootSource' => 'category',
            'layout' => [['id' => 'grid', 'component' => 'Sw:Grid:Container']],
        ]], Context::createDefaultContext());

        $inserted = $this->mutate($id . '/insert-element', ['type' => 'Sw:Product:Listing', 'parentElementId' => 'grid', 'slot' => 'content', 'expectedHeadRevisionId' => $this->live($id)]);
        $listing = $this->reload($id)->getLayout()[0]->slots['content'][0] ?? null;
        static::assertInstanceOf(StoredElement::class, $listing);
        $card = $listing->slots['product-card'][0] ?? null;
        static::assertInstanceOf(StoredElement::class, $card);
        static::assertSame('Sw:Product:Card', $card->component);
        static::assertContains($card->id, $inserted['affectedElementIds']);

        $this->mutate($id . '/remove-element', ['elementId' => $card->id, 'expectedHeadRevisionId' => $this->live($id)]);
        $this->mutate($id . '/duplicate-element', ['elementId' => $listing->id, 'expectedHeadRevisionId' => $this->live($id)]);

        $listings = $this->reload($id)->getLayout()[0]->slots['content'] ?? [];
        static::assertCount(2, $listings);
        foreach ($listings as $element) {
            static::assertSame([], $element->slots['product-card'] ?? [], 'Only a freshly created element receives default content.');
        }
    }

    #[TestDox('provisions a category layout from a preset with the brought card')]
    public function testProvisionerBringsAProductCard(): void
    {
        $id = static::getContainer()->get(ContentSystemLayoutProvisioner::class)->provisionFromPreset(
            'Provisioned category page',
            'Sw:CategoryPage',
            'category',
            Context::createDefaultContext(),
        );

        $listing = $this->findStoredElement($this->reload($id)->getLayout(), 'Sw:Product:Listing');
        static::assertInstanceOf(StoredElement::class, $listing);

        $card = $listing->slots['product-card'][0] ?? null;
        static::assertInstanceOf(StoredElement::class, $card);
        static::assertSame('Sw:Product:Card', $card->component);
        static::assertSame(['type' => 'root', 'id' => 'product'], $card->contextDefinitions->getAllConsumers()['product']->source?->jsonSerialize());
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function mutate(string $action, array $payload): array
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $action, $payload);
        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array<string, mixed>> $elements
     *
     * @return array<string, mixed>|null
     */
    private function findElement(array $elements, string $component): ?array
    {
        foreach ($elements as $element) {
            if ($element['component'] === $component) {
                return $element;
            }

            foreach ($element['slots'] ?? [] as $children) {
                $found = $this->findElement($children, $component);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param list<StoredElement> $elements
     */
    private function findStoredElement(array $elements, string $component): ?StoredElement
    {
        foreach ($elements as $element) {
            if ($element->component === $component) {
                return $element;
            }

            foreach ($element->slots as $children) {
                $found = $this->findStoredElement($children, $component);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function live(string $id): string
    {
        return static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($id);
    }

    private function reload(string $id): ContentLayoutEntity
    {
        $layout = $this->repository()->search(new Criteria([$id]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
