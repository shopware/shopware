<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\AiOrigin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\AiOrigin\ByteReader;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ByteReader::class)]
class ByteReaderTest extends TestCase
{
    public function testReadsBigEndianValuesOneAfterAnother(): void
    {
        $reader = ByteReader::fromString("\x01\x02\x03\x00\x00\x00\x04\x00\x00\x00\x00\x00\x00\x00\x05ABCD");

        static::assertSame(1, $reader->readByte());
        static::assertSame(0x0203, $reader->readUint16());
        static::assertSame(4, $reader->readUint32());
        static::assertSame(5, $reader->readUint64());
        static::assertSame('AB', $reader->readString(2));
        static::assertSame(2, $reader->remaining());
        static::assertSame('CD', $reader->readRest());
        static::assertSame(0, $reader->remaining());
    }

    public function testReadsLittleEndianValues(): void
    {
        $reader = ByteReader::fromString("\x03\x02\x04\x00\x00\x00\x05\x00\x00\x00\x00\x00\x00\x00", littleEndian: true);

        static::assertSame(0x0203, $reader->readUint16());
        static::assertSame(4, $reader->readUint32());
        static::assertSame(5, $reader->readUint64());
    }

    public function testStartsAtTheGivenPositionAndSkips(): void
    {
        $reader = ByteReader::fromString('headerABCDEF', position: 6);
        $reader->skip(2);

        static::assertSame('CD', $reader->readString(2));
    }

    public function testSkipsExpectedDataAndStaysOnAMismatch(): void
    {
        $reader = ByteReader::fromString('JPEG');

        static::assertFalse($reader->skipIfNext('PNG'));
        static::assertFalse($reader->skipIfNext('JPEG and more'));
        static::assertTrue($reader->skipIfNext('JP'));
        static::assertSame('EG', $reader->readRest());
    }

    public function testReadingPastTheEndCutsStringsShortAndYieldsZero(): void
    {
        $reader = ByteReader::fromString("\x01\x02\x03");

        static::assertSame(0, $reader->readUint32());
        static::assertSame(0, $reader->remaining());
        static::assertSame('', $reader->readString(4));
        static::assertSame(0, $reader->readByte());
    }
}
