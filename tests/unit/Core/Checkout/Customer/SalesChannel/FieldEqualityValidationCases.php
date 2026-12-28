<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use Shopware\Core\Framework\Validation\BuildValidationEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @internal
 */
final class FieldEqualityValidationCases
{
    public const VALUE = 'new@example.com';

    /**
     * @return iterable<string, array{list<Constraint>, array<string, string>, string|null}>
     */
    public static function provideCases(): iterable
    {
        yield 'matching confirmation' => [
            [new EqualTo(propertyPath: 'confirmation')],
            ['confirmation' => self::VALUE],
            null,
        ];

        yield 'matching confirmation after an unrelated constraint' => [
            [new NotBlank(), new EqualTo(propertyPath: 'confirmation')],
            ['confirmation' => self::VALUE],
            null,
        ];

        yield 'mismatched confirmation' => [
            [new EqualTo(propertyPath: 'confirmation')],
            ['confirmation' => 'different@example.com'],
            'This value should be equal to different@example.com.',
        ];

        yield 'missing confirmation' => [
            [new EqualTo(propertyPath: 'confirmation')],
            [],
            'This value should be equal to .',
        ];

        yield 'constraint without a property path' => [
            [new EqualTo(value: self::VALUE)],
            [],
            'This value should be equal to .',
        ];

        yield 'constraints without equality' => [[new NotBlank()], [], null];
        yield 'field without constraints' => [[], [], null];
    }

    /**
     * @param list<Constraint> $constraints
     */
    public static function createValidationDispatcher(string $eventName, string $field, array $constraints): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener($eventName, static function (BuildValidationEvent $event) use ($field, $constraints): void {
            $event->getDefinition()->set($field, ...$constraints);
        });

        return $dispatcher;
    }
}
