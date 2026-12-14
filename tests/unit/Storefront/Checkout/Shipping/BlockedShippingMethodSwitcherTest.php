<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Checkout\Shipping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError;
use Shopware\Core\Checkout\Shipping\SalesChannel\ShippingMethodRoute;
use Shopware\Core\Checkout\Shipping\SalesChannel\ShippingMethodRouteResponse;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Checkout\Cart\Error\ShippingMethodChangedError;
use Shopware\Storefront\Checkout\Shipping\BlockedShippingMethodSwitcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(BlockedShippingMethodSwitcher::class)]
class BlockedShippingMethodSwitcherTest extends TestCase
{
    private ShippingMethodCollection $shippingMethodCollection;

    private SalesChannelContext $salesChannelContext;

    private BlockedShippingMethodSwitcher $switcher;

    protected function setUp(): void
    {
        $this->shippingMethodCollection = new ShippingMethodCollection([
            (new ShippingMethodEntity())->assign([
                'id' => 'original-shipping-method-id',
                'name' => 'original-shipping-method-name',
                'translated' => ['name' => 'original-shipping-method-name'],
            ]),
            (new ShippingMethodEntity())->assign([
                'id' => 'any-other-shipping-method-id',
                'name' => 'any-other-shipping-method-name',
                'translated' => ['name' => 'any-other-shipping-method-name'],
            ]),
            (new ShippingMethodEntity())->assign([
                'id' => 'default-shipping-method-id',
                'name' => 'default-shipping-method-name',
                'translated' => ['name' => 'default-shipping-method-name'],
            ]),
        ]);

        $this->salesChannelContext = $this->getSalesChannelContext();
        $this->switcher = new BlockedShippingMethodSwitcher(
            $this->getShippingMethodRoute()
        );
    }

    public function testSwitchDoesNotSwitchWithNoErrors(): void
    {
        $errorCollection = $this->getErrorCollection();
        $newShippingMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('original-shipping-method-id', $newShippingMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );

        static::assertCount(0, $errorCollectionFiltered);
    }

