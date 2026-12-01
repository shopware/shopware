<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Recovery;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\CallableClass;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Maintenance\User\Service\UserProvisioner;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRecoveryServiceTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const VALID_EMAIL = UserProvisioner::USER_EMAIL_FALLBACK;

    private UserRecoveryService $userRecoveryService;

    /**
     * @var EntityRepository<UserCollection>
     */
    private EntityRepository $userRepo;

    private Context $context;

    protected function setUp(): void
    {
        $container = static::getContainer();
        $this->userRepo = $container->get('user.repository');
        $this->userRecoveryService = $container->get(UserRecoveryService::class);
        $this->context = Context::createDefaultContext();
    }

    public function testGenerateUserRecoveryWithNotExistingSalesChannelLanguage(): void
    {
        $this->createRecovery(self::VALID_EMAIL);

        $this->context->assign([
            'languageIdChain' => [Uuid::randomHex()],
        ]);

        $eventDispatched = false;
        $this->addEventListener(
            static::getContainer()->get('event_dispatcher'),
            UserRecoveryRequestEvent::EVENT_NAME,
            static function (UserRecoveryRequestEvent $event) use (&$eventDispatched): void {
                $eventDispatched = true;
            }
        );

        $this->userRecoveryService->generateUserRecovery(self::VALID_EMAIL, $this->context);

        static::assertTrue($eventDispatched);
    }

    public function testGenerateUserRecoveryWithExistingUserInUserScope(): void
    {
        $context = new Context(new AdminApiSource(null));
        $this->userRecoveryService->generateUserRecovery(self::VALID_EMAIL, $context);

        static::assertSame(Context::USER_SCOPE, $context->getScope());

        static::assertSame(1, $this->countRecoveries());
    }

    public function testGenerateUserRecoveryWithoutExistingUser(): void
    {
        static::assertNull($this->createRecovery('foo@bar.com'));
        static::assertSame(0, $this->countRecoveries());
    }

    #[DataProvider('tokenAgeProvider')]
    public function testCheckTokenAppliesTheValidityWindow(float $shareOfLifetime, bool $expectedResult): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);
        static::assertIsString($token);

        $lifetime = 1800;
        $age = (int) round($lifetime * $shareOfLifetime);

        // The token is not stored, so the row is aged in place instead of being re-seeded.
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_recovery SET created_at = DATE_SUB(created_at, INTERVAL :age SECOND)',
            ['age' => $age]
        );

        static::assertSame($expectedResult, $this->userRecoveryService->checkToken($token, $this->context));
    }

    /**
     * @return iterable<string, array{float, bool}>
     */
    public static function tokenAgeProvider(): iterable
    {
        yield 'just issued' => [0.0, true];
        yield 'half the window' => [0.5, true];
        yield 'just inside the window' => [0.99, true];
        yield 'exactly at expiry' => [1.0, false];
        yield 'past expiry' => [1.01, false];
        yield 'long past expiry' => [1.5, false];
    }

    public function testUpdatePassword(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);
        static::assertIsString($token);

        $user = $this->userRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);

        $passwordBefore = $user->getPassword();

        static::assertTrue($this->userRecoveryService->updatePassword($token, 'newPassword', $this->context));

        $userAfter = $this->userRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $userAfter);

        $passwordAfter = $userAfter->getPassword();

        static::assertNotSame($passwordBefore, $passwordAfter);
    }

    public function testIssuedTokenCanBeRedeemedAfterPasswordValidationFails(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);
        static::assertIsString($token);
        static::assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/D', $token);

        try {
            $this->userRecoveryService->updatePassword($token, 'x', $this->context);
            static::fail('Expected password validation to reject the update.');
        } catch (WriteException) {
            static::assertTrue($this->userRecoveryService->checkToken($token, $this->context));
        }

        static::assertTrue($this->userRecoveryService->updatePassword($token, 'newPassword', $this->context));
        static::assertFalse($this->userRecoveryService->updatePassword($token, 'anotherPassword', $this->context));
    }

    public function testAFailedPasswordWriteRollsBackTheRedemption(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);
        static::assertIsString($token);

        $passwordBefore = $this->currentPassword();

        // A password the policy rejects must leave both the account and the link untouched.
        try {
            $this->userRecoveryService->updatePassword($token, 'x', $this->context);
            static::fail('Expected password validation to reject the update.');
        } catch (WriteException) {
            // expected
        }

        static::assertSame($passwordBefore, $this->currentPassword());
        static::assertTrue($this->userRecoveryService->checkToken($token, $this->context));
        static::assertTrue($this->userRecoveryService->updatePassword($token, 'newPassword', $this->context));
        static::assertNotSame($passwordBefore, $this->currentPassword());
    }

    public function testGetRecoveryByToken(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);
        static::assertIsString($token);

        static::assertNull($this->userRecoveryService->getRecoveryByToken('invalid'));

        $recovery = $this->userRecoveryService->getRecoveryByToken($token);
        static::assertNotNull($recovery);
        static::assertSame(self::VALID_EMAIL, $recovery->getUser()->getEmail());
    }

    public function testReEvaluateRules(): void
    {
        $validator = new RuleValidator();
        $this->addEventListener(
            static::getContainer()->get('event_dispatcher'),
            UserRecoveryRequestEvent::EVENT_NAME,
            $validator
        );

        $this->userRecoveryService->generateUserRecovery(
            self::VALID_EMAIL,
            Context::createDefaultContext()
        );

        static::assertInstanceOf(UserRecoveryRequestEvent::class, $validator->event);
        static::assertNotCount(0, $validator->event->getContext()->getRuleIds());
    }

    private function currentPassword(): string
    {
        $user = $this->userRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);

        $password = $user->getPassword();
        static::assertIsString($password);

        return $password;
    }

    /**
     * Issues a recovery and returns the token from the dispatched event.
     *
     * The token is deliberately not retrievable from storage, so the event is the only source.
     */
    private function createRecovery(string $email, ?Context $context = null): ?string
    {
        $token = null;
        $this->addEventListener(
            static::getContainer()->get('event_dispatcher'),
            UserRecoveryRequestEvent::EVENT_NAME,
            static function (UserRecoveryRequestEvent $event) use (&$token): void {
                $token = basename($event->getResetUrl());
            },
            once: true
        );

        $this->userRecoveryService->generateUserRecovery($email, $context ?? Context::createDefaultContext());

        return $token;
    }

    private function countRecoveries(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM user_recovery');
    }
}

/**
 * @internal
 */
class RuleValidator extends CallableClass
{
    public ?UserRecoveryRequestEvent $event = null;

    public function __invoke(): void
    {
        $this->event = func_get_arg(0);
    }
}
