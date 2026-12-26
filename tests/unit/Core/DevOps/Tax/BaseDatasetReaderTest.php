<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\BaseDatasetReader;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(BaseDatasetReader::class)]
class BaseDatasetReaderTest extends TestCase
{
    /**
     * git resolves the empty tree like any base, and it contains nothing.
     */
    private const EMPTY_TREE = '4b825dc642cb6eb9a060e54bf8d69288fbee4904';

    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = \dirname(__DIR__, 5);
    }

    public function testReadsTheDatasetOfTheBase(): void
    {
        $dataset = (new BaseDatasetReader())->read($this->projectDir, 'HEAD');

        static::assertNotNull($dataset);
        static::assertIsArray(json_decode($dataset, true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testReturnsNullWhenTheBaseHasNoDataset(): void
    {
        static::assertNull((new BaseDatasetReader())->read($this->projectDir, self::EMPTY_TREE));
    }

    public function testFailsForAnUnknownBase(): void
    {
        $this->assertBaseUnreadable(fn (): ?string => (new BaseDatasetReader())->read($this->projectDir, 'nowhere'), 'nowhere');
    }

    public function testRejectsAnEmptyBase(): void
    {
        $this->assertBaseUnreadable(fn (): ?string => (new BaseDatasetReader())->read($this->projectDir, ''), '');
    }

    public function testRejectsABaseThatLooksLikeAnOption(): void
    {
        $this->assertBaseUnreadable(fn (): array => (new BaseDatasetReader())->listGeneratedFiles($this->projectDir, '--output=x'), '--output=x');
    }

    public function testListsNothingWhenTheBaseHasNoGeneratedFiles(): void
    {
        static::assertSame([], (new BaseDatasetReader())->listGeneratedFiles($this->projectDir, self::EMPTY_TREE));
    }

    public function testListingFailsForAnUnknownBase(): void
    {
        $this->assertBaseUnreadable(fn (): array => (new BaseDatasetReader())->listGeneratedFiles($this->projectDir, 'nowhere'), 'nowhere');
    }

    private function assertBaseUnreadable(\Closure $call, string $base): void
    {
        try {
            $call();
            static::fail('Expected a TaxException');
        } catch (TaxException $e) {
            static::assertSame(TaxException::BASE_UNREADABLE, $e->getErrorCode());
            static::assertSame($base, $e->getParameter('base'));
        }
    }
}
