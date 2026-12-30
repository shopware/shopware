<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Implemented by {@see AsScheduledTask} services that only run under certain container configuration.
 * The method is static, so the decision is made without instantiating the service and its dependencies.
 */
#[Package('framework')]
interface ConditionalScheduledTask
{
    /**
     * Return false to mark the task as skipped instead of queueing it.
     */
    public static function shouldRun(ParameterBagInterface $bag): bool;
}
