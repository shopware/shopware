<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Checkout\Payment;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Payment\Cart\Error\PaymentMethodBlockedError;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Checkout\Cart\Error\PaymentMethodChangedError;
use Shopware\Storefront\Checkout\Payment\BlockedPaymentMethodSwitcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(BlockedPaymentMethodSwitcher::class)]
class BlockedPaymentMethodSwitcherTest extends TestCase
{
    private PaymentMethodCollection $paymentMethodCollection;

    private SalesChannelContext $salesChannelContext;

    private BlockedPaymentMethodSwitcher $switcher;

    protected function setUp(): void
    {
        $this->paymentMethodCollection = new PaymentMethodCollection([
            (new PaymentMethodEntity())->assign([
                'id' => 'original-payment-method-id',
                'name' => 'original-payment-method-name',
                'translated' => ['name' => 'original-payment-method-name'],
            ]),
            (new PaymentMethodEntity())->assign([
                'id' => 'any-other-payment-method-id',
                'name' => 'any-other-payment-method-name',
                'translated' => ['name' => 'any-other-payment-method-name'],
            ]),
            (new PaymentMethodEntity())->assign([
                'id' => 'default-payment-method-id',
                'name' => 'default-payment-method-name',
                'translated' => ['name' => 'default-payment-method-name'],
            ]),
        ]);

        $this->salesChannelContext = $this->getSalesChannelContext();
        $this->switcher = new BlockedPaymentMethodSwitcher(
            $this->getPaymentMethodRoute()
        );
    }

    public function testSwitchDoesNotSwitchWithNoErrors(): void
    {
        $errorCollection = $this->getErrorCollection();
        $newPaymentMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('original-payment-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );

        static::assertCount(0, $errorCollectionFiltered);
    }

    public function testSwitchBlockedOriginalSwitchToDefault(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
        ]);
        $newPaymentMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('default-payment-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(PaymentMethodChangedError::class, $error);
        static::assertSame([
            'oldPaymentMethodId' => 'original-payment-method-id',
            'oldPaymentMethodName' => 'original-payment-method-name',
            'newPaymentMethodId' => 'default-payment-method-id',
            'newPaymentMethodName' => 'default-payment-method-name',
            'reason' => 'Payment method blocked',
        ], $error->getParameters());
    }

