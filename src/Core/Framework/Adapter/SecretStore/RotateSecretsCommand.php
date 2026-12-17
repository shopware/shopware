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
#[AsCommand(name: 'system:secret-store:rotate', description: 'Re-encrypt stored secrets with the current installation encryption key')]
final class RotateSecretsCommand extends Command
{
    public function __construct(private readonly SecretStore $store)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->store->rotate();
        $output->writeln(\sprintf('Re-encrypted %d secrets.', $count));

        return self::SUCCESS;
    }
}
