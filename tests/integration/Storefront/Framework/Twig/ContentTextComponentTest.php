<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Twig\Environment;

/**
 * @internal
 */
#[Package('discovery')]
class ContentTextComponentTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * Inline mapping inserts a value such as `<p>Alpha & <strong>mapped</strong></p>` as sanitized HTML.
     */
    public function testRendersTheFormattingOfAMappedValue(): void
    {
        $html = $this->renderText('<h2>Details</h2><p>Alpha &amp; <strong>mapped</strong></p><script>alert(1)</script>');

        static::assertStringContainsString('<h2>Details</h2><p>Alpha &amp; <strong>mapped</strong></p>', $html);
        static::assertStringNotContainsString('<script', $html);
        static::assertStringNotContainsString('&amp;amp;', $html);
    }

    /**
     * Escaped markup, authored or mapped, renders as text and is not decoded into tags.
     */
    public function testKeepsEscapedMarkupAsText(): void
    {
        $html = $this->renderText('<p>Price &lt;abc def &lt;b&gt;bold&lt;/b&gt;</p>');

        static::assertStringContainsString('<p>Price &lt;abc def &lt;b&gt;bold&lt;/b&gt;</p>', $html);
    }

    private function renderText(string $text): string
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        return $twig
            ->createTemplate('{{ component(\'Sw:Content:Text\', { text: text }) }}')
            ->render(['text' => $text]);
    }
}
