<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Binding;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Binding\DefaultBindingSpecificationSynthesizer;
use Shopware\Core\Framework\ContentSystem\Binding\Loader\ResolvedBindingSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Binding\Loader\YamlBindingSpecificationLoader;
use Shopware\Core\Framework\ContentSystem\Binding\Serialization\BindingSpecificationCanonicalizer;
use Shopware\Core\Framework\ContentSystem\Binding\Serialization\BindingSpecificationSerializer;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\ElementTypeNameResolver;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * The `associations` config of a `resolvedBy` value in a type file and of an authored binding is checked for
 * its shape at load and never resolved: a malformed value fails the load, and a well-formed path that names no
 * association loads. The files sit in a temporary directory under the prefix `Sw`, so `product/manufacturer.yaml`
 * names the registered `Sw:Product:Manufacturer` type and is validated against it.
 *
 * @internal
 */
#[Package('framework')]
class ResolvedByAssociationsLoadTest extends TestCase
{
    use IntegrationTestBehaviour;

    private Filesystem $filesystem;

    private string $directory;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . '/' . uniqid('content-system-resolved-by-associations-', true);
        $this->filesystem->mkdir($this->directory . '/product');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
    }

    #[TestDox('carries the associations of a single-key resolvedBy value into the synthesized default specification')]
    public function testSingleKeyResolvedByAssociationsReachTheSynthesizedDefault(): void
    {
        $this->writeTypeFile(['entity' => ['property' => 'productId', 'associations' => ['manufacturer.media']]]);

        $config = $this->onlyProductConfig($this->load());

        static::assertSame('product', $config['entity'] ?? null);
        static::assertSame(['manufacturer.media'], $config['associations'] ?? null);
    }

    #[TestDox('carries the associations of a canonical resolvedBy value into the synthesized default specification')]
    public function testCanonicalResolvedByAssociationsReachTheSynthesizedDefault(): void
    {
        $this->writeTypeFile(['loader' => 'entity', 'config' => ['entity' => 'product', 'property' => 'productId', 'associations' => ['manufacturer.media']]]);

        $config = $this->onlyProductConfig($this->load());

        static::assertSame(['manufacturer.media'], $config['associations'] ?? null);
    }

    #[TestDox('loads a well-formed associations path in a type file that names no association')]
    public function testTypeFileWithAnUnresolvableAssociationPathLoads(): void
    {
        $this->writeTypeFile(['entity' => ['property' => 'productId', 'associations' => ['definitelyNotAnAssociation.either']]]);

        $config = $this->onlyProductConfig($this->load());

        static::assertSame(['definitelyNotAnAssociation.either'], $config['associations'] ?? null);
    }

    #[DataProvider('malformedAssociationsProvider')]
    #[TestDox('fails the load of a type file whose resolvedBy associations are malformed: $_dataName')]
    public function testTypeFileWithMalformedAssociationsFailsTheLoad(mixed $associations): void
    {
        $this->writeTypeFile(['entity' => ['property' => 'productId', 'associations' => $associations]]);

        $this->expectLoadFailure();
    }

    #[TestDox('loads a well-formed associations path in an authored binding that names no association')]
    public function testBindingWithAnUnresolvableAssociationPathLoads(): void
    {
        $this->writeBindingFile(['definitelyNotAnAssociation']);

        $config = $this->onlyProductConfig($this->load());

        static::assertSame(['definitelyNotAnAssociation'], $config['associations'] ?? null);
    }

    #[DataProvider('malformedAssociationsProvider')]
    #[TestDox('fails the load of an authored binding whose associations are malformed: $_dataName')]
    public function testBindingWithMalformedAssociationsFailsTheLoad(mixed $associations): void
    {
        $this->writeBindingFile($associations);

        $this->expectLoadFailure();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedAssociationsProvider(): iterable
    {
        yield 'a string instead of a list' => ['manufacturer'];
        yield 'a non-string entry' => [[3]];
        yield 'an empty segment' => [['manufacturer..media']];
        yield 'an empty path' => [['']];
    }

    /**
     * @param array<string, mixed> $resolvedBy
     */
    private function writeTypeFile(array $resolvedBy): void
    {
        $this->filesystem->dumpFile($this->directory . '/product/manufacturer.yaml', Yaml::dump([
            'properties' => [
                'product' => [
                    'type' => 'Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity',
                    'resolvedBy' => $resolvedBy,
                ],
            ],
        ], 8));
    }

    private function writeBindingFile(mixed $associations): void
    {
        $this->filesystem->dumpFile($this->directory . '/product/manufacturer.yaml', Yaml::dump([
            'bindings' => [
                'manufacturer-binding' => [
                    'label' => 'Manufacturer binding',
                    'resolves' => [
                        'product' => ['loader' => 'entity', 'config' => ['entity' => 'product', 'property' => 'productId', 'associations' => $associations]],
                    ],
                ],
            ],
        ], 8));
    }

    /**
     * @return list<ResolvedBindingSpecificationDto>
     */
    private function load(): array
    {
        return $this->loader()->loadDtosFromTypeDirectory($this->directory, 'test', 'Sw');
    }

    private function expectLoadFailure(): void
    {
        try {
            $this->load();
            static::fail('A malformed associations value must fail the load.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::BINDING_SPECIFICATION_LOAD_FAILED, $exception->getErrorCode());
            static::assertStringContainsString('associations', $exception->getMessage());
        }
    }

    /**
     * @param list<ResolvedBindingSpecificationDto> $loaded
     *
     * @return array<string, mixed>
     */
    private function onlyProductConfig(array $loaded): array
    {
        static::assertCount(1, $loaded);
        $binding = $loaded[0]->toSpecification()->resolves()['product'] ?? null;
        static::assertNotNull($binding);
        static::assertSame('entity', $binding->loader);

        return $binding->config;
    }

    private function loader(): YamlBindingSpecificationLoader
    {
        $validator = $this->getContainer()->get('validator');
        static::assertInstanceOf(ValidatorInterface::class, $validator);
        $canonicalizer = $this->getContainer()->get(BindingSpecificationCanonicalizer::class);
        static::assertInstanceOf(BindingSpecificationCanonicalizer::class, $canonicalizer);

        return new YamlBindingSpecificationLoader(
            [],
            new ElementTypeNameResolver(),
            new DefaultBindingSpecificationSynthesizer(),
            new BindingSpecificationSerializer(),
            $canonicalizer,
            $validator,
        );
    }
}
