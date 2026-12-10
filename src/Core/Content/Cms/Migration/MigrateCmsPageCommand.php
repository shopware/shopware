<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[Package('discovery')]
#[AsCommand(name: 'cms:page:migrate-to-content-system', description: 'Rebuilds a CMS layout as an Experience Studio content layout')]
class MigrateCmsPageCommand extends Command
{
    private const PAGE_SIZE = 10;

    private const NEXT_PAGE = 'n';

    private const PREVIOUS_PAGE = 'p';

    /**
     * @param EntityRepository<CmsPageCollection> $cmsPageRepository
     */
    public function __construct(
        private readonly CmsPageMigrator $migrator,
        private readonly EntityRepository $cmsPageRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('cmsPageId', InputArgument::OPTIONAL, 'The id of the CMS page to migrate, asked for when omitted')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the migrated elements instead of saving them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $context = Context::createCLIContext();

        $cmsPageId = $input->getArgument('cmsPageId');
        if (!\is_string($cmsPageId) || $cmsPageId === '') {
            if (!$input->isInteractive()) {
                $io->error('Provide the id of the CMS page to migrate.');

                return self::INVALID;
            }

            $cmsPageId = $this->askForCmsPage($io, $context);
            if ($cmsPageId === null) {
                $io->error('There are no CMS pages to migrate.');

                return self::FAILURE;
            }
        }

        $result = $this->migrator->migrate(
            $cmsPageId,
            $context,
            (bool) $input->getOption('dry-run'),
        );

        if ($result->notes !== []) {
            $io->section('Migration notes');
            $io->listing($result->notes);
        }

        if ($result->layoutId === null) {
            $io->writeln((string) json_encode($result->payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
            $io->success(\sprintf('Dry run for root source "%s", nothing was saved.', $result->rootSource));

            return self::SUCCESS;
        }

        $io->success(\sprintf('Saved content layout %s with root source "%s".', $result->layoutId, $result->rootSource));

        return self::SUCCESS;
    }

    /**
     * Lists the pages by name, a page at a time, and returns the id of the chosen one.
     */
    private function askForCmsPage(SymfonyStyle $io, Context $context): ?string
    {
        $offset = 0;

        while (true) {
            $criteria = (new Criteria())
                ->addSorting(new FieldSorting('name'), new FieldSorting('id'))
                ->setOffset($offset)
                ->setLimit(self::PAGE_SIZE + 1);
            $pages = array_values($this->cmsPageRepository->search($criteria, $context)->getEntities()->getElements());

            if ($pages === []) {
                return null;
            }

            $ids = [];
            $choices = [];
            foreach (\array_slice($pages, 0, self::PAGE_SIZE) as $index => $page) {
                $number = $offset + $index + 1;
                $ids[$number] = $page->getId();
                $choices[$number] = \sprintf('%s (%s)', $page->getTranslation('name') ?? $page->getId(), $page->getType());
            }
            if (\count($pages) > self::PAGE_SIZE) {
                $choices[self::NEXT_PAGE] = 'Next page';
            }
            if ($offset > 0) {
                $choices[self::PREVIOUS_PAGE] = 'Previous page';
            }

            $question = new ChoiceQuestion('Please select a CMS page', $choices);
            // Symfony answers with the label when the choices form a list, this always answers with the key.
            $validate = $question->getValidator();
            \assert($validate !== null);
            $question->setValidator(static function (mixed $answer) use ($choices, $validate): string {
                if (\is_scalar($answer) && \array_key_exists((string) $answer, $choices)) {
                    return (string) $answer;
                }

                $answer = (string) $validate($answer);

                return \array_key_exists($answer, $choices) ? $answer : (string) array_search($answer, $choices, true);
            });
            $answer = (string) $io->askQuestion($question);

            if ($answer === self::NEXT_PAGE) {
                $offset += self::PAGE_SIZE;
            } elseif ($answer === self::PREVIOUS_PAGE) {
                $offset -= self::PAGE_SIZE;
            } else {
                return $ids[(int) $answer];
            }
        }
    }
}
