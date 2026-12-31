<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Sso\UserService;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Sso\SsoException;
use Shopware\Core\Framework\Sso\SsoUser\SsoUserService;
use Shopware\Core\Framework\Sso\TokenService\TokenResult;
use Shopware\Core\Framework\Sso\UserService\ExternalAuthUser;
use Shopware\Core\Framework\Sso\UserService\Token;
use Shopware\Core\Framework\Sso\UserService\UserService;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\Test\Assert\WriteViolations;
use Shopware\Tests\Integration\Core\Framework\Sso\Helper\FakeTokenGenerator;
use Shopware\Tests\Integration\Core\Framework\Sso\Helper\FakeUserInstaller;
use Shopware\Tests\Integration\Core\Framework\Sso\Helper\ValidUserServiceCreator;
use Shopware\Tests\Unit\Core\Framework\Sso\TokenService\_fixtures\JwksIds;
use Symfony\Component\Validator\Constraints\Length;

/**
 * @internal
 */
#[Package('framework')]
class UserServiceTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private UserService $userService;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = static::getContainer()->get(Connection::class);

        $this->userService = (new ValidUserServiceCreator('create'))->create(
            $this->connection,
            static::getContainer()->get('user.repository'),
        );
    }

    public function testGetAndUpdateUserByExternalTokenWithoutTokenUser(): void
    {
        $userId = Uuid::randomHex();
        $email = 'test@email.com';
        $subject = Uuid::randomHex();

        $fakeUserInstaller = new FakeUserInstaller($this->connection);
        $fakeUserInstaller->installBaseUserData($userId, $email);

        $idToken = (new FakeTokenGenerator())->setEmail($email)->setSubject($subject)->generate(JwksIds::KEY_ID_ONE);
        $token = Uuid::randomHex();
        $refreshToken = Uuid::randomHex();

        $tokenResult = TokenResult::createFromResponse(\json_encode([
            'id_token' => $idToken,
            'access_token' => $token,
            'refresh_token' => $refreshToken,
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'any',
        ], \JSON_THROW_ON_ERROR));

        $externalAuthUser = $this->userService->getAndUpdateUserByExternalToken($tokenResult);
        static::assertSame($userId, $externalAuthUser->userId);
        static::assertSame($refreshToken, $externalAuthUser->token?->refreshToken);
        static::assertSame($email, $externalAuthUser->email);

        // ensure data is created and updated
        $tokenUserData = $this->getTokenUserData($subject);
        static::assertIsArray($tokenUserData);
        static::assertArrayHasKey('token', $tokenUserData);
        static::assertArrayHasKey('user_sub', $tokenUserData);
        static::assertArrayHasKey('user_id', $tokenUserData);

        $tokenObject = $tokenUserData['token'];
        static::assertInstanceOf(Token::class, $tokenObject);

        static::assertSame($token, $tokenObject->token);
        static::assertSame($refreshToken, $tokenObject->refreshToken);
        static::assertSame($subject, $tokenUserData['user_sub']);
        static::assertSame($userId, Uuid::fromBytesToHex($tokenUserData['user_id']));

        // check user is activated
        $user = $this->getContainer()->get('user.repository')->search(new Criteria([$externalAuthUser->userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        static::assertTrue($user->getActive());
        static::assertSame('given_name', $user->getFirstName());
        static::assertSame('family_name', $user->getLastName());
        static::assertSame('preferred_username', $user->getUsername());
    }

    public function testFirstSsoLoginAcceptsInviteAndTakesNamesFromIdToken(): void
    {
        $email = 'invited@email.com';
        $this->inviteUser($email);

        $invitedUser = $this->getUserByEmail($email);
        static::assertFalse($invitedUser->getActive(), 'The invited user must stay inactive until the invite is accepted');

        $this->userService->getAndUpdateUserByExternalToken(
            $this->createTokenResult((new FakeTokenGenerator())->setEmail($email)->setSubject(Uuid::randomHex())),
        );

        $acceptedUser = $this->getUserByEmail($email);
        static::assertTrue($acceptedUser->getActive());
        static::assertSame('given_name', $acceptedUser->getFirstName(), 'The first name must come from the id token, not the invite placeholder');
        static::assertSame('family_name', $acceptedUser->getLastName(), 'The last name must come from the id token, not the invite placeholder');
        static::assertSame('preferred_username', $acceptedUser->getUsername());
    }

    public function testAcceptingInviteKeepsEmailAsUsernameWhenPreferredUsernameIsTaken(): void
    {
        $email = 'invited@email.com';
        (new FakeUserInstaller($this->connection))->installBaseUserData(Uuid::randomHex(), 'taken');
        $this->inviteUser($email);

        $this->userService->getAndUpdateUserByExternalToken(
            $this->createTokenResult((new FakeTokenGenerator())->setEmail($email)->setSubject(Uuid::randomHex())->setPreferredUsername('taken')),
        );

        $acceptedUser = $this->getUserByEmail($email);
        static::assertTrue($acceptedUser->getActive(), 'A taken preferred username must not block accepting the invite');
        static::assertSame('given_name', $acceptedUser->getFirstName());
        static::assertSame($email, $acceptedUser->getUsername(), 'The username must fall back to the email when the preferred username is taken');
    }

    public function testFailedInviteActivationDoesNotLinkTheSsoAccount(): void
    {
        $email = 'invited@email.com';
        $subject = Uuid::randomHex();
        $this->inviteUser($email);

        $tooLongGivenName = str_repeat('a', 256);
        $tokenResult = $this->createTokenResult((new FakeTokenGenerator())->setEmail($email)->setSubject($subject)->setGivenName($tooLongGivenName));

        WriteViolations::assertRejectedAt(
            ['/0/firstName' => Length::TOO_LONG_ERROR],
            fn (): ExternalAuthUser => $this->userService->getAndUpdateUserByExternalToken($tokenResult),
        );

        static::assertNull($this->getTokenUserData($subject), 'Without the oauth_user row the next login retries accepting the invite');
        static::assertFalse($this->getUserByEmail($email)->getActive());
    }

    public function testGetAndUpdateUserByExternalTokenWithTokenUser(): void
    {
        $userId = Uuid::randomHex();
        $email = 'anotherFake@email.com';
        $subject = Uuid::randomHex();

        $fakeUserInstaller = new FakeUserInstaller($this->connection);
        $fakeUserInstaller->installBaseUserData($userId, $email);
        $fakeUserInstaller->installTokenUser($userId, $subject);

        $idToken = (new FakeTokenGenerator())->setEmail($email)->setSubject($subject)->generate(JwksIds::KEY_ID_ONE);
        $token = Uuid::randomHex();
        $refreshToken = Uuid::randomHex();

        $tokenResult = TokenResult::createFromResponse(\json_encode([
            'id_token' => $idToken,
            'access_token' => $token,
            'refresh_token' => $refreshToken,
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'any',
        ], \JSON_THROW_ON_ERROR));

        $externalAuthUser = $this->userService->getAndUpdateUserByExternalToken($tokenResult);
        static::assertSame($userId, $externalAuthUser->userId);
        static::assertSame($token, $externalAuthUser->token?->token);
        static::assertSame($refreshToken, $externalAuthUser->token->refreshToken);
        static::assertSame($email, $externalAuthUser->email);

        $tokenUserData = $this->getTokenUserData($subject);
        static::assertIsArray($tokenUserData);
        static::assertArrayHasKey('token', $tokenUserData);
        static::assertArrayHasKey('user_sub', $tokenUserData);
        static::assertArrayHasKey('user_id', $tokenUserData);

        $tokenObject = $tokenUserData['token'];
        static::assertInstanceOf(Token::class, $tokenObject);

        static::assertSame($token, $tokenObject->token);
        static::assertSame($refreshToken, $tokenObject->refreshToken);
        static::assertSame($subject, $tokenUserData['user_sub']);
        static::assertSame($userId, Uuid::fromBytesToHex($tokenUserData['user_id']));
    }

    public function testUserEmailIsUpdated(): void
    {
        $tokenEmail = 'token@email.com';
        $localeEmail = 'locale@email.com';

        $userId = Uuid::randomHex();
        $subject = Uuid::randomHex();

        $fakeUserInstaller = new FakeUserInstaller($this->connection);
        $fakeUserInstaller->installBaseUserData($userId, $localeEmail);
        $fakeUserInstaller->installTokenUser($userId, $subject);

        $idToken = (new FakeTokenGenerator())->setEmail($tokenEmail)->setSubject($subject)->generate(JwksIds::KEY_ID_ONE);
        $token = Uuid::randomHex();
        $refreshToken = Uuid::randomHex();

        $tokenResult = TokenResult::createFromResponse(\json_encode([
            'id_token' => $idToken,
            'access_token' => $token,
            'refresh_token' => $refreshToken,
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'any',
        ], \JSON_THROW_ON_ERROR));

        $externalAuthUser = $this->userService->getAndUpdateUserByExternalToken($tokenResult);
        static::assertSame($userId, $externalAuthUser->userId);
        static::assertSame($token, $externalAuthUser->token?->token);
        static::assertSame($refreshToken, $externalAuthUser->token->refreshToken);
        static::assertSame($localeEmail, $externalAuthUser->email);

        $user = $this->getContainer()->get('user.repository')->search(new Criteria([$userId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);
        static::assertSame($tokenEmail, $user->getEmail());
    }

    public function testGetRefreshedExternalTokenForUserWithoutAuthUserShouldThrowException(): void
    {
        $this->expectExceptionObject(SsoException::tokenNotFound());

        $this->userService->getRefreshedExternalTokenForUser(Uuid::randomHex());
    }

    public function testGetRefreshedExternalTokenForUserWithoutTokenShouldThrowException(): void
    {
        $connection = $this->connection;
        $userId = Uuid::randomHex();
        $fakeUserInstaller = new FakeUserInstaller($connection);
        $fakeUserInstaller->installBaseUserData($userId, 'test@test.com');
        $fakeUserInstaller->installTokenUser($userId, Uuid::randomHex());

        $connection->update('oauth_user', ['token' => null], ['user_id' => Uuid::fromHexToBytes($userId)]);

        $this->expectExceptionObject(SsoException::tokenNotFound());

        $this->userService->getRefreshedExternalTokenForUser($userId);
    }

    public function testGetRefreshedExternalTokenForUser(): void
    {
        $connection = $this->connection;
        $userId = Uuid::randomHex();
        $fakeUserInstaller = new FakeUserInstaller($connection);
        $fakeUserInstaller->installBaseUserData($userId, 'test@test.com');
        $fakeUserInstaller->installTokenUser($userId, Uuid::randomHex());

        $result = $this->userService->getRefreshedExternalTokenForUser($userId);

        static::assertSame('access_token', $result);
    }

    public function testRemoveExternalToken(): void
    {
        $connection = $this->connection;
        $userId = Uuid::randomHex();
        $fakeUserInstaller = new FakeUserInstaller($connection);
        $fakeUserInstaller->installBaseUserData($userId, 'test@test.com');
        $fakeUserInstaller->installTokenUser($userId, Uuid::randomHex());

        $testSQL = 'SELECT `token` FROM `oauth_user` WHERE `user_id` = ?;';

        $check = $connection->executeQuery($testSQL, [Uuid::fromHexToBytes($userId)])->fetchOne();
        static::assertSame('{"token": "invalid", "refreshToken": "invalid"}', $check);

        $this->userService->removeExternalToken($userId);

        $result = $connection->executeQuery($testSQL, [Uuid::fromHexToBytes($userId)])->fetchOne();
        static::assertNull($result);
    }

    public function testSearchOAuthUserByUserIdShouldBeNull(): void
    {
        $result = $this->userService->searchOAuthUserByUserId(Uuid::randomHex());

        static::assertNull($result);
    }

    public function testSearchOAuthUserByUserId(): void
    {
        $connection = $this->connection;
        $userId = Uuid::randomHex();
        $fakeUserInstaller = new FakeUserInstaller($connection);
        $fakeUserInstaller->installBaseUserData($userId, 'test@test.com');
        $fakeUserInstaller->installTokenUser($userId, Uuid::randomHex());

        $result = $this->userService->searchOAuthUserByUserId($userId);

        static::assertInstanceOf(ExternalAuthUser::class, $result);
        static::assertSame($userId, $result->userId);
    }

    public function testUpdateOAuthUserWithNewToken(): void
    {
        $id = Uuid::randomHex();
        $userId = Uuid::randomHex();
        $userSub = Uuid::randomHex();
        $email = 'test@example.com';
        $expiryInPast = new \DateTimeImmutable('1970-01-01 00:00:00');

        $baseUser = ExternalAuthUser::create([
            'id' => $id,
            'user_id' => $userId,
            'user_sub' => $userSub,
            'token' => [
                'token' => 'any',
                'refreshToken' => 'any',
            ],
            'expiry' => $expiryInPast,
            'email' => $email,
        ]);

        $tokenResult = TokenResult::createFromResponse(json_encode([
            'id_token' => 'newIdToken',
            'access_token' => 'newAccessToken',
            'refresh_token' => 'newRefreshToken',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'write',
        ], \JSON_THROW_ON_ERROR));

        $result = $this->userService->updateOAuthUserWithNewToken($baseUser, $tokenResult);

        static::assertSame($id, $result->id);
        static::assertSame($userId, $result->userId);
        static::assertSame($userSub, $result->sub);
        static::assertInstanceOf(Token::class, $result->token);
        static::assertSame('newAccessToken', $result->token->token);
        static::assertSame('newRefreshToken', $result->token->refreshToken);
        static::assertInstanceOf(\DateTimeImmutable::class, $result->expiry);
        static::assertGreaterThan(new \DateTimeImmutable(), $result->expiry);
    }

    public function testSaveOAuthUser(): void
    {
        $userId = Uuid::randomHex();
        $expiry = (new \DateTimeImmutable())->add(new \DateInterval('PT1H'));

        $fakeUserInstaller = new FakeUserInstaller($this->connection);
        $fakeUserInstaller->installBaseUserData($userId, 'foo@bar.baz');
        $fakeUserInstaller->installTokenUser($userId, Uuid::randomHex());

        $savedUser = $this->userService->searchOAuthUserByUserId($userId);
        static::assertInstanceOf(ExternalAuthUser::class, $savedUser);

        $user = ExternalAuthUser::create([
            'id' => $savedUser->id,
            'user_id' => $userId,
            'user_sub' => Uuid::randomHex(),
            'token' => [
                'token' => 'newToken',
                'refreshToken' => 'newRefreshToken',
            ],
            'expiry' => $expiry,
            'email' => 'foo@bar.baz',
        ]);

        $this->userService->saveOAuthUser($user);

        $result = $this->userService->searchOAuthUserByUserId($userId);
        static::assertInstanceOf(ExternalAuthUser::class, $result);
        static::assertSame($user->id, $result->id);
        static::assertSame($user->userId, $result->userId);
        static::assertInstanceOf(Token::class, $result->token);
        static::assertSame('newToken', $result->token->token);
        static::assertSame('newRefreshToken', $result->token->refreshToken);
        static::assertInstanceOf(\DateTimeImmutable::class, $result->expiry);
        static::assertGreaterThan(new \DateTimeImmutable(), $result->expiry);
    }

    /**
     * @return array{id: string, user_id: string, user_sub: string, token: Token, expiry: string}|null
     */
    private function getTokenUserData(string $subject): ?array
    {
        $dbResult = $this->connection->createQueryBuilder()
            ->select('id', 'user_id', 'user_sub', 'token', 'expiry')
            ->from('oauth_user')
            ->where('user_sub = :subject')
            ->setParameter('subject', $subject)
            ->executeQuery()
            ->fetchAssociative();

        if (!\is_array($dbResult)) {
            return null;
        }

        return [
            'id' => $dbResult['id'],
            'user_id' => $dbResult['user_id'],
            'user_sub' => $dbResult['user_sub'],
            'token' => Token::fromArray(\json_decode($dbResult['token'], true, flags: \JSON_THROW_ON_ERROR)),
            'expiry' => $dbResult['expiry'],
        ];
    }

    private function getUserByEmail(string $email): UserEntity
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('email', $email));
        $user = static::getContainer()->get('user.repository')->search($criteria, Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(UserEntity::class, $user);

        return $user;
    }

    private function inviteUser(string $email): void
    {
        $localeId = $this->connection->fetchOne('SELECT LOWER(HEX(`id`)) FROM `locale` WHERE `code` = :code', ['code' => 'en-GB']);
        static::assertIsString($localeId);

        static::getContainer()->get(SsoUserService::class)->inviteUser($email, $localeId, Context::createDefaultContext());
    }

    private function createTokenResult(FakeTokenGenerator $tokenGenerator): TokenResult
    {
        return TokenResult::createFromResponse(\json_encode([
            'id_token' => $tokenGenerator->generate(JwksIds::KEY_ID_ONE),
            'access_token' => Uuid::randomHex(),
            'refresh_token' => Uuid::randomHex(),
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'any',
        ], \JSON_THROW_ON_ERROR));
    }
}
