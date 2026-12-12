<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\DryRunScope;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DryRunScope::class)]
class DryRunScopeTest extends TestCase
{
    public function testScopeSetsTheStatesOnlyWhileItIsOpen(): void
    {
        $context = Context::createDefaultContext();

        static::assertFalse(DryRunScope::isActive());

        $result = DryRunScope::run($context, static function () use ($context): string {
            static::assertTrue(DryRunScope::isActive());
            static::assertTrue($context->hasState(Context::DRY_RUN));
            static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW));

            return 'result';
        });

        static::assertSame('result', $result);
        static::assertFalse(DryRunScope::isActive());
        static::assertFalse($context->hasState(Context::DRY_RUN));
        static::assertFalse($context->hasState(Context::SKIP_TRIGGER_FLOW));
    }

    public function testScopeIsClosedWhenTheOperationFails(): void
    {
        $context = Context::createDefaultContext();

        $operation = static function (bool $fail): string {
            if ($fail) {
                throw new \RuntimeException('failed');
            }

            return 'done';
        };

        $this->expectException(\RuntimeException::class);

        try {
            DryRunScope::run($context, static fn (): string => $operation(true));
        } finally {
            static::assertFalse(DryRunScope::isActive());
            static::assertFalse($context->hasState(Context::DRY_RUN));
        }
    }

    public function testStateThatWasSetBeforeStaysSet(): void
    {
        $context = Context::createDefaultContext();
        $context->addState(Context::SKIP_TRIGGER_FLOW);

        DryRunScope::run($context, static fn (): null => null);

        static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW), 'The state of the caller, for example from the sw-skip-trigger-flow header, is not ours to remove');
        static::assertFalse($context->hasState(Context::DRY_RUN));
    }

    public function testNestedScopesStayOpenUntilTheOuterOneEnds(): void
    {
        $context = Context::createDefaultContext();

        DryRunScope::run($context, static function () use ($context): void {
            DryRunScope::run($context, static fn (): null => null);

            static::assertTrue(DryRunScope::isActive());
            static::assertTrue($context->hasState(Context::DRY_RUN));
        });

        static::assertFalse(DryRunScope::isActive());
        static::assertFalse($context->hasState(Context::DRY_RUN));
    }

    public function testAppliesToAContextWithTheStateAndToAFreshContextInsideTheScope(): void
    {
        $withState = Context::createDefaultContext();
        $withState->addState(Context::DRY_RUN);

        static::assertTrue(DryRunScope::appliesTo($withState));
        static::assertFalse(DryRunScope::appliesTo(Context::createDefaultContext()));

        DryRunScope::run(Context::createDefaultContext(), static function (): void {
            static::assertTrue(DryRunScope::appliesTo(Context::createDefaultContext()), 'A context created inside the scope has no state, but is rolled back as well');
        });

        static::assertFalse(DryRunScope::appliesTo(Context::createDefaultContext()));
    }
}
