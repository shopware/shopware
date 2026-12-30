<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ImportExport\Processing\Reader;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ImportExport\ImportExportException;
use Shopware\Core\Content\ImportExport\Processing\Reader\CsvReader;
use Shopware\Core\Content\ImportExport\Processing\Writer\CsvFileWriter;
use Shopware\Core\Content\ImportExport\Struct\Config;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(CsvReader::class)]
class CsvReaderTest extends TestCase
{
    private const BOM_UTF8 = "\xEF\xBB\xBF";

    /**
     * @var list<resource>
     */
    private array $openStreams = [];

    protected function tearDown(): void
    {
        foreach ($this->openStreams as $stream) {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->openStreams = [];

        parent::tearDown();
    }

    public function testSimpleCsv(): void
    {
        $content = implode(\PHP_EOL, [
            'foo;bar',
            '1;2',
            '"asdf";"zxcv"',
        ]);

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');
        static::assertIsResource($resource);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertCount(2, $result);
        static::assertSame(['foo' => '1', 'bar' => '2'], $result[0]);
        static::assertSame(['foo' => 'asdf', 'bar' => 'zxcv'], $result[1]);
    }

    public function testIncremental(): void
    {
        $content = 'foo;bar' . \PHP_EOL;
        $content .= '1;2' . \PHP_EOL;
        $content .= '"asdf";"zxcv"' . \PHP_EOL;

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');
        static::assertIsResource($resource);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, 0));
        static::assertSame(['foo' => '1', 'bar' => '2'], $record);

