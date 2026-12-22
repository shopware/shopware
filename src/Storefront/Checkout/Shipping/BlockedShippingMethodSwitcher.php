<?php declare(strict_types=1);

namespace Shopware\Storefront\Checkout\Shipping;

use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError;
use Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Checkout\Cart\Error\ShippingMethodChangedError;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal Only to be used by the Storefront
 */
#[Package('checkout')]
class BlockedShippingMethodSwitcher
{
    public function __construct(private readonly AbstractShippingMethodRoute $shippingMethodRoute)
    {
    }

    public function switch(
        ErrorCollection $errors,
        SalesChannelContext $salesChannelContext,
        ?ShippingMethodCollection $shippingMethods = null
    ): ShippingMethodEntity {
        $originalShippingMethod = $salesChannelContext->getShippingMethod();
        if (!$this->isContextShippingMethodBlocked($errors, $salesChannelContext)) {
            return $originalShippingMethod;
        }

        $shippingMethod = $this->getShippingMethodToChangeTo(
            $errors,
            $salesChannelContext,
            $shippingMethods ?? $this->shippingMethodRoute->load(
                new Request(['onlyAvailable' => true]),
                $salesChannelContext,
                new Criteria(),
            )->getShippingMethods(),
        );
        if ($shippingMethod === null) {
            return $originalShippingMethod;
        }

        $this->addNoticeToCart($errors, $shippingMethod, $originalShippingMethod);

        return $shippingMethod;
    }

    public function isContextShippingMethodBlocked(ErrorCollection $errors, SalesChannelContext $salesChannelContext): bool
    {
        $contextShippingMethod = $salesChannelContext->getShippingMethod();
        foreach ($errors as $error) {
            if ($this->blocksContextShippingMethod($error, $contextShippingMethod)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @phpstan-assert-if-true ShippingMethodBlockedError $error
     */
    private function blocksContextShippingMethod(Error $error, ShippingMethodEntity $contextShippingMethod): bool
    {
        if (!$error instanceof ShippingMethodBlockedError) {
            return false;
        }

        // @deprecated tag:v6.8.0 - remove together with the name fallback in the lookup, the error always carries the id
        if ($error->getShippingMethodId() === null) {
            return true;
        }

        return $error->getShippingMethodId() === $contextShippingMethod->getId();
    }

    private function getShippingMethodToChangeTo(
        ErrorCollection $errors,
        SalesChannelContext $salesChannelContext,
        ShippingMethodCollection $shippingMethods
    ): ?ShippingMethodEntity {
        $blocked = $this->getBlockedShippingMethodLookup($errors);

        $defaultShippingMethod = $shippingMethods->get($salesChannelContext->getSalesChannel()->getShippingMethodId());
        if ($defaultShippingMethod !== null && !$this->isBlocked($defaultShippingMethod, $blocked)) {
            return $defaultShippingMethod;
        }

        foreach ($shippingMethods as $shippingMethod) {
            if (!$this->isBlocked($shippingMethod, $blocked)) {
                return $shippingMethod;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function getBlockedShippingMethodLookup(ErrorCollection $errors): array
    {
        // @deprecated tag:v6.8.0 - remove the name fallback, the error always carries the id
        return \array_flip($errors->fmap(static fn (Error $error): ?string => $error instanceof ShippingMethodBlockedError ? ($error->getShippingMethodId() ?? $error->getName()) : null));
    }

    /**
     * @param array<string, string> $blocked
     */
    private function isBlocked(ShippingMethodEntity $shippingMethod, array $blocked): bool
    {
        if (isset($blocked[$shippingMethod->getId()])) {
            return true;
        }

        // @deprecated tag:v6.8.0 - remove the name check together with the name fallback in the lookup
        $name = $shippingMethod->getName();

        return $name !== null && isset($blocked[$name]);
    }

    private function addNoticeToCart(ErrorCollection $cartErrors, ShippingMethodEntity $shippingMethod, ShippingMethodEntity $contextShippingMethod): void
    {
        $newShippingMethodName = $shippingMethod->getTranslation('name');
        if ($newShippingMethodName === null) {
            return;
        }

        foreach ($cartErrors as $error) {
            if (!$this->blocksContextShippingMethod($error, $contextShippingMethod)) {
                continue;
            }

            // Exchange cart blocked warning with notice
            $cartErrors->remove($error->getId());
            $cartErrors->add(new ShippingMethodChangedError(
                oldShippingMethodId: $error->getShippingMethodId(),
                oldShippingMethodName: $error->getName(),
                newShippingMethodId: $shippingMethod->getId(),
                newShippingMethodName: $newShippingMethodName,
                reason: $error->getReason(),
            ));
        }
    }
}
