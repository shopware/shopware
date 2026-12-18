<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\MutationResponse;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MutationResponse::class)]
class MutationResponseRootAssociationsTest extends TestCase
{
    public function testCarriesTheRootAssociationsOfTheMutatedLayout(): void
    {
        $result = MutationResult::fromParts(new StoredTree([], 'product', ['cover', 'cover.media']), [], new DiagnosticsReport([]), []);

        $response = MutationResponse::fromResult($result, new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class)));

        static::assertSame(['cover', 'cover.media'], $response->jsonSerialize()['rootAssociations']);
    }
}
