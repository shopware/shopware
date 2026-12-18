<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentPreviewControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const PREVIEW_URL_URL = '/api/_action/content-system/preview/entity/url';

    /**
     * The studio requests a preview the moment a layout opens, so a freshly created layout arrives here with
     * no elements at all. Resolvability is a write-time gate; the preview only needs a decodable tree.
     */
    #[TestDox('previewUrl mints a token for a layout without elements')]
    public function testPreviewUrlMintsATokenForAnEmptyLayout(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsString($body['url'] ?? null);
        static::assertStringContainsString('/content-system/preview/', $body['url']);
    }

    #[TestDox('previewUrl rejects a numeric wiring key with 400 invalidLayoutStructure')]
    public function testPreviewUrlReturns400ForNumericWiringKey(): void
    {
        $registered = static::getContainer()->get(ContentSystemElementTypeRegistry::class)->all();
        $component = array_key_first($registered);
        static::assertIsString($component);

        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [[
                'id' => 'el-1',
                'component' => $component,
                'properties' => [1 => 'x'],
            ]],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::INVALID_LAYOUT_STRUCTURE, array_column($body['errors'], 'code'));
        // ContentPreviewController::previewUrl calls build() then store() with no branch between them, and
        // build() decodes the layout in ContentPreviewPageBuilder::build() before anything else runs — a
        // numeric wiring key throws there, so a 400 carrying no "url" is the observable signature that
        // decode ran and store never did.
        // Residual: this does not observe the payload store directly, so a future reordering that stored
        // before decoding would not be caught by this test.
        static::assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    /**
     * PHP casts the JSON member name `"0"` to an integer array key, which the stored envelope cannot carry.
     * Without the DTO constraint the mint succeeds and the failure surfaces only on redemption.
     *
     * The layout uses a REGISTERED component on purpose: an unregistered one is itself a 400, which would
     * leave the status and the no-token assertions passing with the constraint removed.
     */
    #[TestDox('previewUrl rejects a numeric queryParameters key with 400 and mints no token')]
    public function testPreviewUrlReturns400ForNumericQueryParameterKey(): void
    {
        $registered = static::getContainer()->get(ContentSystemElementTypeRegistry::class)->all();
        $component = array_key_first($registered);
        static::assertIsString($component);

        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [['id' => 'el-1', 'component' => $component]],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'queryParameters' => ['0' => 'x'],
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        // The body JSON-escapes the quotes around the key, so the message is compared after decoding.
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertSame('Query parameter name "0" must be a string.', $body['errors'][0]['detail'] ?? null);
        static::assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    #[TestDox('previewUrl rejects an unregistered component with 400 and mints no token')]
    public function testPreviewUrlReturns400ForUnregisteredComponent(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [['id' => 'el-1', 'component' => 'Sw:Test:PreviewProbe']],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('CONTENT_SYSTEM__ELEMENT_TYPES_INVALID', (string) $response->getContent());
        static::assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    /**
     * The 400 comes from `validationFailedStatusCode` on the action's `#[MapRequestPayload]`; the attribute
     * defaults to 422, so this case is what keeps the documented status code from drifting.
     */
    #[TestDox('previewUrl rejects a payload missing a required field with 400 rather than 422')]
    public function testPreviewUrlReturns400ForMissingRequiredField(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            // entityType deliberately omitted
            'layout' => [['id' => 'el-1', 'component' => 'Sw:Test:PreviewProbe']],
            'rootAssociations' => [],
            'entityId' => 'does-not-matter',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertArrayHasKey('errors', $body);
    }

    /**
     * `Sw:Content:Text.text` is declared translatable, so its stored shape is a language map and a bare string
     * is a mismatched property type. The codec decodes any value shape, so the draft reaches the check intact
     * and the check is the only thing that can refuse it.
     *
     * The 400 is what pins that the refusal precedes the pipeline: a bare string reaching language reduction
     * throws `translationShapeInvalid`, a 500, so a pipeline that ran first could not produce this status.
     */
    #[TestDox('previewUrl rejects a bare string on a translatable property with 400 elementTypesInvalid')]
    public function testPreviewUrlReturns400ForABareStringOnATranslatableProperty(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [[
                'id' => 'el-1',
                'component' => 'Sw:Content:Text',
                'properties' => ['text' => 'A bare string where a language map belongs'],
            ]],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        // The message quotes the declared type, so it is compared after decoding rather than against the
        // JSON-escaped body.
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertContains(ContentSystemException::ELEMENT_TYPES_INVALID, array_column($body['errors'], 'code'));
        static::assertStringContainsString(
            'Property "text" is declared as "string (translatable)" but carries a value of type "string".',
            implode("\n", array_column($body['errors'], 'detail')),
        );
        static::assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    #[TestDox('previewUrl mints a token for a language map on a translatable property')]
    public function testPreviewUrlMintsATokenForALanguageMapOnATranslatableProperty(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [[
                'id' => 'el-1',
                'component' => 'Sw:Content:Text',
                'properties' => ['text' => [Defaults::LANGUAGE_SYSTEM => 'Some text']],
            ]],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => Uuid::fromStringToHex('preview-product'),
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsString($body['url'] ?? null);
        static::assertStringContainsString('/content-system/preview/', $body['url']);
    }

    #[TestDox('previewUrl rejects a draft carrying an unregistered style option with 400')]
    public function testPreviewUrlReturns400ForUnknownStyleOption(): void
    {
        $registered = static::getContainer()->get(ContentSystemElementTypeRegistry::class)->all();
        $component = array_key_first($registered);
        static::assertIsString($component);

        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [[
                'id' => 'el-1',
                'component' => $component,
                'properties' => [],
                'style' => ['definitely-not-a-style-option' => ['xs' => 'x']],
            ]],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('CONTENT_SYSTEM__ELEMENT_TYPES_INVALID', (string) $response->getContent());
        static::assertStringContainsString('definitely-not-a-style-option', (string) $response->getContent());
    }

    /**
     * The refusal runs ahead of the build gate, so the envelope below is deliberately one the builder would
     * itself reject: a 400 naming the parameter rather than the component is what shows the order.
     */
    #[TestDox('previewUrl rejects a query field selection with 400 field_selection_not_supported')]
    public function testPreviewUrlReturns400ForFieldSelection(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL . '?includes[content_page][]=id', [
            'layout' => [['id' => 'el-1', 'component' => 'Sw:Test:PreviewProbe']],
            'entityType' => 'product',
            'rootAssociations' => [],
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertSame(
            [ContentSystemException::FIELD_SELECTION_NOT_SUPPORTED],
            array_column($body['errors'], 'code'),
        );
        static::assertStringContainsString('includes', (string) $response->getContent());
        static::assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    #[TestDox('previewUrl rejects an unknown entity type with 400')]
    public function testPreviewUrlReturns400ForUnknownEntityType(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [['id' => 'el-1', 'component' => 'Sw:Test:PreviewProbe']],
            'entityType' => 'not_a_real_entity_type',
            'rootAssociations' => [],
            'entityId' => 'some-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('CONTENT_SYSTEM__UNKNOWN_ENTITY_TYPE', (string) $response->getContent());
    }

    #[TestDox('previewUrl rejects a payload without root associations with 400 and mints no token')]
    public function testPreviewUrlReturns400WithoutRootAssociations(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [],
            'entityType' => 'product',
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    #[DataProvider('malformedRootAssociationsProvider')]
    #[TestDox('previewUrl rejects a payload whose root associations are $_dataName with 400 and mints no token')]
    public function testPreviewUrlReturns400ForMalformedRootAssociations(mixed $rootAssociations): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [],
            'rootAssociations' => $rootAssociations,
            'entityType' => 'product',
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedRootAssociationsProvider(): iterable
    {
        yield 'a string instead of a list' => ['manufacturer.media'];
        yield 'a map instead of a list' => [['first' => 'manufacturer.media']];
        yield 'a list holding a non-string entry' => [[42]];
        yield 'a list holding a path with an empty segment' => [['manufacturer..media']];
    }

    /**
     * Only the shape of the list is judged; a well-formed path that names no association of the product is
     * carried, not refused.
     */
    #[TestDox('previewUrl mints a token for root associations holding a path that does not resolve')]
    public function testPreviewUrlMintsATokenForAnUnresolvableRootAssociation(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::PREVIEW_URL_URL, [
            'layout' => [],
            'rootAssociations' => ['manufacturer.media', 'noSuchAssociation'],
            'entityType' => 'product',
            'entityId' => 'some-product-id',
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
        ]);

        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsString($body['url'] ?? null);
    }
}
