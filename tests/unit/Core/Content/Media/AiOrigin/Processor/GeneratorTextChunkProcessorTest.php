<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\AiOrigin\Processor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOrigin;
use Shopware\Core\Content\Media\AiOrigin\Processor\GeneratorTextChunkProcessor;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(GeneratorTextChunkProcessor::class)]
class GeneratorTextChunkProcessorTest extends TestCase
{
    /**
     * @param array<string, string> $textChunks
     */
    #[DataProvider('textChunks')]
    public function testProcess(array $textChunks, ?MediaAiOrigin $expected): void
    {
        static::assertSame($expected, (new GeneratorTextChunkProcessor())->process(new ImageProvenance(textChunks: $textChunks)));
    }

    public static function textChunks(): \Generator
    {
        yield 'Fooocus scheme is generated' => [['parameters' => '{"base_model": "juggernautXL"}', 'fooocus_scheme' => 'fooocus'], MediaAiOrigin::Generated];
        yield 'metadata of InvokeAI 3 and later is generated' => [['invokeai_metadata' => '{"generation_mode": "sdxl_txt2img"}'], MediaAiOrigin::Generated];
        yield 'graph of InvokeAI 3 and later is generated' => [['invokeai_graph' => '{"nodes": {}}'], MediaAiOrigin::Generated];
        yield 'parameters without a tool keyword are no signal' => [['parameters' => '{"base_model": "juggernautXL"}'], null];
        yield 'no text is no signal' => [[], null];
    }
}
