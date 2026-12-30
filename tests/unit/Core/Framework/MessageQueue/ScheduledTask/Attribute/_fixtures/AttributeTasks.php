<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * Builds the registry the way the compiler pass does for the fixture tasks.
 *
 * @internal
 */
class AttributeTasks
{
    public static function createRegistry(
        ?InvokableTask $invokableTask = null,
        ?ConditionalTask $conditionalTask = null,
        bool $conditionalEnabled = true,
    ): AttributeScheduledTaskRegistry {
        $locator = new Container();
        $locator->set(InvokableTask::class, $invokableTask ?? new InvokableTask());
        $locator->set(ConditionalTask::class, $conditionalTask ?? new ConditionalTask());

        return new AttributeScheduledTaskRegistry(
            [
                InvokableTask::class => ['name' => 'test.invokable', 'interval' => 86400, 'rescheduleOnFailure' => false, 'method' => '__invoke'],
                ConditionalTask::class => ['name' => 'test.conditional', 'interval' => 3600, 'rescheduleOnFailure' => true, 'method' => 'cleanup'],
            ],
            $locator,
            new ParameterBag(['test.conditional.enabled' => $conditionalEnabled]),
        );
    }
}
