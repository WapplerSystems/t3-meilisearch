<?php

declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Command;

use Lochmueller\Index\Configuration\Configuration;
use Lochmueller\Index\Configuration\ConfigurationLoader;
use Lochmueller\Index\Indexing\ActiveIndexing;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Meilisearch\Service\PageIndexEligibility;
use WapplerSystems\Meilisearch\Service\Search\PageSearchTerms;
use WapplerSystems\Meilisearch\Service\SearchService;

/**
 * Propose search terms for the pages of a site (PageSearchTerms) and queue
 * the changed pages for re-indexing.
 *
 * Reads each page's indexed document (title and text as the index has them),
 * asks the model for the words visitors would search the page by, and stores
 * them in pages.tx_wsmeilisearch_search_terms of the page row or its
 * translation row. Terms an editor has entered are kept unless --overwrite.
 *
 * Page trees in meilisearch.searchTerms.excludedPageTrees are skipped — a
 * help with thousands of pages already speaks the visitors' language of the
 * software, and one model call per page there costs more than it finds.
 */
#[AsCommand(
    name: 'ws_meilisearch:page-search-terms',
    description: 'Propose the words visitors search each page by (stored per page, appended to the indexed text) and queue the pages for re-indexing.',
)]
final class PageSearchTermsCommand extends Command
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly ConnectionPool $connectionPool,
        private readonly PageIndexEligibility $eligibility,
        private readonly PageSearchTerms $searchTerms,
        private readonly SearchService $searchService,
        private readonly ConfigurationLoader $configurationLoader,
        private readonly ActiveIndexing $activeIndexing,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('site', InputArgument::REQUIRED, 'Site identifier.')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'Only this page uid (all languages).')
            ->addOption('language', 'l', InputOption::VALUE_REQUIRED, 'Only this language id.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many proposals (0 = no limit).', '0')
            ->addOption('overwrite', null, InputOption::VALUE_NONE, 'Replace terms that are already stored (also an editor\'s).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the proposals, store and queue nothing.')
            ->addOption('no-queue', null, InputOption::VALUE_NONE, 'Store the terms but do not queue the pages for re-indexing.')
            ->addOption('clear-excluded', null, InputOption::VALUE_NONE, 'Empty the terms of pages in meilisearch.searchTerms.excludedPageTrees (after adding a tree there) and queue them; proposes nothing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $site = $this->siteFinder->getSiteByIdentifier((string)$input->getArgument('site'));
        $dryRun = (bool)$input->getOption('dry-run');
        $overwrite = (bool)$input->getOption('overwrite');
        $limit = max(0, (int)$input->getOption('limit'));
        $onlyLanguage = $input->getOption('language') !== null ? (int)$input->getOption('language') : null;

        $pages = $input->getOption('page') !== null
            ? [(int)$input->getOption('page')]
            : $this->pagesOf($site);
        $excluded = $this->excludedTrees($site);
        $proposed = 0;
        $changedPages = [];
        if ($input->getOption('clear-excluded')) {
            // A tree added to the exclusion keeps the terms it got before:
            // blog posts on technical subjects got "IFC-Export Kurs,
            // LOIN-Schulung …" and outranked the help (04.12.2026).
            foreach ($pages as $pageUid) {
                if ($excluded === [] || !$this->inTrees($pageUid, $excluded)) {
                    continue;
                }
                foreach ($site->getLanguages() as $language) {
                    $row = $this->searchTerms->row($pageUid, $language->getLanguageId());
                    if ($row !== null && trim((string)($row[PageSearchTerms::COLUMN] ?? '')) !== '') {
                        $io->writeln(sprintf('clear %d/%d', $pageUid, $language->getLanguageId()));
                        if (!$dryRun) {
                            $this->searchTerms->store((int)$row['uid'], '');
                            $changedPages[$pageUid] = true;
                        }
                        $proposed++;
                    }
                }
            }
            $pages = [];
        }
        foreach ($pages as $pageUid) {
            if ($excluded !== [] && $this->inTrees($pageUid, $excluded)) {
                continue;
            }
            foreach ($site->getLanguages() as $language) {
                $languageId = $language->getLanguageId();
                if ($onlyLanguage !== null && $languageId !== $onlyLanguage) {
                    continue;
                }
                if ($this->eligibility->ineligibleReason($pageUid, $languageId, $site) !== null) {
                    continue;
                }
                $row = $this->searchTerms->row($pageUid, $languageId);
                if ($row === null) {
                    continue;
                }
                $stored = trim((string)($row[PageSearchTerms::COLUMN] ?? ''));
                if ($stored !== '' && !$overwrite) {
                    continue;
                }
                $docId = $languageId === 0 ? 'pages-' . $pageUid : 'pages-' . $pageUid . '-l' . $languageId;
                $document = $this->searchService->documents($site, [$docId])[0] ?? null;
                if ($document === null) {
                    continue;
                }
                $title = (string)($document['title'] ?? '');
                $text = PageSearchTerms::stripFrom((string)($document['content'] ?? ''), $stored);
                $terms = $this->searchTerms->propose($site, $title, $text, $language->getTitle());
                if ($terms === []) {
                    continue;
                }
                $line = implode(', ', $terms);
                $io->writeln(sprintf('%s  %s: %s', $docId, $title, $line));
                if (!$dryRun) {
                    $this->searchTerms->store((int)$row['uid'], $line);
                    $changedPages[$pageUid] = true;
                }
                $proposed++;
                if ($limit > 0 && $proposed >= $limit) {
                    break 2;
                }
            }
        }

        if (!$dryRun && !$input->getOption('no-queue')) {
            foreach (array_keys($changedPages) as $pageUid) {
                $configuration = $this->configurationLoader->loadByPageTraversing($pageUid);
                if ($configuration instanceof Configuration) {
                    $this->activeIndexing->fillQueue($configuration->modifyForPartialIndexing($pageUid), true);
                }
            }
        }
        $io->success(sprintf('%d changes%s, %d pages queued.', $proposed, $dryRun ? ' (dry run)' : '', $dryRun || $input->getOption('no-queue') ? 0 : count($changedPages)));

        return Command::SUCCESS;
    }

    /**
     * Default-language page uids below the site root, the root included.
     *
     * @return list<int>
     */
    private function pagesOf(Site $site): array
    {
        $all = [];
        $level = [$site->getRootPageId()];
        while ($level !== []) {
            array_push($all, ...$level);
            $qb = $this->connectionPool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $level = array_map('intval', $qb->select('uid')->from('pages')->where(
                $qb->expr()->in('pid', $qb->createNamedParameter($level, \TYPO3\CMS\Core\Database\Connection::PARAM_INT_ARRAY)),
                $qb->expr()->eq('sys_language_uid', 0),
                $qb->expr()->eq('deleted', 0),
            )->executeQuery()->fetchFirstColumn());
        }

        return $all;
    }

    /** @return list<int> */
    private function excludedTrees(Site $site): array
    {
        $value = $site->getSettings()->get('meilisearch.searchTerms.excludedPageTrees', []);
        if (!is_array($value)) {
            $value = explode(',', (string)$value);
        }

        return array_values(array_filter(array_map('intval', $value), static fn (int $uid): bool => $uid > 0));
    }

    /** @param list<int> $roots */
    private function inTrees(int $pageUid, array $roots): bool
    {
        $uid = $pageUid;
        for ($depth = 0; $uid > 0 && $depth < 30; $depth++) {
            if (in_array($uid, $roots, true)) {
                return true;
            }
            $qb = $this->connectionPool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $uid = (int)$qb->select('pid')->from('pages')->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($uid, \Doctrine\DBAL\ParameterType::INTEGER)),
            )->executeQuery()->fetchOne();
        }

        return false;
    }
}
