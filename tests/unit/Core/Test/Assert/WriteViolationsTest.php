<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Test\Assert;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\ExpectedArrayException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\UnexpectedFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\System\Locale\Exception\InvalidLocaleCodeException;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WriteViolations::class)]
class WriteViolationsTest extends TestCase
{
    public function testAWriteThatThrowsNothingIsAccepted(): void
    {
        WriteViolations::assertAccepted(static function (): void {});
    }

    #[TestDox('A write rejected with a $_dataName fails the accepted assertion')]
    #[DataProvider('rejectionProvider')]
    public function testARejectedWriteFailsTheAcceptedAssertion(\Throwable $rejection): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Expected the write to be accepted'));

        WriteViolations::assertAccepted(static fn (): never => throw $rejection);
    }

    public function testARejectedWriteHasTheCodesOfAllItsViolationsInOrder(): void
    {
        WriteViolations::assertRejected(['A', 'B', 'C'], fn (): never => throw $this->rejection(['A', 'B'], ['C']));
    }

    public function testABareConstraintViolationExceptionHasTheCodesOfItsViolations(): void
    {
        WriteViolations::assertRejected(['A', 'B'], static fn (): never => throw self::violationException('', '/value', 'A', 'B'));
    }

    #[TestDox('A write rejected with a $_dataName and other codes fails the rejected assertion')]
    #[DataProvider('rejectionProvider')]
    public function testARejectedWriteWithOtherCodesFailsTheRejectedAssertion(\Throwable $rejection): void
    {
        $this->expectException(ExpectationFailedException::class);

        WriteViolations::assertRejected(['B'], static fn (): never => throw $rejection);
    }

    public function testAnAcceptedWriteFailsTheRejectedAssertion(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Expected the write to be rejected'));

        WriteViolations::assertRejected(['A'], static function (): void {});
    }

    public function testAWriteRejectedWithAnExceptionWithoutErrorCodeFailsTheRejectedAssertion(): void
    {
        $this->expectException(ExpectationFailedException::class);

        WriteViolations::assertRejected(['A'], static fn (): never => throw (new WriteException())->add(new \RuntimeException('no error code')));
    }

    #[TestDox('A rejected write has the error codes of its other exceptions next to the codes of its violations')]
    public function testARejectedWriteHasTheErrorCodesOfItsOtherExceptions(): void
    {
        $rejection = (new WriteException())
            ->add(self::violationException('/0', '/name', 'A'))
            ->add(new UnexpectedFieldException('/0/data', 'extended'))
            ->add(new InvalidLocaleCodeException('xx'));

        WriteViolations::assertRejected(
            ['A', 'FRAMEWORK__WRITE_UNEXPECTED_FIELD_ERROR', 'SYSTEM__INVALID_LOCALE_CODE'],
            static fn (): never => throw $rejection
        );
    }

    #[TestDox('A field exception has its error code at its path, another exception at the empty pointer')]
    public function testAFieldExceptionHasItsErrorCodeAtItsPath(): void
    {
        $rejection = (new WriteException())
            ->add(new UnexpectedFieldException('/0/data', 'extended'))
            ->add(new ExpectedArrayException('/0/children'))
            ->add(new InvalidLocaleCodeException('xx'));

        WriteViolations::assertRejectedAt([
            '/0/data' => 'FRAMEWORK__WRITE_UNEXPECTED_FIELD_ERROR',
            '/0/children' => 'FRAMEWORK__WRITE_MALFORMED_INPUT',
            '' => 'SYSTEM__INVALID_LOCALE_CODE',
        ], static fn (): never => throw $rejection);
    }

    public function testARejectedWriteHasItsCodesAtThePointerOfTheRecordAndTheField(): void
    {
        $rejection = (new WriteException())
            ->add(self::violationException('/0', '/name', 'A'))
            ->add(self::violationException('/1', '/price', 'B'));

        WriteViolations::assertRejectedAt(['/1/price' => 'B', '/0/name' => 'A'], static fn (): never => throw $rejection);
    }

    #[TestDox('A pointer with several violations takes the list of their codes in order')]
    public function testAPointerWithSeveralViolationsTakesTheListOfTheirCodes(): void
    {
        WriteViolations::assertRejectedAt(['/0/value' => ['A', 'B']], fn (): never => throw $this->rejection(['A', 'B']));
    }

    public function testABareConstraintViolationExceptionHasItsCodesAtThePointerOfTheField(): void
    {
        WriteViolations::assertRejectedAt(['/value' => 'A'], static fn (): never => throw self::violationException('', '/value', 'A'));
    }

    public function testAViolationWithoutACodeTakesNull(): void
    {
        $violations = new ConstraintViolationList([new ConstraintViolation('', null, [], null, '/value', null)]);

        WriteViolations::assertRejectedAt(['/0/value' => null], static fn (): never => throw new WriteConstraintViolationException($violations, '/0'));
    }

    /**
     * @param non-empty-array<string, string|non-empty-list<string>> $expected
     */
    #[TestDox('The pointer assertion fails for $_dataName')]
    #[DataProvider('pointerMismatchProvider')]
    public function testThePointerAssertionFailsForAMismatch(array $expected): void
    {
        $this->expectException(ExpectationFailedException::class);

        WriteViolations::assertRejectedAt($expected, fn (): never => throw $this->rejection(['A', 'B']));
    }

    public static function pointerMismatchProvider(): \Generator
    {
        yield 'another pointer' => ['expected' => ['/0/other' => ['A', 'B']]];
        yield 'another code' => ['expected' => ['/0/value' => ['A', 'C']]];
        yield 'the codes in another order' => ['expected' => ['/0/value' => ['B', 'A']]];
        yield 'a missing violation' => ['expected' => ['/0/value' => 'A']];
        yield 'an additional pointer' => ['expected' => ['/0/value' => ['A', 'B'], '/0/other' => 'C']];
    }

    public function testAnAcceptedWriteFailsThePointerAssertion(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Expected the write to be rejected'));

        WriteViolations::assertRejectedAt(['/0/value' => 'A'], static function (): void {});
    }

    public static function rejectionProvider(): \Generator
    {
        yield 'write exception' => ['rejection' => (new WriteException())->add(self::violationException('/0', '/value', 'A'))];
        yield 'bare constraint violation exception' => ['rejection' => self::violationException('', '/value', 'A')];
    }

    /**
     * @param list<string> ...$codesPerException
     */
    private function rejection(array ...$codesPerException): WriteException
    {
        $exception = new WriteException();
        foreach ($codesPerException as $codes) {
            $exception->add(self::violationException('/0', '/value', ...$codes));
        }

        return $exception;
    }

    private static function violationException(string $path, string $propertyPath, string ...$codes): WriteConstraintViolationException
    {
        $violations = new ConstraintViolationList();
        foreach ($codes as $code) {
            $violations->add(new ConstraintViolation('', null, [], null, $propertyPath, null, null, $code));
        }

        return new WriteConstraintViolationException($violations, $path);
    }
}
