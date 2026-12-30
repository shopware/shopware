<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\AllowEmptyString;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\AllowHtml;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Flag;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\LongTextFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 *
 * @phpstan-import-type SetsArray from HtmlSanitizer
 */
#[Package('framework')]
#[CoversClass(LongTextFieldSerializer::class)]
class LongTextFieldSerializerTest extends TestCase
{
    private LongTextFieldSerializer $serializer;

    protected function setUp(): void
    {
        $definitionRegistry = static::createStub(DefinitionInstanceRegistry::class);

        $sanitizer = new HtmlSanitizer(null, true, $this->getHtmlSanitizerSets(), $this->getHtmlSanitizerFieldSets());
        $this->serializer = new LongTextFieldSerializer(Validation::createValidator(), $definitionRegistry, $sanitizer);
    }

    public function testEncodeThrowExceptionOnWrongField(): void
    {
        $field = new ManyToOneAssociationField('test', 'test', 'test');
        $existence = new EntityExistence('test', [], true, false, false, []);
        $keyPair = new KeyValuePair('longText', null, false);
        $bag = new WriteParameterBag(
            new ProductDefinition(),
            WriteContext::createFromContext(Context::createDefaultContext()),
            '',
            new WriteCommandQueue()
        );

        $this->expectExceptionObject(DataAbstractionLayerException::invalidSerializerField(LongTextField::class, $field));

        iterator_to_array($this->serializer->encode($field, $existence, $keyPair, $bag));
    }

    #[DataProvider('encodeProvider')]
    public function testEncode(?string $text, ?string $expectedValue): void
    {
        $field = (new LongTextField('long_text', 'longText'))->addFlags(new AllowHtml());
        $existence = new EntityExistence('test', [], false, false, false, []);
        $keyPair = new KeyValuePair('longText', $text, false);
        $bag = new WriteParameterBag(
            new ProductDefinition(),
            WriteContext::createFromContext(Context::createDefaultContext()),
            '',
            new WriteCommandQueue()
        );

        $result = iterator_to_array($this->serializer->encode($field, $existence, $keyPair, $bag));

        static::assertArrayHasKey('long_text', $result);
        static::assertSame($expectedValue, $result['long_text']);
    }

    public static function encodeProvider(): \Generator
    {
        yield 'Long text with null value' => [
            'text' => null,
            'expectedValue' => null,
        ];

        yield 'Long text with only invalid tag' => [
            'text' => '<ul class="list-default-style"></ul>',
            'expectedValue' => null,
        ];

        yield 'Long text with invalid tag' => [
            'text' => 'Some text<ul class="list-default-style"></ul>',
            'expectedValue' => 'Some text',
        ];

        yield 'Long text with valid tag' => [
            'text' => '<ul class="list-default-style"><li></li></ul>',
            'expectedValue' => '<ul class="list-default-style"><li></li></ul>',
        ];
    }

    /**
     * @param list<Flag> $flags
     */
    #[DataProvider('acceptedValueProvider')]
    public function testEncodeAcceptsTheValue(?string $input, ?string $expected, array $flags = []): void
    {
        static::assertSame(['long_text' => $expected], $this->encode($input, $flags));
    }

    /**
     * @return \Generator<string, array{?string, ?string, 2?: list<Flag>}>
     */
    public static function acceptedValueProvider(): \Generator
    {
        yield 'string values are passed through' => ['test12-B', 'test12-B', [new Required()]];
        yield 'null is allowed without required flag' => [null, null];
        yield 'sanitation can be turned off' => ['<test>', '<test>', [new Required(), new AllowHtml(false)]];
        yield 'empty string is treated as null without allow empty flag' => ['', null];
        yield 'empty string is passed through with allow empty flag' => ['', '', [new AllowEmptyString()]];
        yield 'empty string is allowed with required and allow empty flags' => ['', '', [new Required(), new AllowEmptyString()]];
        yield 'HTML content is sanitized' => ['<script></script>test12-B', 'test12-B', [new Required(), new AllowHtml()]];
        yield 'a "<" that does not start a tag survives on a plain text field' => ['I <3 Kisses', 'I <3 Kisses', [new Required()]];
        yield 'a "<" that does not start a tag survives across line breaks' => ["line one\nI <3 line two", "line one\nI <3 line two", [new Required()]];
    }

    /**
     * @param list<Flag> $flags
     */
    #[DataProvider('rejectedValueProvider')]
    public function testEncodeRejectsTheValue(bool|string|null $input, string $expectedCode, array $flags): void
    {
        WriteViolations::assertRejectedAt(['/longText' => $expectedCode], fn (): array => $this->encode($input, $flags));
    }

