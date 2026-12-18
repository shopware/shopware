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
    description: 'Re-encrypt stored secrets and import legacy credentials with the current installation key',
    help: <<<'HELP'
        Legacy credentials are imported even when the current encryption key stays the same.
        To rotate the key, configure the new SHOPWARE_ENCRYPTION_KEY before running this command.
        For the first switch from an unchanged APP_SECRET, run <info>%command.full_name%</info>.
        For any other rotation, supply the former encryption key or APP_SECRET verbatim only for this command.

            <info>SHOPWARE_PREVIOUS_ENCRYPTION_KEY="$OLD_KEY" %command.full_name%</info>

        If APP_SECRET changed since the legacy credentials were written, pass its former raw value only for this run.

            <info>SHOPWARE_PREVIOUS_APP_SECRET="$OLD_APP_SECRET" %command.full_name%</info>
        HELP,
)]
final class RotateSecretsCommand extends Command
{
    /**
     * @param iterable<LegacySecretImporter> $importers
     */
    public function __construct(
        private readonly SecretStore $store,
        private readonly iterable $importers = [],
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->store->rotate();
        $imported = 0;
        foreach ($this->importers as $importer) {
            $imported += $importer->importLegacySecrets();
        }

        $output->writeln(\sprintf('Re-encrypted %d %s.', $count, $count === 1 ? 'secret' : 'secrets'));
        $output->writeln(\sprintf('Imported %d legacy %s.', $imported, $imported === 1 ? 'secret' : 'secrets'));

        return self::SUCCESS;
    }
}
