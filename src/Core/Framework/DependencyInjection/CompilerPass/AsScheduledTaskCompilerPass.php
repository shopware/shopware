<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Shopware\Core\Framework\DependencyInjection\DependencyInjectionException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AsScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Collects the services tagged with `shopware.as_scheduled_task` and hands the configuration of their
 * {@see AsScheduledTask} attribute to the {@see AttributeScheduledTaskRegistry}.
 *
 * @internal
 */
#[Package('framework')]
class AsScheduledTaskCompilerPass implements CompilerPassInterface
{
    final public const TAG = 'shopware.as_scheduled_task';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AttributeScheduledTaskRegistry::class)) {
            return;
        }

        $tasks = [];
        $services = [];
        $names = [];

        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $serviceId) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($serviceId)->getClass() ?? $serviceId);
            $reflection = \is_string($class) ? $container->getReflectionClass($class, false) : null;
            $attribute = ($reflection?->getAttributes(AsScheduledTask::class)[0] ?? null)?->newInstance();

            if ($reflection === null || $attribute === null) {
                throw DependencyInjectionException::scheduledTaskAttributeMissing($serviceId, self::TAG);
            }

            $class = $reflection->getName();

            if ($reflection->isSubclassOf(ScheduledTask::class)) {
                throw DependencyInjectionException::scheduledTaskAttributeOnTaskMessage($serviceId);
            }

            if (!$reflection->hasMethod($attribute->method)
                || !$reflection->getMethod($attribute->method)->isPublic()
                || $reflection->getMethod($attribute->method)->isStatic()
                || $reflection->getMethod($attribute->method)->getNumberOfRequiredParameters() > 0
            ) {
                throw DependencyInjectionException::scheduledTaskMethodNotCallable($serviceId, $attribute->method);
            }

            if (isset($names[$attribute->name])) {
                throw DependencyInjectionException::duplicateScheduledTaskName($attribute->name, $names[$attribute->name], $serviceId);
            }

            $names[$attribute->name] = $serviceId;
            $services[$class] = new Reference($serviceId);
            $tasks[$class] = [
                'name' => $attribute->name,
                'interval' => $attribute->interval,
                'rescheduleOnFailure' => $attribute->rescheduleOnFailure,
                'method' => $attribute->method,
            ];
        }

        $container->getDefinition(AttributeScheduledTaskRegistry::class)
            ->setArgument(0, $tasks)
            ->setArgument(1, ServiceLocatorTagPass::register($container, $services));
    }
}
