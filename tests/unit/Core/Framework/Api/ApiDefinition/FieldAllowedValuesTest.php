<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\FieldAllowedValues;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(FieldAllowedValues::class)]
class FieldAllowedValuesTest extends TestCase
{
    public function testExposesValuesAndStrictness(): void
    {
        $allowed = new FieldAllowedValues(['a', 1, 2.5, true], true);

        static::assertSame(['a', 1, 2.5, true], $allowed->values);
        static::assertTrue($allowed->strict);
    }

    public function testDocumentationOnlyList(): void
    {
        $allowed = new FieldAllowedValues([], false);

        static::assertSame([], $allowed->values);
        static::assertFalse($allowed->strict);
    }
}