        $offset = $reader->getOffset();

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');
        static::assertIsResource($resource);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, $offset));
        static::assertSame(['foo' => 'asdf', 'bar' => 'zxcv'], $record);

        $offset = $reader->getOffset();
        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');
        static::assertIsResource($resource);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, $offset));
        static::assertNull($record);
    }

    public function testHeaderOnlyFileAdvancesOffsetToEof(): void
    {
        $content = 'url http://127.0.0.1:8000/media/%C3%9Fhopware-log%C3%B6.png';

        $reader = new CsvReader();
        $resource = fopen('php://temp', 'r+');
        static::assertIsResource($resource);
        fwrite($resource, $content);
        rewind($resource);

        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertSame([], $result);
        static::assertSame(\strlen($content), $reader->getOffset());
    }

    public function testHeader(): void
    {
        $content = implode(\PHP_EOL, [
            'foo;bar',
            '1;2',
            '"asdf";"zxcv"',
            '"asdf";"zxcv";should not be included',
            '"remaining should be empty"',
            '"asdf";',
            ';zxcv',
            ';',
            '',
            ';;should be skipped',
        ]);

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');

        static::assertIsResource($resource);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertCount(6, $result);

        $i = 0;
        static::assertSame(['foo' => '1', 'bar' => '2'], $result[$i++]);
        static::assertSame(['foo' => 'asdf', 'bar' => 'zxcv'], $result[$i++]);
        static::assertSame(['foo' => 'asdf', 'bar' => 'zxcv'], $result[$i++]);
        static::assertSame(['foo' => 'remaining should be empty', 'bar' => ''], $result[$i++]);
        static::assertSame(['foo' => 'asdf', 'bar' => ''], $result[$i++]);
        static::assertSame(['foo' => '', 'bar' => 'zxcv'], $result[$i]);
    }

    public function testRowsWithOnlyZeroValuesAreNotSkipped(): void
    {
        $content = implode(\PHP_EOL, [
            'foo;bar',
            '0;0',
            '0;',
            ';',
        ]);

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');

        static::assertIsResource($resource);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertSame([
            ['foo' => '0', 'bar' => '0'],
            ['foo' => '0', 'bar' => ''],
        ], array_values($result));
    }

    public function testExportedValuesAreImportedUnchanged(): void
    {
        $records = [
            ['street' => '-', 'phoneNumber' => '+49 30 123456', 'stock' => '-2', 'name' => '=1+1', 'title' => '\'=1+1'],
            ['street' => 'Main Street 1', 'phoneNumber' => "\t1", 'stock' => '3', 'name' => '\'Quoted', 'title' => ''],
            ['street' => 'A\";=1+1;\"', 'phoneNumber' => 'C:\path\\', 'stock' => '0', 'name' => '{"text":"say \"hi\""}', 'title' => 'x'],
        ];

        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $config = new Config([], [], []);
        $writer = new CsvFileWriter($filesystem);
        foreach ($records as $index => $record) {
            $writer->append($config, $record, $index);
        }
        $writer->finish($config, 'export.csv');

        $resource = $filesystem->readStream('export.csv');
        $result = $this->getAll((new CsvReader())->read($config, $resource, 0));

        static::assertSame($records, array_values($result));
    }

    public function testQuoteBeforeAFormulaIsRemovedWithoutAHeader(): void
    {
        $reader = new CsvReader(withHeader: false);
        $resource = fopen('data://text/plain,' . rawurlencode('\'=1+1;\'-2'), 'r');

        static::assertIsResource($resource);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertSame([['=1+1', '\'-2']], array_values($result));
    }

    public function testTheEscapeParameterReadsFilesExportedByAnEarlierVersion(): void
    {
        $resource = fopen('php://temp', 'r+');
        static::assertIsResource($resource);
        fputcsv($resource, ['name', 'comment'], ';', '"', '\\');
        fputcsv($resource, ['A\";=1+1;\"', '{"text":"say \"hi\""}'], ';', '"', '\\');
        rewind($resource);

        $result = $this->getAll((new CsvReader())->read(new Config([], ['escape' => '\\'], []), $resource, 0));

        static::assertSame([['name' => 'A\";=1+1;\"', 'comment' => '{"text":"say \"hi\""}']], array_values($result));
    }

    public static function eolProvider(): \Generator
    {
        yield 'windows' => ["\r\n"];
        yield 'unix' => ["\n"];
    }

    #[DataProvider('eolProvider')]
    public function testDifferentEOL(string $eol): void
    {
        $content = 'foo;bar' . $eol;
        $content .= '1;2' . $eol;
        $content .= '"asdf";"zxcv"' . $eol;

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');
        static::assertIsResource($resource);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertCount(2, $result);
        static::assertSame(['foo' => '1', 'bar' => '2'], $result[0]);
        static::assertSame(['foo' => 'asdf', 'bar' => 'zxcv'], $result[1]);
    }

    public function testThrowsOnInvalidResource(): void
    {
        $reader = new CsvReader();

        $this->expectExceptionObject(ImportExportException::invalidResource('$resource'));

        /** @phpstan-ignore argument.type (invalid argument on purpose) */
        \iterator_to_array($reader->read(new Config([], [], []), 'not a resource', 0));
    }

    public function testUtf8BOMIsRemoved(): void
    {
        $content = 'foo;bar' . \PHP_EOL;
        $content .= '1;2' . \PHP_EOL;
        $content .= '"asdf";"zxcv"' . \PHP_EOL;

        $bomContent = self::BOM_UTF8 . $content;

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $bomContent, 'r');
        static::assertIsResource($resource);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertCount(2, $result);
        static::assertSame(['foo' => '1', 'bar' => '2'], $result[0]);
        static::assertSame(['foo' => 'asdf', 'bar' => 'zxcv'], $result[1]);
    }

    public function testUf8BomOnlyRemovedAtBeginning(): void
    {
        $content = 'foo;bar' . \PHP_EOL;
        $content .= '1;2' . \PHP_EOL;
        $content .= self::BOM_UTF8 . 'asdf;"zxcv"' . \PHP_EOL;

        $reader = new CsvReader();
        $resource = fopen('data://text/plain,' . $content, 'r');
        static::assertIsResource($resource);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertCount(2, $result);
        static::assertSame(['foo' => '1', 'bar' => '2'], $result[0]);
        static::assertSame(['foo' => self::BOM_UTF8 . 'asdf', 'bar' => 'zxcv'], $result[1]);
    }

    public function testReadsNonSeekableStream(): void
    {
        $content = self::BOM_UTF8 . 'foo;bar' . \PHP_EOL;
        $content .= '1;2' . \PHP_EOL;
        $content .= '"asdf";"zxcv"' . \PHP_EOL;

        $reader = new CsvReader();
        $resource = $this->openNonSeekableStream($content);
        $result = $this->getAll($reader->read(new Config([], [], []), $resource, 0));

        static::assertCount(2, $result);
        static::assertSame(['foo' => '1', 'bar' => '2'], $result[0]);
        static::assertSame(['foo' => 'asdf', 'bar' => 'zxcv'], $result[1]);
    }

    public function testIncrementalReadOnNonSeekableStream(): void
    {
        $content = 'foo;bar' . \PHP_EOL;
        $content .= '"value one foo";"value one bar"' . \PHP_EOL;
        $content .= '"value two foo";"value two bar"' . \PHP_EOL;
        $content .= '100;200' . \PHP_EOL;

        $reader = new CsvReader();
        $resource = $this->openNonSeekableStream($content);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, 0));
        static::assertSame(['foo' => 'value one foo', 'bar' => 'value one bar'], $record);

        $offset = $reader->getOffset();

        $reader = new CsvReader();
        $resource = $this->openNonSeekableStream($content);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, $offset));
        static::assertSame(['foo' => 'value two foo', 'bar' => 'value two bar'], $record);

        $offset = $reader->getOffset();

        $reader = new CsvReader();
        $resource = $this->openNonSeekableStream($content);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, $offset));
        static::assertSame(['foo' => '100', 'bar' => '200'], $record);
    }

    public function testIncrementalReadOnNonSeekableStreamWithOffsetLargerThanSeekChunkSize(): void
    {
        $largeValue = str_repeat('thisIsATest', 1000);
        $content = 'foo;bar' . \PHP_EOL;
        $content .= $largeValue . ';value one bar' . \PHP_EOL;
        $content .= 'value two foo;value two bar' . \PHP_EOL;

        $reader = new CsvReader();
        $resource = $this->openNonSeekableStream($content);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, 0));

        static::assertSame(['foo' => $largeValue, 'bar' => 'value one bar'], $record);

        $offset = $reader->getOffset();
        static::assertGreaterThan(1024, $offset);

        $reader = new CsvReader();
        $resource = $this->openNonSeekableStream($content);
        $record = $this->getFirst($reader->read(new Config([], [], []), $resource, $offset));

        static::assertSame(['foo' => 'value two foo', 'bar' => 'value two bar'], $record);
    }

    /**
     * @param iterable<array<string>> $iterable
     *
     * @return array<array<string>>
     */
    private function getAll(iterable $iterable): array
    {
        $result = [];

        foreach ($iterable as $key => $record) {
            $result[$key] = $record;
        }

        return $result;
    }

    /**
     * @param iterable<array<string>> $iterable
     *
     * @return array<string>|null
     */
    private function getFirst(iterable $iterable): ?array
    {
        foreach ($iterable as $first) {
            return $first;
        }

        return null;
    }

    /**
     * @return resource
     */
    private function openNonSeekableStream(string $content)
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        static::assertIsResource($server, \sprintf('Failed to create loopback server: %s (%d)', (string) $errstr, (int) $errno));

        $accepted = false;
        try {
            $address = stream_socket_get_name($server, false);
            static::assertIsString($address);

            $client = stream_socket_client('tcp://' . $address, $errno, $errstr, 5);
            static::assertIsResource($client, \sprintf('Failed to connect to loopback server: %s (%d)', (string) $errstr, (int) $errno));
            $this->openStreams[] = $client;

            $accepted = stream_socket_accept($server, 5);
            static::assertIsResource($accepted);

            // Assumes the test payload fits into OS loopback TCP buffers before the client reads it.
            $totalLength = \strlen($content);
            $written = 0;
            while ($written < $totalLength) {
                $chunk = fwrite($accepted, substr($content, $written));
                static::assertIsInt($chunk);
                static::assertGreaterThan(0, $chunk);
                $written += $chunk;
            }
        } finally {
            if (\is_resource($accepted)) {
                fclose($accepted);
            }

            fclose($server);
        }

        static::assertFalse(stream_get_meta_data($client)['seekable']);

        return $client;
    }
}
