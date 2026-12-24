<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearchEntities;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ToolSearchEntities::class)]
class ToolSearchEntitiesTest extends TestCase
{
    public function testExistsAsksTheEntityLookup(): void
    {
        $entities = new ToolSearchEntities(static fn (string $entity): bool => $entity === 'product', [], static fn (): bool => true, static fn (): array => []);

        static::assertTrue($entities->exists('product'));
        static::assertFalse($entities->exists('country'));
    }

    public function testAllowsAToolWhenTheCallerHoldsOneOfItsOperationsOnTheEntity(): void
    {
        $checked = [];
        $entities = new ToolSearchEntities(
            static fn (): bool => true,
            ['acme-entity-upsert' => ['create', 'update']],
            static function (string $privilege) use (&$checked): bool {
                $checked[] = $privilege;

                return $privilege === 'product:update';
            },
            static fn (): array => [],
        );

        static::assertTrue($entities->allows('acme-entity-upsert', 'product'));
        static::assertSame(['product:create', 'product:update'], $checked);
        static::assertFalse($entities->allows('acme-entity-upsert', 'order'));
    }

    public function testAllowsAToolThatNeedsNoPrivilegeWithoutAskingForOne(): void
    {
        $entities = new ToolSearchEntities(
            static fn (): bool => true,
            [],
            static fn (string $privilege): bool => throw new \LogicException('Asked for ' . $privilege),
            static fn (): array => [],
            ['acme-entity-schema'],
        );

        static::assertTrue($entities->allows('acme-entity-schema', 'product'));
    }

    public function testDoesNotAllowAToolWithoutEntityParameter(): void
    {
        $entities = new ToolSearchEntities(static fn (): bool => true, [], static fn (): bool => true, static fn (): array => []);

        static::assertFalse($entities->allows('acme-report', 'product'));
    }

    public function testFieldsAsksTheFieldLookup(): void
    {
        $entities = new ToolSearchEntities(
            static fn (): bool => true,
            [],
            static fn (): bool => true,
            static fn (string $entity): array => $entity === 'product' ? ['price', 'productNumber'] : [],
        );

        static::assertSame(['price', 'productNumber'], $entities->fields('product'));
        static::assertSame([], $entities->fields('order'));
    }
}
