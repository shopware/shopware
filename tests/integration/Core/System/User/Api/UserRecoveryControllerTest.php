<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Api;

use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Log\Monolog\DoctrineSQLHandler;
use Shopware\Core\Framework\Log\Monolog\ExcludeFlowEventHandler;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\EventDispatcherBehaviour;
use Shopware\Core\Maintenance\User\Service\UserProvisioner;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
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
    use EventDispatcherBehaviour;

    private const VALID_EMAIL = UserProvisioner::USER_EMAIL_FALLBACK;

    private const CHECK_PATH = '/api/_action/user/user-recovery/token/check';

    private const PASSWORD_PATH = '/api/_action/user/user-recovery/password';

    public function testUpdateUserPassword(): void
    {
        $browser = $this->getBrowser(authorized: false);

        $browser->jsonRequest('POST', '/api/_action/user/user-recovery', ['email' => 'missing@example.com']);
        $unknownAccount = $browser->getResponse();

        $token = $this->requestRecoveryToken(self::VALID_EMAIL);

        // An unknown address must be indistinguishable from a known one.
        static::assertSame($unknownAccount->getStatusCode(), $browser->getResponse()->getStatusCode());
        static::assertSame($unknownAccount->getContent(), $browser->getResponse()->getContent());
        static::assertMatchesRegularExpression('/^[a-zA-Z0-9]{32}$/D', $token);

        $browser->jsonRequest('POST', self::CHECK_PATH, ['token' => $token]);
        $this->assertTokenCheckResponse($browser->getResponse(), Response::HTTP_OK);

        $browser->jsonRequest('PATCH', self::PASSWORD_PATH, [
            'token' => $token,
            'password' => 'short',
            'passwordConfirm' => 'short',
        ]);
        static::assertSame(Response::HTTP_BAD_REQUEST, $browser->getResponse()->getStatusCode());

        $errors = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['errors'];
        static::assertArrayHasKey('{{ limit }}', $errors[0]['meta']['parameters']);
        // The rejected password must not be echoed back on a credential-bearing route.
        static::assertArrayNotHasKey('{{ value }}', $errors[0]['meta']['parameters']);
        static::assertArrayNotHasKey('trace', $errors[0]);

        $browser->jsonRequest('PATCH', self::PASSWORD_PATH, [
            'token' => $token,
            'password' => 'NewPassword!',
            'passwordConfirm' => 'NewPassword!',
        ]);
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());

        // The link is consumed by the reset.
        $browser->jsonRequest('POST', self::CHECK_PATH, ['token' => $token]);
        $this->assertTokenCheckResponse($browser->getResponse(), Response::HTTP_BAD_REQUEST);
    }

    public function testTheQueryStringRouteAndHashFieldStillWork(): void
    {
        $token = $this->requestRecoveryToken(self::VALID_EMAIL);

        $browser = $this->getBrowser(authorized: false);
        $browser->request('GET', '/api/_action/user/user-recovery/hash?hash=' . $token);
        $this->assertTokenCheckResponse($browser->getResponse(), Response::HTTP_OK);

        $browser->jsonRequest('PATCH', self::PASSWORD_PATH, [
            'hash' => $token,
            'password' => 'NewPassword!',
            'passwordConfirm' => 'NewPassword!',
        ]);
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
    }

    public function testRetryAfterMailTransportFailureReplacesLink(): void
    {
        static::getContainer()->get(SystemConfigService::class)->set('core.basicInformation.email', 'shop@example.com');

        $dispatcher = static::getContainer()->get('event_dispatcher');

        $issuances = [];
        $this->addEventListener($dispatcher, UserRecoveryRequestEvent::EVENT_NAME, static function (UserRecoveryRequestEvent $event) use (&$issuances): void {
            $issuances[] = $event->getRecoveryId();
        });

        $this->addEventListener($dispatcher, MessageEvent::class, static function (): void {
            throw new TransportException('Test mail transport unavailable.');
        }, once: true);

        $logger = static::getContainer()->get('logger');
        static::assertInstanceOf(Logger::class, $logger);

        $records = new TestHandler();
        $logger->pushHandler($records);

        try {
            $firstToken = $this->requestRecoveryToken(self::VALID_EMAIL);
        } finally {
            $logger->popHandler();
        }

        $failures = array_values(array_filter(
            $records->getRecords(),
            static fn (LogRecord $record): bool => $record->message === 'Could not send mail.'
        ));

        static::assertCount(1, $failures);
        static::assertArrayHasKey('exceptionClass', $failures[0]->context);
        // A failed delivery must not park the credential in the log.
        static::assertStringNotContainsString($firstToken, json_encode($failures[0]->toArray(), \JSON_THROW_ON_ERROR));

        $retryToken = $this->requestRecoveryToken(self::VALID_EMAIL);

        static::assertCount(2, $issuances);
        static::assertNotSame($issuances[0], $issuances[1]);

        $browser = $this->getBrowser(authorized: false);

        // Re-requesting replaces the outstanding link, the undelivered one is dead.
        $browser->jsonRequest('POST', self::CHECK_PATH, ['token' => $firstToken]);
        $this->assertTokenCheckResponse($browser->getResponse(), Response::HTTP_BAD_REQUEST);

        $browser->jsonRequest('POST', self::CHECK_PATH, ['token' => $retryToken]);
        $this->assertTokenCheckResponse($browser->getResponse(), Response::HTTP_OK);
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

        $authorization = ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['access_token'], 'HTTP_ACCEPT' => 'application/json'];
        $refresh = ['client_id' => 'administration', 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']];

        $token = $this->requestRecoveryToken($email);

        $browser->jsonRequest('PATCH', self::PASSWORD_PATH, ['token' => $token, 'password' => 'NewPassword!', 'passwordConfirm' => 'mismatch']);
        static::assertTrue($browser->getResponse()->isClientError());

        // A rejected reset leaves the existing session alone.
        $browser->request('GET', '/api/_info/me', server: $authorization);
        static::assertTrue($browser->getResponse()->isSuccessful());

        $refreshed = $this->requestOAuthToken($refresh);
        static::assertIsString($refreshed['refresh_token']);
        $refresh['refresh_token'] = $refreshed['refresh_token'];

        $browser->jsonRequest('PATCH', self::PASSWORD_PATH, ['token' => $token, 'password' => 'NewPassword!', 'passwordConfirm' => 'NewPassword!']);
        static::assertTrue($browser->getResponse()->isSuccessful());

        $browser->request('GET', '/api/_info/me', server: $authorization);
        static::assertSame(Response::HTTP_UNAUTHORIZED, $browser->getResponse()->getStatusCode());
        $revoked = $this->requestOAuthToken($refresh);
        static::assertArrayNotHasKey('access_token', $revoked);
        static::assertSame((string) Response::HTTP_UNAUTHORIZED, $revoked['errors'][0]['status']);

        $login['password'] = 'NewPassword!';
        static::assertArrayHasKey('access_token', $this->requestOAuthToken($login));
    }

    public function testUpdateUserPasswordWithInvalidToken(): void
    {
        $this->createRecovery(self::VALID_EMAIL);

        $this->getBrowser()->request(
            'PATCH',
            self::PASSWORD_PATH,
            [
                'token' => 'invalid',
                'password' => 'NewPassword!',
                'passwordConfirm' => 'NewPassword!',
            ]
        );

        static::assertSame(Response::HTTP_BAD_REQUEST, $this->getBrowser()->getResponse()->getStatusCode());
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
        $this->addEventListener(
            static::getContainer()->get('event_dispatcher'),
            UserRecoveryRequestEvent::EVENT_NAME,
            function (UserRecoveryRequestEvent $event) use (&$dispatchedEvent): void {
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

        static::assertSame(Response::HTTP_OK, $this->getBrowser()->getResponse()->getStatusCode());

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
        );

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
     * Issues a recovery and returns the token from the dispatched event.
     *
     * The token is deliberately not retrievable from storage, so the event is the only source.
     */
    private function requestRecoveryToken(string $email): string
    {
        $resetUrl = null;
        $this->addEventListener(
            static::getContainer()->get('event_dispatcher'),
            UserRecoveryRequestEvent::EVENT_NAME,
            static function (UserRecoveryRequestEvent $event) use (&$resetUrl): void {
                $resetUrl = $event->getResetUrl();
            },
            once: true
        );

        $browser = $this->getBrowser(authorized: false);
        $browser->jsonRequest('POST', '/api/_action/user/user-recovery', ['email' => $email]);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        static::assertNotNull($resetUrl);

        return basename($resetUrl);
    }

    private function assertTokenCheckResponse(Response $response, int $expectedStatus): void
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
