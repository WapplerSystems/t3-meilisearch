<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service;

use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Contracts\HybridSearchOptions;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Configuration\SearchConfigurationProvider;
use WapplerSystems\Meilisearch\Event\AfterSearchEvent;
use WapplerSystems\Meilisearch\Event\BeforeSearchEvent;
use WapplerSystems\Meilisearch\Service\Rag\Statistics\UsageCounter;

/**
 * Frontend-facing search wrapper.
 *
 * Both keyword and hybrid paths use the raw Meilisearch SDK directly. SEAL's
 * highlight() returns through a `hitsToDocuments` generator that asserts every
 * requested highlight field is present in `_formatted` on every hit — but
 * Meilisearch only emits `_formatted` for fields the document actually has, so
 * the assertion fires on heterogeneous indexes where e.g. `subtitle` is only
 * set on pages. Going via the raw SDK sidesteps that and lets us use
 * attributesToCrop for snippet previews on both paths.
 *
 * Highlight/crop/marker/tag values come from meilisearch.frontend.* and
 * meilisearch.display.*.{highlight,crop} via SearchConfigurationProvider;
 * see settings.definitions.yaml and settings.yaml in the Set.
 */
final class SearchService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Hardcoded fallback for sites whose display config doesn't declare any
     * highlight attributes — preserves the original SearchService behaviour
     * if an integrator wipes meilisearch.display.* without replacing it.
     */
    private const FALLBACK_HIGHLIGHT_FIELDS = ['title', 'subtitle', 'description', 'abstract', 'keywords', 'teaser', 'bodytext'];
    private const FALLBACK_CROP_FIELDS = ['bodytext:200', 'description:200', 'teaser:200'];

    public function __construct(
        private readonly SearchEngineFactory $engineFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SearchConfigurationProvider $configProvider,
        private readonly QueryRecoveryService $queryRecovery,
        private readonly QueryVectorProvider $queryVectors,
        private readonly UsageCounter $usageCounter,
    ) {}

    /**
     * The documents with these ids, in the order asked, without vectors.
     * Ids the index does not hold are left out; a failing lookup returns none.
     * $filters are further filter expressions a document has to match (the
     * raw filters of a search, e.g. a product the conversation narrowed to).
     *
     * @param list<string> $ids
     * @param list<string> $filters
     * @return list<array<string,mixed>>
     */
    public function documents(Site $site, array $ids, array $filters = []): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        $client = $ids === [] ? null : $this->engineFactory->createClientForSite($site);
        if ($client === null) {
            return [];
        }
        $quote = static fn (string $value): string => '"' . str_replace(['"', '\\'], '', $value) . '"';
        try {
            $result = $client->index($this->engineFactory->getIndexName($site))->getDocuments(
                (new DocumentsQuery())
                    ->setFilter(['id IN [' . implode(', ', array_map($quote, $ids)) . ']', ...$filters])
                    ->setLimit(count($ids)),
            );
        } catch (\Throwable $e) {
            $this->logger?->warning('Documents by id failed: {message}', ['message' => $e->getMessage()]);

            return [];
        }
        $byId = [];
        foreach ($result->getResults() as $document) {
            $document = (array)$document;
            unset($document['_vectors']);
            $byId[(string)($document['id'] ?? '')] = $document;
        }

        return array_values(array_filter(array_map(static fn (string $id): ?array => $byId[$id] ?? null, $ids)));
    }

    /**
     * @param array{
     *     filters?: array<string,scalar|array<int,scalar>>,
     *     facets?: list<string>,
     *     page?: int,
     *     perPage?: int,
     *     hybrid?: bool,
     *     semanticRatio?: float,
     *     sort?: list<string>|string,
     * } $options
     */
    public function search(Site $site, string $query, array $options = []): SearchResult
    {
        // Types this site keeps out of the visitor-facing search on top of the
        // internal knowledge resources — read once here so every query below
        // (main, facet side queries, recovery) applies the same exclusion.
        $options['__excludedTypes'] = array_values(array_filter(array_map(
            'strval',
            (array)$site->getSettings()->get('meilisearch.search.excludedTypes', []),
        )));
        $before = new BeforeSearchEvent($query, $options, $site);
        $this->eventDispatcher->dispatch($before);

        if ($this->engineFactory->createClientForSite($site) === null) {
            $failed = SearchResult::failed();
            $this->eventDispatcher->dispatch(new AfterSearchEvent($before->query, $before->options, $failed, $site));
            return $failed;
        }

        $page = max(1, (int)($before->options['page'] ?? 1));
        $perPage = max(1, (int)($before->options['perPage'] ?? 20));
        $useHybrid = (bool)($before->options['hybrid'] ?? false)
            && trim((string)$site->getSettings()->get('meilisearch.embedder.source', '')) !== '';

        // Resolve the strategy here instead of inside directSearch so both
        // the recovery pass and the analytics row see the value that was
        // actually in force.
        $before->options['matchingStrategy'] = $this->resolveMatchingStrategy($site, $before->options);

        try {
            $result = $useHybrid
                ? $this->hybridSearch($site, $before->query, $before->options, $page, $perPage)
                : $this->keywordSearch($site, $before->query, $before->options, $page, $perPage);
            $result = $this->recoverIfEmpty($site, $before->query, $before->options, $page, $perPage, $useHybrid, $result);
        } catch (\Throwable $e) {
            $this->logger?->error('Meilisearch search failed: {message}', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
            // Not "no results": that hid a broken index for weeks (filter on an attribute the index did not have).
            // The page says the search is unavailable, and monitoring counts it.
            $result = SearchResult::failed();
            $this->usageCounter->increment($site->getIdentifier(), UsageCounter::SEARCH_FAILED);
        }

        // Hand the recovery outcome to the analytics listener: a row saying
        // "0 hits" reads very differently once it also says whether an
        // alternative was found, offered or applied.
        $before->options['__recovery'] = $result->recovery !== ''
            ? $result->recovery
            : ($result->alternatives !== [] ? 'offered' : ($result->totalHits === 0 ? 'none' : ''));
        $before->options['__alternatives'] = array_map(
            static fn (QueryAlternative $a): string => $a->kind . ':' . $a->query,
            $result->alternatives,
        );

        $after = new AfterSearchEvent($before->query, $before->options, $result, $site);
        $this->eventDispatcher->dispatch($after);
        return $after->result;
    }

    /**
     * Several searches in one Meilisearch round trip (multi-search), for
     * callers that need a batch at once — RAG retrieval runs the question and
     * each documentation query in every lane, up to sixteen searches that
     * used to go out one after another. Each request goes through the same
     * events and parameters as search(); query vectors are fetched in one
     * provider call first (QueryVectorProvider::warm()).
     *
     * Requests with facets need the single path (side queries) and take it;
     * one that comes back empty and allows zero-result recovery is repeated
     * on the single path, which recovers; the whole batch falls back to it
     * when the multi-search fails.
     *
     * @param list<array{0:string,1:array<string,mixed>}> $requests query and options, as for search()
     * @return list<SearchResult> in request order
     */
    public function searchMany(Site $site, array $requests): array
    {
        $client = $this->engineFactory->createClientForSite($site);
        if ($client === null || count($requests) < 2) {
            return array_map(fn (array $r): SearchResult => $this->search($site, $r[0], $r[1]), $requests);
        }
        $excludedTypes = array_values(array_filter(array_map(
            'strval',
            (array)$site->getSettings()->get('meilisearch.search.excludedTypes', []),
        )));
        $hasEmbedder = trim((string)$site->getSettings()->get('meilisearch.embedder.source', '')) !== '';

        $prepared = [];
        foreach ($requests as $position => [$query, $options]) {
            $options['__excludedTypes'] = $excludedTypes;
            $before = new BeforeSearchEvent($query, $options, $site);
            $this->eventDispatcher->dispatch($before);
            $before->options['matchingStrategy'] = $this->resolveMatchingStrategy($site, $before->options);
            $single = ($before->options['facets'] ?? []) !== [];
            $prepared[$position] = ['before' => $before, 'single' => $single];
        }

        $vectorTexts = [];
        foreach ($prepared as $item) {
            if (!$item['single'] && $hasEmbedder && (bool)($item['before']->options['hybrid'] ?? false)) {
                $vectorTexts[] = $this->vectorQueryFor($item['before']->query, $item['before']->options);
            }
        }
        $this->queryVectors->warm($site, $vectorTexts);

        $indexName = $this->engineFactory->getIndexName($site);
        $queries = [];
        foreach ($prepared as $position => $item) {
            if ($item['single']) {
                continue;
            }
            $before = $item['before'];
            $page = max(1, (int)($before->options['page'] ?? 1));
            $perPage = max(1, (int)($before->options['perPage'] ?? 20));
            $hybrid = $hasEmbedder && (bool)($before->options['hybrid'] ?? false) ? $this->hybridParams($site, $before->options) : null;
            [$params] = $this->buildSearchParams($site, $before->query, $before->options, $page, $perPage, $hybrid);
            $queries[$position] = ['indexUid' => $indexName, 'q' => $before->query] + $params;
            $prepared[$position]['page'] = $page;
            $prepared[$position]['perPage'] = $perPage;
        }

        $raw = [];
        if ($queries !== []) {
            try {
                $response = $client->multiSearch(array_map(
                    static fn (array $q): \Meilisearch\Contracts\SearchQuery => self::searchQuery($q),
                    array_values($queries),
                ));
                $raw = array_combine(array_keys($queries), array_slice((array)($response['results'] ?? []), 0, count($queries))) ?: [];
            } catch (\Throwable $e) {
                $this->logger?->warning('Multi-search failed, searching one by one: {message}', ['message' => $e->getMessage()]);
                return array_map(fn (array $r): SearchResult => $this->search($site, $r[0], $r[1]), $requests);
            }
        }

        $results = [];
        foreach ($prepared as $position => $item) {
            if ($item['single']) {
                $results[$position] = $this->search($site, $requests[$position][0], $requests[$position][1]);
                continue;
            }
            $before = $item['before'];
            $engine = is_array($raw[$position] ?? null) ? $raw[$position] : [];
            $hits = is_array($engine['hits'] ?? null) ? $engine['hits'] : [];
            if ($hits === [] && ($before->options['recover'] ?? true) !== false) {
                $results[$position] = $this->search($site, $requests[$position][0], $requests[$position][1]);
                continue;
            }
            $result = new SearchResult(
                hits: $hits,
                totalHits: (int)($engine['estimatedTotalHits'] ?? $engine['totalHits'] ?? count($hits)),
                facets: [],
                page: $item['page'],
                perPage: $item['perPage'],
            );
            $before->options['__recovery'] = $result->totalHits === 0 ? 'none' : '';
            $before->options['__alternatives'] = [];
            $after = new AfterSearchEvent($before->query, $before->options, $result, $site);
            $this->eventDispatcher->dispatch($after);
            $results[$position] = $after->result;
        }
        ksort($results);

        return array_values($results);
    }

    /**
     * @param array<string,mixed> $q indexUid, q and search parameters as directSearch() sends them
     */
    private static function searchQuery(array $q): \Meilisearch\Contracts\SearchQuery
    {
        $query = (new \Meilisearch\Contracts\SearchQuery())
            ->setIndexUid((string)$q['indexUid'])
            ->setQuery((string)$q['q'])
            ->setLimit((int)$q['limit'])
            ->setOffset((int)$q['offset']);
        if (isset($q['filter'])) {
            $query->setFilter(is_array($q['filter']) ? $q['filter'] : [$q['filter']]);
        }
        if (isset($q['hybrid'])) {
            $hybrid = new HybridSearchOptions();
            if (isset($q['hybrid']['semanticRatio'])) {
                $hybrid->setSemanticRatio((float)$q['hybrid']['semanticRatio']);
            }
            if (!empty($q['hybrid']['embedder'])) {
                $hybrid->setEmbedder((string)$q['hybrid']['embedder']);
            }
            $query->setHybrid($hybrid);
        }
        if (isset($q['vector'])) {
            $query->setVector($q['vector']);
        }
        if (isset($q['matchingStrategy'])) {
            $query->setMatchingStrategy((string)$q['matchingStrategy']);
        }
        if (isset($q['sort'])) {
            $query->setSort($q['sort']);
        }
        // A floor set by the caller (retrieval lanes) has to reach the engine
        // in the multi-search too; without these two the batched lane searches
        // ignored it and every lane kept its places whatever the score.
        if (isset($q['rankingScoreThreshold'])) {
            $query->setRankingScoreThreshold((float)$q['rankingScoreThreshold']);
        }
        if (isset($q['showRankingScore'])) {
            $query->setShowRankingScore((bool)$q['showRankingScore']);
        }
        $query->setAttributesToHighlight($q['attributesToHighlight'])
            ->setHighlightPreTag((string)$q['highlightPreTag'])
            ->setHighlightPostTag((string)$q['highlightPostTag'])
            ->setAttributesToCrop($q['attributesToCrop'])
            ->setCropMarker((string)$q['cropMarker']);

        return $query;
    }

    /**
     * Zero-result rescue. Asks QueryRecoveryService for near spellings that
     * do have hits, then decides how much to do with them:
     *
     *   • a single high-confidence alternative (typo fixed, compound split,
     *     tokens joined) is run for the visitor right away — landing on an
     *     empty page when one character was wrong is the worst outcome of
     *     the three;
     *   • anything else is handed to the template as "did you mean" chips,
     *     so relaxing the query stays the visitor's decision.
     *
     * Opt out per call with `['recover' => false]` — RAG retrieval does,
     * because it has its own fallback ladder and must not pay for a second.
     *
     * @param array<string,mixed> $options
     */
    private function recoverIfEmpty(
        Site $site,
        string $query,
        array $options,
        int $page,
        int $perPage,
        bool $useHybrid,
        SearchResult $result,
    ): SearchResult {
        if ($result->totalHits > 0 || trim($query) === '') {
            return $result;
        }
        if (($options['recover'] ?? true) === false) {
            return $result;
        }
        if (!(bool)$site->getSettings()->get('meilisearch.search.recovery.enabled', true)) {
            return $result;
        }

        $filter = $this->withKnowledgeResourceExclusion(
            $this->buildMeilisearchFilter((array)($options['filters'] ?? [])),
            $options,
        );
        $alternatives = $this->queryRecovery->recover(
            $site,
            $query,
            $filter,
            $useHybrid ? $this->hybridParams($site, $options) : null,
            $this->highlightFields($site),
            max(1, (int)$site->getSettings()->get('meilisearch.search.recovery.maxAlternatives', 4)),
        );
        if ($alternatives === []) {
            return $result;
        }

        $best = $alternatives[0];
        $autoApply = (bool)$site->getSettings()->get('meilisearch.search.recovery.autoApply', true);
        if (!$autoApply || !$best->getIsAutoApplicable()) {
            return $result->withRecovery($alternatives, originalQuery: $query);
        }

        // Re-run the real search with the better spelling. Deliberately
        // bypasses search() so no second recovery pass and no duplicate
        // Before/AfterSearchEvent can fire.
        $recoveredOptions = $options;
        $recoveredOptions['page'] = 1;
        try {
            $recovered = $useHybrid
                ? $this->hybridSearch($site, $best->query, $recoveredOptions, 1, $perPage)
                : $this->keywordSearch($site, $best->query, $recoveredOptions, 1, $perPage);
        } catch (\Throwable $e) {
            $this->logger?->warning('Recovered query "{query}" failed: {message}', [
                'query' => $best->query,
                'message' => $e->getMessage(),
            ]);
            return $result->withRecovery($alternatives, originalQuery: $query);
        }
        if ($recovered->totalHits < 1) {
            return $result->withRecovery($alternatives, originalQuery: $query);
        }

        return $recovered->withRecovery(
            alternatives: array_values(array_slice($alternatives, 1)),
            effectiveQuery: $best->query,
            originalQuery: $query,
            recovery: $best->kind,
        );
    }

    /**
     * @param array<string,mixed> $options
     */
    private function resolveMatchingStrategy(Site $site, array $options): string
    {
        $strategy = trim((string)($options['matchingStrategy'] ?? ''));
        if ($strategy !== '') {
            return $strategy;
        }
        return trim((string)$site->getSettings()->get('meilisearch.search.matchingStrategy', 'all'));
    }

    /**
     * Highlightable text fields — also the fields QueryRecoveryService
     * reads the correctly spelled word out of.
     *
     * @return list<string>
     */
    private function highlightFields(Site $site): array
    {
        $fields = $this->configProvider->highlightAttributes($site) ?: self::FALLBACK_HIGHLIGHT_FIELDS;
        if (!in_array('content', $fields, true)) {
            $fields[] = 'content';
        }
        return array_values($fields);
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function hybridParams(Site $site, array $options): array
    {
        return (new HybridSearchOptions())
            ->setEmbedder(EmbedderConfigurator::EMBEDDER_NAME)
            ->setSemanticRatio($this->resolveSemanticRatio($site, $options))
            ->toArray();
    }

    /**
     * The text the semantic half should be embedded from, which is not
     * necessarily the string the keyword half searches for.
     *
     * RAG retrieval condenses the visitor's question into a keyword query
     * before searching ("Wie erlaube ich Mitarbeitern zu sehen, wer welche
     * Lizenz belegt?" → "Lizenzbelegung anzeigen"). That rewrite exists for
     * the keyword half, and it earns its keep there. For the semantic half it
     * is destructive: the condensation drops the subject and the intent, and
     * an instruction-tuned embedder is trained on whole questions. Measured on
     * the live corpus, the example above ranks its document first when the
     * question is embedded as asked, and does not reach the context at all
     * when the condensed form is embedded instead.
     *
     * So the caller may pass the original wording as `vectorQuery` and let the
     * keyword query stay condensed. Both halves then get the form they were
     * built for. Without the option the two are the same string, which is what
     * the frontend search does — it has no rewrite step.
     *
     * Also deliberately read from the options rather than from the event
     * query: the stop-word stripper and the zero-result recovery both rewrite
     * `$query` on their way here, and neither should touch what gets embedded.
     *
     * @param array<string,mixed> $options
     */
    private function vectorQueryFor(string $query, array $options): string
    {
        $vectorQuery = trim((string)($options['vectorQuery'] ?? ''));

        return $vectorQuery !== '' ? $vectorQuery : $query;
    }

    /**
     * @param array<string,mixed> $options
     */
    private function keywordSearch(Site $site, string $query, array $options, int $page, int $perPage): SearchResult
    {
        return $this->directSearch($site, $query, $options, $page, $perPage, null);
    }

    /**
     * @param array<string,mixed> $options
     */
    private function hybridSearch(Site $site, string $query, array $options, int $page, int $perPage): SearchResult
    {
        return $this->directSearch($site, $query, $options, $page, $perPage, $this->hybridParams($site, $options));
    }

    /**
     * Single execution path against the raw Meilisearch SDK. Used by both
     * keyword and hybrid search. Pass `$hybridParams` from `HybridSearchOptions`
     * to enable the semantic blend; pass `null` for plain keyword search.
     *
     * @param array<string,mixed> $options
     * @param array<string,mixed>|null $hybridParams
     */
    private function directSearch(Site $site, string $query, array $options, int $page, int $perPage, ?array $hybridParams): SearchResult
    {
        $client = $this->engineFactory->createClientForSite($site);
        if ($client === null) {
            return SearchResult::empty();
        }
        $index = $client->index($this->engineFactory->getIndexName($site));
        [$params, $facets, $hybridParams] = $this->buildSearchParams($site, $query, $options, $page, $perPage, $hybridParams);

        $response = $index->search($query, $params);
        $raw = $response->toArray();

        $hits = is_array($raw['hits'] ?? null) ? $raw['hits'] : [];
        $total = (int)($raw['estimatedTotalHits'] ?? $raw['totalHits'] ?? count($hits));
        $facetDistribution = is_array($raw['facetDistribution'] ?? null) ? $raw['facetDistribution'] : [];

        // Disjunctive faceting: when the user has an active filter on a facet
        // attribute, the main query's facetDistribution for that attribute only
        // lists the values matching the filter — i.e. the OTHER checkboxes
        // disappear from the panel and the visitor can't switch within the
        // attribute without first clearing it. Fetch the un-filtered
        // distribution for each user-filtered attribute via side queries
        // (same query, all OTHER filters, no hits requested) and merge them in.
        $userFilters = (array)($options['filters'] ?? []);
        foreach ($facets as $facetField) {
            if (!array_key_exists($facetField, $userFilters)) {
                continue;
            }
            $sideFilters = $userFilters;
            unset($sideFilters[$facetField]);
            $sideParams = [
                'limit' => 0,
                'facets' => [$facetField],
            ];
            // Keep the knowledge_resource exclusion here too — without it the
            // side query (which drops the user's `type` filter) would list
            // knowledge_resource as an available facet value again.
            $sideFilter = $this->withKnowledgeResourceExclusion(
                $this->buildMeilisearchFilter($sideFilters),
                $options,
            );
            if ($sideFilter !== '') {
                $sideParams['filter'] = $sideFilter;
            }
            if ($hybridParams !== null) {
                $sideParams['hybrid'] = $hybridParams;
                // Same query, same vector — a side query that ranked
                // differently from the main one would count the wrong facet
                // values. Reuses the cached vector, no second roundtrip.
                if (isset($params['vector'])) {
                    $sideParams['vector'] = $params['vector'];
                }
            }
            try {
                $sideRaw = $index->search($query, $sideParams)->toArray();
                $sideDistribution = is_array($sideRaw['facetDistribution'] ?? null)
                    ? $sideRaw['facetDistribution']
                    : [];
                if (isset($sideDistribution[$facetField]) && is_array($sideDistribution[$facetField])) {
                    $facetDistribution[$facetField] = $sideDistribution[$facetField];
                }
            } catch (\Throwable $e) {
                // Side-query failure (rare — same engine, same index) is
                // non-fatal: the panel just falls back to the filtered
                // distribution for this attribute. Log and continue.
                $this->logger?->warning('Disjunctive facet side-query failed for {field}: {message}', [
                    'field' => $facetField,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return new SearchResult(
            hits: $hits,
            totalHits: $total,
            facets: $this->mapMeilisearchFacets($facetDistribution),
            page: $page,
            perPage: $perPage,
        );
    }


    /**
     * The Meilisearch search parameters for one query, shared by directSearch()
     * and searchMany(). Returns the parameters, the requested facets and the
     * hybrid block as actually used — null when the query vector was needed
     * but could not be had (see the comment inside).
     *
     * @param array<string,mixed> $options
     * @param array<string,mixed>|null $hybridParams
     * @return array{0:array<string,mixed>,1:list<string>,2:array<string,mixed>|null}
     */
    private function buildSearchParams(Site $site, string $query, array $options, int $page, int $perPage, ?array $hybridParams): array
    {
        $params = [
            'limit' => $perPage,
            'offset' => ($page - 1) * $perPage,
        ];

        // Knowledge resources are indexed for RAG-grounding but must not show
        // up in the FE result list. Excluded by default; callers that need
        // them (RAG retrieval) opt in via $options['includeKnowledgeResources'].
        // Applied to the main query AND every disjunctive-facet side query
        // below — otherwise removing the `type` filter for the side query
        // re-exposes knowledge_resource as a facet checkbox.
        $filter = $this->withKnowledgeResourceExclusion(
            $this->buildMeilisearchFilter((array)($options['filters'] ?? [])),
            $options,
        );
        if ($filter !== '') {
            $params['filter'] = $filter;
        }

        $facets = [];
        foreach ((array)($options['facets'] ?? []) as $facetField) {
            $field = (string)$facetField;
            if ($field !== '') {
                $facets[] = $field;
            }
        }
        if ($facets !== []) {
            $params['facets'] = $facets;
        }

        // With a `userProvided` embedder Meilisearch cannot embed the query
        // itself, so PHP supplies the vector (QueryVectorProvider). Without it
        // the hybrid block is theatre: the semantic half has nothing to compare
        // against, every ratio up to 0.5 measures the same as keyword-only, and
        // 1.0 returns nothing. So if the vector is needed but unavailable —
        // provider down, quota reached, wrong dimensions — drop the hybrid
        // block and search by keyword, which is what those searches were
        // effectively doing anyway, only now it is deliberate and logged.
        if ($hybridParams !== null) {
            $vector = $this->queryVectors->forQuery($site, $this->vectorQueryFor($query, $options));
            if ($vector !== null) {
                $params['vector'] = $vector;
            } elseif ($this->queryVectors->isNeeded($site)) {
                $hybridParams = null;
            }
        }
        if ($hybridParams !== null) {
            $params['hybrid'] = $hybridParams;
        }

        // matchingStrategy lets the caller switch Meilisearch's
        // "which tokens may be dropped if the corpus has no document
        // matching all of them?" behaviour. Three modes:
        //  - "last"      (Meilisearch default): drop trailing tokens.
        //                FE-search returns "tokenA OR tokenB"-style
        //                matches for a two-word query like "foo bar", which
        //                surfaces docs that only mention one of the
        //                words — confusing for users who typed a 2-word
        //                product name expecting an exact-phrase intent.
        //  - "all":      require every query token. Strict AND.
        //  - "frequency": drop the highest-frequency tokens first.
        //                Used by RAG retrieval for verb-led questions.
        // Callers explicitly opt in via the option; otherwise the
        // SearchConfigurationProvider site-setting controls the default.
        $strategy = $this->resolveMatchingStrategy($site, $options);
        if ($strategy !== '') {
            $params['matchingStrategy'] = $strategy;
        }

        // Callers that add documents on their own terms (a listener filling the
        // context from another language) need a floor: without one a search
        // always returns its top hits, relevant or not.
        if (isset($options['rankingScoreThreshold']) && is_numeric($options['rankingScoreThreshold'])) {
            $params['rankingScoreThreshold'] = max(0.0, min(1.0, (float)$options['rankingScoreThreshold']));
            $params['showRankingScore'] = true;
        }

        $sort = [];
        foreach ($this->normalizeSort($options['sort'] ?? null) as [$field, $direction]) {
            $sort[] = $field . ':' . $direction;
        }
        if ($sort !== []) {
            $params['sort'] = $sort;
        }

        $highlightFields = $this->configProvider->highlightAttributes($site) ?: self::FALLBACK_HIGHLIGHT_FIELDS;
        $cropFields = $this->configProvider->cropAttributes($site) ?: self::FALLBACK_CROP_FIELDS;
        // `content` is the canonical full-text field (page body, file text).
        // Always make it highlightable + croppable so result templates can
        // render a snippet even for docs without a dedicated description /
        // teaser — e.g. Content-Block pages whose body lives only in `content`.
        if (!in_array('content', $highlightFields, true)) {
            $highlightFields[] = 'content';
        }
        $hasContentCrop = false;
        foreach ($cropFields as $cropField) {
            if ($cropField === 'content' || str_starts_with((string)$cropField, 'content:')) {
                $hasContentCrop = true;
                break;
            }
        }
        if (!$hasContentCrop) {
            $cropFields[] = 'content:' . (int)$site->getSettings()->get('meilisearch.frontend.cropLength', 200);
        }
        $params['attributesToHighlight'] = $highlightFields;
        $params['highlightPreTag'] = $this->configProvider->highlightPreTag($site);
        $params['highlightPostTag'] = $this->configProvider->highlightPostTag($site);
        $params['attributesToCrop'] = $cropFields;
        $params['cropMarker'] = $this->configProvider->cropMarker($site);

        return [$params, $facets, $hybridParams];
    }

    /**
     * @param array<string,mixed> $options
     */
    private function resolveSemanticRatio(Site $site, array $options): float
    {
        if (array_key_exists('semanticRatio', $options) && is_numeric($options['semanticRatio'])) {
            return $this->clampRatio((float)$options['semanticRatio']);
        }
        return $this->clampRatio((float)$site->getSettings()->get('meilisearch.embedder.semanticRatio', 0.5));
    }

    private function clampRatio(float $ratio): float
    {
        return max(0.0, min(1.0, $ratio));
    }

    /**
     * Normalize the `sort` option into [field, direction] pairs.
     * Accepts:
     *  - a string `"field:desc"` (single sort)
     *  - a list of strings `["fileSize:desc", "title:asc"]` (multi-sort)
     *  - a list of [field, direction] tuples
     * Unknown directions default to asc — keyword that always works in both
     * SEAL and Meilisearch syntax. Empty / malformed entries are skipped so
     * a stray "" from a form submission doesn't poison the whole sort.
     *
     * @return iterable<array{0:string,1:'asc'|'desc'}>
     */
    private function normalizeSort(mixed $raw): iterable
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return;
        }
        $entries = is_array($raw) ? $raw : [$raw];
        foreach ($entries as $entry) {
            if (is_string($entry) && $entry !== '') {
                $parts = explode(':', $entry, 2);
                $field = trim($parts[0] ?? '');
                $dir = strtolower(trim($parts[1] ?? 'asc'));
            } elseif (is_array($entry) && count($entry) >= 2) {
                $field = trim((string)$entry[0]);
                $dir = strtolower(trim((string)$entry[1]));
            } else {
                continue;
            }
            if ($field === '') {
                continue;
            }
            yield [$field, $dir === 'desc' ? 'desc' : 'asc'];
        }
    }

    /**
     * Translate the same options.filters shape used by SEAL into a Meilisearch
     * filter expression. Strings are wrapped in double quotes; embedded quotes
     * are escaped. Numeric / boolean values are emitted unquoted so they hit
     * Meilisearch's numeric/boolean comparison.
     *
     * @param array<string,mixed> $options
     */
    private function withKnowledgeResourceExclusion(string $filter, array $options): string
    {
        if ($options['includeKnowledgeResources'] ?? false) {
            return $filter;
        }
        // Page passages of files (FilePassageSchemaProvider) are grounding
        // for the assistant like knowledge resources: one manual would
        // otherwise fill the result list with forty of its pages.
        $types = array_unique(array_merge(['knowledge_resource', 'file_passage'], (array)($options['__excludedTypes'] ?? [])));
        $exclude = implode(' AND ', array_map(
            static fn (string $type): string => 'type != "' . addcslashes($type, '"\\') . '"',
            $types,
        ));
        return $filter !== '' ? '(' . $filter . ') AND ' . $exclude : $exclude;
    }

    /**
     * Translate the same options.filters shape used by SEAL into a Meilisearch
     * filter expression. Strings are wrapped in double quotes; embedded quotes
     * are escaped. Numeric / boolean values are emitted unquoted so they hit
     * Meilisearch's numeric/boolean comparison.
     *
     * @param array<string,scalar|array<int,scalar>> $filters
     */
    private function buildMeilisearchFilter(array $filters): string
    {
        $parts = [];
        // Reserved key: AccessControlFilter (and any future caller that
        // needs a compound expression like `accessGroups IS EMPTY OR
        // accessGroups IN […]`) stores raw Meilisearch filter strings
        // under `__rawFilters`. They're AND-conjoined with the regular
        // field=value filters and with each other, each one parenthesised:
        // AND binds tighter than OR, so an unwrapped `a OR b` next to an
        // access expression would read `a OR (b AND access)` and let every
        // `a` document past the access check.
        $rawFilters = $filters['__rawFilters'] ?? null;
        unset($filters['__rawFilters']);
        if (is_array($rawFilters)) {
            foreach ($rawFilters as $expression) {
                $expression = trim((string)$expression);
                if ($expression !== '') {
                    $parts[] = '(' . $expression . ')';
                }
            }
        }
        foreach ($filters as $field => $value) {
            $field = (string)$field;
            if ($field === '') {
                continue;
            }
            if (is_array($value)) {
                $value = array_values(array_filter($value, static fn ($v) => $v !== '' && $v !== null));
                if ($value === []) {
                    continue;
                }
                $encoded = array_map(fn ($v) => $this->encodeFilterValue($v), $value);
                $parts[] = $field . ' IN [' . implode(', ', $encoded) . ']';
                continue;
            }
            if ($value === '' || $value === null) {
                continue;
            }
            $parts[] = $field . ' = ' . $this->encodeFilterValue($value);
        }
        return implode(' AND ', $parts);
    }

    private function encodeFilterValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        $string = (string)$value;
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $string) . '"';
    }

    /**
     * Meilisearch returns facetDistribution as flat {attribute => {value => count}}.
     *
     * @param array<string,mixed> $distribution
     * @return array<string,array<string,int>>
     */
    private function mapMeilisearchFacets(array $distribution): array
    {
        $out = [];
        foreach ($distribution as $field => $values) {
            if (!is_array($values)) {
                continue;
            }
            $flattened = [];
            foreach ($values as $value => $count) {
                $flattened[(string)$value] = (int)$count;
            }
            if ($flattened !== []) {
                $out[(string)$field] = $flattened;
            }
        }
        return $out;
    }
}