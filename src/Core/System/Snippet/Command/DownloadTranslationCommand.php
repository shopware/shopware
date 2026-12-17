<?php declare(strict_types=1);

namespace Shopware\Core\System\Snippet\Command;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Snippet\Command\Util\TranslationCommandHelper;
use Shopware\Core\System\Snippet\Service\AbstractTranslationLoader;
use Shopware\Core\System\Snippet\Service\TranslationArchiveLoader;
use Shopware\Core\System\Snippet\SnippetException;
use Shopware\Core\System\Snippet\Struct\TranslationConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[AsCommand(
    name: 'translation:download',
    description: 'Downloads all configured translations without creating languages or snippet sets.',
)]
class DownloadTranslationCommand extends Command
{
    private const FIRST_PACKAGED_RELEASE = '6.7.2.0';

    private const FIRST_PACKAGED_MAJOR = '6.7';

    /**
     * @internal
     */
    public function __construct(
        private readonly AbstractTranslationLoader $translationLoader,
        private readonly TranslationConfig $config,
        private readonly TranslationArchiveLoader $archiveLoader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('package', null, InputOption::VALUE_REQUIRED, 'Download one translation package by its exact name, e.g. "2026-12-01-c33e3ef" or "v6.7.16.2"');
        $this->addOption('release', null, InputOption::VALUE_REQUIRED, 'Download the translation package of a Shopware release, e.g. "6.7.16.2"');
        $this->addOption('major', null, InputOption::VALUE_REQUIRED, 'Download the newest translation package of a Shopware major, e.g. "6.7"');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $package = $input->getOption('package');
        $release = $input->getOption('release');
        $major = $input->getOption('major');

        if (\count(array_filter([$package, $release, $major], \is_string(...))) > 1) {
            $output->writeln('<error>Use only one of --package, --release and --major.</error>');

            return self::INVALID;
        }

        if (\is_string($release)) {
            if (preg_match('/^v?\d+(\.\d+){3}\z/', $release) !== 1) {
                $output->writeln(\sprintf('<error>"%s" is not a valid Shopware release, e.g. 6.7.16.2.</error>', OutputFormatter::escape($release)));

                return self::INVALID;
            }

            $release = ltrim($release, 'v');

            if (version_compare($release, self::FIRST_PACKAGED_RELEASE, '<')) {
                return $this->printNotPackaged($output);
            }

            $package = 'v' . $release;
        }

        if (\is_string($major)) {
            if (preg_match('/^v?\d+\.\d+\z/', $major) !== 1) {
                $output->writeln(\sprintf('<error>"%s" is not a valid Shopware major, e.g. 6.7.</error>', OutputFormatter::escape($major)));

                return self::INVALID;
            }

            $major = ltrim($major, 'v');

            if (version_compare($major, self::FIRST_PACKAGED_MAJOR, '<')) {
                return $this->printNotPackaged($output);
            }

            $package = 'v' . $major;
        }

        if (\is_string($package)) {
            return $this->downloadPackage($package, $output);
        }

        if ($this->config->archiveManifestUrl !== null) {
            try {
                $this->archiveLoader->download($this->config->locales);
                TranslationCommandHelper::printDownloadedFromArchive($output);

                return self::SUCCESS;
            } catch (SnippetException $e) {
                TranslationCommandHelper::printArchiveUnavailable($output, $e);
            }
        }

        TranslationCommandHelper::executeLoadWithProgressBar(
            $this->config->locales,
            $output,
            'Downloading translations',
            fn (string $locale) => $this->translationLoader->download($locale),
        );

        $output->write(\PHP_EOL);

        return self::SUCCESS;
    }

    private function printNotPackaged(OutputInterface $output): int
    {
        $output->writeln(\sprintf('<error>Translation packages are available from Shopware %s on.</error>', self::FIRST_PACKAGED_RELEASE));

        return self::INVALID;
    }

    // A requested package is never replaced by the file by file download, which would silently load another state
    private function downloadPackage(string $package, OutputInterface $output): int
    {
        try {
            $this->archiveLoader->downloadPackage($this->config->locales, $package);
        } catch (SnippetException $e) {
            $cause = $e->getPrevious() !== null ? \sprintf(' (%s)', trim($e->getPrevious()->getMessage())) : '';
            $output->writeln(\sprintf('<error>%s</error>', OutputFormatter::escape($e->getMessage() . $cause)));

            return self::FAILURE;
        }

        $output->writeln(\sprintf('Downloaded the translation package "%s".', $package));

        return self::SUCCESS;
    }
}
