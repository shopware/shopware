<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WriteConstraintViolationException::class)]
class WriteConstraintViolationExceptionTest extends TestCase
{
    #[TestDox('carries the violations, path and aggregated message')]
    public function testAccessors(): void
    {
        $exception = self::createException();

        static::assertSame(
            'Caught 1 constraint violation errors.' . \PHP_EOL . \PHP_EOL . '1. [/0/type] This value should not be blank.',
            $exception->getMessage()
        );
        static::assertSame('FRAMEWORK__WRITE_CONSTRAINT_VIOLATION', $exception->getErrorCode());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertCount(1, $exception->getViolations());
        static::assertSame('/0', $exception->getPath());

        $exception->setPath('/1');
        static::assertSame('/1', $exception->getPath());
    }

    #[TestDox('message lists every violation with its pointer and is updated when the path changes')]
    public function testMessageContainsAllViolations(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, '/name', ''),
            new ConstraintViolation('The value "$1 \\1" is not valid.', null, [], null, '/price', '$1 \\1'),
        ]);

        $exception = new WriteConstraintViolationException($violations, '/0');

        static::assertSame(
            implode(\PHP_EOL, [
                'Caught 2 constraint violation errors.',
                '',
                '1. [/0/name] This value should not be blank.',
                '2. [/0/price] The value "$1 \\1" is not valid.',
            ]),
            $exception->getMessage()
        );

        $exception->setPath('/3');

        static::assertStringContainsString('1. [/3/name] This value should not be blank.', $exception->getMessage());
        static::assertStringNotContainsString('/0/', $exception->getMessage());
    }

    #[TestDox('message has no violation details when the list is empty')]
    public function testMessageWithoutViolations(): void
    {
        $exception = new WriteConstraintViolationException(new ConstraintViolationList(), '/0');

        static::assertSame('Caught 0 constraint violation errors.', $exception->getMessage());
    }

    #[TestDox('toArray exposes message, template, parameters and property path per violation')]
    public function testToArray(): void
    {
        static::assertSame([
            [
                'message' => 'This value should not be blank.',
                'messageTemplate' => 'blank-template',
                'parameters' => ['{{ value }}' => ''],
                'propertyPath' => '/type',
            ],
        ], self::createException()->toArray());
    }

    #[TestDox('getErrors prefixes the pointer with the write path')]
    public function testGetErrors(): void
    {
        $errors = iterator_to_array(self::createException()->getErrors(), false);

        static::assertCount(1, $errors);
        static::assertSame('/0/type', $errors[0]['source']['pointer']);
        static::assertSame('This value should not be blank.', $errors[0]['detail']);
    }

    private static function createException(): WriteConstraintViolationException
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation(
                'This value should not be blank.',
                'blank-template',
                ['{{ value }}' => ''],
                null,
                '/type',
                ''
            ),
        ]);

        return new WriteConstraintViolationException($violations, '/0');
    }
}
