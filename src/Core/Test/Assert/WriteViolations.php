<?php declare(strict_types=1);

namespace Shopware\Core\Test\Assert;

use PHPUnit\Framework\Assert;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\WriteFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;

/**
 * Asserts on a write that the DAL accepts or rejects. A rejection is either a WriteException, as thrown by a
 * repository or the sync API, or a bare WriteConstraintViolationException, as thrown by a field serializer.
 *
 * A WriteException can also carry other exceptions than constraint violations. They count with their error code:
 * a WriteFieldException at its path, any other ShopwareHttpException at the empty pointer.
 *
 * @internal
 */
#[Package('framework')]
final class WriteViolations
{
    public static function assertAccepted(callable $write): void
    {
        $rejection = null;

        try {
            $write();
        } catch (WriteException|WriteConstraintViolationException $exception) {
            $rejection = $exception;
        }

        Assert::assertNull($rejection, 'Expected the write to be accepted, but it was rejected: ' . $rejection?->getMessage());
    }

    /**
     * @param non-empty-list<string> $expectedCodes
     */
    public static function assertRejected(array $expectedCodes, callable $write): void
    {
        Assert::assertSame($expectedCodes, array_column(self::violations($write), 'code'));
    }

    /**
     * The pointer is the path of the violation as the API reports it, for example `/0/name`.
     * A pointer with several violations takes the list of their codes, a violation without a code takes null.
     *
     * @param non-empty-array<string, string|non-empty-list<string|null>|null> $expectedCodesByPointer
     */
    public static function assertRejectedAt(array $expectedCodesByPointer, callable $write): void
    {
        $expected = array_map(static fn (string|array|null $codes): array => \is_array($codes) ? $codes : [$codes], $expectedCodesByPointer);

        $codesByPointer = [];
        foreach (self::violations($write) as $violation) {
            $codesByPointer[$violation['pointer']][] = $violation['code'];
        }

        ksort($expected);
        ksort($codesByPointer);

        Assert::assertSame($expected, $codesByPointer);
    }

    /**
     * @return list<array{pointer: string, code: string|null}>
     */
    private static function violations(callable $write): array
    {
        $rejection = null;

        try {
            $write();
        } catch (WriteException|WriteConstraintViolationException $exception) {
            $rejection = $exception;
        }

        if ($rejection === null) {
            Assert::fail('Expected the write to be rejected, but it was accepted.');
        }

        $violations = [];
        foreach ($rejection instanceof WriteException ? $rejection->getExceptions() : [$rejection] as $inner) {
            if ($inner instanceof WriteConstraintViolationException) {
                foreach ($inner->getViolations() as $violation) {
                    $violations[] = ['pointer' => $inner->getPath() . $violation->getPropertyPath(), 'code' => $violation->getCode()];
                }

                continue;
            }

            Assert::assertInstanceOf(ShopwareHttpException::class, $inner, $rejection->getMessage());
            $violations[] = ['pointer' => $inner instanceof WriteFieldException ? $inner->getPath() : '', 'code' => $inner->getErrorCode()];
        }

        return $violations;
    }
}
