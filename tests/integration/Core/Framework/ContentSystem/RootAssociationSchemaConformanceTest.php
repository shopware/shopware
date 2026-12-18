<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\ValidationResult;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi3Generator;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;

/**
 * The OpenAPI document is assembled from component and path fragments, so every property named
 * `rootAssociations` is checked after its reference and composition layers are resolved.
 *
 * @internal
 */
#[Package('framework')]
class RootAssociationSchemaConformanceTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const DOCUMENT_URI = 'https://shopware.test/schema/admin-api.json';

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function rootAssociationRequestProvider(): iterable
    {
        yield 'a diagnose request without root associations is refused' => [
            'ContentLayoutDiagnoseRequest',
            ['layout' => []],
            false,
        ];

        yield 'a diagnose request with a malformed root association is refused' => [
            'ContentLayoutDiagnoseRequest',
            ['layout' => [], 'rootAssociations' => ['cover..media']],
            false,
        ];

        yield 'a diagnose request with an unresolved but well-formed root association is admitted' => [
            'ContentLayoutDiagnoseRequest',
            ['layout' => [], 'rootAssociations' => ['notAnAssociation']],
            true,
        ];

        yield 'a preview request without root associations is refused' => [
            'ContentPreviewEntityRequest',
            [
                'layout' => [],
                'entityType' => 'product',
                'entityId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b',
                'salesChannelId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c',
            ],
            false,
        ];

        yield 'a preview request with a malformed root association is refused' => [
            'ContentPreviewEntityRequest',
            [
                'layout' => [],
                'rootAssociations' => ['cover..media'],
                'entityType' => 'product',
                'entityId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b',
                'salesChannelId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c',
            ],
            false,
        ];

        yield 'a preview request with an unresolved but well-formed root association is admitted' => [
            'ContentPreviewEntityRequest',
            [
                'layout' => [],
                'rootAssociations' => ['notAnAssociation'],
                'entityType' => 'product',
                'entityId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b',
                'salesChannelId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c',
            ],
            true,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('rootAssociationRequestProvider')]
    public function testThePublishedRequestSchemaRequiresAndShapesRootAssociations(string $schemaName, array $payload, bool $valid): void
    {
        $result = $this->validator()->validate(
            self::asJsonValue($payload),
            self::DOCUMENT_URI . '#/components/schemas/' . $schemaName,
        );

        static::assertSame($valid, $result->isValid(), self::explain($result));
    }

    public function testEveryPublishedRootAssociationPatternIsTheServerRulePattern(): void
    {
        $patterns = [];
        $document = $this->document();
        self::collectRootAssociationPatterns($document, $document, '', $patterns);

        static::assertArrayHasKey(
            '/components/schemas/ContentLayoutDiagnoseRequest/properties/rootAssociations',
            $patterns,
            'The walk did not reach the diagnose request.',
        );

        foreach ($patterns as $path => $pattern) {
            static::assertSame(RootAssociationPathRule::SCHEMA_PATTERN, $pattern, $path);
        }
    }

    private function validator(): Validator
    {
        $validator = new Validator();
        $resolver = $validator->resolver();
        static::assertNotNull($resolver);
        static::assertTrue($resolver->registerRaw(self::asJsonValue($this->document()), self::DOCUMENT_URI));

        return $validator;
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return $this->getContainer()->get(OpenApi3Generator::class)->generate(
            $this->getContainer()->get(DefinitionInstanceRegistry::class)->getDefinitions(),
            DefinitionService::API,
        );
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, mixed> $document
     * @param array<string, string> $patterns
     */
    private static function collectRootAssociationPatterns(array $node, array $document, string $pointer, array &$patterns): void
    {
        foreach ($node as $key => $value) {
            if (!\is_array($value)) {
                continue;
            }

            $childPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);

            if ($key === 'properties' && \array_key_exists('rootAssociations', $value)) {
                static::assertIsArray($value['rootAssociations']);
                $patterns[$childPointer . '/rootAssociations'] = self::itemsPattern($value['rootAssociations'], $document, $childPointer . '/rootAssociations');
            }

            if ($key === 'example' || $key === 'examples') {
                continue;
            }

            self::collectRootAssociationPatterns($value, $document, $childPointer, $patterns);
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $document
     */
    private static function itemsPattern(array $schema, array $document, string $pointer): string
    {
        $schema = self::resolveReference($schema, $document);

        if (isset($schema['items'])) {
            static::assertIsArray($schema['items']);
            $items = self::resolveReference($schema['items'], $document);
            $pattern = $items['pattern'] ?? null;
            static::assertIsString($pattern, $pointer . ' declares no items pattern.');

            return $pattern;
        }

        $allOf = $schema['allOf'] ?? null;
        static::assertIsArray($allOf, $pointer . ' declares neither items nor allOf.');

        foreach ($allOf as $part) {
            static::assertIsArray($part);
            $resolved = self::resolveReference($part, $document);
            if (isset($resolved['items']) || isset($resolved['allOf'])) {
                return self::itemsPattern($resolved, $document, $pointer);
            }
        }

        static::fail('The rootAssociations allOf contains no array schema.');
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private static function resolveReference(array $schema, array $document): array
    {
        while (isset($schema['$ref'])) {
            $reference = $schema['$ref'];
            static::assertIsString($reference);
            static::assertStringStartsWith('#/', $reference);

            $resolved = $document;
            foreach (explode('/', substr($reference, 2)) as $segment) {
                $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
                static::assertArrayHasKey($segment, $resolved, $reference);
                static::assertIsArray($resolved[$segment]);
                $resolved = $resolved[$segment];
            }

            $schema = $resolved;
        }

        return $schema;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function asJsonValue(array $value): mixed
    {
        return json_decode(json_encode($value, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);
    }

    private static function explain(ValidationResult $result): string
    {
        $error = $result->error();

        if ($error === null) {
            return 'The document accepted the payload.';
        }

        return json_encode((new ErrorFormatter())->format($error), \JSON_THROW_ON_ERROR) ?: '';
    }
}
