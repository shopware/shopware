<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\LayoutDiagnosticsResultNormalizer;
use Shopware\Core\Framework\ContentSystem\Resolution\CandidateOrigin;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyKind;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyResolution;
use Shopware\Core\Framework\ContentSystem\Resolution\ResolutionCandidate;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutDiagnosticsResultNormalizer::class)]
class LayoutDiagnosticsResultNormalizerTest extends TestCase
{
    private const SCHEMA_ID = 'https://shopware.test/admin-api/content-layout-diagnostics.json';

    #[DataProvider('normalizesCandidateConfigCompletePerOriginProvider')]
    #[TestDox('normalizes a candidate configComplete per its origin, regardless of the constructed value')]
    public function testNormalizesCandidateConfigCompletePerOrigin(CandidateOrigin $origin, bool $constructed, ?bool $expected): void
    {
        $candidate = new ResolutionCandidate(origin: $origin, contextKey: 'product', configComplete: $constructed);
        $resolution = new PropertyResolution('product', PropertyKind::Reference, false, null, null, 'Some\\Fqcn', $candidate);

        $normalized = (new LayoutDiagnosticsResultNormalizer())->normalizeResolutions(['el-1' => [$resolution]]);

        static::assertSame($expected, $normalized['el-1'][0]['resolved']['configComplete']);
    }

    #[TestDox('leaves the resolved slot null when the property resolved to no candidate')]
    public function testLeavesTheResolvedSlotNullWithoutACandidate(): void
    {
        $resolution = new PropertyResolution('product', PropertyKind::Reference, true, fqcn: 'Some\\Fqcn');

        $normalized = (new LayoutDiagnosticsResultNormalizer())->normalizeResolutions(['el-1' => [$resolution]]);

        static::assertNull($normalized['el-1'][0]['resolved']);
    }

    #[TestDox('serializes a root-ambient candidate as origin root, carrying its context key and a null provider element id')]
    public function testSerializesRootOriginCandidate(): void
    {
        $candidate = new ResolutionCandidate(origin: CandidateOrigin::Root, contextKey: 'product');
        $resolution = new PropertyResolution('product', PropertyKind::Reference, true, null, null, 'Some\\Fqcn', $candidate, [$candidate]);

        $normalized = (new LayoutDiagnosticsResultNormalizer())->normalizeResolutions(['el-1' => [$resolution]]);

        static::assertSame('root', $normalized['el-1'][0]['resolved']['origin']);
        static::assertSame('product', $normalized['el-1'][0]['resolved']['contextKey']);
        // The wire's null provider address is what tells a client the value comes from the layout's bound root
        // source rather than from an element it could point at.
        static::assertNull($normalized['el-1'][0]['resolved']['providerElementId']);
        static::assertSame('root', $normalized['el-1'][0]['candidates'][0]['origin']);
    }

    /**
     * @param array<string, mixed>|null $configTemplate
     */
    #[DataProvider('configTemplateProvider')]
    #[TestDox('serializes a loader candidate carrying $_dataName in a shape the published candidate schema admits')]
    public function testSerializesTheConfigTemplateAsTheSchemaDeclares(?array $configTemplate): void
    {
        $candidate = new ResolutionCandidate(origin: CandidateOrigin::Loader, loaderSource: 'entity', configTemplate: $configTemplate);
        $resolution = new PropertyResolution('product', PropertyKind::Reference, false, null, null, 'Some\\Fqcn', $candidate);

        $normalized = (new LayoutDiagnosticsResultNormalizer())->normalizeResolutions(['el-1' => [$resolution]]);

        $resolved = $normalized['el-1'][0]['resolved'];
        static::assertIsArray($resolved);
        static::assertSame($configTemplate, $resolved['configTemplate']);

        $error = self::candidateSchemaValidator()->validate(
            json_decode(json_encode($resolved, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR),
            self::SCHEMA_ID . '#/components/schemas/ContentLayoutResolutionCandidate'
        )->error();

        static::assertSame([], $error === null ? [] : (new ErrorFormatter())->format($error));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function configTemplateProvider(): iterable
    {
        yield 'an empty config template, which a loader overriding no capability list offers and which encodes as []' => [[]];

        yield 'an inferable config template' => [['entity' => 'product']];

        yield 'no config template' => [null];
    }

    /**
     * @return iterable<string, array{CandidateOrigin, bool, ?bool}>
     */
    public static function normalizesCandidateConfigCompletePerOriginProvider(): iterable
    {
        // Parent and Root are pinned false per the wire contract, so neither can leak a true into the response
        // schema when constructed with configComplete=true.
        yield 'parent pins false even when constructed true' => [CandidateOrigin::Parent, true, false];
        yield 'parent stays false when constructed false' => [CandidateOrigin::Parent, false, false];
        yield 'root pins false even when constructed true' => [CandidateOrigin::Root, true, false];
        yield 'root stays false when constructed false' => [CandidateOrigin::Root, false, false];
        yield 'item pins false even when constructed true' => [CandidateOrigin::Item, true, false];
        yield 'loader passes through true' => [CandidateOrigin::Loader, true, true];
        yield 'loader passes through false' => [CandidateOrigin::Loader, false, false];
        yield 'stored is null even when constructed true' => [CandidateOrigin::Stored, true, null];
        yield 'stored is null when constructed false' => [CandidateOrigin::Stored, false, null];
    }

    private static function candidateSchemaValidator(): Validator
    {
        $schema = file_get_contents(\dirname(__DIR__, 6) . '/src/Core/Framework/Api/ApiDefinition/Generator/Schema/AdminApi/components/schemas/ContentLayoutDiagnostics.json');
        static::assertIsString($schema);

        $validator = new Validator();
        $validator->resolver()?->registerRaw(json_decode($schema, false, 512, \JSON_THROW_ON_ERROR), self::SCHEMA_ID);

        return $validator;
    }
}
