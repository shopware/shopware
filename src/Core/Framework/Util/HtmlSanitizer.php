<?php

declare(strict_types=1);

namespace Shopware\Core\Framework\Util;

use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @phpstan-type SetsArray array<string, array{
 *     name?: string,
 *     tags?: list<string>,
 *     attributes?: list<string>,
 *     options?: array<string, bool|array{values: list<string>}>,
 *     custom_attributes?: list<array{tags: list<string>, attributes: list<string>}>,
 *     custom_tags?: list<array{tag: string, type: string, contents: string, attr_collections: list<string>, attributes: list<string>}>
 * }>
 */
#[Package('framework')]
class HtmlSanitizer implements ResetInterface
{
    private const LINK_TARGET_REL_OPTIONS = [
        'HTML.TargetNoreferrer' => 'noreferrer',
        'HTML.TargetNoopener' => 'noopener',
    ];

    /**
     * @deprecated tag:v6.8.0 - Will be removed together with the repair of double-encoded entities
     *
     * One or more `&amp;` directly followed by a named, decimal or hexadecimal entity, e.g. `&amp;ouml;` or `&amp;amp;#246;`
     */
    private const DOUBLE_ENCODED_ENTITY_PATTERN = '/&amp;(?:amp;)*(#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i';

    /**
     * Exact HTMLPurifier_Encoder::cleanUTF8() character set minus `<`, `>`, `&`, and `\r`.
     * Strings matching this pattern contain no markup, entities, line-ending normalization targets,
     * control characters, or invalid UTF-8 and are returned verbatim by HTMLPurifier under default options.
     */
    private const SAFE_PLAIN_TEXT_PATTERN = '/^[\x{9}\x{A}\x{20}-\x{25}\x{27}-\x{3B}\x{3D}\x{3F}-\x{7E}\x{A0}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*$/Du';

    private const PLAIN_TEXT_SAFE_OPTION_PREFIXES = [
        'Attr.',
        'Cache.',
        'CSS.',
        'URI.',
    ];

    private const PLAIN_TEXT_SAFE_OPTIONS = [
        'HTML.Forms' => true,
        'HTML.Trusted' => true,
    ];

    /**
     * @var \HTMLPurifier[]
     */
    private array $purifiers = [];

    private ?\HTMLPurifier $plainTextPurifier = null;

    private readonly string $cacheDir;

    private readonly HtmlPurifierConfigProvider $configProvider;

    private readonly bool $providerAllowsPlainTextBypass;

    /**
     * @var array<string, bool>
     */
    private array $plainTextBypassAllowed = [];

    /**
     * @deprecated tag:v6.8.0 - Will be removed, double-encoded input is no longer repaired
     */
    private readonly bool $repairDoubleEncodedEntities;

    /**
     * @internal
     *
     * @param SetsArray $sets
     * @param array<string, array{sets?: list<string>|null}> $fieldSets
     */
    public function __construct(
        ?string $cacheDir = null,
        private readonly bool $cacheEnabled = true,
        private readonly array $sets = [],
        private readonly array $fieldSets = [],
        private readonly bool $enabled = true,
        ?HtmlPurifierConfigProvider $configProvider = null,
    ) {
        $this->cacheDir = (string) $cacheDir;
        $this->configProvider = $configProvider ?? new HtmlPurifierConfigProvider();
        $this->providerAllowsPlainTextBypass = $this->configProvider->allowsPlainTextBypass();
        $this->repairDoubleEncodedEntities = !Feature::isActive('v6.8.0.0');
    }

    /**
     * @param array<string, array<string>>|null $options
     */
    public function sanitize(string $text, ?array $options = [], bool $override = false, ?string $field = null): string
    {
        if (!$this->enabled) {
            return $text;
        }

        if ($this->canBypassForPlainText($override, $field) && $this->isSafePlainText($text)) {
            return $text;
        }

        /**
         * @deprecated tag:v6.8.0 - Double-encoded entities are no longer repaired, the sender has to send single-encoded HTML
         */
        if ($this->repairDoubleEncodedEntities) {
            $text = $this->collapseDoubleEncodedEntities($text);
        }

        $options ??= [];

        $hash = Hasher::hash([
            $options,
            $field,
        ]);

        if ($override) {
            $hash .= '-override';
        }

        if (!isset($this->purifiers[$hash])) {
            $config = $this->getConfig($options, $override, $field);
            $this->purifiers[$hash] = new \HTMLPurifier($config);
        }

        return $this->purifiers[$hash]->purify($text);
    }

