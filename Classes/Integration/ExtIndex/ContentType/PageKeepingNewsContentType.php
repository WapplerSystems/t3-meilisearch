<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Integration\ExtIndex\ContentType;

use Lochmueller\Index\Indexing\Database\ContentType\NewsContentType;
use Lochmueller\Index\Indexing\Database\DatabaseIndexingDto;
use TYPO3\CMS\Core\Domain\Record;

/**
 * EXT:index's news content type without the two ways it loses pages. Swapped in
 * via Configuration/Services.yaml.
 *
 * NewsContentType::addVariants() treats every news plugin as a detail page: it
 * empties the queue — the page itself included — and refills it with one detail
 * URL per news record of type "default" (seen in lochmueller/index 2.5.0, still
 * the same code in 3.1.1). Two consequences:
 *
 * 1. A list page disappears from the index. A page whose news plugin only lists
 *    (archive, overview, year pages) gets no document at all, and if its news are
 *    of type "internal page" or "external link" there is not even a detail variant
 *    left. On kenston.com that dropped the publication overview and all twenty year
 *    pages.
 * 2. A second news plugin on the same page crashes. The first one left the queue
 *    empty, the second calls offsetGet(0) on it, and every reindex logs an
 *    OutOfRangeException ("SplDoublyLinkedList::offsetGet(): Argument #1 ($index)
 *    is out of range") for that page.
 *
 * Here the page stays. Detail variants are added only where this plugin renders the
 * detail view itself: news_newsdetail, or news_pi1 without a detailPid elsewhere.
 * A detail-only plugin (news_newsdetail) still replaces the page, as upstream does:
 * without a news argument it renders nothing worth finding.
 */
class PageKeepingNewsContentType extends NewsContentType
{
    /**
     * @param \SplQueue<DatabaseIndexingDto> $queue
     */
    public function addVariants(Record $record, \SplQueue &$queue): void
    {
        if ($queue->isEmpty()) {
            // An earlier detail plugin on this page has already replaced it.
            return;
        }
        /** @var DatabaseIndexingDto $dto */
        $dto = $queue->offsetGet(0);

        if ($record->getRecordType() === 'news_newsdetail') {
            parent::addVariants($record, $queue);
            return;
        }
        if (!$this->rendersDetailHere($record, $dto->pageUid)) {
            return;
        }
        foreach ($this->getNewsRecords($record, $dto->languageUid) as $news) {
            if ($news->getRecordType() !== '0') {
                continue;
            }
            $queue[] = new DatabaseIndexingDto($dto->title, $dto->content, $dto->pageUid, $dto->languageUid, [
                '_language' => $dto->languageUid,
                'tx_news_pi1' => [
                    'action' => 'detail',
                    'controller' => 'News',
                    'news' => $news->getUid(),
                ],
            ], $dto->site);
        }
    }

    /**
     * news_pi1 links to settings.detailPid when it is set; only without one (or
     * with this page) does the plugin show the detail view on its own page.
     */
    protected function rendersDetailHere(Record $record, int $pageUid): bool
    {
        $flexForm = $record->get('pi_flexform');
        $array = is_object($flexForm) && method_exists($flexForm, 'toArray') ? $flexForm->toArray() : [];
        $detailPid = $this->pageUid($array['additional']['settings']['detailPid'] ?? null);
        return $detailPid === 0 || $detailPid === $pageUid;
    }

    private function pageUid(mixed $value): int
    {
        if (is_iterable($value)) {
            foreach ($value as $item) {
                return $this->pageUid($item);
            }
            return 0;
        }
        if (is_object($value) && method_exists($value, 'get')) {
            return (int)$value->get('uid');
        }
        if (is_object($value) && method_exists($value, 'getUid')) {
            return (int)$value->getUid();
        }
        return (int)$value;
    }
}
