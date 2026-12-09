<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App\Command;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\App\Command\RecoverAppSecretsCommand;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\AppSystemTestBehaviour;
use Shopware\Core\Test\Integration\App\TestAppServer;
use Shopware\Tests\Integration\Core\Framework\App\GuzzleTestClientBehaviour;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
class RecoverAppSecretsCommandTest extends TestCase
{
    use AppSystemTestBehaviour;
    use DatabaseTransactionBehaviour;
    use GuzzleTestClientBehaviour;
    use KernelTestBehaviour;

    private CommandTester $tester;

    private AppSecretStore $secretStore;

    protected function setUp(): void
    {
        $this->loadAppsFromDir(__DIR__ . '/../Manifest/_fixtures/test');
        $this->secretStore = static::getContainer()->get(AppSecretStore::class);
        $this->tester = new CommandTester(static::getContainer()->get(RecoverAppSecretsCommand::class));
    }

    public function testListShowsCurrentAndStoredSecretsWithShopIdAndExpiry(): void
    {
        $this->secretStore->add(ShopIdProvider::APP_SECRET_TYPE_RECOVERY, new AppSecret('test', 'stored-secret', new \DateTimeImmutable('2030-01-01 12:00:00'), ['shopId' => 'copied-shop']));

        $this->tester->execute(['--list' => true, '--all' => true]);

        $display = $this->tester->getDisplay();
        static::assertStringContainsString(TestAppServer::APP_SECRET, $display);
        static::assertStringContainsString(static::getContainer()->get(ShopIdProvider::class)->getShopId()->id, $display);
        static::assertStringContainsString('stored-secret', $display);
        static::assertStringContainsString('copied-shop', $display);
        static::assertStringContainsString('2030-01-01T12:00:00', $display);
    }

    public function testStartPrintsTheStoredSecretsAsJson(): void
    {
        $this->secretStore->add(ShopIdProvider::APP_SECRET_TYPE_RECOVERY, new AppSecret('test', 'stored-secret', new \DateTimeImmutable('+1 day'), ['shopId' => 'copied-shop']));

        $this->tester->execute(['--start' => true, '--all' => true]);

        static::assertSame([['app' => 'test', 'secret' => 'stored-secret']], json_decode($this->tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testStartPrintsTheCurrentSecretWhenNothingIsStored(): void
    {
        $this->tester->execute(['--start' => true, '--all' => true]);

        static::assertSame([['app' => 'test', 'secret' => TestAppServer::APP_SECRET]], json_decode($this->tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testStartWithAppPrintsOnlyThatApp(): void
    {
        $this->secretStore->add(ShopIdProvider::APP_SECRET_TYPE_RECOVERY, new AppSecret('test', 'stored-secret', new \DateTimeImmutable('+1 day'), ['shopId' => 'copied-shop']));
        $this->secretStore->add(ShopIdProvider::APP_SECRET_TYPE_RECOVERY, new AppSecret('other-app', 'other-secret', new \DateTimeImmutable('+1 day'), ['shopId' => 'copied-shop']));

        $this->tester->execute(['--start' => true, '--app' => 'test']);

        static::assertSame([['app' => 'test', 'secret' => 'stored-secret']], json_decode($this->tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testFinishRegistersAgainWithTheSecretFromTheJson(): void
    {
        $shopId = static::getContainer()->get(ShopIdProvider::class)->getShopId()->id;
        $this->appendNewResponse(new Response(200, [], json_encode([
            'proof' => hash_hmac('sha256', $shopId . EnvironmentHelper::getVariable('APP_URL') . 'test', TestAppServer::TEST_SETUP_SECRET),
            'secret' => 'new-secret',
            'confirmation_url' => TestAppServer::CONFIRMATION_URL,
        ], \JSON_THROW_ON_ERROR)));
        $this->appendNewResponse(new Response(200));
        $requestsBefore = $this->getRequestCount();

        $this->tester->setInputs(['[{"app": "test", "secret": "handed-over-secret"}]']);
        $this->tester->execute(['--finish' => true]);

        static::assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $handshake = $this->getPastRequest($requestsBefore);
        static::assertSame(hash_hmac('sha256', $handshake->getUri()->getQuery(), 'handed-over-secret'), $handshake->getHeaderLine('shopware-shop-signature'));
        static::assertSame('new-secret', static::getContainer()->get(Connection::class)->fetchOne('SELECT app_secret FROM app WHERE name = ?', ['test']));
    }

    public function testFinishSkipsAnAppThisShopDoesNotHave(): void
    {
        $requestsBefore = $this->getRequestCount();

        $this->tester->setInputs(['[{"app": "missing-app", "secret": "some-secret"}]']);
        $this->tester->execute(['--finish' => true]);

        static::assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        static::assertSame($requestsBefore, $this->getRequestCount());
    }
}
