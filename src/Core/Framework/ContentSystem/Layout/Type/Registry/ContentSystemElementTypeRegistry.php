<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Registry;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\AbstractContentSystemElementTypeLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContentReferenceValidator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;

/**
 * @internal
 */
#[Package('framework')]
class ContentSystemElementTypeRegistry extends AbstractContentSystemElementTypeRegistry
{
    /**
     * @internal
     *
     * @param iterable<AbstractContentSystemElementTypeLoader> $loaders
     */
    public function __construct(
        private readonly iterable $loaders,
        private readonly SlotDefaultContentReferenceValidator $defaultContentValidator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getDecorated(): AbstractContentSystemElementTypeRegistry
    {
        throw new DecorationPatternException(self::class);
    }

    /**
     * @return array<string, ContentSystemElementTypeSpecification>
     */
    public function all(): array
    {
        $types = [];

        // Cross-loader dedup: individual loaders guarantee internal uniqueness, this catches collisions across loaders
        foreach ($this->loaders as $loader) {
            foreach ($loader->load() as $specification) {
                $name = $specification->name();

                if (\array_key_exists($name, $types)) {
                    throw ContentSystemException::elementTypeDuplicate(
                        $name,
                        $types[$name]->source(),
                        $specification->source(),
                    );
                }

                $types[$name] = $specification;
            }
        }

        return $this->withResolvableDefaultContent($types);
    }

    public function has(string $name): bool
    {
        return \array_key_exists($name, $this->all());
    }

    public function get(string $name): ContentSystemElementTypeSpecification
    {
        return $this->all()[$name] ?? throw ContentSystemException::elementTypeNotFound($name);
    }

    /**
     * The default content of an app or plugin type may name a type of another app or plugin, whose lifecycle can
     * remove or change that type later, so the registry drops the default content of such a slot and logs it instead
     * of failing every load, which would also block every app install. App install and update already reject the
     * app's own unresolvable default content. Core and bundle types fail the load, because no extension lifecycle
     * removes what they name; a cycle fails it only when no app or plugin type on it gives up its default content.
     *
     * @param array<string, ContentSystemElementTypeSpecification> $types
     *
     * @return array<string, ContentSystemElementTypeSpecification>
     */
    private function withResolvableDefaultContent(array $types): array
    {
        while (($violations = $this->defaultContentValidator->validate($types)) !== []) {
            $dropped = false;

            foreach ($violations as $violation) {
                if (!str_starts_with($violation->typeSource, 'app:') && !str_starts_with($violation->typeSource, 'plugin:')) {
                    continue;
                }

                $types[$violation->typeName] = $types[$violation->typeName]->withoutSlotDefaultContent($violation->slotName);
                $dropped = true;
                $this->logger->warning('Content system: dropped the default content of slot "{slot}" of "{type}" from {source}. {reason}', [
                    'slot' => $violation->slotName,
                    'type' => $violation->typeName,
                    'source' => $violation->typeSource,
                    'reason' => $violation->message,
                ]);
            }

            if (!$dropped) {
                throw ContentSystemException::elementTypeLoadFailed($violations[0]->typeSource, $violations[0]->message);
            }
        }

        return $types;
    }
}