    public function testSwitchBlockedOriginalWithTranslatedName(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
        ]);

        $this->paymentMethodCollection->remove('any-other-payment-method-id');
        $this->paymentMethodCollection->remove('default-payment-method-id');
        $this->paymentMethodCollection->add((new PaymentMethodEntity())->assign([
            'id' => 'translated-payment-method-id',
            'name' => null,
            'translated' => ['name' => 'translated-payment-method-name'],
        ]));

        $newPaymentMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);
        static::assertSame('translated-payment-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(PaymentMethodChangedError::class, $error);
        static::assertSame([
            'oldPaymentMethodId' => 'original-payment-method-id',
            'oldPaymentMethodName' => 'original-payment-method-name',
            'newPaymentMethodId' => 'translated-payment-method-id',
            'newPaymentMethodName' => 'translated-payment-method-name',
            'reason' => 'Payment method blocked',
        ], $error->getParameters());
    }

    public function testSwitchBlockedOriginalAndDefaultSwitchToAnyOther(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
            ['id' => 'default-payment-method-id', 'name' => 'default-payment-method-name'],
        ]);
        $newPaymentMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('any-other-payment-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );
        static::assertCount(2, $errorCollectionFiltered);

        $expectedParameters = [
            [
                'oldPaymentMethodId' => 'original-payment-method-id',
                'oldPaymentMethodName' => 'original-payment-method-name',
                'newPaymentMethodId' => 'any-other-payment-method-id',
                'newPaymentMethodName' => 'any-other-payment-method-name',
                'reason' => 'Payment method blocked',
            ],
            [
                'oldPaymentMethodId' => 'default-payment-method-id',
                'oldPaymentMethodName' => 'default-payment-method-name',
                'newPaymentMethodId' => 'any-other-payment-method-id',
                'newPaymentMethodName' => 'any-other-payment-method-name',
                'reason' => 'Payment method blocked',
            ],
        ];

        $i = 0;
        foreach ($errorCollectionFiltered as $error) {
            static::assertSame($error->getParameters(), $expectedParameters[$i]);
            ++$i;
        }
    }

    public function testSwitchBlockedOriginalAndNoDefaultSwitchToAnyOther(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
        ]);
        $salesChannelContext = $this->getSalesChannelContext(true);
        $newPaymentMethod = $this->switcher->switch($errorCollection, $salesChannelContext);

        static::assertSame('any-other-payment-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );

        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(PaymentMethodChangedError::class, $error);
        static::assertSame([
            'oldPaymentMethodId' => 'original-payment-method-id',
            'oldPaymentMethodName' => 'original-payment-method-name',
            'newPaymentMethodId' => 'any-other-payment-method-id',
            'newPaymentMethodName' => 'any-other-payment-method-name',
            'reason' => 'Payment method blocked',
        ], $error->getParameters());
    }

    public function testSwitchWithProvidedPaymentMethodsDoesNotLoadRoute(): void
    {
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
        ]);

        $paymentMethodRoute = $this->createMock(PaymentMethodRoute::class);
        $paymentMethodRoute
            ->expects($this->never())
            ->method('load');

        $switcher = new BlockedPaymentMethodSwitcher($paymentMethodRoute);
        $anyOtherPaymentMethod = $this->paymentMethodCollection->get('any-other-payment-method-id');
        $defaultPaymentMethod = $this->paymentMethodCollection->get('default-payment-method-id');
        static::assertInstanceOf(PaymentMethodEntity::class, $anyOtherPaymentMethod);
        static::assertInstanceOf(PaymentMethodEntity::class, $defaultPaymentMethod);

        $newPaymentMethod = $switcher->switch(
            $errorCollection,
            $this->salesChannelContext,
            new PaymentMethodCollection([
                $anyOtherPaymentMethod,
                $defaultPaymentMethod,
            ])
        );

        static::assertSame('default-payment-method-id', $newPaymentMethod->getId());

        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(PaymentMethodChangedError::class, $error);
        static::assertSame([
            'oldPaymentMethodId' => 'original-payment-method-id',
            'oldPaymentMethodName' => 'original-payment-method-name',
            'newPaymentMethodId' => 'default-payment-method-id',
            'newPaymentMethodName' => 'default-payment-method-name',
            'reason' => 'Payment method blocked',
        ], $error->getParameters());
    }

    public function testSwitchBlockedOriginalAndDefaultAndAnyOtherDoesNotSwitch(): void
    {
        $switcher = new BlockedPaymentMethodSwitcher(
            $this->getPaymentMethodRoute(true)
        );
        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
            ['id' => 'default-payment-method-id', 'name' => 'default-payment-method-name'],
        ]);
        $newPaymentMethod = $switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('original-payment-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );

        static::assertCount(0, $errorCollectionFiltered);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testSwitchBlockedOriginalToMethodWithSameName(): void
    {
        $this->paymentMethodCollection->remove('any-other-payment-method-id');
        $this->paymentMethodCollection->remove('default-payment-method-id');
        $this->paymentMethodCollection->add((new PaymentMethodEntity())->assign([
            'id' => 'same-name-payment-method-id',
            'name' => 'original-payment-method-name',
            'translated' => ['name' => 'original-payment-method-name'],
        ]));

        $errorCollection = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
        ]);
        $newPaymentMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('same-name-payment-method-id', $newPaymentMethod->getId());

        // Assert notices
        $errorCollectionFiltered = $errorCollection->filter(
            static fn ($error): bool => $error instanceof PaymentMethodChangedError
        );
        static::assertCount(1, $errorCollectionFiltered);
        $error = $errorCollectionFiltered->first();
        static::assertInstanceOf(PaymentMethodChangedError::class, $error);
        static::assertSame([
            'oldPaymentMethodId' => 'original-payment-method-id',
            'oldPaymentMethodName' => 'original-payment-method-name',
            'newPaymentMethodId' => 'same-name-payment-method-id',
            'newPaymentMethodName' => 'original-payment-method-name',
            'reason' => 'Payment method blocked',
        ], $error->getParameters());
    }

    /**
     * @deprecated tag:v6.8.0 - remove together with the name fallback, the blocked error always carries the id
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testSwitchBlockedErrorWithoutIdBlocksByName(): void
    {
        $errorCollection = new ErrorCollection();
        $errorCollection->add(new PaymentMethodBlockedError(
            name: 'original-payment-method-name',
            reason: 'Payment method blocked',
        ));
        $errorCollection->add(new PaymentMethodBlockedError(
            name: 'default-payment-method-name',
            reason: 'Payment method blocked',
        ));

        $newPaymentMethod = $this->switcher->switch($errorCollection, $this->salesChannelContext);

        static::assertSame('any-other-payment-method-id', $newPaymentMethod->getId());
    }

    public function testOnlyAvailableFlagIsSet(): void
    {
        $paymentMethod = $this->paymentMethodCollection->get('original-payment-method-id');
        $errors = $this->getErrorCollection([
            ['id' => 'original-payment-method-id', 'name' => 'original-payment-method-name'],
        ]);

        $context = Generator::generateSalesChannelContext(paymentMethod: $paymentMethod);

        $paymentMethodRoute = $this->createMock(PaymentMethodRoute::class);
        $paymentMethodRoute
            ->expects($this->once())
            ->method('load')
            ->with(
                static::equalTo(new Request(['onlyAvailable' => true])),
                $context,
                static::isInstanceOf(Criteria::class)
            );

        $switcher = new BlockedPaymentMethodSwitcher($paymentMethodRoute);
        $switcher->switch($errors, $context);
    }

    public function callbackLoadPaymentMethods(Request $request, SalesChannelContext $context, Criteria $criteria): PaymentMethodRouteResponse
    {
        $paymentMethodResponse = $this->createMock(PaymentMethodRouteResponse::class);
        $paymentMethodResponse
            ->expects($this->once())
            ->method('getPaymentMethods')
            ->willReturn($this->paymentMethodCollection);

        return $paymentMethodResponse;
    }

    private function callbackLoadPaymentMethodsForAllBlocked(): PaymentMethodRouteResponse
    {
        $paymentMethodResponse = $this->createMock(PaymentMethodRouteResponse::class);
        $paymentMethodResponse
            ->expects($this->once())
            ->method('getPaymentMethods')
            ->willReturn(new PaymentMethodCollection());

        return $paymentMethodResponse;
    }

    /**
     * @param list<array{id: string, name: string}> $blockedPaymentMethods
     */
    private function getErrorCollection(array $blockedPaymentMethods = []): ErrorCollection
    {
        $errorCollection = new ErrorCollection();

        foreach ($blockedPaymentMethods as $method) {
            $errorCollection->add(new PaymentMethodBlockedError(
                id: $method['id'],
                name: $method['name'],
                reason: 'Payment method blocked',
            ));
        }

        return $errorCollection;
    }

    private function getSalesChannelContext(bool $dontReturnDefaultPaymentMethod = false): SalesChannelContext
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(TestDefaults::SALES_CHANNEL);
        $salesChannel->setLanguageId(Defaults::LANGUAGE_SYSTEM);
        if ($dontReturnDefaultPaymentMethod) {
            $salesChannel->setPaymentMethodId('not-a-valid-id');
        } else {
            $salesChannel->setPaymentMethodId('default-payment-method-id');
        }

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannel')->willReturn($salesChannel);
        $salesChannelContext->method('getContext')->willReturn(Context::createDefaultContext());
        $salesChannelContext->method('getPaymentMethod')->willReturn($this->paymentMethodCollection->get('original-payment-method-id'));

        return $salesChannelContext;
    }

    private function getPaymentMethodRoute(bool $dontReturnAnyOtherPaymentMethod = false): PaymentMethodRoute
    {
        $paymentMethodRoute = static::createStub(PaymentMethodRoute::class);

        if ($dontReturnAnyOtherPaymentMethod) {
            $paymentMethodRoute
                ->method('load')
                ->willReturnCallback($this->callbackLoadPaymentMethodsForAllBlocked(...));
        } else {
            $paymentMethodRoute
                ->method('load')
                ->willReturnCallback($this->callbackLoadPaymentMethods(...));
        }

        return $paymentMethodRoute;
    }
}
