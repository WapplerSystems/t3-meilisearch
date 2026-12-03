<?php

declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Search;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Service\Llm\LlmOptions;
use WapplerSystems\Meilisearch\Service\Llm\LlmProviderRegistry;

/**
 * Words a visitor would search a page by, also those the page never uses.
 *
 * Search and chat match the visitor's words against the page. A company
 * website calls its job ads "Karriere"; the visitor asks for
 * "Stellenanzeigen", and among ten thousand help pages the short career page
 * lost to a lesson on "betroffene Stellen anzeigen" (LINEAR, 04.12.2026). The
 * model proposes such words once per page (doc2query); they are stored in
 * pages.tx_wsmeilisearch_search_terms, where an editor can correct them, and
 * appended to the page's text when it is indexed — so they reach the keyword
 * and the vector search alike, with no change to the index schema.
 */
final class PageSearchTerms
{
    public const COLUMN = 'tx_wsmeilisearch_search_terms';

    private const PROMPT = 'You help visitors find the pages of a company website. Given the title and text of one page, write up to %1$d words or short phrases (at most four words each) that a visitor might type into the website\'s search or chat when looking for what this page is for. Describe the purpose of the page in the visitor\'s everyday words, including synonyms the page itself does not use (for a careers page e.g. "Stellenanzeigen", "Jobs", "offene Stellen", "Bewerbung"; for a contact page "Telefonnummer", "Ansprechpartner"). Never list technical subjects, products or software functions the page only mentions (e.g. heat load, cooling load, standards): those belong to the software help, and a visitor asking about them must not land on this page. Write them in %2$s. One per line, no numbering, no explanation.';

    public function __construct(
        private readonly LlmProviderRegistry $providerRegistry,
        private readonly ConnectionPool $connectionPool,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Proposed terms for a page, [] when the model is not configured or fails.
     *
     * @return list<string>
     */
    public function propose(Site $site, string $title, string $text, string $languageLabel): array
    {
        $settings = $site->getSettings();
        $provider = $this->providerRegistry->get(trim((string)$settings->get('meilisearch.rag.provider', '')));
        if ($provider === null || trim($title . $text) === '') {
            return [];
        }
        $count = max(3, min(20, (int)$settings->get('meilisearch.searchTerms.count', 10)));
        $messages = [
            ['role' => 'system', 'content' => sprintf(self::PROMPT, $count, $languageLabel)],
            ['role' => 'user', 'content' => 'Title: ' . $title . "\n\n" . mb_substr(trim($text), 0, 2500)],
        ];
        try {
            $answer = $provider->complete($messages, ['temperature' => 0.0, 'maxTokens' => 16 * $count] + LlmOptions::forHelpers(LlmOptions::fromSettings($settings)));
        } catch (\Throwable $e) {
            $this->logger?->warning('Search terms for "{title}" failed: {message}', ['title' => $title, 'message' => $e->getMessage()]);

            return [];
        }

        return self::parse($answer, $title, $count);
    }

    /**
     * Lines of the model's answer as terms: without bullets and quotes, no
     * duplicates, nothing the title already says, at most $count.
     *
     * @return list<string>
     */
    public static function parse(string $answer, string $title, int $count): array
    {
        $titleLower = mb_strtolower($title);
        $terms = [];
        foreach (preg_split('/\R|,/u', $answer) ?: [] as $line) {
            // Markdown emphasis ("**Unternehmensprofil**") is no part of a term.
            $term = trim((string)preg_replace(['/\*+|_{2,}/u', '/^\s*(?:[-•]|\d+[.)])\s*/u', '/^["\'`„“”]+|["\'`„“”.]+$/u'], '', trim($line)));
            $key = mb_strtolower($term);
            if ($term === '' || mb_strlen($term) > 60 || $key === $titleLower || isset($terms[$key])) {
                continue;
            }
            $terms[$key] = $term;
        }

        return array_slice(array_values($terms), 0, $count);
    }

    /**
     * The stored terms of a page in a language ('' when none): the page row
     * for the default language, its translation row otherwise.
     */
    public function stored(int $pageUid, int $languageId): string
    {
        $row = $this->row($pageUid, $languageId);

        return $row === null ? '' : trim((string)($row[self::COLUMN] ?? ''));
    }

    /**
     * The row that holds the terms of a page in a language, null when the
     * page has no row in that language.
     *
     * @return array<string,mixed>|null
     */
    public function row(int $pageUid, int $languageId): ?array
    {
        try {
            $qb = $this->connectionPool->getQueryBuilderForTable('pages');
            $qb->getRestrictions()->removeAll();
            $qb->select('uid', self::COLUMN)->from('pages')->where($qb->expr()->eq('deleted', 0));
            if ($languageId === 0) {
                $qb->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($pageUid, \Doctrine\DBAL\ParameterType::INTEGER)));
            } else {
                $qb->andWhere(
                    $qb->expr()->eq('l10n_parent', $qb->createNamedParameter($pageUid, \Doctrine\DBAL\ParameterType::INTEGER)),
                    $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($languageId, \Doctrine\DBAL\ParameterType::INTEGER)),
                );
            }
            $row = $qb->setMaxResults(1)->executeQuery()->fetchAssociative();
        } catch (\Throwable $e) {
            // The column may not exist yet during the first deploy.
            $this->logger?->debug('Search terms row of page {uid} not readable: {message}', ['uid' => $pageUid, 'message' => $e->getMessage()]);

            return null;
        }

        return $row === false ? null : $row;
    }

    public function store(int $rowUid, string $terms): void
    {
        $this->connectionPool->getConnectionForTable('pages')->update('pages', [self::COLUMN => $terms], ['uid' => $rowUid]);
    }

    /**
     * The page text with the terms appended, as indexed.
     */
    public static function appendTo(string $content, string $terms): string
    {
        $terms = trim($terms);

        return $terms === '' ? $content : rtrim($content) . "\n\n" . $terms;
    }

    /**
     * The page text without terms appended earlier, so a new proposal is not
     * fed its own previous answer.
     */
    public static function stripFrom(string $content, string $terms): string
    {
        $terms = trim($terms);
        $content = rtrim($content);
        if ($terms !== '' && str_ends_with($content, $terms)) {
            return rtrim(mb_substr($content, 0, mb_strlen($content) - mb_strlen($terms)));
        }

        return $content;
    }
}
