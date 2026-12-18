<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\SecretStore;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[Package('framework')]
#[AsCommand(
    name: 'system:secret-store:rotate',
    description: 'Re-encrypt stored secrets with the current installation encryption key',
    help: <<<'HELP'
        Configure the new SHOPWARE_ENCRYPTION_KEY before running this command.
        For the first switch from an unchanged APP_SECRET, run <info>%command.full_name%</info>.
        For any other rotation, supply the former encryption key or APP_SECRET verbatim only for this command.

            <info>SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_KEY" %command.full_name%</info>
        HELP,
)]
final class RotateSecretsCommand extends Command
{
    public function __construct(private readonly SecretStore $store)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->store->rotate();
        $output->writeln(\sprintf('Re-encrypted %d %s.', $count, $count === 1 ? 'secret' : 'secrets'));

        return self::SUCCESS;
    }
}
