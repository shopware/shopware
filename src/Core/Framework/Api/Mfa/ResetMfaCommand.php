<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[Package('framework')]
#[AsCommand(name: 'user:reset-mfa', description: 'Revoke the local second factor and require authenticator setup')]
final class ResetMfaCommand extends Command
{
    public function __construct(private readonly Connection $connection, private readonly LocalMfa $mfa)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('username', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = $this->connection->fetchOne('SELECT id FROM user WHERE username = ?', [$input->getArgument('username')]);
        if (!$id) {
            $io->error('Unknown user.');

            return self::FAILURE;
        }
        if ($input->isInteractive() && !$io->confirm('Revoke sessions and require a new authenticator?', false)) {
            return self::FAILURE;
        }
        $token = $this->mfa->reset(Uuid::fromBytesToHex($id), null);
        $io->warning('Verify the user independently. Deliver this one-time setup ticket privately within 15 minutes.');
        $output->writeln($token);

        return self::SUCCESS;
    }
}
