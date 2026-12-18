<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\MailTemplate\Service\Event\MailErrorEvent;
use Shopware\Core\Content\MailTemplate\Service\Event\MailSentEvent;
use Shopware\Core\Framework\Api\OAuth\AuthCode;
use Shopware\Core\Framework\Api\OAuth\AuthCodeRepository;
use Shopware\Core\Framework\Api\OAuth\Client\ApiClient;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Log\Monolog\DoctrineSQLHandler;
use Shopware\Core\Framework\Log\Monolog\ExcludeFlowEventHandler;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Maintenance\User\Service\UserProvisioner;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRecoveryControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const VALID_EMAIL = UserProvisioner::USER_EMAIL_FALLBACK;

    public function testRetryAfterMailTransportFailureReplacesLink(): void
    {
        static::getContainer()->get(SystemConfigService::class)->set('core.basicInformation.email', 'shop@example.com');
        $events = EventHookDispatcher::fromContainer(static::getContainer());
        $issuances = [];
        $events->on(UserRecoveryRequestEvent::EVENT_NAME, static function (UserRecoveryRequestEvent $event) use (&$issuances): void {
            $issuances[] = $event->getRecoveryId();
        });
        $events->on(MessageEvent::class, static function (): void {
            throw new TransportException('Test mail transport unavailable.');
        }, once: true);
        $failure = null;
        $events->on(MailErrorEvent::class, static function (MailErrorEvent $event) use (&$failure): void {
            $failure = $event;
        });

        $firstToken = $this->requestRecoveryToken(self::VALID_EMAIL);
        static::assertInstanceOf(MailErrorEvent::class, $failure);
        $failedRecovery = $failure->getTemplateData()['userRecovery'] ?? null;
        $failedRecoveryId = self::recoveryIdOf($failedRecovery);
        $metadata = $failure->getLogData();
        static::assertSame(UserRecoveryRequestEvent::EVENT_NAME, $metadata['eventName']);
        static::assertArrayHasKey('exceptionClass', $metadata);
        static::assertStringNotContainsString($firstToken, json_encode($metadata, \JSON_THROW_ON_ERROR));

        $sent = null;
        $events->on(MailSentEvent::class, static function (MailSentEvent $event) use (&$sent): void {
            $sent = $event;
        });
        $retryToken = $this->requestRecoveryToken(self::VALID_EMAIL);
        static::assertInstanceOf(MailSentEvent::class, $sent);
        $sentRecoveryId = self::recoveryIdOf($sent->getTemplateData()['userRecovery'] ?? null);
        static::assertNotSame($failedRecoveryId, $sentRecoveryId);
        static::assertSame([$failedRecoveryId, $sentRecoveryId], $issuances);
        static::assertSame(UserRecoveryRequestEvent::EVENT_NAME, $sent->getEventName());
        static::assertStringNotContainsString($retryToken, json_encode($sent->getLogData(), \JSON_THROW_ON_ERROR));

        $browser = $this->getBrowser(authorized: false);
        $path = '/api/_action/user/user-recovery/token/check';
        $browser->jsonRequest('POST', $path, ['token' => $firstToken]);
        $this->assertHashCheckResponse($browser->getResponse(), Response::HTTP_BAD_REQUEST);
        $browser->jsonRequest('POST', $path, ['token' => $retryToken]);
        $this->assertHashCheckResponse($browser->getResponse(), Response::HTTP_OK);
    }

    public function testUpdateUserPassword(): void
    {
        $browser = $this->getBrowser(authorized: false);
        $browser->jsonRequest('POST', '/api/_action/user/user-recovery', ['email' => 'missing@example.com']);
        $unknownAccount = $browser->getResponse();
        $hash = $this->requestRecoveryToken(self::VALID_EMAIL);
        static::assertSame($unknownAccount->getStatusCode(), $browser->getResponse()->getStatusCode());
        static::assertSame($unknownAccount->getContent(), $browser->getResponse()->getContent());
        static::assertMatchesRegularExpression('/^[a-zA-Z0-9]{32}$/D', $hash);

        $path = '/api/_action/user/user-recovery/token/check';
        $browser->jsonRequest('POST', $path, ['token' => $hash]);
        $this->assertHashCheckResponse($browser->getResponse(), Response::HTTP_OK);

        $browser->jsonRequest('PATCH', '/api/_action/user/user-recovery/password', [
            'token' => $hash,
            'password' => 'short',
            'passwordConfirm' => 'short',
        ]);
        static::assertSame(Response::HTTP_BAD_REQUEST, $browser->getResponse()->getStatusCode());
        $errors = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['errors'];
        static::assertArrayHasKey('{{ limit }}', $errors[0]['meta']['parameters']);
        static::assertArrayNotHasKey('{{ value }}', $errors[0]['meta']['parameters']);
        static::assertArrayNotHasKey('trace', $errors[0]);

        $browser->jsonRequest('PATCH', '/api/_action/user/user-recovery/password', [
            'token' => $hash,
            'password' => 'NewPassword!',
            'passwordConfirm' => 'NewPassword!',
        ]);
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());

        $browser->jsonRequest('POST', $path, ['token' => $hash]);
        $this->assertHashCheckResponse($browser->getResponse(), Response::HTTP_BAD_REQUEST);
    }

    public function testSuccessfulResetRevokesPriorCredentialsAndAllowsLoginWithTheNewPassword(): void
    {
        $email = 'recovery-admin@example.com';
        static::getContainer()->get(UserProvisioner::class)->provision('recovery-admin', 'CurrentPassword!', ['email' => $email]);
        $browser = $this->getBrowser(authorized: false);
        $login = ['client_id' => 'administration', 'grant_type' => 'password', 'username' => 'recovery-admin', 'password' => 'CurrentPassword!'];
        $tokens = $this->requestOAuthToken($login);
        static::assertIsString($tokens['access_token']);
        static::assertIsString($tokens['refresh_token']);
        $authorization = ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token']];
        $refresh = ['client_id' => 'administration', 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']];

        $hash = $this->requestRecoveryToken($email);
        $recovery = static::getContainer()->get(UserRecoveryService::class)->getRecoveryByToken($hash);
        static::assertNotNull($recovery);
        $userId = $recovery->getUserId();
        static::assertNotSame('', $userId);
        $codes = static::getContainer()->get(AuthCodeRepository::class);
        $code = new AuthCode();
        $code->setClient(new ApiClient('shopware-cli', true, confidential: false));
        $code->setIdentifier('recovery-test-code');
        $code->setUserIdentifier($userId);
        $code->setExpiryDateTime(new \DateTimeImmutable('+5 minutes'));
        $codes->persistNewAuthCode($code);

        $path = '/api/_action/user/user-recovery/password';
        $browser->jsonRequest('PATCH', $path, ['token' => $hash, 'password' => 'NewPassword!', 'passwordConfirm' => 'mismatch']);
        static::assertTrue($browser->getResponse()->isClientError());
        static::assertFalse($codes->isAuthCodeRevoked($code->getIdentifier()));
        $browser->request('GET', '/api/_info/me', server: $authorization);
        static::assertTrue($browser->getResponse()->isSuccessful());
        $refreshed = $this->requestOAuthToken($refresh);
        static::assertIsString($refreshed['refresh_token']);
        $refresh['refresh_token'] = $refreshed['refresh_token'];

        $browser->jsonRequest('PATCH', $path, ['token' => $hash, 'password' => 'NewPassword!', 'passwordConfirm' => 'NewPassword!']);
        static::assertTrue($browser->getResponse()->isSuccessful());
        static::assertTrue($codes->isAuthCodeRevoked($code->getIdentifier()));
        $browser->request('GET', '/api/_info/me', server: $authorization);
        static::assertSame(Response::HTTP_UNAUTHORIZED, $browser->getResponse()->getStatusCode());
        static::assertSame('invalid_grant', $this->requestOAuthToken($refresh)['error']);

        $login['password'] = 'NewPassword!';
        static::assertArrayHasKey('access_token', $this->requestOAuthToken($login));
    }

    public function testUpdateUserPasswordWithInvalidHash(): void
    {
        $this->createRecovery(self::VALID_EMAIL);

        $this->getBrowser()->request(
            'PATCH',
            '/api/_action/user/user-recovery/password',
            [
                'token' => 'invalid',
                'password' => 'NewPassword!',
                'passwordConfirm' => 'NewPassword!',
            ]
        );

        static::assertSame(400, $this->getBrowser()->getResponse()->getStatusCode());
    }

    public function testCreateUserRecovery(): void
    {
        $logger = static::getContainer()->get('monolog.logger.business_events');
        $handlers = $logger->getHandlers();
        $logger->setHandlers([
            new ExcludeFlowEventHandler(static::getContainer()->get(DoctrineSQLHandler::class), [
                UserRecoveryRequestEvent::EVENT_NAME,
            ]),
        ]);

        $dispatchedEvent = null;

        EventHookDispatcher::fromContainer(static::getContainer())->on(
            UserRecoveryRequestEvent::EVENT_NAME,
            static function (UserRecoveryRequestEvent $event) use (&$dispatchedEvent): void {
                $dispatchedEvent = $event;
            },
        );
        $this->getBrowser()->request(
            'POST',
            '/api/_action/user/user-recovery',
            [
                'email' => self::VALID_EMAIL,
            ]
        );

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());

        $issued = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM user_recovery r INNER JOIN `user` u ON u.id = r.user_id WHERE u.email = :email',
            ['email' => self::VALID_EMAIL]
        );

        static::assertSame(1, (int) $issued);
        static::assertNotNull($dispatchedEvent);

        // excluded events and its mail events should not be logged
        $originalEvent = $dispatchedEvent->getName();
        $logCriteria = new Criteria();
        $logCriteria->addFilter(new OrFilter([
            new EqualsFilter('message', $originalEvent),
            new EqualsFilter('context.additionalData.eventName', $originalEvent),
        ]));

        $logEntries = static::getContainer()->get('log_entry.repository')->search(
            $logCriteria,
            Context::createDefaultContext()
        )->getEntities();

        static::assertCount(0, $logEntries);

        $this->resetEventDispatcher();
        $logger->setHandlers($handlers);
    }

    /**
     * @param array<string, string> $grant
     *
     * @return array<string, mixed>
     */
    private function requestOAuthToken(array $grant): array
    {
        $browser = $this->getBrowser(authorized: false);
        $browser->jsonRequest('POST', '/api/oauth/token', $grant);

        return json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * The flow still hands templates the DAL entity until 6.8 and the struct from 6.8 on, so the stock
     * variables keep resolving either way.
     */
    private static function recoveryIdOf(mixed $recovery): string
    {
        if ($recovery instanceof UserRecoveryStruct) {
            return $recovery->getRecoveryId();
        }

        static::assertInstanceOf(UserRecoveryEntity::class, $recovery);

        return $recovery->getId();
    }

    private function requestRecoveryToken(string $email): string
    {
        $resetUrl = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            UserRecoveryRequestEvent::EVENT_NAME,
            static function (UserRecoveryRequestEvent $event) use (&$resetUrl): void {
                $resetUrl = $event->getResetUrl();
            },
        );
        $browser = $this->getBrowser(authorized: false);
        $browser->jsonRequest('POST', '/api/_action/user/user-recovery', ['email' => $email]);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        static::assertNotNull($resetUrl);

        return basename($resetUrl);
    }

    private function assertHashCheckResponse(Response $response, int $expectedStatus): void
    {
        static::assertSame($expectedStatus, $response->getStatusCode());
        static::assertSame('', $response->getContent());
        static::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    private function createRecovery(string $email): void
    {
        static::getContainer()->get(UserRecoveryService::class)->generateUserRecovery(
            $email,
            Context::createDefaultContext()
        );
    }
}
