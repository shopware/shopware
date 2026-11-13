<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Recovery;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\CallableClass;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Util\RecoveryTokenHasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Maintenance\User\Service\UserProvisioner;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryCollection;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;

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
     * @var EntityRepository<UserRecoveryCollection>
     */
    private EntityRepository $userRecoveryRepo;

    /**
     * @var EntityRepository<UserCollection>
     */
    private EntityRepository $userRepo;

    private Context $context;

    private RecoveryTokenHasher $hasher;

    protected function setUp(): void
    {
        $container = static::getContainer();
        $this->userRepo = $container->get('user.repository');
        $this->userRecoveryRepo = $container->get('user_recovery.repository');
        $this->userRecoveryService = $container->get(UserRecoveryService::class);
        $this->hasher = $container->get(RecoveryTokenHasher::class);
        $this->context = Context::createDefaultContext();
    }

    public function testGenerateUserRecoveryWithNotExistingSalesChannelLanguage(): void
    {
        $this->createRecovery(self::VALID_EMAIL);

        $this->context->assign([
            'languageIdChain' => [Uuid::randomHex()],
        ]);

        $eventDispatched = false;
        EventHookDispatcher::fromContainer(static::getContainer())->on(UserRecoveryRequestEvent::EVENT_NAME, static function (UserRecoveryRequestEvent $event) use (&$eventDispatched): void {
            $eventDispatched = true;
        });

        $this->userRecoveryService->generateUserRecovery(self::VALID_EMAIL, $this->context);

        static::assertTrue($eventDispatched);
    }

    public function testGenerateUserRecoveryWithExistingUser(): void
    {
        $this->createRecovery(self::VALID_EMAIL);

        $userRecovery = $this->userRecoveryRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserRecoveryEntity::class, $userRecovery);
    }

    public function testGenerateUserRecoveryWithoutExistingUser(): void
    {
        $this->userRecoveryService->generateUserRecovery('foo@bar.com', $this->context);

        $userRecovery = $this->userRecoveryRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertNull($userRecovery);
    }

    #[DataProvider('dataProviderTestCheckHash')]
    public function testCheckHash(\DateInterval $timeInterval, string $hash, bool $expectedResult): void
    {
        $user = $this->userRepo->search(new Criteria(), $this->context)->getEntities()->first();

        static::assertInstanceOf(UserEntity::class, $user);

        $createdTime = (new \DateTime())->sub($timeInterval);

        $userId = $user->getId();
        $creatData = [
            'createdAt' => $createdTime,
            // @deprecated tag:v6.8.0 - seed the digest only
            'hash' => Feature::isActive('v6.8.0.0') ? $this->hasher->hash(UserRecoveryDefinition::ENTITY_NAME, $hash) : $hash,
            'userId' => $userId,
        ];

        $this->userRecoveryRepo->create([$creatData], $this->context);

        static::assertSame($expectedResult, $this->userRecoveryService->checkHash($hash, $this->context));
    }

    /**
     * @return array<array<int, \DateInterval|string|bool>>
     */
    public static function dataProviderTestCheckHash(): array
    {
        return [
            [
                new \DateInterval('PT0H'),
                Random::getAlphanumericString(32),
                true,
            ],
            [
                new \DateInterval('PT3H'),
                Random::getAlphanumericString(32),
                false,
            ],
            [
                new \DateInterval('PT1H'),
                Random::getAlphanumericString(32),
                true,
            ],
            [
                new \DateInterval('PT1H58M'),
                Random::getAlphanumericString(32),
                true,
            ],
            [
                new \DateInterval('PT2H'),
                Random::getAlphanumericString(32),
                false,
            ],
            [
                new \DateInterval('PT2H1M'),
                Random::getAlphanumericString(32),
                false,
            ],
        ];
    }

    public function testStoredHashIsNotTheMailedToken(): void
    {
        Feature::skipTestIfInActive('v6.8.0.0', $this);

        $token = $this->createRecovery(self::VALID_EMAIL);

        $recovery = $this->userRecoveryRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserRecoveryEntity::class, $recovery);

        static::assertNotSame($token, $recovery->getHash());
        static::assertSame($this->hasher->hash(UserRecoveryDefinition::ENTITY_NAME, $token), $recovery->getHash());
    }

    /**
     * @deprecated tag:v6.8.0 - Removed with the plaintext storage of user recovery tokens
     */
    public function testStoredHashIsTheMailedTokenBeforeV68(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $token = $this->createRecovery(self::VALID_EMAIL);

        $recovery = $this->userRecoveryRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserRecoveryEntity::class, $recovery);

        static::assertSame($token, $recovery->getHash());
    }

    public function testPlaintextRowIsNotRedeemable(): void
    {
        Feature::skipTestIfInActive('v6.8.0.0', $this);

        $token = $this->createPlaintextRow();

        static::assertFalse($this->userRecoveryService->checkHash($token, $this->context));
        static::assertNull($this->userRecoveryService->getUserByHash($token, $this->context));
    }

    /**
     * @deprecated tag:v6.8.0 - Removed with the plaintext storage of user recovery tokens
     */
    public function testPlaintextRowIsRedeemableBeforeV68(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $token = $this->createPlaintextRow();

        static::assertTrue($this->userRecoveryService->checkHash($token, $this->context));
        static::assertInstanceOf(UserEntity::class, $this->userRecoveryService->getUserByHash($token, $this->context));
    }

    public function testUpdatePassword(): void
    {
        $hash = $this->createRecovery(self::VALID_EMAIL);

        $user = $this->userRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);

        $passwordBefore = $user->getPassword();

        $this->userRecoveryService->updatePassword($hash, 'newPassword', $this->context);

        $userAfter = $this->userRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $userAfter);

        $passwordAfter = $userAfter->getPassword();

        static::assertNotSame($passwordBefore, $passwordAfter);
    }

    public function testGetUserByHash(): void
    {
        $hash = $this->createRecovery(self::VALID_EMAIL);

        $invalid = $this->userRecoveryService->getUserByHash('invalid', $this->context);
        static::assertNull($invalid);

        $valid = $this->userRecoveryService->getUserByHash($hash, $this->context);
        static::assertInstanceOf(UserEntity::class, $valid);
        static::assertSame(self::VALID_EMAIL, $valid->getEmail());
    }

    public function testReEvaluateRules(): void
    {
        $validator = new RuleValidator();
        EventHookDispatcher::fromContainer(static::getContainer())->on(UserRecoveryRequestEvent::EVENT_NAME, $validator);

        $this->userRecoveryService->generateUserRecovery(
            self::VALID_EMAIL,
            Context::createDefaultContext()
        );

        static::assertInstanceOf(UserRecoveryRequestEvent::class, $validator->event);
        static::assertNotCount(0, $validator->event->getContext()->getRuleIds());
    }

    /**
     * @return string the plaintext token taken from the mailed reset URL
     */
    private function createRecovery(string $email): string
    {
        $resetUrl = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(UserRecoveryRequestEvent::EVENT_NAME, static function (UserRecoveryRequestEvent $event) use (&$resetUrl): void {
            $resetUrl = $event->getResetUrl();
        });

        $this->userRecoveryService->generateUserRecovery(
            $email,
            Context::createDefaultContext()
        );

        static::assertIsString($resetUrl);
        $tokenStart = strrpos($resetUrl, '/');
        static::assertIsInt($tokenStart);

        return substr($resetUrl, $tokenStart + 1);
    }

    /**
     * @return string the token written to the row as project code would before 6.8
     */
    private function createPlaintextRow(): string
    {
        $user = $this->userRepo->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);

        $token = Random::getAlphanumericString(32);
        $this->userRecoveryRepo->create([[
            'hash' => $token,
            'userId' => $user->getId(),
        ]], $this->context);

        return $token;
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
