<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Webhook\Service;

use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\InvalidArgumentException as DBALInvalidArgumentException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\AppLocaleProvider;
use Shopware\Core\Framework\App\Hmac\Guzzle\AuthMiddleware;
use Shopware\Core\Framework\App\Payload\AppPayloadServiceHelper;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Message\HeldDeliveryStamp;
use Shopware\Core\Framework\Webhook\Message\WebhookEventMessage;
use Shopware\Core\Framework\Webhook\Outbox\DeliveryResponse;
use Shopware\Core\Framework\Webhook\Outbox\OutboxEntry;
use Shopware\Core\Framework\Webhook\Outbox\OutboxInsert;
use Shopware\Core\Framework\Webhook\Outbox\RetryDelayCalculator;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookClient;
use Shopware\Core\Framework\Webhook\Service\WebhookDeliveryService;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Framework\Webhook\Service\WebhookRequest;
use Shopware\Core\Framework\Webhook\Service\WebhookSigningSecretResolver;
use Shopware\Core\Framework\Webhook\WebhookFailureStrategy;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WebhookDeliveryService::class)]
class WebhookDeliveryServiceTest extends TestCase
{
    private const FIXED_TIMESTAMP = 1713182400; // 2024-04-15T12:00:00Z

    private MockHandler $guzzleMock;

    private WebhookClient $webhookClient;

    private AppPayloadServiceHelper&MockObject $appPayloadServiceHelper;

    private WebhookOutboxStore&MockObject $webhookOutboxStore;

    private RetryDelayCalculator $retryDelayCalculator;

    private CollectingMessageBus $bus;

    private WebhookHealthService&MockObject $webhookHealthService;

    private LoggerInterface&MockObject $logger;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock(new \DateTimeImmutable('2026-04-15 12:00:00'));

        $this->guzzleMock = new MockHandler();
        $stack = HandlerStack::create($this->guzzleMock);
        $stack->push(new AuthMiddleware('6.7.0', static::createStub(AppLocaleProvider::class)));
        $this->webhookClient = new WebhookClient(new Client(['handler' => $stack]), $this->clock);

        $this->appPayloadServiceHelper = $this->createMock(AppPayloadServiceHelper::class);
        $this->webhookOutboxStore = $this->createMock(WebhookOutboxStore::class);
        $this->retryDelayCalculator = new RetryDelayCalculator($this->clock);
        $this->bus = new CollectingMessageBus();
        $this->webhookHealthService = $this->createMock(WebhookHealthService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testProcessDispatchesMessagesToBusWhenAdminWorkerDisabledAndNotForceSynchronous(): void
    {
        $service = $this->createService(isAdminWorkerEnabled: false);

        $msg1 = $this->createMessage();
        $msg2 = $this->createMessage();

        $this->webhookOutboxStore->expects($this->never())->method('recordOutboxEntry');
        $this->appPayloadServiceHelper->expects($this->never())->method('createWebhookRequest');
        $this->webhookHealthService->expects($this->never())->method('resetErrorCount');
        $this->logger->expects($this->never())->method('error');

        $service->process([$msg1, $msg2]);

        $envelopes = $this->bus->getMessages();
        static::assertCount(2, $envelopes);
        static::assertSame($msg1, $envelopes[0]->getMessage());
        static::assertSame($msg2, $envelopes[1]->getMessage());
    }

    public function testProcessDeliversBatchSynchronouslyWhenAdminWorkerEnabled(): void
    {
        $msg = $this->createMessage();
        $webhookRequest = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($webhookRequest);
        $this->webhookOutboxStore->expects($this->once())->method('recordInflightOutboxEntry')
            ->with(static::isInstanceOf(OutboxInsert::class))
            ->willReturn(new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 1, deliveryStatus: 'running'));
        $this->webhookOutboxStore->expects($this->never())->method('markRunning');

        $this->queueGuzzleResponse(new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'));

        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')
            ->willReturn(true);
        $this->webhookHealthService->expects($this->once())->method('resetErrorCount');
        $this->logger->expects($this->never())->method('error');

        $service = $this->createService(isAdminWorkerEnabled: true);
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->process([$msg]));

        static::assertCount(0, $this->bus->getMessages());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testProcessDeliversBatchSynchronouslyWhenForceSynchronous(): void
    {
        $msg = $this->createMessage();
        $webhookRequest = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($webhookRequest);
        $this->webhookOutboxStore->expects($this->once())->method('recordInflightOutboxEntry')
            ->with(static::isInstanceOf(OutboxInsert::class))
            ->willReturn(new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 1, deliveryStatus: 'running'));
        $this->webhookOutboxStore->expects($this->never())->method('markRunning');

        $this->queueGuzzleResponse(new Response(200, [], '{"status":"ok"}'));

        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')
            ->willReturn(true);
        $this->webhookHealthService->expects($this->once())->method('resetErrorCount');
        $this->logger->expects($this->never())->method('error');

        $service = $this->createService(isAdminWorkerEnabled: false);
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->process([$msg], forceSynchronous: true));

