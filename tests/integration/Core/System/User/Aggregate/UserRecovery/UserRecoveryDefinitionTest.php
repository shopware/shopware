<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Aggregate\UserRecovery;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\ReadProtection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\WriteProtection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRecoveryDefinitionTest extends TestCase
{
    use KernelTestBehaviour;

    public function testRecoveryEntityIsAvailableToUserAndSystemScopes(): void
    {
        $protections = static::getContainer()->get(UserRecoveryDefinition::class)->getProtections();

        foreach ([ReadProtection::class, WriteProtection::class] as $type) {
            $protection = $protections->get($type);
            static::assertNotNull($protection);
            static::assertTrue($protection->isAllowed(Context::SYSTEM_SCOPE));
            static::assertTrue($protection->isAllowed(Context::USER_SCOPE));
            static::assertFalse($protection->isAllowed(Context::CRUD_API_SCOPE));
        }
    }

    public function testUpsertIsProtectedForCrudApiScope(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        Context::createDefaultContext()->scope(Context::CRUD_API_SCOPE, static function (Context $context): void {
            self::getContainer()->get('user_recovery.repository')->upsert([
                [
                    'id' => Uuid::randomHex(),
                    'userId' => Uuid::randomHex(),
                    'hash' => 'test',
                ],
            ], $context);
        });
    }

    public function testSearchIsProtectedForCrudApiScope(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        Context::createDefaultContext()->scope(Context::CRUD_API_SCOPE, static function (Context $context): void {
            self::getContainer()->get('user_recovery.repository')->search(new Criteria(), $context);
        });
    }
}
