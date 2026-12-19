<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\TestOrder;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('checkout')]
class TestSessionTokenGeneratorTest extends TestCase
{
    use AdminApiTestBehaviour;
    use KernelTestBehaviour;

    public function testTheContainerSignsTokensForTheConfiguredLifetime(): void
    {
        $generator = static::getContainer()->get(TestSessionTokenGenerator::class);

        $issuedAt = time();
        ['token' => $token, 'expiresAt' => $expiresAt] = $generator->create(TestDefaults::SALES_CHANNEL);

        static::assertEqualsWithDelta(15 * 60, $expiresAt->getTimestamp() - $issuedAt, 2, 'shopware.checkout.test_session_token_ttl defaults to PT15M');

        static::assertSame(TestDefaults::SALES_CHANNEL, $generator->verify($token, TestDefaults::SALES_CHANNEL)->salesChannelId);
    }

    public function testAnAdminApiAccessTokenStartsNoTestSession(): void
    {
        $generator = static::getContainer()->get(TestSessionTokenGenerator::class);
        $browser = $this->getBrowser();
        $authorization = (string) $browser->getServerParameter('HTTP_Authorization');

        $this->expectExceptionObject(TestOrderException::invalidTestSessionToken());

        $generator->verify(substr($authorization, \strlen('Bearer ')), TestDefaults::SALES_CHANNEL);
    }
}
