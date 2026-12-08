<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Payload;

use GuzzleHttp\Psr7\Request;
use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Api\Serializer\JsonEntityEncoder;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\Hmac\Guzzle\AuthMiddleware;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\InAppPurchase;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Webhook\Service\WebhookRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal only for use by the app-system
 */
#[Package('framework')]
class AppPayloadServiceHelper
{
    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $definitionRegistry,
        private readonly JsonEntityEncoder $entityEncoder,
        private readonly ShopIdProvider $shopIdProvider,
        private readonly InAppPurchase $inAppPurchase,
        private readonly string $shopUrl,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws ShopIdChangeSuggestedException
     */
    public function buildSource(string $appVersion, string $appName): Source
    {
        return new Source(
            $this->shopUrl,
            $this->shopIdProvider->getShopId()->id,
            $appVersion,
            $this->inAppPurchase->getJWTByExtension($appName),
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $webhookHeaders
     */
    public function createWebhookRequest(
        array $payload,
        string $url,
        string $shopwareVersion,
        int $connectionTimeout,
        int $requestTimeout,
        ?string $secret = null,
        ?string $languageId = null,
        ?string $userLocale = null,
        array $webhookHeaders = [],
    ): WebhookRequest {
        $timestamp = $this->clock->now()->getTimestamp();

        $payload['timestamp'] = $timestamp;

        $jsonPayload = json_encode($payload, \JSON_THROW_ON_ERROR);

        $headers = array_merge(
            [
                'Content-Type' => 'application/json',
                'sw-version' => $shopwareVersion,
            ],
            $webhookHeaders
        );

        if ($languageId !== null && $userLocale !== null) {
            $headers[AuthMiddleware::SHOPWARE_CONTEXT_LANGUAGE] = $languageId;
            $headers[AuthMiddleware::SHOPWARE_USER_LANGUAGE] = $userLocale;
        }

        $request = new Request(
            'POST',
            $url,
            $headers,
            $jsonPayload
        );

        $options = [
            'connect_timeout' => $connectionTimeout,
            'timeout' => $requestTimeout,
        ];

        if ($secret !== null) {
            $options[AuthMiddleware::APP_REQUEST_TYPE] = [AuthMiddleware::APP_SECRET => $secret];
        }

        return new WebhookRequest(
            $request,
            $headers,
            $jsonPayload,
            $timestamp,
            $options,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function encode(SourcedPayloadInterface $payload): array
    {
        $array = $payload->jsonSerialize();

        foreach ($array as $propertyName => $property) {
            if ($property instanceof SalesChannelContext) {
                $array[$propertyName] = $this->encodeSalesChannelContext($property);
            } elseif ($property instanceof Entity) {
                $array[$propertyName] = $this->encodeEntity($property);
            } elseif ($property instanceof RequestDataBag) {
                $array[$propertyName] = $property->all();
            }
        }

        return $array;
    }

    /**
     * @param array{timeout?: int} $additionalOptions
     */
    public function createRequestOptions(
        SourcedPayloadInterface $payload,
        AppEntity $app,
        Context $context,
        array $additionalOptions = []
    ): AppPayloadStruct {
        if (!$app->getAppSecret()) {
            throw AppException::registrationFailed($app->getName(), 'App secret is missing');
        }

        $defaultOptions = [
            AuthMiddleware::APP_REQUEST_CONTEXT => $context,
            AuthMiddleware::APP_REQUEST_TYPE => [
                AuthMiddleware::APP_SECRET => $app->getAppSecret(),
                AuthMiddleware::VALIDATED_RESPONSE => true,
            ],
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $this->buildPayload($payload, $app),
        ];

        return new AppPayloadStruct(\array_merge($defaultOptions, $additionalOptions));
    }

    private function buildPayload(SourcedPayloadInterface $payload, AppEntity $app): string
    {
        $payload->setSource($this->buildSource($app->getVersion(), $app->getName()));
        $encoded = $this->encode($payload);

        return \json_encode($encoded, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function encodeEntity(Entity $entity): array
    {
        $definition = $this->definitionRegistry->getByEntityName($entity->getApiAlias());

        return $this->entityEncoder->encode(
            new Criteria(),
            $definition,
            $entity,
            '/api'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function encodeSalesChannelContext(SalesChannelContext $salesChannelContext): array
    {
        $array = $salesChannelContext->jsonSerialize();

        foreach ($array as $propertyName => $property) {
            if ($property instanceof Entity) {
                $array[$propertyName] = $this->encodeEntity($property);
            }
        }

        // explicit signal for apps, so they need not rely on how the context states serialize; absent outside test checkouts
        if ($salesChannelContext->hasState(CheckoutTestMode::STATE)) {
            $array[CheckoutTestMode::APP_SIGNAL] = true;
        }

        return $array;
    }
}
