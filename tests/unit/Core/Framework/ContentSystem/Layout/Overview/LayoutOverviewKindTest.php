<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Overview;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewKind;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutOverviewKind::class)]
class LayoutOverviewKindTest extends TestCase
{
    private const SCHEMA_DIR = __DIR__ . '/../../../../../../../src/Core/Framework/Api/ApiDefinition/Generator/Schema/AdminApi/paths/';

    #[TestDox('names the kinds in the order of the sort by kind, and a page is the only kind that is no template')]
    public function testNamesTheKinds(): void
    {
        static::assertSame(['product', 'category', 'landing_page'], LayoutOverviewKind::values());
        static::assertSame(['product', 'category'], LayoutOverviewKind::templateValues());
        static::assertSame(
            [true, true, false],
            array_map(static fn (LayoutOverviewKind $kind): bool => $kind->isTemplate(), LayoutOverviewKind::cases()),
        );
        static::assertSame(['all', 'product', 'category', 'landing_page', 'unused'], LayoutOverviewQuery::views());
    }

    #[TestDox('is the list of kinds that the OpenAPI schemas of the Overview routes name')]
    public function testTheSchemasNameTheKinds(): void
    {
        $overview = $this->readSchema('content-system-layout-overview.json');
        $request = $overview['paths']['/_action/content-system/layout/overview']['post']['requestBody']['content']['application/json']['schema']['properties'];
        $response = $overview['paths']['/_action/content-system/layout/overview']['post']['responses']['200']['content']['application/json']['schema']['properties'];
        $create = $this->readSchema('content-system-layout-create.json')['paths']['/_action/content-system/layout/create']['post']['requestBody']['content']['application/json']['schema']['properties'];

        static::assertSame(LayoutOverviewQuery::views(), $request['view']['enum']);
        static::assertSame(LayoutOverviewKind::values(), $request['kinds']['items']['enum']);
        static::assertSame([...LayoutOverviewKind::values(), null], $overview['components']['schemas']['ContentLayoutOverviewItem']['properties']['kind']['enum']);
        static::assertSame(LayoutOverviewQuery::views(), array_keys($response['views']['properties']));
        static::assertSame(LayoutOverviewKind::templateValues(), array_keys($response['defaults']['properties']));
        static::assertSame(LayoutOverviewKind::values(), $create['kind']['enum']);
    }

    /**
     * @return array<string, mixed>
     */
    private function readSchema(string $file): array
    {
        $content = file_get_contents(self::SCHEMA_DIR . $file);
        static::assertIsString($content);

        $schema = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($schema);

        return $schema;
    }
}
