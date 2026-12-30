<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cookie\Xml;

use Shopware\Core\Content\Cookie\Service\CookieDefinitionMerger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\XmlReader;

/**
 * Reads the `Resources/config/cookies.xml` of a bundle.
 * A cookie with a `group` attribute is returned as an entry of the matching core group.
 *
 * @internal
 *
 * @phpstan-import-type CookieDefinition from CookieDefinitionMerger
 */
#[Package('discovery')]
class CookieXmlReader extends XmlReader
{
    protected string $xsdFile = __DIR__ . '/../Schema/cookies-1.0.xsd';

    /**
     * @return list<CookieDefinition>
     */
    public function read(string $xmlFile): array
    {
        /** @var list<CookieDefinition> $cookies the structure is guaranteed by the XSD */
        $cookies = parent::read($xmlFile);

        return $cookies;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function parseFile(\DOMDocument $xml): array
    {
        \assert($xml->documentElement instanceof \DOMElement);

        $cookies = [];
        foreach (self::getAllChildren($xml->documentElement) as $element) {
            $cookie = $this->parseElement($element);

            if ($element->hasAttribute('group')) {
                $cookie = [
                    'snippet_name' => CookieDefinitionMerger::CORE_GROUPS[$element->getAttribute('group')],
                    'entries' => [$cookie],
                ];
            }

            $cookies[] = $cookie;
        }

        return $cookies;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseElement(\DOMElement $element): array
    {
        $values = [];

        foreach (self::getAllChildren($element) as $child) {
            $values[str_replace('-', '_', $child->tagName)] = $child->tagName === 'entries'
                ? array_map($this->parseElement(...), self::getAllChildren($child))
                : trim($child->textContent);
        }

        foreach (['when-config', 'when-not-empty'] as $condition) {
            if ($element->hasAttribute($condition)) {
                $values[str_replace('-', '_', $condition)] = $element->getAttribute($condition);
            }
        }

        return $values;
    }
}
