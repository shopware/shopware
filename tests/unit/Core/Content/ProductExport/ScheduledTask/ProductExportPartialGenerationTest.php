<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\ScheduledTask;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGeneration;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportPartialGeneration::class)]
class ProductExportPartialGenerationTest extends TestCase
{
    public function testQueuedMessageKeepsTheRunId(): void
    {
        $serializer = new PhpSerializer();

        $message = $serializer->decode($serializer->encode(new Envelope(new ProductExportPartialGeneration('export', 'channel', 200, 'run'))))->getMessage();

        static::assertInstanceOf(ProductExportPartialGeneration::class, $message);
        static::assertSame('run', $message->getRunId());
    }

    public function testMessageQueuedBeforeRunsHadAnIdIsReadable(): void
    {
        $serializer = new PhpSerializer();
        $body = stripslashes($serializer->encode(new Envelope(new ProductExportPartialGeneration('export', 'channel', 200)))['body']);

        $property = "\0" . ProductExportPartialGeneration::class . "\0runId";
        $body = str_replace(
            [\sprintf('s:%d:"%s";N;', \strlen($property), $property), ProductExportPartialGeneration::class . '":4:'],
            ['', ProductExportPartialGeneration::class . '":3:'],
            $body,
            $replacements
        );
        static::assertSame(2, $replacements);

        $message = $serializer->decode(['body' => addslashes($body)])->getMessage();

        static::assertInstanceOf(ProductExportPartialGeneration::class, $message);
        static::assertSame('export', $message->getProductExportId());
        static::assertSame('channel', $message->getSalesChannelId());
        static::assertSame(200, $message->getOffset());
        static::assertNull($message->getRunId());
    }
}
