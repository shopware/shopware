<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Github;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class SplitIntegrationSuitesTest extends TestCase
{
    private const PROJECT_DIR = __DIR__ . '/../../..';

    #[TestDox('The two $domain batches cover $root without overlap')]
    #[DataProvider('splitDomainProvider')]
    public function testBatchesCoverTheWholeDomain(string $domain, string $root): void
    {
        $rest = $this->suite('core-' . $domain . '-batch1');
        $listed = $this->suite('core-' . $domain . '-batch2');

        static::assertSame([$root], $rest['directory']);
        static::assertNotSame([], $listed['directory']);
        static::assertSame($listed['directory'], $rest['exclude']);
        static::assertSame([], $listed['exclude']);

        foreach ($listed['directory'] as $directory) {
            static::assertStringStartsWith($root . '/', $directory);
            static::assertDirectoryExists(self::PROJECT_DIR . '/' . $directory);
        }
    }

    public static function splitDomainProvider(): \Generator
    {
        yield 'checkout' => ['domain' => 'checkout', 'root' => 'tests/integration/Core/Checkout'];
        yield 'content' => ['domain' => 'content', 'root' => 'tests/integration/Core/Content'];
    }

    /**
     * @return array{directory: list<string>, exclude: list<string>}
     */
    private function suite(string $name): array
    {
        $dom = new \DOMDocument();
        static::assertTrue($dom->load(self::PROJECT_DIR . '/phpunit.xml.dist'));
        $xpath = new \DOMXPath($dom);

        $entries = ['directory' => [], 'exclude' => []];
        foreach (\array_keys($entries) as $type) {
            foreach ($xpath->query(\sprintf('//testsuite[@name="%s"]/%s', $name, $type)) ?: [] as $node) {
                $entries[$type][] = (string) $node->nodeValue;
            }
            sort($entries[$type]);
        }

        return $entries;
    }
}