    public function testSwitchBlockedOriginalSwitchToDefault(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
        ]);
        $newShippingMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('default-shipping-method-id', $newShippingMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(ShippingMethodChangedError::class, $error);
        static::assertSame([
            'oldShippingMethodId' => 'original-shipping-method-id',
            'oldShippingMethodName' => 'original-shipping-method-name',
            'newShippingMethodId' => 'default-shipping-method-id',
            'newShippingMethodName' => 'default-shipping-method-name',
            'reason' => 'Shipping method blocked',
        ], $error->getParameters());
    }

    public function testSwitchBlockedOriginalWithTranslatedName(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
        ]);

        $this->shippingMethodCollection->remove('any-other-shipping-method-id');
        $this->shippingMethodCollection->remove('default-shipping-method-id');
        $this->shippingMethodCollection->add((new ShippingMethodEntity())->assign([
            'id' => 'translated-shipping-method-id',
            'name' => null,
            'translated' => ['name' => 'translated-shipping-method-name'],
        ]));

        $newPaymentMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);
        static::assertSame('translated-shipping-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(ShippingMethodChangedError::class, $error);
        static::assertSame([
            'oldShippingMethodId' => 'original-shipping-method-id',
            'oldShippingMethodName' => 'original-shipping-method-name',
            'newShippingMethodId' => 'translated-shipping-method-id',
            'newShippingMethodName' => 'translated-shipping-method-name',
            'reason' => 'Shipping method blocked',
        ], $error->getParameters());
    }

    public function testSwitchBlockedOriginalAndDefaultSwitchToAnyOther(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
            ['id' => 'default-shipping-method-id', 'name' => 'default-shipping-method-name'],
        ]);
        $newShippingMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('any-other-shipping-method-id', $newShippingMethod->getId());

        static::assertCount(2, $errorCollection);
        static::assertInstanceOf(ShippingMethodBlockedError::class, $errorCollection->get('shipping-method-blocked-default-shipping-method-id'));
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(ShippingMethodChangedError::class, $error);
        static::assertSame([
            'oldShippingMethodId' => 'original-shipping-method-id',
            'oldShippingMethodName' => 'original-shipping-method-name',
            'newShippingMethodId' => 'any-other-shipping-method-id',
            'newShippingMethodName' => 'any-other-shipping-method-name',
            'reason' => 'Shipping method blocked',
        ], $error->getParameters());
    }

    public function testSwitchKeepsContextMethodWhenOnlyAnotherDeliveryMethodIsBlocked(): void
    {
        $shippingMethodRoute = $this->createMock(ShippingMethodRoute::class);
        $shippingMethodRoute->expects($this->never())->method('load');
        $switcher = new BlockedShippingMethodSwitcher($shippingMethodRoute);

        $errorCollection = $this->getErrorCollection([
            ['id' => 'any-other-shipping-method-id', 'name' => 'any-other-shipping-method-name'],
        ]);
        $newShippingMethod = $switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('original-shipping-method-id', $newShippingMethod->getId());
        static::assertCount(1, $errorCollection);
        static::assertInstanceOf(ShippingMethodBlockedError::class, $errorCollection->get('shipping-method-blocked-any-other-shipping-method-id'));
    }

    public function testSwitchBlockedOriginalAndNoDefaultSwitchToAnyOther(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
        ]);
        $salesChannelContext = $this->getSalesChannelContext(true);
        $newShippingMethod = $this->switcher->switch($errorCollection, $salesChannelContext);

        static::assertSame('any-other-shipping-method-id', $newShippingMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );

        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(ShippingMethodChangedError::class, $error);
        static::assertSame([
            'oldShippingMethodId' => 'original-shipping-method-id',
            'oldShippingMethodName' => 'original-shipping-method-name',
            'newShippingMethodId' => 'any-other-shipping-method-id',
            'newShippingMethodName' => 'any-other-shipping-method-name',
            'reason' => 'Shipping method blocked',
        ], $error->getParameters());
    }

    public function testSwitchWithProvidedShippingMethodsDoesNotLoadRoute(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
        ]);

        $shippingMethodRoute = $this->createMock(ShippingMethodRoute::class);
        $shippingMethodRoute
            ->expects($this->never())
            ->method('load');

        $switcher = new BlockedShippingMethodSwitcher($shippingMethodRoute);
        $anyOtherShippingMethod = $this->shippingMethodCollection->get('any-other-shipping-method-id');
        $defaultShippingMethod = $this->shippingMethodCollection->get('default-shipping-method-id');
        static::assertInstanceOf(ShippingMethodEntity::class, $anyOtherShippingMethod);
        static::assertInstanceOf(ShippingMethodEntity::class, $defaultShippingMethod);

        $newShippingMethod = $switcher->switch(
            $errorCollection,
            $this->salesChannelContext,
            new ShippingMethodCollection([
                $anyOtherShippingMethod,
                $defaultShippingMethod,
            ])
        );

        static::assertSame('default-shipping-method-id', $newShippingMethod->getId());

        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(ShippingMethodChangedError::class, $error);
        static::assertSame([
            'oldShippingMethodId' => 'original-shipping-method-id',
            'oldShippingMethodName' => 'original-shipping-method-name',
            'newShippingMethodId' => 'default-shipping-method-id',
            'newShippingMethodName' => 'default-shipping-method-name',
            'reason' => 'Shipping method blocked',
        ], $error->getParameters());
    }

    public function testSwitchBlockedOriginalAndDefaultAndAnyOtherDoesNotSwitch(): void
    {
        $switcher = new BlockedShippingMethodSwitcher(
            $this->getShippingMethodRoute(true)
        );
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
            ['id' => 'default-shipping-method-id', 'name' => 'default-shipping-method-name'],
        ]);
        $newShippingMethod = $switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('original-shipping-method-id', $newShippingMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );

        static::assertCount(0, $errorCollectionFiltered);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testSwitchBlockedOriginalToMethodWithSameName(): void
    {
        $this->shippingMethodCollection->remove('any-other-shipping-method-id');
        $this->shippingMethodCollection->remove('default-shipping-method-id');
        $this->shippingMethodCollection->add((new ShippingMethodEntity())->assign([
            'id' => 'same-name-shipping-method-id',
            'name' => 'original-shipping-method-name',
            'translated' => ['name' => 'original-shipping-method-name'],
        ]));

        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
        ]);
        $newShippingMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('same-name-shipping-method-id', $newShippingMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof ShippingMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(ShippingMethodChangedError::class, $error);
        static::assertSame([
            'oldShippingMethodId' => 'original-shipping-method-id',
            'oldShippingMethodName' => 'original-shipping-method-name',
            'newShippingMethodId' => 'same-name-shipping-method-id',
            'newShippingMethodName' => 'original-shipping-method-name',
            'reason' => 'Shipping method blocked',
        ], $error->getParameters());
    }

    /**
     * @deprecated tag:v6.8.0 - remove together with the name fallback, the blocked error always carries the id
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testSwitchBlockedErrorWithoutIdBlocksByName(): void
    {
        $errorCollection = new ErrorCollection();
        $errorCollection->add(new ShippingMethodBlockedError(
            name: 'original-shipping-method-name',
            reason: 'Shipping method blocked',
        ));
        $errorCollection->add(new ShippingMethodBlockedError(
            name: 'default-shipping-method-name',
            reason: 'Shipping method blocked',
        ));

        $newShippingMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('any-other-shipping-method-id', $newShippingMethod->getId());
    }

    /**
     * @deprecated tag:v6.8.0 - remove together with the name fallback, the blocked error always carries the id
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testSwitchBlockedErrorWithoutIdSwitchesContextMethodWithoutNameInCurrentLanguage(): void
    {
        $contextShippingMethod = $this->shippingMethodCollection->get('original-shipping-method-id');
        static::assertInstanceOf(ShippingMethodEntity::class, $contextShippingMethod);
        $contextShippingMethod->assign(['name' => null]);

        $errorCollection = new ErrorCollection();
        $errorCollection->add(new ShippingMethodBlockedError(
            name: 'original-shipping-method-name',
            reason: 'Shipping method blocked',
        ));

        $newShippingMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('default-shipping-method-id', $newShippingMethod->getId());
    }

    public function callbackLoadShippingMethods(Request $request, SalesChannelContext $context, Criteria $criteria): ShippingMethodRouteResponse
    {
        $shippingMethodResponse = $this->createMock(ShippingMethodRouteResponse::class);
        $shippingMethodResponse
            ->expects($this->once())
            ->method('getShippingMethods')
            ->willReturn($this->shippingMethodCollection);

        return $shippingMethodResponse;
    }

    public function callbackLoadShippingMethodsForAllBlocked(Request $request, SalesChannelContext $context, Criteria $criteria): ShippingMethodRouteResponse
    {
        $shippingMethodResponse = $this->createMock(ShippingMethodRouteResponse::class);
        $shippingMethodResponse
            ->expects($this->once())
            ->method('getShippingMethods')
            ->willReturn(new ShippingMethodCollection());

        return $shippingMethodResponse;
    }

    public function testOnlyAvailableFlagIsSet(): void
    {
        $shippingMethod = $this->shippingMethodCollection->get('original-shipping-method-id');
        $errors = $this->getErrorCollection([
            ['id' => 'original-shipping-method-id', 'name' => 'original-shipping-method-name'],
        ]);

        $context = Generator::generateSalesChannelContext(shippingMethod: $shippingMethod);

        $shippingMethodRoute = $this->createMock(ShippingMethodRoute::class);
        $shippingMethodRoute
            ->expects($this->once())
            ->method('load')
            ->with(
                static::equalTo(new Request(['onlyAvailable' => true])),
                $context,
                static::isInstanceOf(Criteria::class)
            );

        $switcher = new BlockedShippingMethodSwitcher($shippingMethodRoute);
        $switcher->switch($errors, $context);
    }

    /**
     * @param list<array{id: string, name: string}> $blockedShippingMethods
     */
    private function getErrorCollection(array $blockedShippingMethods = []): ErrorCollection
    {
        $errorCollection = new ErrorCollection();

        foreach ($blockedShippingMethods as $method) {
            $errorCollection->add(new ShippingMethodBlockedError(
                id: $method['id'],
                name: $method['name'],
                reason: 'Shipping method blocked'
            ));
        }

        return $errorCollection;
    }

    private function getSalesChannelContext(bool $dontReturnDefaultShippingMethod = false): SalesChannelContext
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(TestDefaults::SALES_CHANNEL);
        $salesChannel->setLanguageId(Defaults::LANGUAGE_SYSTEM);
        if ($dontReturnDefaultShippingMethod) {
            $salesChannel->setShippingMethodId('not-a-valid-id');
        } else {
            $salesChannel->setShippingMethodId('default-shipping-method-id');
        }

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannel')->willReturn($salesChannel);
        $salesChannelContext->method('getContext')->willReturn(Context::createDefaultContext());
        $salesChannelContext->method('getShippingMethod')->willReturn($this->shippingMethodCollection->get('original-shipping-method-id'));

        return $salesChannelContext;
    }

    private function getShippingMethodRoute(bool $dontReturnAnyOtherShippingMethod = false): ShippingMethodRoute
    {
        $shippingMethodRoute = static::createStub(ShippingMethodRoute::class);

        if ($dontReturnAnyOtherShippingMethod) {
            $shippingMethodRoute
                ->method('load')
                ->willReturnCallback($this->callbackLoadShippingMethodsForAllBlocked(...));
        } else {
            $shippingMethodRoute
                ->method('load')
                ->willReturnCallback($this->callbackLoadShippingMethods(...));
        }

        return $shippingMethodRoute;
    }
}