    /**
     * Removes all HTML elements and attributes from the given text while keeping their text content, except for
     * elements like `<script>` or `<style>`, whose content is dropped. A `<` that does not start a tag and any
     * HTML entity are kept verbatim.
     */
    public function stripTags(string $text): string
    {
        if (!str_contains($text, '<')) {
            return $text;
        }

        $this->plainTextPurifier ??= new \HTMLPurifier($this->getPlainTextConfig());

        $purified = $this->plainTextPurifier->purify(str_replace('&', '&amp;', $text));

        return htmlspecialchars_decode($purified, \ENT_NOQUOTES);
    }

    public function reset(): void
    {
        $this->purifiers = [];
    }

    private function canBypassForPlainText(bool $override, ?string $field): bool
    {
        if (!$this->providerAllowsPlainTextBypass) {
            return false;
        }

        if ($override) {
            return true;
        }

        $fieldKey = (string) $field;
        if (isset($this->plainTextBypassAllowed[$fieldKey])) {
            return $this->plainTextBypassAllowed[$fieldKey];
        }

        $sets = $this->fieldSets[$fieldKey]['sets'] ?? ['basic'];

        foreach ($sets as $set) {
            if (!isset($this->sets[$set]['options'])) {
                continue;
            }

            foreach (array_keys($this->sets[$set]['options']) as $optionKey) {
                if (!$this->isPlainTextSafeOption($optionKey)) {
                    return $this->plainTextBypassAllowed[$fieldKey] = false;
                }
            }
        }

        return $this->plainTextBypassAllowed[$fieldKey] = true;
    }

