<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Util;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 *
 * @phpstan-import-type SetsArray from HtmlSanitizer
 */
#[Package('framework')]
class HtmlSanitizerDefinitionCacheTest extends TestCase
{
    private Filesystem $filesystem;

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->cacheDir = Path::join(sys_get_temp_dir(), uniqid('html-sanitizer-', true));
        $this->filesystem->mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->cacheDir);
    }

    public function testWritesTheHtmlDefinitionOfAFieldToTheCache(): void
    {
        $sets = ['description' => ['tags' => ['p', 'b']]];
        $fieldSets = ['product.description' => ['sets' => ['description']]];

        $this->createSanitizer($sets, $fieldSets)->sanitize('<p>Lorem <b>ipsum</b></p>', [], false, 'product.description');

        static::assertCount(
            1,
            $this->findCachedHtmlDefinitions(),
            'The HTML definition of the field is serialized, so the next request reads it instead of building it again',
        );
    }

    public function testKeepsHtml5ElementsWhenTheDefinitionComesFromTheCache(): void
    {
        $sets = ['html5' => ['tags' => ['section', 'mark']]];
        $fieldSets = ['product.description' => ['sets' => ['html5']]];
        $html = '<section><mark>Lorem</mark></section>';

        $this->createSanitizer($sets, $fieldSets)->sanitize($html, [], false, 'product.description');

        static::assertSame(
            $html,
            $this->createSanitizer($sets, $fieldSets)->sanitize($html, [], false, 'product.description'),
            'The cached definition contains the HTML5 elements added to the raw definition',
        );
    }

    public function testFieldsThatDifferOnlyInCustomAttributesDoNotShareACachedDefinition(): void
    {
        $sets = [
            'with_custom_attribute' => [
                'tags' => ['a'],
                'attributes' => ['href', 'data-url'],
                'custom_attributes' => [['tags' => ['a'], 'attributes' => ['data-url']]],
            ],
            'without_custom_attribute' => [
                'tags' => ['a'],
                'attributes' => ['href', 'data-url'],
            ],
        ];
        $fieldSets = [
            'snippet.value' => ['sets' => ['with_custom_attribute']],
            'product.description' => ['sets' => ['without_custom_attribute']],
        ];
        $html = '<a href="/privacy" data-url="/widgets/privacy">Privacy</a>';

        static::assertSame($html, $this->createSanitizer($sets, $fieldSets)->sanitize($html, [], false, 'snippet.value'));

        static::assertSame(
            '<a href="/privacy">Privacy</a>',
            $this->createSanitizer($sets, $fieldSets)->sanitize($html, [], false, 'product.description'),
            'The custom attribute of the other field is part of its own cached definition only',
        );
    }

    /**
     * @param SetsArray $sets
     * @param array<string, array{sets?: list<string>|null}> $fieldSets
     */
    private function createSanitizer(array $sets, array $fieldSets): HtmlSanitizer
    {
        return new HtmlSanitizer(cacheDir: $this->cacheDir, sets: $sets, fieldSets: $fieldSets);
    }

    /**
     * @return list<string>
     */
    private function findCachedHtmlDefinitions(): array
    {
        return glob(Path::join($this->cacheDir, 'HTML', '*.ser')) ?: [];
    }
}
