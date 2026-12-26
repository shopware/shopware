<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppService;
use Shopware\Core\Framework\App\Command\AppPrinter;
use Shopware\Core\Framework\App\Command\RefreshAppCommand;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppInstallParameters;
use Shopware\Core\Framework\App\Lifecycle\RefreshableAppDryRun;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RefreshAppCommand::class)]
class RefreshAppCommandTest extends TestCase
{
    private MockObject&AppService $appService;

    private MockObject&AppPrinter $appPrinter;

    private CommandTester $commandTester;

    protected function setUp(): void
    {
        $this->appService = $this->createMock(AppService::class);
        $this->appPrinter = $this->createMock(AppPrinter::class);

        $this->commandTester = new CommandTester(new RefreshAppCommand(
            $this->appService,
            $this->appPrinter
        ));
    }

    #[TestDox('Nothing is refreshed when no app changed')]
    public function testNotesWhenNothingIsRefreshable(): void
    {
        $this->appService->method('getRefreshableAppInfo')->willReturn(new RefreshableAppDryRun());
        $this->appService->expects($this->never())->method('doRefreshApps');
        $this->appPrinter->expects($this->never())->method('printInstalledApps');

        static::assertSame(Command::SUCCESS, $this->commandTester->execute([]));
        static::assertStringContainsString('Nothing to install, update or delete.', $this->commandTester->getDisplay());
    }

    #[TestDox('Refreshable apps are refreshed, the result is printed')]
    public function testRefreshesApps(): void
    {
        $this->appService->method('getRefreshableAppInfo')->willReturn($this->createDryRunWithInstallableApp());
        $this->appService
            ->expects($this->once())
            ->method('doRefreshApps')
            ->willReturnCallback(function (AppInstallParameters $parameters, Context $context, array $appNames): array {
                $this->assertTrue($parameters->activate);
                $this->assertSame(['test'], $appNames);

                return [];
            });
        $this->appPrinter->expects($this->once())->method('printInstalledApps');
        $this->appPrinter->expects($this->once())->method('printIncompleteInstallations')->with(static::anything(), []);

        static::assertSame(Command::SUCCESS, $this->commandTester->execute([
            '--force' => true,
            '--activate' => true,
        ]));
    }

    #[TestDox('Apps are matched by any of the requested names')]
    public function testMatchesAppsByAnyRequestedName(): void
    {
        $dryRun = $this->createDryRunWithInstallableApp();
        $dryRun->uninstall('second', ['id' => 'second-id'], Context::createDefaultContext());
        $dryRun->uninstall('unrequested', ['id' => 'unrequested-id'], Context::createDefaultContext());

        $this->appService->method('getRefreshableAppInfo')->willReturn($dryRun);
        $this->appService
            ->expects($this->once())
            ->method('doRefreshApps')
            ->willReturnCallback(function (AppInstallParameters $parameters, Context $context, array $appNames): array {
                $this->assertSame(['test', 'second'], $appNames);

                return [];
            });
        $this->appPrinter->expects($this->once())->method('printInstalledApps');

        static::assertSame(Command::SUCCESS, $this->commandTester->execute([
            'name' => ['nonmatching', 'test', 'second'],
            '--force' => true,
            '--activate' => true,
        ]));
    }

    #[TestDox('The refresh fails when an app could not be refreshed')]
    public function testFailsWhenAnAppCouldNotBeRefreshed(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../Manifest/_fixtures/test/manifest.xml');
        $fails = [['manifest' => $manifest, 'exception' => new \RuntimeException('refused')]];

        $this->appService->method('getRefreshableAppInfo')->willReturn($this->createDryRunWithInstallableApp());
        $this->appService->expects($this->once())->method('doRefreshApps')->willReturn($fails);
        $this->appPrinter->expects($this->once())->method('printIncompleteInstallations')->with(static::anything(), $fails);

        static::assertSame(Command::FAILURE, $this->commandTester->execute(['--force' => true]));
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with the `--no-validate` option
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    #[TestDox('The deprecated --no-validate option still refreshes the apps')]
    public function testNoValidateStillRefreshesTheApps(): void
    {
        $this->appService->method('getRefreshableAppInfo')->willReturn($this->createDryRunWithInstallableApp());
        $this->appService->expects($this->once())->method('doRefreshApps')->willReturn([]);
        $this->appPrinter->expects($this->once())->method('printInstalledApps');

        static::assertSame(Command::SUCCESS, $this->commandTester->execute([
            '--force' => true,
            '--no-validate' => true,
        ]));
    }

    #[TestDox('Declining the permission summary aborts the refresh')]
    public function testAbortsWhenPermissionsAreDeclined(): void
    {
        $this->appService->method('getRefreshableAppInfo')->willReturn($this->createDryRunWithInstallableApp());
        $this->appService->expects($this->never())->method('doRefreshApps');
        $this->appPrinter->expects($this->never())->method('printInstalledApps');

        $this->commandTester->setInputs(['no']);

        static::assertSame(Command::FAILURE, $this->commandTester->execute([]));
        static::assertStringContainsString('Aborting due to user input.', $this->commandTester->getDisplay());
    }

    private function createDryRunWithInstallableApp(): RefreshableAppDryRun
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../Manifest/_fixtures/test/manifest.xml');

        $dryRun = new RefreshableAppDryRun();
        $dryRun->install($manifest, new AppInstallParameters(), Context::createDefaultContext());

        return $dryRun;
    }
}
