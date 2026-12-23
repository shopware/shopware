<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Command;

use Shopware\Core\DevOps\Tax\DefaultTaxRatesDatasetFile;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesRewriter;
use Shopware\Core\DevOps\Tax\MonorepoCheck;
use Shopware\Core\DevOps\Tax\Source\GovUkClient;
use Shopware\Core\DevOps\Tax\Source\PublishedCountryRates;
use Shopware\Core\DevOps\Tax\Source\TedbClient;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[Package('checkout')]
#[AsCommand(
    name: 'sync:tax:default-rates',
    description: 'Rewrite the default tax rates dataset with the rates published by TEDB and GOV.UK',
)]
class SyncTaxDefaultRatesCommand extends Command
{
    private const UNITED_KINGDOM = 'GB';

    public function __construct(
        private readonly MonorepoCheck $monorepoCheck,
        private readonly DefaultTaxRatesDatasetFile $datasetFile,
        private readonly TedbClient $tedbClient,
        private readonly GovUkClient $govUkClient,
        private readonly DefaultTaxRatesRewriter $rewriter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('date', null, InputOption::VALUE_REQUIRED, 'The day the published rates are read for (Y-m-d), today in UTC by default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->monorepoCheck->isMonorepo()) {
            $io->error('This command only runs inside a shopware/platform checkout.');

            return self::FAILURE;
        }

        $date = $input->getOption('date') ?? gmdate('Y-m-d');
        if (!\is_string($date) || !$this->isDate($date)) {
            $io->error('The option "--date" has to be a date of the format Y-m-d.');

            return self::FAILURE;
        }

        $raw = $this->datasetFile->read();
        $dataset = $this->datasetFile->decode($raw);
        $countries = array_values(array_filter(array_map(strval(...), array_keys($dataset)), static fn (string $iso): bool => $iso !== 'unresolved'));

        try {
            $published = $this->fetchPublishedRates($countries, $date);
        } catch (TaxException $e) {
            $io->error([$e->getMessage() . '.', 'Nothing was written.']);

            return self::FAILURE;
        }

        $rewrite = $this->rewriter->rewrite($dataset, $published, $date);
        $encoded = $this->rewriter->encode($rewrite->dataset);

        $uncovered = array_diff($countries, array_keys($published));
        if ($uncovered !== []) {
            $io->warning('No source publishes the rates of ' . implode(', ', $uncovered) . ', they stay as they are.');
        }

        if ($encoded === $raw) {
            $io->writeln('Dataset unchanged.');

            return self::SUCCESS;
        }

        $this->datasetFile->write($encoded);

        $io->writeln($rewrite->changes === [] ? ['Dataset reformatted.'] : $rewrite->changes);

        $unresolved = array_keys($rewrite->dataset['unresolved'] ?? []);
        if ($unresolved !== []) {
            $io->writeln('Unresolved: ' . implode(', ', $unresolved));
        }

        return self::SUCCESS;
    }

    /**
     * @param list<string> $countries
     *
     * @return array<string, PublishedCountryRates>
     */
    private function fetchPublishedRates(array $countries, string $date): array
    {
        $memberStates = array_values(array_filter($countries, TedbClient::supports(...)));
        if ($memberStates === []) {
            throw TaxException::publishedRatesUnusable('TEDB', 'the dataset holds no country it publishes a rate for');
        }

        $published = $this->tedbClient->fetch($memberStates, $date);

        if (\in_array(self::UNITED_KINGDOM, $countries, true)) {
            $published[self::UNITED_KINGDOM] = $this->govUkClient->fetch();
        }

        return $published;
    }

    private function isDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
