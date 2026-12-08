<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\Aggregate\OrderTransaction;

use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCapture\OrderTransactionCaptureCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCustomFieldsTrait;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\Framework\Deprecation\BCChange\ParameterTypeWidening;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeWidening;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

/**
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class OrderTransactionEntity extends Entity
{
    use EntityCustomFieldsTrait;
    use EntityIdTrait;

    protected string $orderId;

    protected string $orderVersionId;

    protected ?string $identifier = null;

    protected string $paymentMethodId;

    protected CalculatedPrice $amount;

    /**
     * @var array<string, scalar|array<array-key, mixed>|null>|null
     */
    protected ?array $payload = null;

    protected ?PaymentMethodEntity $paymentMethod = null;

    protected ?OrderEntity $order = null;

    protected ?StateMachineStateEntity $stateMachineState = null;

    protected string $stateId;

    protected ?OrderTransactionCaptureCollection $captures = null;

    protected ?OrderEntity $primaryOrder = null;

    /**
     * @var array<string, mixed>|null
     */
    protected ?array $validationData = null;

    public function getOrderId(): string
    {
        return $this->orderId;
    }

    public function setOrderId(string $orderId): void
    {
        $this->orderId = $orderId;
    }

    public function getPaymentMethodId(): string
    {
        return $this->paymentMethodId;
    }

    public function setPaymentMethodId(string $paymentMethodId): void
    {
        $this->paymentMethodId = $paymentMethodId;
    }

    public function getAmount(): CalculatedPrice
    {
        return $this->amount;
    }

    public function setAmount(CalculatedPrice $amount): void
    {
        $this->amount = $amount;
    }

    public function getPaymentMethod(): ?PaymentMethodEntity
    {
        return $this->paymentMethod;
    }

    public function setPaymentMethod(PaymentMethodEntity $paymentMethod): void
    {
        $this->paymentMethod = $paymentMethod;
    }

    public function getOrder(): ?OrderEntity
    {
        return $this->order;
    }

    public function setOrder(OrderEntity $order): void
    {
        $this->order = $order;
    }

    public function getStateMachineState(): ?StateMachineStateEntity
    {
        return $this->stateMachineState;
    }

    public function setStateMachineState(StateMachineStateEntity $stateMachineState): void
    {
        $this->stateMachineState = $stateMachineState;
    }

    public function getStateId(): string
    {
        return $this->stateId;
    }

    public function setStateId(string $stateId): void
    {
        $this->stateId = $stateId;
    }

    public function getCaptures(): ?OrderTransactionCaptureCollection
    {
        return $this->captures;
    }

    public function setCaptures(OrderTransactionCaptureCollection $captures): void
    {
        $this->captures = $captures;
    }

    public function getOrderVersionId(): string
    {
        return $this->orderVersionId;
    }

    public function setOrderVersionId(string $orderVersionId): void
    {
        $this->orderVersionId = $orderVersionId;
    }

    public function getIdentifier(): ?string
    {
        return $this->identifier;
    }

    public function setIdentifier(?string $identifier): void
    {
        $this->identifier = $identifier;
    }

    /**
     * @return array<string, mixed>
     */
    #[ReturnTypeWidening(version: 'v6.8.0', newType: '?array')]
    public function getValidationData(): array
    {
        /** @deprecated tag:v6.8.0 - Remove the fallback when the return type becomes nullable. */
        return $this->validationData ?? [];
    }

    /**
     * @param array<string, mixed> $validationData
     */
    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'validationData', newType: '?array')]
    public function setValidationData(array $validationData): void
    {
        $this->validationData = $validationData;
    }

    public function getPrimaryOrder(): ?OrderEntity
    {
        return $this->primaryOrder;
    }

    public function setPrimaryOrder(?OrderEntity $primaryOrder): void
    {
        $this->primaryOrder = $primaryOrder;
    }

    /**
     * @return array<string, scalar|array<array-key, mixed>|null>
     */
    #[ReturnTypeWidening(version: 'v6.8.0', newType: '?array')]
    public function getPayload(): array
    {
        /** @deprecated tag:v6.8.0 - Remove the fallback when the return type becomes nullable. */
        return $this->payload ?? [];
    }

    /**
     * @param array<string, scalar|array<array-key, mixed>|null> $payload
     */
    #[ParameterTypeWidening(version: 'v6.8.0', parameterName: 'payload', newType: '?array')]
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }
}