        static::assertCount(0, $this->bus->getMessages());
    }

    public function testDeliverSuccessfulCallsMarkSuccessAndResetsErrorCount(): void
    {
        $msg = $this->createMessage();
        $webhookRequest = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($webhookRequest);
        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->with($msg->getWebhookEventId())
            ->willReturn(new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 1, deliveryStatus: 'running'));

        $this->queueGuzzleResponse(new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'));

        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')
            ->with(static::isInstanceOf(OutboxEntry::class), static::anything())
            ->willReturn(true);
        $this->webhookHealthService->expects($this->once())->method('resetErrorCount')
            ->with($msg->getWebhookId());
        $this->webhookOutboxStore->expects($this->never())->method('markPendingRetry');
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');
        $this->logger->expects($this->never())->method('error');

        $service = $this->createService();
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->deliver($msg));
    }

    public function testDeliverFailedNonTerminalSchedulesRetryWithoutRecordingFailure(): void
    {
        $msg = $this->createMessage();
        $webhookRequest = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($webhookRequest);
        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->willReturn(new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 2, deliveryStatus: 'running'));

        $this->queueGuzzleResponse(new Response(500, [], '{"error":"fail"}'));

        $this->webhookHealthService->expects($this->never())->method('recordLegacyFailure');
        $this->webhookOutboxStore->expects($this->once())->method('markPendingRetry')
            ->with(static::isInstanceOf(OutboxEntry::class), static::isInstanceOf(\DateTimeImmutable::class), static::anything())
            ->willReturn(true);
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');
        $this->logger->expects($this->never())->method('error');

        $service = $this->createService();
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->deliver($msg));
    }

    public function testDeliverTerminalFailureMarksFailedAndRecordsFailure(): void
    {
        $msg = $this->createMessage();
        $webhookRequest = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($webhookRequest);
        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->willReturn(new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 6, deliveryStatus: 'running'));

        $this->queueGuzzleResponse(new Response(500, [], '{"error":"fail"}'));

        $this->webhookOutboxStore->expects($this->once())->method('markFailed')
            ->with(static::isInstanceOf(OutboxEntry::class), static::isInstanceOf(DeliveryResponse::class))
            ->willReturn(true);
        $this->webhookOutboxStore->expects($this->never())->method('markPendingRetry');
        $this->webhookHealthService->expects($this->once())->method('recordLegacyFailure')
            ->with($msg->getWebhookId(), WebhookFailureStrategy::DisableOnThreshold);
        $this->webhookHealthService->expects($this->never())->method('resetErrorCount');
        $this->logger->expects($this->never())->method('error');

        $service = $this->createService();
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->deliver($msg));
    }

    public function testDeliverSkipsWhenMarkRunningReturnsNull(): void
    {
        $msg = $this->createMessage();

        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->with($msg->getWebhookEventId())
            ->willReturn(null);

        $this->appPayloadServiceHelper->expects($this->never())->method('createWebhookRequest');
        $this->webhookOutboxStore->expects($this->never())->method('markSuccess');
        $this->webhookOutboxStore->expects($this->never())->method('markPendingRetry');
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');
        $this->webhookHealthService->expects($this->never())->method('recordLegacyFailure');
        $this->webhookHealthService->expects($this->never())->method('resetErrorCount');
        $this->logger->expects($this->once())->method('warning');

        $service = $this->createService();
        $service->deliver($msg);
    }

    public function testDeliverMarksFailedWithoutSendingWhenTheWebhookWasDeleted(): void
    {
        $msg = $this->createMessageWithoutApp();

        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->willReturn(new OutboxEntry(webhookId: null, webhookEventId: 'stub', sequence: 1, executionCount: 1, deliveryStatus: 'running'));

        $this->appPayloadServiceHelper->expects($this->never())->method('createWebhookRequest');
        $this->webhookOutboxStore->expects($this->once())->method('markFailed')
            ->with(static::isInstanceOf(OutboxEntry::class), null)
            ->willReturn(true);
        $this->webhookHealthService->expects($this->never())->method('recordFailure');
        $this->logger->expects($this->once())->method('info');

        $service = $this->createService();
        $service->deliver($msg);
    }

    public function testDeliverBatchMarksFailedWithoutSendingWhenTheWebhookWasDeleted(): void
    {
        $this->webhookOutboxStore->expects($this->once())->method('recordInflightOutboxEntry')
            ->willReturn(new OutboxEntry(webhookId: null, webhookEventId: 'stub', sequence: 1, executionCount: 1, deliveryStatus: 'running'));

        $this->appPayloadServiceHelper->expects($this->never())->method('createWebhookRequest');
        $this->webhookOutboxStore->expects($this->once())->method('markFailed')
            ->with(static::isInstanceOf(OutboxEntry::class), null)
            ->willReturn(true);
        $this->webhookHealthService->expects($this->never())->method('recordFailure');
        $this->logger->expects($this->once())->method('info');

        $service = $this->createService(isAdminWorkerEnabled: true);
        $service->process([$this->createMessageWithoutApp()]);
    }

    public function testStaleSuccessDoesNotResetErrorCount(): void
    {
        $msg = $this->createMessage();
        $webhookRequest = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($webhookRequest);
        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->willReturn(new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 1, deliveryStatus: 'running'));

        $this->queueGuzzleResponse(new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'));

        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')
            ->with(static::isInstanceOf(OutboxEntry::class), static::anything())
            ->willReturn(false);
        $this->webhookHealthService->expects($this->never())->method('resetErrorCount');
        $this->webhookHealthService->expects($this->never())->method('recordLegacyFailure');
        $this->logger->expects($this->once())->method('warning');
        $this->webhookOutboxStore->expects($this->never())->method('markPendingRetry');
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');

        $service = $this->createService();
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->deliver($msg));
    }

    public function testDeliverBatchToleratesNonUtf8ResponseBody(): void
    {
        $msg1 = $this->createMessage();
        $msg2 = $this->createMessage();

        $webhookRequest1 = $this->createWebhookRequest();
        $webhookRequest2 = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->exactly(2))->method('createWebhookRequest')
            ->willReturnOnConsecutiveCalls($webhookRequest1, $webhookRequest2);

        $this->webhookOutboxStore->method('recordInflightOutboxEntry')
            ->willReturnOnConsecutiveCalls(
                new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 2, deliveryStatus: 'running'),
                new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 2, executionCount: 1, deliveryStatus: 'running'),
            );
        $this->webhookOutboxStore->expects($this->never())->method('markRunning');

        $this->queueGuzzleResponse(new Response(500, [], pack('C*', 0xB1)));
        $this->queueGuzzleResponse(new Response(200, [], '{"status":"ok"}'));

        $this->webhookOutboxStore->expects($this->once())->method('markPendingRetry')
            ->with(
                static::isInstanceOf(OutboxEntry::class),
                static::isInstanceOf(\DateTimeImmutable::class),
                static::callback(static fn (DeliveryResponse $r): bool => $r->responseContent === null && $r->responseStatusCode === 500),
            )
            ->willReturn(true);
        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')
            ->with(static::isInstanceOf(OutboxEntry::class), static::anything())
            ->willReturn(true);

        $this->logger->expects($this->never())->method('error');

        $this->webhookHealthService->expects($this->never())->method('recordLegacyFailure');
        $this->webhookHealthService->expects($this->once())->method('resetErrorCount')
            ->with($msg2->getWebhookId());

        $service = $this->createService(isAdminWorkerEnabled: true);
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->process([$msg1, $msg2]));
    }

    public function testDeliverBatchPersistenceFailureLogsBatchIndexAndPartitionKey(): void
    {
        $msg1 = $this->createMessage();
        $msg2 = $this->createMessage();

        $this->appPayloadServiceHelper->expects($this->exactly(2))->method('createWebhookRequest')
            ->willReturnOnConsecutiveCalls($this->createWebhookRequest(), $this->createWebhookRequest());

        $this->webhookOutboxStore->method('recordInflightOutboxEntry')
            ->willReturnOnConsecutiveCalls(
                new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: 1, deliveryStatus: 'running'),
                new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 2, executionCount: 1, deliveryStatus: 'running'),
            );

        $this->queueGuzzleResponse(new Response(200, [], '{"status":"ok"}'));
        $this->queueGuzzleResponse(new Response(200, [], '{"status":"ok"}'));

        $dbalException = new DBALInvalidArgumentException('Connection lost');
        $calls = 0;
        $this->webhookOutboxStore->expects($this->exactly(2))
            ->method('markSuccess')
            ->willReturnCallback(static function () use (&$calls, $dbalException): bool {
                ++$calls;
                if ($calls === 1) {
                    throw $dbalException;
                }

                return true;
            });

        $this->logger->expects($this->once())->method('error')
            ->with(
                'Webhook delivery result handling failed for event {eventId}',
                static::callback(function (array $context) use ($msg1): bool {
                    return $context['eventId'] === $msg1->getWebhookEventId()
                        && $context['webhookId'] === $msg1->getWebhookId()
                        && $context['partitionKey'] === $msg1->getPartitionKey()
                        && $context['batchIndex'] === 0
                        && $context['exception'] instanceof DBALException;
                })
            );

        $this->webhookHealthService->expects($this->once())->method('resetErrorCount')
            ->with($msg2->getWebhookId());

        $service = $this->createService(isAdminWorkerEnabled: true);
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->process([$msg1, $msg2]));
    }

    public function testBuildRequestStripsReservedWebhookHeadersCaseInsensitively(): void
    {
        $msg = $this->createMessage(webhookHeaders: [
            'x-shopware-event-id' => 'spoofed-event',
            'X-Shopware-Sequence' => 'spoofed-sequence',
            'X-SHOPWARE-ATTEMPT' => 'spoofed-attempt',
            'X-Custom' => 'value',
        ]);
        $entry = new OutboxEntry(webhookId: 'stub', webhookEventId: $msg->getWebhookEventId(), sequence: 42, executionCount: 3, deliveryStatus: 'running');

        $this->webhookOutboxStore->expects($this->never())->method('markRunning');
        $this->webhookHealthService->expects($this->never())->method('resetErrorCount');
        $this->logger->expects($this->never())->method('error');

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')
            ->with(
                static::anything(),
                static::anything(),
                static::anything(),
                static::anything(),
                static::anything(),
                static::anything(),
                static::anything(),
                static::anything(),
                static::callback(static function (array $headers) use ($msg): bool {
                    return $headers[WebhookDeliveryService::HEADER_EVENT_ID] === $msg->getWebhookEventId()
                        && $headers[WebhookDeliveryService::HEADER_SEQUENCE] === '42'
                        && $headers[WebhookDeliveryService::HEADER_ATTEMPT] === '2'
                        && $headers['X-Custom'] === 'value'
                        && !isset($headers['x-shopware-event-id'])
                        && !isset($headers['X-SHOPWARE-ATTEMPT']);
                })
            )
            ->willReturn($this->createWebhookRequest());

        $this->createService()->buildRequest($msg, $entry);
    }

    /**
     * @param 'markSuccess'|'markPendingRetry' $throwingMethod
     */
    #[DataProvider('dbalSwallowCases')]
    public function testDeliverSwallowsDBALAndLeavesRowForCrashRecovery(string $throwingMethod, Response $response, int $executionCount): void
    {
        $msg = $this->createMessage();
        $webhookRequest = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($webhookRequest);
        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->willReturn(new OutboxEntry(webhookId: 'stub', webhookEventId: 'stub', sequence: 1, executionCount: $executionCount, deliveryStatus: 'running'));

        $this->queueGuzzleResponse($response);

        $dbalException = new DBALInvalidArgumentException('Connection lost');
        $this->webhookOutboxStore->expects($this->once())->method($throwingMethod)
            ->willThrowException($dbalException);

        $this->webhookHealthService->expects($this->never())->method('resetErrorCount');

        $this->logger->expects($this->once())->method('error')
            ->with(
                'Webhook delivery persistence failed for event {eventId}',
                static::callback(function (array $context) use ($msg): bool {
                    return $context['eventId'] === $msg->getWebhookEventId()
                        && $context['webhookId'] === $msg->getWebhookId()
                        && $context['exception'] instanceof DBALException;
                })
            );

        $service = $this->createService();
        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $service->deliver($msg));
    }

    /**
     * @return iterable<string, array{0: string, 1: Response, 2: int}>
     */
    public static function dbalSwallowCases(): iterable
    {
        yield 'success path' => ['markSuccess', new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'), 1];
        yield 'retry path' => ['markPendingRetry', new Response(500, [], '{"error":"fail"}'), 2];
    }

    public function testHoldDispatchesEachMessageWithHeldStamp(): void
    {
        $service = $this->createService();
        $message = $this->createMessage();

        $this->webhookOutboxStore->expects($this->never())->method('recordInflightOutboxEntry');
        $this->appPayloadServiceHelper->expects($this->never())->method('createWebhookRequest');
        $this->webhookHealthService->expects($this->never())->method('recordSuccess');
        $this->logger->expects($this->never())->method('error');

        $service->hold([$message]);

        $envelopes = $this->bus->getMessages();
        static::assertCount(1, $envelopes);
        static::assertSame($message, $envelopes[0]->getMessage());
        static::assertNotNull($envelopes[0]->last(HeldDeliveryStamp::class));
    }

    public function testCurrentSuccessRecordsHealth(): void
    {
        [$message, $entry] = $this->prepareDelivery(new Response(204));

        $calls = [];
        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')
            ->with($entry, static::isInstanceOf(DeliveryResponse::class))
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'markSuccess';

                return true;
            });
        $this->webhookHealthService->expects($this->once())->method('recordSuccess')
            ->with($message->getWebhookId(), $entry, static::isInstanceOf(\Closure::class))
            ->willReturnCallback(static function (string $webhookId, OutboxEntry $entry, \Closure $writeRow) use (&$calls): void {
                $calls[] = 'recordSuccess';
                $writeRow();
            });
        $this->webhookHealthService->expects($this->once())->method('clearRowlessErrorCount')
            ->with($message->getWebhookId())
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'clearRowlessErrorCount';
            });
        $this->webhookHealthService->expects($this->never())->method('resetErrorCount');
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));

        static::assertSame(['recordSuccess', 'markSuccess', 'clearRowlessErrorCount'], $calls, 'health first, then the row, then the row-less error count');
    }

    public function testAStaleSuccessClearsNoErrorCount(): void
    {
        [$message, $entry] = $this->prepareDelivery(new Response(204));

        $this->webhookHealthService->expects($this->once())->method('recordSuccess')
            ->with($message->getWebhookId(), $entry, static::isInstanceOf(\Closure::class))
            ->willReturnCallback(self::writingTheRow());
        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')->willReturn(false);
        $this->webhookHealthService->expects($this->never())->method('clearRowlessErrorCount');
        $this->logger->expects($this->once())->method('warning');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    public function testAnExceptionCarryingA2xxIsASuccess(): void
    {
        $message = $this->createMessage();
        $entry = new OutboxEntry(
            webhookId: $message->getWebhookId(),
            webhookEventId: $message->getWebhookEventId(),
            sequence: 1,
            executionCount: 1,
            deliveryStatus: 'running',
        );
        $request = $this->createWebhookRequest();

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($request);
        $this->webhookOutboxStore->method('markRunning')->willReturn($entry);
        $this->guzzleMock->append(new RequestException('Delivery failed', $request->request, new Response(204)));

        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')
            ->with($entry, static::isInstanceOf(DeliveryResponse::class))
            ->willReturn(true);
        $this->webhookHealthService->expects($this->once())->method('recordSuccess')
            ->with($message->getWebhookId(), $entry, static::isInstanceOf(\Closure::class))
            ->willReturnCallback(self::writingTheRow());
        $this->webhookHealthService->expects($this->never())->method('recordFailure');
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    public function testCurrentTransientFailureHoldsADegradedDelivery(): void
    {
        [$message, $entry] = $this->prepareDelivery(new Response(503));

        $this->webhookHealthService->expects($this->once())->method('recordFailure')
            ->with($message->getWebhookId(), ErrorClassification::Transient, $entry)
            ->willReturnCallback(self::placingAs(EndpointState::Degraded));
        $this->webhookOutboxStore->expects($this->once())->method('markPaused')
            ->with($entry, static::isInstanceOf(DeliveryResponse::class));
        $this->webhookOutboxStore->expects($this->never())->method('markPendingRetry');
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    public function testUnfollowedRedirectKeepsTrunkSuccessContractFlagOff(): void
    {
        [$message] = $this->prepareDelivery(new Response(302, [], ''));

        $this->webhookOutboxStore->expects($this->once())->method('markSuccess')->willReturn(true);
        $this->webhookHealthService->expects($this->once())->method('resetErrorCount');
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureDisabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    public function testAStaleFailureLeavesTheDeliveryRowUntouched(): void
    {
        [$message, $entry] = $this->prepareDelivery(new Response(503));

        $this->webhookHealthService->expects($this->once())->method('recordFailure')
            ->with($message->getWebhookId(), ErrorClassification::Transient, $entry)
            ->willReturn(null);
        $this->webhookOutboxStore->expects($this->never())->method('markPaused');
        $this->webhookOutboxStore->expects($this->never())->method('markPendingRetry');
        $this->webhookOutboxStore->expects($this->never())->method('markFailed');
        $this->logger->expects($this->once())->method('warning');
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    public function testAMessageOnlyFailureOnAnUnhealthyWebhookReleasesTheNextTrialAfterFailingTheRow(): void
    {
        [$message, $entry] = $this->prepareDelivery(new Response(400));

        $calls = [];
        $this->webhookHealthService->expects($this->once())->method('recordFailure')
            ->with($message->getWebhookId(), ErrorClassification::NonTransientPayload, $entry)
            ->willReturnCallback(self::placingAs(EndpointState::Degraded));
        $this->webhookOutboxStore->expects($this->once())->method('markFailed')
            ->with($entry, static::isInstanceOf(DeliveryResponse::class))
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'markFailed';

                return true;
            });
        $this->webhookHealthService->expects($this->once())->method('releaseNextTrialAfter')
            ->with($message->getWebhookId(), $entry)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'releaseNextTrialAfter';
            });
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));

        static::assertSame(['markFailed', 'releaseNextTrialAfter'], $calls);
    }

    public function testAMessageOnlyFailureOnAHealthyWebhookReleasesNothing(): void
    {
        [$message] = $this->prepareDelivery(new Response(400));

        $this->webhookHealthService->expects($this->once())->method('recordFailure')->willReturnCallback(self::placingAs(EndpointState::Healthy));
        $this->webhookOutboxStore->expects($this->once())->method('markFailed')->willReturn(true);
        $this->webhookHealthService->expects($this->never())->method('releaseNextTrialAfter');
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    public function testAMessageOnlyFailureThatLostItsRowReleasesNothing(): void
    {
        [$message] = $this->prepareDelivery(new Response(400));

        $this->webhookHealthService->expects($this->once())->method('recordFailure')->willReturnCallback(self::placingAs(EndpointState::Degraded));
        $this->webhookOutboxStore->expects($this->once())->method('markFailed')->willReturn(false);
        $this->webhookHealthService->expects($this->never())->method('releaseNextTrialAfter');
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    #[DataProvider('failuresWithoutAResponse')]
    public function testAFailureWithoutAResponseIsClassifiedByItsCause(\Exception $failure, ErrorClassification $classification, string $placement): void
    {
        [$message, $entry] = $this->prepareDelivery($failure);

        $this->webhookHealthService->expects($this->once())->method('recordFailure')
            ->with($message->getWebhookId(), $classification, $entry)
            ->willReturnCallback(self::placingAs(EndpointState::Healthy));
        $this->webhookOutboxStore->expects($this->once())->method($placement)->willReturn(true);
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    #[DataProvider('resultPlacementCases')]
    public function testFailedDeliveryRowPlacementFollowsClassificationAndResultingState(
        int $responseStatus,
        ErrorClassification $classification,
        EndpointState $resultingState,
        string $expectedPlacement,
        int $executionCount,
    ): void {
        [$message, $entry] = $this->prepareDelivery(new Response($responseStatus, [], '{"error":"fail"}'), $executionCount);

        $this->webhookHealthService->expects($this->once())->method('recordFailure')
            ->with($message->getWebhookId(), $classification, $entry)
            ->willReturnCallback(self::placingAs($resultingState));
        $this->webhookHealthService->expects($this->never())->method('recordLegacyFailure');
        $this->webhookHealthService->expects($this->never())->method('recordSuccess');

        foreach (['markPaused', 'markFailed', 'markPendingRetry', 'markSuccess'] as $placement) {
            if ($placement === $expectedPlacement) {
                continue;
            }
            $this->webhookOutboxStore->expects($this->never())->method($placement);
        }
        $this->webhookOutboxStore->expects($this->once())->method($expectedPlacement)
            ->with($entry, ...match ($expectedPlacement) {
                'markPendingRetry' => [static::anything(), static::isInstanceOf(DeliveryResponse::class)],
                default => [static::isInstanceOf(DeliveryResponse::class)],
            })
            ->willReturn(true);
        $this->logger->expects($this->never())->method('error');

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    /**
     * @return iterable<string, array{\Exception, ErrorClassification, string}>
     */
    public static function failuresWithoutAResponse(): iterable
    {
        yield 'a request the HTTP rules refuse to send fails at once as a rejection' => [
            AppException::appSystemRequestNotAllowed('App system request target is not allowed.'),
            ErrorClassification::NonTransientAuth,
            'markFailed',
        ];
        yield 'a network error is retried' => [
            new ConnectException('Connection refused', new Request('POST', 'https://example.com/webhook')),
            ErrorClassification::Transient,
            'markPendingRetry',
        ];
        yield 'any other app error is retried' => [
            AppException::noSourceSupports(),
            ErrorClassification::Transient,
            'markPendingRetry',
        ];
    }

    /**
     * @return iterable<string, array{int, ErrorClassification, EndpointState, string, int}>
     */
    public static function resultPlacementCases(): iterable
    {
        yield 'payload-class 400 fails the row' => [400, ErrorClassification::NonTransientPayload, EndpointState::Healthy, 'markFailed', 1];
        yield 'any failure on DISABLED fails the row' => [500, ErrorClassification::Transient, EndpointState::Disabled, 'markFailed', 1];
        yield 'transient on HEALTHY retries with backoff' => [500, ErrorClassification::Transient, EndpointState::Healthy, 'markPendingRetry', 1];
        yield 'transient on HEALTHY past the retry budget fails the row' => [500, ErrorClassification::Transient, EndpointState::Healthy, 'markFailed', 6];
        yield 'transient on HEALTHY passes the attempt number through' => [500, ErrorClassification::Transient, EndpointState::Healthy, 'markPendingRetry', 2];
        yield 'unfollowed redirect (302 without Location) on HEALTHY fails the row' => [302, ErrorClassification::TransientRedirect, EndpointState::Healthy, 'markFailed', 1];
    }

    #[DataProvider('retryAfterCases')]
    public function testRetryAfterOnlyAffectsRateLimits(Response $response, int $expectedDelay): void
    {
        [$message] = $this->prepareDelivery($response);

        $this->webhookHealthService->expects($this->once())->method('recordFailure')->willReturnCallback(self::placingAs(EndpointState::Healthy));
        $this->logger->expects($this->never())->method('error');
        $this->webhookOutboxStore->expects($this->once())->method('markPendingRetry')
            ->with(static::isInstanceOf(OutboxEntry::class), $this->clock->now()->modify(\sprintf('+%d seconds', $expectedDelay)), static::anything())
            ->willReturn(true);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->createService()->deliver($message));
    }

    /**
     * @return iterable<string, array{Response, int}>
     */
    public static function retryAfterCases(): iterable
    {
        yield 'rate-limit header is case-insensitive' => [new Response(429, ['retry-after' => '120']), 120];
        yield 'non-rate-limit uses the retry schedule' => [new Response(503, ['Retry-After' => '120']), 5];
    }

    /**
     * @return \Closure(string, ErrorClassification, OutboxEntry, \Closure(EndpointState): void): EndpointState
     */
    private static function placingAs(EndpointState $state): \Closure
    {
        return static function (string $webhookId, ErrorClassification $classification, OutboxEntry $entry, \Closure $placeFailedRow) use ($state): EndpointState {
            $placeFailedRow($state);

            return $state;
        };
    }

    /**
     * @return \Closure(string, OutboxEntry, \Closure(): void): void
     */
    private static function writingTheRow(): \Closure
    {
        return static function (string $webhookId, OutboxEntry $entry, \Closure $writeRow): void {
            $writeRow();
        };
    }

    private function queueGuzzleResponse(Response|\Exception $response): void
    {
        $this->guzzleMock->append($response);
    }

    /**
     * @return array{WebhookEventMessage, OutboxEntry}
     */
    private function prepareDelivery(Response|\Exception $response, int $executionCount = 1): array
    {
        $message = $this->createMessage();
        $entry = new OutboxEntry(
            webhookId: $message->getWebhookId(),
            webhookEventId: $message->getWebhookEventId(),
            sequence: 1,
            executionCount: $executionCount,
            deliveryStatus: 'running',
        );

        $this->appPayloadServiceHelper->expects($this->once())->method('createWebhookRequest')->willReturn($this->createWebhookRequest());
        $this->webhookOutboxStore->expects($this->once())->method('markRunning')
            ->with($message->getWebhookEventId())
            ->willReturn($entry);
        $this->queueGuzzleResponse($response);

        return [$message, $entry];
    }

    private function createService(
        bool $isAdminWorkerEnabled = false,
        string $failureStrategy = WebhookFailureStrategy::DisableOnThreshold->value,
    ): WebhookDeliveryService {
        $signingSecretResolver = static::createStub(WebhookSigningSecretResolver::class);
        $signingSecretResolver->method('resolve')->willReturnCallback(
            static fn (WebhookEventMessage $message): ?string => $message->getSecret()
        );

        return new WebhookDeliveryService(
            $this->webhookClient,
            $this->appPayloadServiceHelper,
            $signingSecretResolver,
            $this->webhookOutboxStore,
            $this->retryDelayCalculator,
            $this->bus,
            $this->webhookHealthService,
            $this->logger,
            $isAdminWorkerEnabled,
            $failureStrategy,
        );
    }

    /**
     * @param array<string, string> $webhookHeaders
     */
    private function createMessage(?string $webhookEventId = null, ?string $webhookId = null, array $webhookHeaders = ['X-Custom' => 'value']): WebhookEventMessage
    {
        return new WebhookEventMessage(
            webhookEventId: $webhookEventId ?? Uuid::randomHex(),
            payload: ['data' => 'test-payload'],
            appId: Uuid::randomHex(),
            webhookId: $webhookId ?? Uuid::randomHex(),
            shopwareVersion: '6.7.0',
            url: 'https://example.com/webhook',
            secret: 'test-secret',
            languageId: Uuid::randomHex(),
            userLocale: 'en-GB',
            webhookHeaders: $webhookHeaders,
            partitionKey: 'test-partition',
        );
    }

    private function createMessageWithoutApp(): WebhookEventMessage
    {
        return new WebhookEventMessage(
            webhookEventId: Uuid::randomHex(),
            payload: ['data' => 'test-payload'],
            appId: null,
            webhookId: Uuid::randomHex(),
            shopwareVersion: '6.7.0',
            url: 'https://example.com/webhook',
            secret: null,
            languageId: Uuid::randomHex(),
            userLocale: 'en-GB',
            webhookHeaders: [],
            partitionKey: 'test-partition',
        );
    }

    private function createWebhookRequest(): WebhookRequest
    {
        $body = json_encode(['data' => 'test-payload', 'timestamp' => self::FIXED_TIMESTAMP], \JSON_THROW_ON_ERROR);

        return new WebhookRequest(
            request: new Request('POST', 'https://example.com/webhook', ['Content-Type' => 'application/json'], $body),
            headers: ['Content-Type' => 'application/json'],
            body: $body,
            timestamp: self::FIXED_TIMESTAMP,
            options: ['connect_timeout' => 10, 'timeout' => 20],
        );
    }
}
