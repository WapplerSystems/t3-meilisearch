<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Integration\ExtIndex\Repository;

use Lochmueller\Index\Domain\Repository\PagesRepository;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendGroupRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Exception\Page\PageNotFoundException;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * EXT:index's pages repository with two changes. Swapped in via
 * Configuration/Services.yaml.
 *
 * 1. No crash on a deleted page. After a page is deleted, DataHandler's
 *    cache-clear hook hands its uid to EXT:index
 *    (DataHandlerUpdateHook::clearCacheCmd), which resolves the rootline to
 *    find the indexing configuration — and RootlineUtility throws "Broken
 *    rootline" for a deleted page. The delete itself is already done, but the
 *    backend request ends in an exception (seen with lochmueller/index 2.2.0,
 *    still the same code in 2.5.0). A deleted page has no configuration and
 *    nothing to index, so an empty rootline is the right answer; removing its
 *    documents is PageIndexSync's job.
 *
 * 2. Access-protected branches, opt-in per site. EXT:index collects child
 *    pages with the frontend restrictions of an anonymous visitor, so the
 *    traversal never descends below a page with fe_group set. On a site that
 *    sits mostly behind a login nothing is left to search. With
 *    `meilisearch.indexing.accessProtectedPages` the group restriction is
 *    dropped here (hidden, start/end time and deleted still apply). The
 *    documents get their effective groups from FileAccessResolver in
 *    IndexEventListener and the search filters by the visitor's groups.
 */
class TolerantPagesRepository extends PagesRepository
{
    /** @var array<string,bool> site identifier => accessProtectedPages */
    private array $protectedPagesSetting = [];

    public function __construct(
        ConnectionPool $connectionPool,
        private readonly SiteFinder $siteFinder,
    ) {
        parent::__construct($connectionPool);
    }

    public function getRootline(int $pageUid): array
    {
        try {
            return parent::getRootline($pageUid);
        } catch (PageNotFoundException) {
            return [];
        }
    }

    /**
     * @return iterable<int>
     */
    public function findChildPageUids(int $parentId): iterable
    {
        if (!$this->indexesAccessProtectedPages($parentId)) {
            yield from parent::findChildPageUids($parentId);
            return;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($this->getTableName());
        $restrictions = GeneralUtility::makeInstance(FrontendRestrictionContainer::class);
        $restrictions->removeByType(FrontendGroupRestriction::class);
        $queryBuilder->setRestrictions($restrictions);

        $statement = $queryBuilder->select('uid')
            ->from($this->getTableName())
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($parentId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('sys_language_uid', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->executeQuery();
        foreach ($statement->iterateAssociative() as $row) {
            yield (int)$row['uid'];
        }
    }

    private function indexesAccessProtectedPages(int $pageUid): bool
    {
        try {
            $site = $this->siteFinder->getSiteByPageId($pageUid);
        } catch (SiteNotFoundException) {
            return false;
        }
        $identifier = $site->getIdentifier();
        return $this->protectedPagesSetting[$identifier]
            ??= (bool)$site->getSettings()->get('meilisearch.indexing.accessProtectedPages', false);
    }
}