    private function isPlainTextSafeOption(string $optionKey): bool
    {
        if (isset(self::PLAIN_TEXT_SAFE_OPTIONS[$optionKey])) {
            return true;
        }

        foreach (self::PLAIN_TEXT_SAFE_OPTION_PREFIXES as $prefix) {
            if (str_starts_with($optionKey, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isSafePlainText(string $text): bool
    {
        if ($text === '') {
            return true;
        }

        if (\strpbrk($text, "<>&\r") !== false) {
            return false;
        }

        if (\PHP_EOL !== "\n" && str_contains($text, "\n")) {
            return false;
        }

        return preg_match(self::SAFE_PLAIN_TEXT_PATTERN, $text) === 1;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed, double-encoded input is no longer repaired
     *
     * Repairs double-encoded input from a sender, e.g. `&amp;ouml;`, to `&ouml;`.
     * Only the extra `&amp;` layers in front of a known entity are removed, the entity itself is left to HTMLPurifier.
     * The result never contains a decoded `<`, `>` or `"`, so escaped text like `&lt;b&gt;` can't turn into markup.
     */
    private function collapseDoubleEncodedEntities(string $text): string
    {
        if (!str_contains($text, '&amp;')) {
            return $text;
        }

        return preg_replace_callback(
            self::DOUBLE_ENCODED_ENTITY_PATTERN,
            static function (array $match): string {
                $entity = '&' . $match[1] . ';';

                // An unknown name like in `AT&amp;T;` is plain text, not an entity
                if (html_entity_decode($entity, \ENT_QUOTES | \ENT_HTML5, 'UTF-8') === $entity) {
                    return $match[0];
                }

                return $entity;
            },
            $text
        ) ?? $text;
    }

    private function getBaseConfig(): \HTMLPurifier_Config
    {
        $config = $this->configProvider->getConfig();

        if ($this->cacheDir !== '') {
            $config->set('Cache.SerializerPath', $this->cacheDir);
        }

        if (!$this->cacheEnabled) {
            $config->set('Cache.DefinitionImpl', null);
        }

        $config->set('Cache.SerializerPermissions', 0775 & ~umask());

        return $config;
    }

    private function getPlainTextConfig(): \HTMLPurifier_Config
    {
        $config = $this->getBaseConfig();
        $config->set('HTML.AllowedElements', []);
        $config->set('HTML.AllowedAttributes', []);
        $config->set('Core.NormalizeNewlines', false);

        return $config;
    }

    /**
     * @param array<string, array<string>> $options
     */
    private function getConfig(array $options, bool $override, ?string $field): \HTMLPurifier_Config
    {
        $config = $this->getBaseConfig();

        $allowedElements = [];
        $allowedAttributes = [];
        $linkTargetRels = array_fill_keys(self::LINK_TARGET_REL_OPTIONS, true);
        $customAttributes = [];
        $customTags = [];

        foreach ($options as $element => $attributes) {
            if ($element !== '*') {
                $allowedElements[] = $element;
            }

            foreach ($attributes as $attr) {
                $allowedAttributes[] = $element === '*' ? $attr : \sprintf('%s.%s', $element, $attr);
            }
        }

        if (!$override) {
            $sets = $this->fieldSets[(string) $field]['sets'] ?? ['basic'];

            foreach ($sets as $set) {
                if (isset($this->sets[$set]['tags'])) {
                    $allowedElements = array_merge($allowedElements, $this->sets[$set]['tags']);
                }
                if (isset($this->sets[$set]['custom_tags'])) {
                    $allowedTags = array_map(static fn (array $customElement) => $customElement['tag'], $this->sets[$set]['custom_tags']);
                    $allowedElements = array_merge($allowedElements, $allowedTags);
                    foreach ($this->sets[$set]['custom_tags'] as $customTag) {
                        $allowedAttributes = array_merge($allowedAttributes, $customTag['attributes']);

                        $customAttributes[$customTag['tag']] = array_values($customTag['attributes']);
                    }
                    $customTags = array_merge($customTags, $this->sets[$set]['custom_tags']);
                }
                if (isset($this->sets[$set]['attributes'])) {
                    $allowedAttributes = array_merge($allowedAttributes, $this->sets[$set]['attributes']);
                }
                if (isset($this->sets[$set]['custom_attributes'])) {
                    foreach ($this->sets[$set]['custom_attributes'] as $customAttribute) {
                        foreach ($customAttribute['tags'] as $tag) {
                            $customAttributes[$tag] = array_merge($customAttribute['attributes'], $customAttributes[$tag] ?? []);
                        }
                    }
                }
                if (isset($this->sets[$set]['options'])) {
                    foreach ($this->sets[$set]['options'] as $key => $value) {
                        if (\is_array($value) && \array_key_exists('values', $value)) {
                            $value = $value['values'];
                        }

                        if (isset(self::LINK_TARGET_REL_OPTIONS[$key])) {
                            $linkTargetRels[self::LINK_TARGET_REL_OPTIONS[$key]] = (bool) $value;

                            continue;
                        }

                        $config->set($key, $value);
                    }
                }
            }
        }

        $config->set('HTML.AllowedElements', $allowedElements);
        $config->set('HTML.AllowedAttributes', $allowedAttributes);

        $config->set('HTML.TargetNoreferrer', false);
        $config->set('HTML.TargetNoopener', false);

        $definition = $config->getHTMLDefinition(true);

        if (!$definition instanceof \HTMLPurifier_HTMLDefinition) {
            return $config;
        }

        $this->addHTML5Tags($definition);
        $this->addLinkTargetRelTransform($definition, array_keys(array_filter($linkTargetRels)));

        $manager = $definition->manager;
        if (!$manager instanceof \HTMLPurifier_HTMLModuleManager) {
            return $config;
        }

        foreach ($customTags as $customTag) {
            if ($manager->getElement($customTag['tag']) === false) {
                $definition->addElement(
                    $customTag['tag'],
                    $customTag['type'],
                    $customTag['contents'],
                    $customTag['attr_collections'],
                    $customTag['attributes'],
                );
            }
        }

        foreach ($customAttributes as $tag => $attributes) {
            foreach ($attributes as $attribute) {
                $definition->addAttribute($tag, $attribute, 'Text');
            }
        }

        return $config;
    }

    /**
     * @param list<string> $rels
     */
    private function addLinkTargetRelTransform(\HTMLPurifier_HTMLDefinition $definition, array $rels): void
    {
        if ($rels === []) {
            return;
        }

        $module = $definition->getAnonymousModule();
        $link = $module->info['a'] ?? $module->addBlankElement('a');
        \assert($link instanceof \HTMLPurifier_ElementDef);

        $link->attr_transform_post[] = new LinkTargetRelAttrTransform($rels);
    }

    private function addHTML5Tags(\HTMLPurifier_HTMLDefinition $definition): void
    {
        $definition->addElement('section', 'Block', 'Flow', 'Common');
        $definition->addElement('nav', 'Block', 'Flow', 'Common');
        $definition->addElement('article', 'Block', 'Flow', 'Common');
        $definition->addElement('aside', 'Block', 'Flow', 'Common');
        $definition->addElement('header', 'Block', 'Flow', 'Common');
        $definition->addElement('footer', 'Block', 'Flow', 'Common');
        $definition->addElement('canvas', 'Block', 'Flow', 'Common', [
            'width' => 'Length',
            'height' => 'Length',
        ]);
        $definition->addElement('bdi', 'Block', 'Flow', 'Common');
        $definition->addElement('audio', 'Block', 'Flow', 'Common', [
            'src' => 'URI',
            'preload' => 'Enum#auto,metadata,none',
            'autoplay' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            'loop' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            'muted' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            'controls' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
        ]);
        $definition->addElement('datalist', 'Block', 'Flow', 'Common', [
            'id' => 'ID',
        ]);
        $definition->addElement('dialog', 'Block', 'Flow', 'Common', [
            'open' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
        ]);
        $definition->addElement('embed', 'Block', 'Flow', 'Common', [
            'src' => 'URI',
            'type' => 'Text',
            'width' => 'Length',
            'height' => 'Length',
        ]);
        $definition->addElement('main', 'Block', 'Flow', 'Common');
        $definition->addElement('menu', 'Block', 'Flow', 'Common');
        $definition->addElement('meter', 'Block', 'Flow', 'Common', [
            'form' => 'ID',
            'value' => 'Text',
            'min' => 'Length',
            'max' => 'Length',
            'low' => 'Text',
            'high' => 'Text',
            'optimum' => 'Text',
        ]);
        $definition->addElement('progress', 'Block', 'Flow', 'Common', [
            'value' => 'Number',
            'max' => 'Number',
        ]);
        $definition->addElement('rp', 'Block', 'Flow', 'Common');
        $definition->addElement('rt', 'Block', 'Flow', 'Common');
        $definition->addElement('ruby', 'Block', 'Flow', 'Common');
        $definition->addElement('summary', 'Block', 'Flow', 'Common');
        $definition->addElement('time', 'Block', 'Flow', 'Common', [
            'datetime' => 'Text',
        ]);
        $definition->addElement('output', 'Block', 'Flow', 'Common', [
            'for' => 'ID',
            'form' => 'ID',
            'name' => 'CDATA',
        ]);
        $definition->addElement('svg', 'Block', 'Flow', 'Common', [
            'width' => 'Length',
            'height' => 'Length',
        ]);
        $definition->addElement('track', 'Block', 'Flow', 'Common', [
            'default' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            'kind' => 'Enum#subtitles,captions,descriptions,chapters,metadata',
            'label' => 'Text',
            'src' => 'URI',
            'srclang' => 'LanguageCode',
        ]);
        $definition->addElement(
            'details',
            'Block',
            'Flow',
            'Common',
            [
                'open' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            ]
        );

        $definition->addElement('figure', 'Block', 'Optional: (figcaption, Flow) | (Flow, figcaption) | Flow', 'Common');
        $definition->addElement('figcaption', 'Inline', 'Flow', 'Common');
        $definition->addElement('video', 'Block', 'Optional: (source, Flow) | (Flow, source) | Flow', 'Common', [
            'src' => 'URI',
            'width' => 'Length',
            'height' => 'Length',
            'poster' => 'URI',
            'preload' => 'Enum#auto,metadata,none',
            'controls' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            'autoplay' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            'loop' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
            'muted' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
        ]);
        $definition->addElement('source', 'Block', 'Flow', 'Common', [
            'src' => 'URI',
            'type' => 'Text',
            'media' => 'Text',
            'sizes' => 'Text',
            'srcset' => 'Text',
            'crossorigin' => 'Enum#anonymous,use-credentials',
        ]);

        $definition->addElement('mark', 'Inline', 'Inline', 'Common');
        $definition->addElement('wbr', 'Inline', 'Empty', 'Core');

        // Add new HTML5 input types
        $definition->addElement(
            'input',
            'Form',
            'Empty',
            'Common',
            [
                'accept' => 'Text',
                'alt' => 'Text',
                'autocomplete' => 'Enum#on,off',
                'autofocus' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
                'checked' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
                'dirname' => 'Text',
                'disabled' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
                'form' => 'ID',
                'formaction' => 'URI',
                'formenctype' => 'Enum#application/x-www-form-urlencoded,multipart/form-data,text/plain',
                'formmethod' => 'Enum#get,post',
                'formnovalidate' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
                'formtarget' => 'Enum#_blank,_self,_parent,_top',
                'height' => 'Length',
                'list' => 'ID',
                'max' => 'Text',
                'maxlength' => 'Number',
                'min' => 'Text',
                'minlength' => 'Number',
                'multiple' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
                'name' => 'CDATA',
                'pattern' => 'Text',
                'placeholder' => 'Text',
                'readonly' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
                'required' => new \HTMLPurifier_AttrDef_HTML_Bool(true),
                'size' => 'Number',
                'src' => 'URI',
                'step' => 'Text',
                'type' => 'Enum#text,password,checkbox,radio,submit,reset,file,hidden,image,button,date,time,datetime-local,week,month,number,email,url,search,tel,color,range',
                'value' => 'Text',
                'width' => 'Length',
            ]
        );
    }
}
