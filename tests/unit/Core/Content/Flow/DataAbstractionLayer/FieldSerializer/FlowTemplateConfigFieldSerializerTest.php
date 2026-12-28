<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Flow\DataAbstractionLayer\FieldSerializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Aggregate\FlowTemplate\FlowTemplateDefinition;
use Shopware\Core\Content\Flow\DataAbstractionLayer\Field\FlowTemplateConfigField;
use Shopware\Core\Content\Flow\DataAbstractionLayer\FieldSerializer\FlowTemplateConfigFieldSerializer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(FlowTemplateConfigFieldSerializer::class)]
class FlowTemplateConfigFieldSerializerTest extends TestCase
{
    private FlowTemplateConfigFieldSerializer $serializer;

    protected function setUp(): void
    {
        parent::setUp();

        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $definitionRegistry = static::createStub(DefinitionInstanceRegistry::class);

        $this->serializer = new FlowTemplateConfigFieldSerializer($validator, $definitionRegistry);
    }

    public function testSerializeWithInvalidConfigArray(): void
    {
        WriteViolations::assertRejectedAt(['/someId/eventName' => Type::INVALID_TYPE_ERROR], fn (): ?string => $this->encode([
            'eventName' => 111,
            'description' => 'description test',
            'sequences' => [],
        ]));
    }

    public function testSerializeWithValidConfigArray(): void
    {
        $config = $this->encode([
            'eventName' => 'test',
            'description' => 'description test',
            'sequences' => [
                [
                    'id' => '1111',
                    'actionName' => 'action.name',
                ],
            ],
        ]);

        if ($config === null) {
            return;
        }

        $data = json_decode($config, true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('sequences', $data);
        static::assertCount(1, $data['sequences']);

        static::assertArrayHasKey('parentId', $data['sequences'][0]);
        static::assertArrayHasKey('ruleId', $data['sequences'][0]);
        static::assertArrayHasKey('position', $data['sequences'][0]);
        static::assertArrayHasKey('displayGroup', $data['sequences'][0]);
        static::assertArrayHasKey('trueCase', $data['sequences'][0]);

        static::assertSame(1, $data['sequences'][0]['position']);
        static::assertSame(1, $data['sequences'][0]['displayGroup']);
        static::assertSame(0, $data['sequences'][0]['trueCase']);
    }

    public function testFieldArgumentNotInstanceOfFlowTemplateConfigField(): void
    {
        static::expectException(DataAbstractionLayerException::class);

        $this->encode([
            'eventName' => 111,
            'description' => 'description test',
            'sequences' => [],
        ], new DateField('config', 'config'));
    }

    public function testDataValueIsNotArray(): void
    {
        $config = $this->encode();
        static::assertNull($config);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encode(?array $data = null, ?Field $field = null): ?string
    {
        $field ??= new FlowTemplateConfigField('config', 'config');
        $existence = new EntityExistence('config', ['someId' => true], true, false, false, []);
        $keyPair = new KeyValuePair('someId', $data, false);
        $bag = new WriteParameterBag(
            static::createStub(FlowTemplateDefinition::class),
            WriteContext::createFromContext(Context::createDefaultContext()),
            '',
            new WriteCommandQueue()
        );

        $data = iterator_to_array($this->serializer->encode($field, $existence, $keyPair, $bag));

        return $data['config'] ?? null;
    }
}
