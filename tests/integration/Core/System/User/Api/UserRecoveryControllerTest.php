<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Monolog\DoctrineSQLHandler;
use Shopware\Core\Framework\Log\Monolog\ExcludeFlowEventHandler;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Maintenance\User\Service\UserProvisioner;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRecoveryControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const VALID_EMAIL = UserProvisioner::USER_EMAIL_FALLBACK;

    public function testCheckUserRecoveryAcceptsAValidToken(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);

        $this->getBrowser()->request('GET', '/api/_action/user/user-recovery/hash', ['hash' => $token]);

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());
    }

    public function testCheckUserRecoveryRejectsAnExpiredToken(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);
        $this->expireRecoveries();

        $this->getBrowser()->request('GET', '/api/_action/user/user-recovery/hash', ['hash' => $token]);

        static::assertSame(400, $this->getBrowser()->getResponse()->getStatusCode());
    }

    public function testCheckUserRecoveryRejectsAPlaintextRow(): void
    {
        Feature::skipTestIfInActive('v6.8.0.0', $this);

        $token = $this->createPlaintextRow(self::VALID_EMAIL);

        $this->getBrowser()->request('GET', '/api/_action/user/user-recovery/hash', ['hash' => $token]);

        static::assertSame(400, $this->getBrowser()->getResponse()->getStatusCode());
    }

    public function testUpdateUserPassword(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);

        $this->getBrowser()->request(
            'PATCH',
            '/api/_action/user/user-recovery/password',
            [
                'hash' => $token,
                'password' => 'NewPassword!',
                'passwordConfirm' => 'NewPassword!',
            ]
        );

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());
    }

    public function testUpdateUserPasswordWithInvalidHash(): void
    {
        $this->createRecovery(self::VALID_EMAIL);

        $this->getBrowser()->request(
            'PATCH',
            '/api/_action/user/user-recovery/password',
            [
                'hash' => 'invalid',
                'password' => 'NewPassword!',
                'passwordConfirm' => 'NewPassword!',
            ]
        );

        static::assertSame(400, $this->getBrowser()->getResponse()->getStatusCode());
    }

    public function testUpdateUserPasswordRejectsAnExpiredToken(): void
    {
        $token = $this->createRecovery(self::VALID_EMAIL);
        $this->expireRecoveries();

        $this->getBrowser()->request(
            'PATCH',
            '/api/_action/user/user-recovery/password',
            [
                'hash' => $token,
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

        $criteria = new Criteria();
        $criteria->setLimit(1);
        $criteria->addFilter(new EqualsFilter('user.email', self::VALID_EMAIL));

        $userRecovery = static::getContainer()->get('user_recovery.repository')->search(
            $criteria,
            Context::createDefaultContext()
        )->getEntities()->first();

        static::assertNotNull($userRecovery);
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
     * @return string the plaintext token taken from the mailed reset URL
     */
    private function createRecovery(string $email): string
    {
        $resetUrl = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(UserRecoveryRequestEvent::EVENT_NAME, static function (UserRecoveryRequestEvent $event) use (&$resetUrl): void {
            $resetUrl = $event->getResetUrl();
        });

        static::getContainer()->get(UserRecoveryService::class)->generateUserRecovery(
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
    private function createPlaintextRow(string $email): string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('email', $email));
        $userId = static::getContainer()->get('user.repository')->searchIds($criteria, Context::createDefaultContext())->firstId();
        static::assertIsString($userId);

        $token = Random::getAlphanumericString(32);
        static::getContainer()->get('user_recovery.repository')->create([[
            'hash' => $token,
            'userId' => $userId,
        ]], Context::createDefaultContext());

        return $token;
    }

    private function expireRecoveries(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `user_recovery` SET `created_at` = :createdAt',
            ['createdAt' => (new \DateTimeImmutable('-3 hours'))->format(Defaults::STORAGE_DATE_TIME_FORMAT)]
        );
    }
}