    /**
     * @return \Generator<string, array{bool|string|null, string, list<Flag>}>
     */
    public static function rejectedValueProvider(): \Generator
    {
        yield 'required HTML-only content after tag stripping' => ['<test>', NotBlank::IS_BLANK_ERROR, [new Required()]];
        yield 'required null content' => [null, NotBlank::IS_BLANK_ERROR, [new Required()]];
        yield 'required empty content' => ['', NotBlank::IS_BLANK_ERROR, [new Required()]];
        yield 'wrong type' => [true, Type::INVALID_TYPE_ERROR, [new Required()]];
        yield 'required and allow empty with null' => [null, NotNull::IS_NULL_ERROR, [new Required(), new AllowEmptyString()]];
    }

    public function testDecodeThrowExceptionOnWrongField(): void
    {
        $field = new LongTextField('test', 'test');

        $this->expectExceptionObject(DataAbstractionLayerException::invalidArraySerialization($field, []));

        $this->serializer->decode($field, []);
    }

    #[DataProvider('decodeProvider')]
    public function testDecode(?string $value, ?string $expectResult): void
    {
        $field = new LongTextField('test', 'test');

        $decoded = $this->serializer->decode($field, $value);

        static::assertSame($expectResult, $decoded);
    }

    public static function decodeProvider(): \Generator
    {
        yield 'Long text with null value' => [
            'value' => null,
            'expectResult' => null,
        ];

        yield 'Long text with empty value' => [
            'value' => '',
            'expectResult' => '',
        ];

        yield 'Long text with string' => [
            'value' => 'Some text',
            'expectResult' => 'Some text',
        ];
    }

    /**
     * @param list<Flag> $flags
     *
     * @return array<string, mixed>
     */
    private function encode(bool|string|null $input, array $flags): array
    {
        $field = new LongTextField('long_text', 'longText');
        $field->addFlags(...$flags);
        $bag = new WriteParameterBag(
            new ProductDefinition(),
            WriteContext::createFromContext(Context::createDefaultContext()),
            '',
            new WriteCommandQueue()
        );

        return iterator_to_array($this->serializer->encode($field, EntityExistence::createEmpty(), new KeyValuePair('longText', $input, false), $bag));
    }

    /**
     * @return array<string, array{sets?: list<string>|null}>
     */
    private function getHtmlSanitizerFieldSets(): array
    {
        return [
            'product_translation.description' => [
                'sets' => ['basic', 'media', 'HTML5'],
            ],
        ];
    }

    /**
     * @return SetsArray
     */
    private function getHtmlSanitizerSets(): array
    {
        return [
            'HTML5' => [
                'tags' => [
                    'article', 'aside', 'audio', 'bdi', 'canvas', 'datalist', 'details', 'dialog', 'embed', 'figcaption', 'figure',
                    'footer', 'header', 'main', 'mark', 'meter', 'nav', 'progress', 'rp', 'rt', 'ruby', 'section', 'summary',
                    'time', 'wbr', 'output', 'canvas', 'svg', 'track', 'video', 'source', 'input',
                ],
                'attributes' => [
                    'controls', 'open', 'min', 'max', 'datetime', 'for', 'type', 'kind', 'srclang', 'label', 'value', 'placeholder',
                    'autoplay', 'loop', 'muted', 'preload', 'low', 'high', 'optimum', 'default', 'poster', 'media', 'maxlength',
                    'minlength', 'pattern', 'required', 'autocomplete', 'autofocus', 'disabled', 'readonly', 'multiple', 'formaction',
                    'formenctype', 'formmethod', 'formnovalidate', 'formtarget', 'list', 'step', 'checked', 'accept',
                ],
                'custom_attributes' => [],
                'options' => [],
            ],
            'basic' => [
                'tags' => [
                    'a', 'abbr', 'acronym', 'address', 'b', 'bdo', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code',
                    'col', 'colgroup', 'dd', 'del', 'dfn', 'dir', 'div', 'dl', 'dt', 'em', 'font', 'h1', 'h2', 'h3', 'h4', 'h5',
                    'h6', 'hr', 'i', 'ins', 'kbd', 'li', 'menu', 'ol', 'p', 'pre', 'q', 's', 'samp', 'small', 'span', 'strike',
                    'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'tt', 'u', 'ul', 'var', 'img',
                ],
                'attributes' => [
                    'align', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'cite', 'class', 'clear', 'color', 'colspan', 'dir',
                    'face', 'frame', 'height', 'href', 'id', 'lang', 'name', 'noshade', 'nowrap', 'rel', 'rev', 'rowspan', 'scope',
                    'size', 'span', 'start', 'style', 'summary', 'title', 'type', 'valign', 'value', 'width', 'target', 'src', 'alt',
                ],
                'options' => [
                    'Attr.AllowedFrameTargets' => [
                        'values' => ['_blank', '_self', '_parent', '_top'],
                    ],
                    'Attr.AllowedRel' => [
                        'values' => ['nofollow', 'print'],
                    ],
                    'Attr.EnableID' => true,
                ],
                'custom_attributes' => [],
            ],
            'media' => [
                'tags' => ['img'],
                'attributes' => ['src', 'alt'],
                'custom_attributes' => [],
                'options' => [],
            ],
        ];
    }
}
