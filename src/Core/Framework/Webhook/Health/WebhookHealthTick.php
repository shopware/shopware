<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Health;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('framework')]
class WebhookHealthTick
{
    public const INTERVAL_SECONDS = 60;

    /**
     * Last completed tick, in {@see Defaults::STORAGE_DATE_TIME_FORMAT}.
     */
    public const HEARTBEAT_STORAGE_KEY = 'webhook.health.tick.completed_at';

    private ?\DateTimeImmutable $nextAttemptAt = null;

    public function __construct(
        private readonly AbstractKeyValueStorage $keyValueStorage,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly WebhookHealthService $healthService,
    ) {
    }

    public function run(): void
    {
        $now = $this->clock->now();
        if ($this->nextAttemptAt !== null && $now < $this->nextAttemptAt) {
            return;
        }

        $this->nextAttemptAt = $now->modify(\sprintf('+%d seconds', self::INTERVAL_SECONDS));

        try {
            $lastTickAt = $this->keyValueStorage->get(self::HEARTBEAT_STORAGE_KEY);
            if ($this->isStale(\is_string($lastTickAt) ? $lastTickAt : null)) {
                $this->healthService->followActiveColumn();
            }

            if (!$this->healthService->tick()) {
                return;
            }

            $this->keyValueStorage->set(
                self::HEARTBEAT_STORAGE_KEY,
                $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT)
            );
        } catch (\Throwable $e) {
            // Health maintenance must not stop the delivery worker.
            $this->logger->error('Webhook health tick failed', ['exception' => $e]);
        }
    }

    /**
     * @return array{lastTickAt: ?string, stale: bool}
     */
    public function status(): array
    {
        // The storage may cache every value per process, and the heartbeat is written by a worker process.
        if ($this->keyValueStorage instanceof ResetInterface) {
            $this->keyValueStorage->reset();
        }

        $lastTickAt = $this->keyValueStorage->get(self::HEARTBEAT_STORAGE_KEY);
        $lastTickAt = \is_string($lastTickAt) ? $lastTickAt : null;

        return [
            'lastTickAt' => $lastTickAt,
            'stale' => $this->isStale($lastTickAt),
        ];
    }

    /**
     * Allows one missed interval; missing or invalid heartbeats are stale.
     */
    private function isStale(?string $lastTickAt): bool
    {
        if ($lastTickAt === null) {
            return true;
        }

        try {
            $lastTick = new \DateTimeImmutable($lastTickAt);
        } catch (\Exception) {
            return true;
        }

        return $lastTick->getTimestamp() + 2 * self::INTERVAL_SECONDS < $this->clock->now()->getTimestamp();
    }
}
