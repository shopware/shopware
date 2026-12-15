<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\ElementTypeTwigExtension;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElementTypeTwigExtension::class)]
class ElementTypeTwigExtensionTest extends TestCase
{
    public function testTellsWhetherAComponentNamesARegisteredElementType(): void
    {
        $types = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $types->method('has')->willReturnCallback(static fn (string $component): bool => $component === 'Sw:Content:Text');

        $twig = new Environment(new ArrayLoader([
            'test' => '{{ "Sw:Content:Text" is content_element_type ? "registered" : "unknown" }} {{ "acme-teaser" is content_element_type ? "registered" : "unknown" }}',
        ]));
        $twig->addExtension(new ElementTypeTwigExtension($types));

        static::assertSame('registered unknown', $twig->render('test'));
    }
}
