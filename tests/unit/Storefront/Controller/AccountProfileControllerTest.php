<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractChangeCustomerProfileRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractChangeEmailRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractDeleteCustomerRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\ChangePasswordRoute;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\AccountProfileController;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Page\Account\Overview\AccountOverviewPageLoader;
use Shopware\Storefront\Page\Account\Profile\AccountProfilePage;
use Shopware\Storefront\Page\Account\Profile\AccountProfilePageLoader;
use Shopware\Tests\Unit\Storefront\Controller\Stub\AccountProfileControllerStub;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AccountProfileController::class)]
class AccountProfileControllerTest extends TestCase
{
    private AccountProfilePageLoader&Stub $profilePageLoader;

    private AbstractChangeCustomerProfileRoute&Stub $changeCustomerProfileRoute;

    private ChangePasswordRoute&Stub $changePasswordRoute;

    private AccountProfileControllerStub $controller;

    protected function setUp(): void
    {
        $this->profilePageLoader = static::createStub(AccountProfilePageLoader::class);
        $this->changeCustomerProfileRoute = static::createStub(AbstractChangeCustomerProfileRoute::class);
        $this->changePasswordRoute = static::createStub(ChangePasswordRoute::class);

        $this->controller = new AccountProfileControllerStub(
            static::createStub(AccountOverviewPageLoader::class),
            $this->profilePageLoader,
            $this->changeCustomerProfileRoute,
            $this->changePasswordRoute,
            static::createStub(AbstractChangeEmailRoute::class),
            static::createStub(AbstractDeleteCustomerRoute::class),
            static::createStub(LoggerInterface::class),
        );
    }

    public function testProfileOverviewKeepsTheRedirectTarget(): void
    {
        $this->controller->profileOverview(
            new Request(['redirectTo' => 'frontend.checkout.confirm.page']),
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame('@Storefront/storefront/page/account/profile/index.html.twig', $this->controller->recorder()->renderStorefrontView);
        static::assertSame('frontend.checkout.confirm.page', $this->controller->recorder()->renderStorefrontParameters['redirectTo']);
    }

    public function testProfileOverviewRendersSubmittedProfileData(): void
    {
        $this->profilePageLoader->method('load')->willReturn(new AccountProfilePage());
        $submittedData = new RequestDataBag(['accountType' => 'business', 'company' => 'Shopware AG']);

        $request = new Request();
        $request->attributes->set('profileFormData', $submittedData);

        $this->controller->profileOverview($request, static::createStub(SalesChannelContext::class));

        static::assertSame('@Storefront/storefront/page/account/profile/index.html.twig', $this->controller->recorder()->renderStorefrontView);
        static::assertSame($submittedData, $this->controller->recorder()->renderStorefrontParameters['profileFormData']);
    }

    public function testSaveProfileWithDefaultRedirect(): void
    {
        $this->controller->saveProfile(
            new RequestDataBag(),
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request()
        );

        static::assertArrayHasKey('frontend.account.profile.page', $this->controller->recorder()->redirected);
        static::assertSame(['account.profileUpdateSuccess'], $this->controller->recorder()->flashBag[StorefrontController::SUCCESS]);
    }

    public function testSaveProfileReturnsToTheRedirectTarget(): void
    {
        $this->controller->saveProfile(
            new RequestDataBag(),
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request([], ['redirectTo' => 'frontend.checkout.confirm.page'])
        );

        static::assertArrayHasKey('frontend.checkout.confirm.page', $this->controller->recorder()->redirected);
    }

    public function testSaveProfileWithConstraintViolationForwardsSubmittedData(): void
    {
        $this->changeCustomerProfileRoute->method('change')->willThrowException(
            new ConstraintViolationException(new ConstraintViolationList(), [])
        );
        $submittedData = new RequestDataBag(['accountType' => 'business', 'company' => 'Shopware AG', 'vatIds' => ['DE123']]);

        $this->controller->saveProfile(
            $submittedData,
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request([], ['redirectTo' => 'frontend.checkout.confirm.page'])
        );

        static::assertSame('frontend.account.profile.page', $this->controller->recorder()->forwardToRoute);
        static::assertInstanceOf(ConstraintViolationException::class, $this->controller->recorder()->forwardToRouteAttributes['formViolations']);
        static::assertSame($submittedData, $this->controller->recorder()->forwardToRouteAttributes['profileFormData']);
        static::assertSame([], $this->controller->recorder()->redirected);
    }

    public function testSavePasswordWithMissingPasswordParam(): void
    {
        $this->expectExceptionObject(RoutingException::missingRequestParameter('password'));

        $this->controller->savePassword(
            new RequestDataBag(),
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request()
        );
    }

    public function testSavePasswordWithConstraintViolation(): void
    {
        $this->changePasswordRoute->method('change')->willThrowException(
            new ConstraintViolationException(new ConstraintViolationList(), [])
        );

        $this->controller->savePassword(
            $this->passwordDataBag(),
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request()
        );

        static::assertSame('frontend.account.profile.page', $this->controller->recorder()->forwardToRoute);
        static::assertTrue($this->controller->recorder()->forwardToRouteAttributes['passwordFormViolation']);
        static::assertInstanceOf(ConstraintViolationException::class, $this->controller->recorder()->forwardToRouteAttributes['formViolations']);
        static::assertSame(['account.passwordChangeNoSuccess'], $this->controller->recorder()->flashBag[StorefrontController::DANGER]);
    }

    public function testThrottledPasswordCheckShowsRetryMessage(): void
    {
        $this->changePasswordRoute->method('change')->willThrowException(new RateLimitExceededException(time() + 60));
        $this->controller->savePassword($this->passwordDataBag(), static::createStub(SalesChannelContext::class), new CustomerEntity(), new Request());

        static::assertSame(['error.rateLimitExceeded'], $this->controller->recorder()->flashBag[StorefrontController::INFO]);
        static::assertArrayHasKey('frontend.account.profile.page', $this->controller->recorder()->redirected);
    }

    public function testSavePasswordWithDefaultRedirect(): void
    {
        $this->controller->savePassword(
            $this->passwordDataBag(),
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request()
        );

        static::assertArrayHasKey('frontend.account.profile.page', $this->controller->recorder()->redirected);
        static::assertSame(['account.passwordChangeSuccess'], $this->controller->recorder()->flashBag[StorefrontController::SUCCESS]);
    }

    public function testSavePasswordWithCustomRedirect(): void
    {
        $this->controller->savePassword(
            $this->passwordDataBag(),
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request([], ['redirectTo' => 'frontend.home.page'])
        );

        static::assertArrayHasKey('frontend.home.page', $this->controller->recorder()->redirected);
    }

    public function testSavePasswordWithForwardToParam(): void
    {
        $this->controller->savePassword(
            $this->passwordDataBag(),
            static::createStub(SalesChannelContext::class),
            new CustomerEntity(),
            new Request([], ['forwardTo' => 'frontend.account.home.page'])
        );

        static::assertSame('frontend.account.home.page', $this->controller->recorder()->forwardToRoute);
    }

    private function passwordDataBag(): RequestDataBag
    {
        return new RequestDataBag(['password' => new RequestDataBag([
            'newPassword' => 'newPassword123',
            'newPasswordConfirm' => 'newPassword123',
            'password' => 'oldPassword',
        ])]);
    }
}
