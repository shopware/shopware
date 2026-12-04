<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Command;

use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\Lifecycle\AppSecretRotationService;
use Shopware\Core\Framework\App\Lifecycle\Registration\AppRegistrationService;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal only for use by the app-system
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\App\Command\RecoverAppSecretsCommandTest
 */
#[Package('framework')]
#[AsCommand(
    name: 'app:secret:recover',
    description: 'Hand app secrets from a shop copy to the shop it took over, so that shop can register with its apps again.',
)]
class RecoverAppSecretsCommand extends Command
{
    /**
     * @param EntityRepository<AppCollection> $appRepository
     */
    public function __construct(
        private readonly EntityRepository $appRepository,
        private readonly AppSecretStore $appSecretStore,
        private readonly AppSecretRotationService $rotationService,
        private readonly ShopIdProvider $shopIdProvider,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('list', null, InputOption::VALUE_NONE, 'On the copy: print every secret it holds, with ShopId and expiry. The output contains live app secrets.');
        $this->addOption('start', null, InputOption::VALUE_NONE, 'On the copy: print the secrets the original shop needs, as JSON. The output contains live app secrets.');
        $this->addOption('finish', null, InputOption::VALUE_NONE, 'On the original shop: read the JSON printed by --start from standard input and register with each app again');
        $this->addOption('app', null, InputOption::VALUE_REQUIRED, 'With --list or --start: the name of the app');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'With --list or --start: all apps instead of one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $steps = array_values(array_filter(['list', 'start', 'finish'], static fn (string $step): bool => (bool) $input->getOption($step)));
        $step = \count($steps) === 1 ? $steps[0] : null;
        $app = $input->getOption('app');
        $all = (bool) $input->getOption('all');

        $error = $this->validateInput($step, $app !== null, $all);
        if ($error !== null) {
            $io->error($error);

            return self::FAILURE;
        }

        return match ($step) {
            'list' => $this->printSecrets($app, $io),
            'start' => $this->printHandover($app, $io, $output),
            default => $this->recoverRegistrations($input, $io),
        };
    }

    private function validateInput(?string $step, bool $hasApp, bool $all): ?string
    {
        return match (true) {
            $step === null => 'Pass exactly one of --list, --start or --finish.',
            $step === 'finish' && ($hasApp || $all) => '--finish reads the app names from standard input and takes no --app or --all.',
            $step !== 'finish' && $hasApp === $all => 'Pass --app or --all.',
            default => null,
        };
    }

    private function printSecrets(?string $appName, SymfonyStyle $io): int
    {
        try {
            $shopId = $this->shopIdProvider->getShopId()->id;
        } catch (ShopIdChangeSuggestedException $exception) {
            $shopId = $exception->shopId->id;
        }

        $rows = [];
        foreach ($this->loadCurrentSecrets($appName) as $secret) {
            $rows[] = [$secret->appName, $shopId, '-', $secret->secret];
        }
        foreach ($this->appSecretStore->find(ShopIdProvider::APP_SECRET_TYPE_RECOVERY, $appName) as $secret) {
            \assert(\is_string($secret->payload['shopId']) && $secret->expiresAt !== null);
            $rows[] = [$secret->appName, $secret->payload['shopId'], $secret->expiresAt->format(\DATE_ATOM), $secret->secret];
        }

        if ($rows === []) {
            $io->error('No secrets found.');

            return self::FAILURE;
        }

        $io->warning('This output contains live app secrets. Handle it as a credential.');
        $io->table(['App', 'ShopId', 'Expires', 'Secret'], $rows);

        return self::SUCCESS;
    }

    private function printHandover(?string $appName, SymfonyStyle $io, OutputInterface $output): int
    {
        $kept = $this->appSecretStore->find(ShopIdProvider::APP_SECRET_TYPE_RECOVERY, $appName);
        $appsWithKept = array_map(static fn (AppSecret $secret): string => $secret->appName, $kept);
        $current = array_filter(
            $this->loadCurrentSecrets($appName),
            static fn (AppSecret $secret): bool => !\in_array($secret->appName, $appsWithKept, true)
        );

        $handover = array_map(
            static fn (AppSecret $secret): array => ['app' => $secret->appName, 'secret' => $secret->secret],
            [...$kept, ...$current]
        );

        if ($handover === []) {
            $io->error('No secrets found.');

            return self::FAILURE;
        }

        $output->writeln(json_encode($handover, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * @return list<AppSecret>
     */
    private function loadCurrentSecrets(?string $appName): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new NotEqualsFilter('appSecret', null));
        if ($appName !== null) {
            $criteria->addFilter(new EqualsFilter('name', $appName));
        }

        $secrets = [];
        foreach ($this->appRepository->search($criteria, Context::createCLIContext())->getEntities() as $app) {
            $secrets = [
                ...$secrets,
                ...$this->appSecretStore->find(AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED, $app->getName()),
                new AppSecret($app->getName(), (string) $app->getAppSecret()),
            ];
        }

        return $secrets;
    }

    private function recoverRegistrations(InputInterface $input, SymfonyStyle $io): int
    {
        $secretsByApp = $this->readHandover($input);
        if ($secretsByApp === []) {
            $io->error('Standard input must be the JSON printed by --start.');

            return self::FAILURE;
        }

        $context = Context::createCLIContext();
        $criteria = (new Criteria())->addFilter(new EqualsAnyFilter('name', array_keys($secretsByApp)));
        $apps = $this->appRepository->search($criteria, $context)->getEntities();

        $failed = false;
        foreach ($apps as $app) {
            try {
                $this->rotationService->rotateNow($app->getId(), $context, AppSecretRotationService::TRIGGER_CLI, $secretsByApp[$app->getName()]);
                $io->success(\sprintf('App %s registered again.', $app->getName()));
            } catch (\Throwable $exception) {
                $io->error(\sprintf('App %s could not register again: %s', $app->getName(), $exception->getMessage()));
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, list<string>>
     */
    private function readHandover(InputInterface $input): array
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;

        $handover = json_decode((string) stream_get_contents($stream ?? \STDIN), true);
        if (!\is_array($handover) || !array_is_list($handover)) {
            return [];
        }

        $secretsByApp = [];
        foreach ($handover as $entry) {
            if (!\is_array($entry) || !\is_string($entry['app'] ?? null) || !\is_string($entry['secret'] ?? null) || $entry['secret'] === '') {
                return [];
            }

            $secretsByApp[$entry['app']][] = $entry['secret'];
        }

        return $secretsByApp;
    }
}
