<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Struct;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\CloneScope;
use Shopware\Tests\Unit\Core\Framework\Struct\Fixture\CloneStructUnitEnum;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CloneScope::class)]
class CloneScopeTest extends TestCase
{
    public function testCopyOutsideAScopeCopiesEveryReference(): void
    {
        $shared = new ArrayStruct(['name' => 'shared']);

        $copy = CloneScope::copyArray([$shared, new ArrayStruct(['child' => $shared])]);

        static::assertNotSame($shared, $copy[0]);
        static::assertNotSame($copy[0], $copy[1]->get('child'));
        static::assertEquals($shared, $copy[1]->get('child'));
    }

    public function testSharedScopeCopiesAnObjectReachedTwiceOnce(): void
    {
        $shared = new ArrayStruct(['name' => 'shared']);

        $copy = CloneScope::shared(static fn () => CloneScope::copyArray([$shared, new ArrayStruct(['child' => $shared])]));

        static::assertNotSame($shared, $copy[0]);
        static::assertSame($copy[0], $copy[1]->get('child'));
        static::assertEquals($shared, $copy[0]);
    }

    public function testIsolatedScopeInsideASharedScopeCopiesEveryReference(): void
    {
        $shared = new ArrayStruct(['name' => 'shared']);

        $copy = CloneScope::shared(static fn () => [
            CloneScope::copy($shared),
            CloneScope::isolated(static fn () => CloneScope::copy($shared)),
            CloneScope::copy($shared),
        ]);

        static::assertNotSame($copy[0], $copy[1]);
        static::assertSame($copy[0], $copy[2]);
    }

    public function testScopeEndsWhenTheCopyThrows(): void
    {
        $shared = new ArrayStruct(['name' => 'shared']);
        $this->expectExceptionObject(new \RuntimeException('copy failed'));

        try {
            CloneScope::shared(static fn () => throw new \RuntimeException('copy failed'));
        } finally {
            static::assertNotSame(CloneScope::copy($shared), CloneScope::copy($shared));
        }
    }

    public function testCopyArrayKeepsScalarsAndEnums(): void
    {
        $array = ['count' => 3, 'name' => 'red', 'enum' => CloneStructUnitEnum::Case, 'nested' => ['flag' => true]];

        static::assertSame($array, CloneScope::copyArray($array));
    }
}
