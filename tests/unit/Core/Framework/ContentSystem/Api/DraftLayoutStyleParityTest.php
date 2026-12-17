<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\AttributionReconciler;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\BoxSpacingNormalizer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Breakpoint;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\ElementStyleNormalizer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Registry\AbstractContentSystemStyleOptionRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Specification\StyleOptionSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Specification\StyleOptionValueType;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutDefaultSeeder;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutWriteBoundary;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTreeStyleNormalizer;
use Shopware\Core\Framework\ContentSystem\Validation\ViolationConstraintMapper;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The style parity invariant, in three parts. The definition pin loads `content-system.php` and asserts
 * `DraftLayoutDecoder` and `LayoutWriteBoundary` reference one `StoredTreeStyleNormalizer` service id (their
 * two `service()` references sit far apart in that file), which covers every style option without sampling.
 * The normalizer-behavior half — one hand-built instance feeding both paths — is the first behavioral test
 * below. The container-wired behavioral half, which resolves both services from DI and compares their
 * normalized output, lives in the integration test of the same name.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(DraftLayoutDecoder::class)]
class DraftLayoutStyleParityTest extends TestCase
{
    private const ELEMENT_ID = 'parity-element';

    #[TestDox('wires DraftLayoutDecoder and LayoutWriteBoundary to one StoredTreeStyleNormalizer service id')]
    public function testBothServicesReferenceOneNormalizerServiceId(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator()))
            ->load(\dirname(__DIR__, 6) . '/src/Core/Framework/DependencyInjection/content-system.php');

        static::assertSame([StoredTreeStyleNormalizer::class], $this->normalizerReferences($container, LayoutWriteBoundary::class));
        static::assertSame([StoredTreeStyleNormalizer::class], $this->normalizerReferences($container, DraftLayoutDecoder::class));
    }

    #[TestDox('yields the same style shape from the draft decode path as the write boundary produces for the same raw element')]
    public function testDraftDecodeMatchesWriteBoundaryStyle(): void
    {
        // A scalar exercises the normalizer that wraps it in a breakpoint map.
        $raw = [[
            'id' => self::ELEMENT_ID,
            'component' => 'Sw:Content:Text',
            'properties' => ['text' => [Defaults::LANGUAGE_SYSTEM => '<p>Parity</p>']],
            'style' => ['align-self' => 'center'],
        ]];

        // One normalizer instance feeds both paths, so a path that stops calling it is what the comparison
        // catches. Which instance the container hands each service is a wiring question this test does not
        // make; the integration test of the same name pins that the container-wired paths normalize
        // identically (observable behavior, not instance identity).
        $normalizer = new StoredTreeStyleNormalizer($this->styleNormalizer());
        $elementCodec = new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class));

        $draftStyle = (new DraftLayoutDecoder($elementCodec, $normalizer, new ViolationConstraintMapper()))
            ->decode($raw)[0]->style->toArray();

        $written = $this->boundary($normalizer)->apply(new StoredTree((new StoredTreeCodec($elementCodec, new RootAssociationPathRule()))->decode($raw), null, []));
        $writtenStyle = $written->roots[0]->style->toArray();

        static::assertSame($writtenStyle, $draftStyle);

        // Guards the equivalence against being vacuously true on an untouched map.
        static::assertIsArray($draftStyle['align-self']);
        static::assertSame(Breakpoint::values(), array_keys($draftStyle['align-self']));
    }

    /**
     * Seeding and attribution reconciliation pass through: both act on properties and wiring, so neither
     * reaches the style map this test compares.
     */
    private function boundary(StoredTreeStyleNormalizer $normalizer): LayoutWriteBoundary
    {
        $seeder = static::createStub(LayoutDefaultSeeder::class);
        $seeder->method('seed')->willReturnArgument(0);

        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willReturnArgument(0);

        return new LayoutWriteBoundary($seeder, $normalizer, $reconciler, new ViolationConstraintMapper());
    }

    /**
     * A registry holding the breakpoint-aware option used by the fixture.
     */
    private function styleNormalizer(): ElementStyleNormalizer
    {
        $registry = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $registry->method('all')->willReturn([
            'align-self' => new StyleOptionSpecification(
                'align-self',
                new StyleOptionValueType(StyleOptionValueType::TYPE_STRING, ['auto', 'start', 'center', 'end'], null, null, 'auto'),
                true,
                null,
                'core',
            ),
        ]);

        return new ElementStyleNormalizer($registry, new BoxSpacingNormalizer());
    }

    /**
     * Every constructor argument of the service that references the normalizer, by id. Matching by id
     * rather than by argument index keeps the pin alive across a constructor reorder; a service handed a
     * second normalizer under a NEW id answers `[]` here and fails the comparison.
     *
     * @param class-string $serviceId
     *
     * @return list<string>
     */
    private function normalizerReferences(ContainerBuilder $container, string $serviceId): array
    {
        $references = [];

        foreach ($container->getDefinition($serviceId)->getArguments() as $argument) {
            if ($argument instanceof Reference && (string) $argument === StoredTreeStyleNormalizer::class) {
                $references[] = (string) $argument;
            }
        }

        return $references;
    }
}
