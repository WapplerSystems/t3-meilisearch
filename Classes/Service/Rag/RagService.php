<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Event\AfterRagAnswerEvent;
use WapplerSystems\Meilisearch\Event\RagAnswerGuardEvent;
use WapplerSystems\Meilisearch\Event\BeforeLlmCallEvent;
use WapplerSystems\Meilisearch\Event\BeforeRagQueryEvent;
use WapplerSystems\Meilisearch\Event\RagCitationLabelsEvent;
use WapplerSystems\Meilisearch\Event\RagClarificationEvent;
use WapplerSystems\Meilisearch\Event\RagContextEntriesEvent;
use WapplerSystems\Meilisearch\Event\RagContextHitsEvent;
use WapplerSystems\Meilisearch\Event\RagAnswerNotesEvent;
use WapplerSystems\Meilisearch\Event\RagScopeOptionsEvent;
use WapplerSystems\Meilisearch\Service\Llm\LlmException;
use WapplerSystems\Meilisearch\Service\Rag\Escalation\Escalation;
use WapplerSystems\Meilisearch\Service\Rag\Escalation\EscalationResolver;
use WapplerSystems\Meilisearch\Service\Llm\LlmProviderInterface;
use WapplerSystems\Meilisearch\Service\Llm\LlmOptions;
use WapplerSystems\Meilisearch\Service\Llm\LlmProviderRegistry;
use WapplerSystems\Meilisearch\Service\SearchResult;
use WapplerSystems\Meilisearch\Service\SearchService;
use WapplerSystems\Meilisearch\Service\Rag\Statistics\UsageCounter;

/**
 * Retrieval-Augmented Generation orchestrator.
 *
 * Flow:
 *   1. Run a search (hybrid if both useHybrid setting + embedder configured)
 *      to fetch the top-N hits for the question.
 *   2. Build a chat prompt that pins the LLM to those hits and asks it to
 *      cite them by id.
 *   3. Call the configured LLM provider.
 *   4. Parse `[id=...]` markers from the response and zip them back to the
 *      original hits so the template can render clickable citations.
 *
 * Failures degrade gracefully: an LlmException turns into RagAnswer::failed,
 * keeping the surrounding page rendering alive.
 */
final class RagService implements LoggerAwareInterface
{
    /** Words of a reaction to the previous answer, no subject of their own (withOwnWording()). */
    /** Words of a follow-up that point back to the previous turn, see isTopicChange(). */
    private const REFERRING_WORDS = [
        'das', 'dies', 'diese', 'dieser', 'dieses', 'es', 'dort', 'dafür', 'dazu', 'damit', 'davon', 'darin',
        'hier', 'hierfür', 'dann', 'auch', 'noch', 'dasselbe', 'genauso', 'ebenso', 'trotzdem', 'immer',
        'it', 'this', 'that', 'these', 'those', 'there', 'then', 'also', 'same', 'still',
        'dat', 'deze', 'daar', 'ook', 'to', 'tam', 'też', 'bu', 'şu', 'это', 'там',
    ];

    private const REACTION_WORDS = [
        'verstehe', 'versteh', 'nicht', 'bitte', 'genauer', 'einfacher', 'ausführlicher', 'kürzer', 'erklären',
        'erkläre', 'nochmal', 'danke', 'vielen', 'meinst', 'beispiel', 'understand', 'please', 'explain', 'simpler',
        'again', 'thanks', 'example', 'sicher', 'glaube', 'stimmt', 'falsch', 'richtig', 'wirklich', 'korrekt',
        'think', 'wrong', 'really', 'correct', 'right',
    ];

    /**
     * Words of a follow-up that ask for more or other detail of the same
     * thing, no subject of their own: "genau beschreibung wie" and "inklusive
     * einheit" counted as a new subject (two unknown words of five letters),
     * the conversation was dropped from the search and none of the pages
     * cited before came back (LINEAR 22.12.2026, 2.2: a7038699, d537d59a).
     * Not counted by isTopicChange() and namesOwnTerm().
     */
    private const REQUEST_WORDS = [
        'genau', 'genaue', 'genauen', 'genauere', 'beschreibung', 'beschreiben', 'beschreibe', 'inklusive', 'inkl',
        'detailliert', 'detaillierte', 'details', 'detail', 'schritt', 'schritte', 'schritten', 'anleitung',
        'erklärung', 'ausführlich', 'ausführliche', 'konkret', 'konkreter', 'nochmals', 'zeigen', 'information',
        'informationen', 'infos', 'weitere', 'weiteren', 'mehr', 'welche', 'welcher', 'welches', 'woher',
        'exactly', 'exact', 'description', 'describe', 'including', 'detailed', 'steps', 'instructions',
        'explanation', 'more', 'which',
    ];

    /**
     * How many extra hits to fetch when identical documents are collapsed.
     * Four is the size of the largest reuse group observed in a production
     * knowledge base (one topic under four schema generators), so a context
     * of N still fills up when every hit has three twins.
     */
    private const COLLAPSE_OVERFETCH = 4;

    /**
     * Over-fetch when release copies are collapsed by title. Measured on a
     * production knowledge base: a question about the software protection returns
     * 25 hits carrying five distinct titles — six copies of one topic, one per
     * documented release and product. Fetching four times the context size is
     * then not enough to fill it with five different documents.
     */
    private const TITLE_COLLAPSE_OVERFETCH = 8;

    /** Hard ceiling so a large maxContextHits cannot turn into a huge query. */
    private const COLLAPSE_MAX_FETCH = 50;

    /** Side queries per answer for swapping an older release copy for the current one. */
    private const CURRENT_RELEASE_LOOKUPS = 5;

    use LoggerAwareTrait;

    /**
     * Citation patterns. We grab every `[...]` block (excluding nested
     * brackets) and then pick id-shaped tokens out of the inner text — the
     * final filter against $validIds keeps random brackets (markdown links,
     * regex literals, …) from leaking through.
     *
     * Forms the LLM has been observed to emit despite the prompt asking for
     * plain `[id]`:
     *   [pages-42]                    (the intended form)
     *   [id=pages-42]                 (LLM treated "id" in the prompt as a key)
     *   [id=pages-42, id=news-7]      (multiple grouped in one bracket)
     *   [pages-42, news-7]            (bare, comma-separated)
     *   [pages-42][news-7]            (chained)
     * The block+token approach catches all of these.
     */
    private const CITATION_BLOCK_PATTERN = '/\[([^\[\]]+)\]/';

    /**
     * Marker the system prompt tells the model to put in front of a reply to
     * a question outside the assistant's subject (a recipe, a joke, politics,
     * a jailbreak attempt).
     *
     * Without it, "not my subject" and "my sources do not cover this" were
     * indistinguishable: both cite nothing, so both got the contact card and
     * the support team received chat logs about cooking recipes. The
     * model is the only part of the pipeline that can tell the two apart, and
     * a marker in the reply costs nothing, where a separate triage call would
     * add a round trip to every question. The marker never reaches the
     * visitor: the stream holds back a reply's first characters until it is
     * clear whether they spell the marker, and the final text drops it
     * wherever the model put it.
     */
    public const OUT_OF_SCOPE_MARKER = '[out-of-scope]';
    /**
     * Topic tag the prompt may ask for in front of a reply, e.g. "[topic:sales]"
     * for a question about prices. Only keys listed in meilisearch.rag.topics
     * count; the contact card can then point to the right team
     * (RagEscalationEvent::$topic). Stripped like the out-of-scope marker.
     */
    public const TOPIC_TAG_FORMAT = '[topic:%s]';
    /** Context id of the site's fixed facts, see withFixedFacts(). */
    public const FIXED_FACTS_ID = 'site-facts';
    /** Context id of the site's fact sheet, see withFixedFacts(). */
    public const FACT_SHEET_ID = 'site-fact-sheet';
    /** Tolerant form for the final text: case, spaces, `_` or a missing hyphen. */
    private const OUT_OF_SCOPE_PATTERN = '/\[\s*out[\s_-]*of[\s_-]*scope\s*\]/i';
    private const TOPIC_PATTERN = '/\[\s*topic\s*:\s*([a-z_-]+)\s*\]/i';
    /**
     * Fixed reply the prompt may ask for instead of a literal sentence, e.g.
     * "[reply:no-answer:de]"; replaced by the sentence configured for that key
     * and language in meilisearch.rag.fixedReplies.
     *
     * Given two literal sentences in the prompt, one per language, a model
     * picks the wrong one now and then (measured: the English "nothing found"
     * sentence under a German question, 1 run in 3), although it gets the
     * language of every free-text answer right. Naming the language as a code
     * it does reliably; the sentence then comes from the configuration.
     */
    private const REPLY_PATTERN = '/\[\s*reply\s*:\s*([a-z_-]+)\s*:\s*([a-z]{2})\s*\]/i';
    private const CITATION_TOKEN_PATTERN = '/[A-Za-z0-9_:.\-]+/';

    /** Why the answer guard withdrew the last answer of ask() and what it said, for test runs (ws_meilisearch:ask --json). */
    private ?string $lastWithdrawal = null;

    /** The last fixedAnswer() matched an entry with topic "-" (no contact card). */
    private bool $fixedAnswerWithoutCard = false;

    /** Reason and replaced answer of the last answer a guard listener turned into a question back (CLI runs). */
    private ?string $lastAskedInstead = null;

    /** Why guard listeners cut the last answer, and the model's draft before the cut; null when nobody did. */
    private ?string $lastRevision = null;

    /** The query retrieval ran with for the last answer, when the rewrite changed the question. */
    private ?string $lastSearchQuery = null;

    /**
     * Context of the last ask() as the model got it (after retrieval, kept
     * citations and context entries), null when retrieval did not run. With
     * the internal option "contextHits" a comparison run hands it back
     * unchanged, so every variant answers from the same documents
     * (LINEAR 22.12.2026, Vergleichstest).
     *
     * @var list<array<string,mixed>>|null
     */
    private ?array $lastContextHits = null;

    /** The model's reply of the last ask() before any guard touched it. */
    private ?string $lastRawAnswer = null;

    /**
     * Evidence step of the last ask() with the internal option "evidenceFirst":
     * the quotes the model named, each with whether it was found verbatim in
     * the entry it names.
     *
     * @var array{raw:string,quotes:list<array{id:string,quote:string,found:bool}>}|null
     */
    private ?array $lastEvidence = null;

    /**
     * Milliseconds since the start of the last ask()/askStreaming() at the end
     * of each phase, in order: rewrite, titles, retrieval, firstToken (stream),
     * answer, guard, notes, suggestions. Logged once per answer and printed by
     * ws_meilisearch:ask --json — where the response time goes, measured
     * instead of guessed.
     *
     * @var array<string,int>
     */
    private array $timings = [];

    private float $timingStart = 0.0;

    /** Model that answered the last ask()/askStreaming() call. */
    private string $lastModel = '';

    /** Reciprocal rank fusion constant (Cormack et al.): damps the top ranks' lead. */
    private const FUSION_K = 60;

    public function __construct(
        private readonly SearchService $searchService,
        private readonly LlmProviderRegistry $providerRegistry,
        private readonly PromptBuilder $promptBuilder,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly QueryRewriter $queryRewriter,
        private readonly SuggestionGenerator $suggestionGenerator,
        private readonly QueryClassifier $queryClassifier,
        private readonly EscalationResolver $escalationResolver,
        private readonly Reranker $reranker,
        private readonly NeighbourSuggestions $neighbourSuggestions,
        private readonly PublishDateEnricher $publishDateEnricher,
        private readonly UsageCounter $usageCounter,
        private readonly QuestionLanguage $questionLanguage,
    ) {}

    /**
     * Assemble the LLM connection + sampling options from Site Settings.
     * Shared by ask()/askStreaming() and the conversational query rewrite.
     *
     * @return array<string,mixed>
     */
    /**
     * The exact context retrieval the answer path uses: search, then the
     * relaxation fallbacks when nothing came back.
     *
     * Split out so a retrieval check can exercise the same code instead of
     * an approximation of it. A harness that reimplements retrieval measures
     * the harness, not the product.
     *
     * @param array<string,mixed> $searchOptions
     * @return list<array<string,mixed>>
     */
    private function searchForContext(
        Site $site,
        string $query,
        array $searchOptions,
        int $maxHits,
        bool $collapseIdentical = true,
        bool $rerank = false,
    ): array {
        $collapseByTitle = $this->collapsesReleaseCopies($site);
        // The language filter matches the page tree, not the text. Documents
        // indexed for every site language — file passages — would otherwise
        // ground a German answer in the English manual.
        if ((bool)$site->getSettings()->get('meilisearch.rag.restrictToContentLanguage', false)) {
            $searchOptions = $this->withContentLanguage($site, $searchOptions);
        }
        // Reranking needs a wider candidate set than the context it keeps:
        // the point is to promote a document retrieval ranked sixth or tenth.
        $rerankCandidates = $rerank ? $this->rerankCandidates($site, $maxHits) : 0;
        if ($rerankCandidates > 0) {
            $searchOptions['perPage'] = max((int)($searchOptions['perPage'] ?? 0), $rerankCandidates);
        }
        if ($collapseIdentical || $collapseByTitle) {
            // Ask for more than we need: the collapse below can only promote a
            // spare if one was fetched. Without the over-fetch a question whose
            // top five hits are five copies of one topic would end up with a
            // one-document context — worse than the duplication it fixes.
            $factor = $collapseByTitle ? self::TITLE_COLLAPSE_OVERFETCH : self::COLLAPSE_OVERFETCH;
            $searchOptions['perPage'] = max(
                (int)($searchOptions['perPage'] ?? 0),
                min($maxHits * $factor, self::COLLAPSE_MAX_FETCH),
            );
        }

        // Version preference for the collapse comes from the visitor's own
        // wording, not from the condensed keyword query — the rewrite is free
        // to drop a release number, and then a question about release 24 would
        // silently be answered from the current one.
        $askedAs = trim((string)($searchOptions['vectorQuery'] ?? '')) ?: $query;

        $lanes = $this->retrievalLanes($site);
        if ($lanes !== []) {
            $hits = $this->searchLanes($site, $query, $searchOptions, $askedAs, $lanes, $collapseIdentical, $collapseByTitle);
            if ($hits !== [] && $rerankCandidates > 0) {
                // Lanes fix how much of each kind reaches the context; the
                // reranker only decides the order the model reads them in.
                $hits = $this->rerankHits($site, $askedAs, $hits);
            }
        } else {
            $collapsed = $this->limitPerParent($site, $this->collapseContext($this->fusedSearch($site, $query, $searchOptions), $askedAs, $collapseIdentical, $collapseByTitle));
            if ($rerankCandidates > 0) {
                $collapsed = $this->rerankHits($site, $askedAs, array_values(array_slice($collapsed, 0, $rerankCandidates)));
            }
            $hits = array_values(array_slice($collapsed, 0, $maxHits));
        }
        if ($hits === []) {
            $hits = array_values(array_slice(
                $this->limitPerParent($site, $this->collapseContext(
                    $this->retrieveWithFallbacks($site, $query, $searchOptions, $maxHits),
                    $askedAs,
                    $collapseIdentical,
                    $collapseByTitle,
                )),
                0,
                $maxHits,
            ));
        }
        if ($collapseByTitle) {
            $hits = $this->preferCurrentRelease($site, $hits, $askedAs, $searchOptions);
        }

        return $this->labelCitations($site, $this->adjustContextHits($site, $askedAs, $hits, $searchOptions), $this->resolveLanguageId($searchOptions));
    }

    /**
     * At most meilisearch.rag.maxPassagesPerParent hits per parent document
     * (0: no limit). Passages of one long manual are near neighbours in the
     * vector space — without a cap a question about it fills the whole
     * context with five of its pages and leaves no room for the product
     * page or the second manual that also applies. Hits without a parentId
     * are not affected. The list keeps its order; the spares the over-fetch
     * brought in move up.
     *
     * @param list<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function limitPerParent(Site $site, array $hits): array
    {
        $max = (int)$site->getSettings()->get('meilisearch.rag.maxPassagesPerParent', 0);
        if ($max <= 0) {
            return $hits;
        }
        $seen = [];
        $kept = [];
        foreach ($hits as $hit) {
            $parent = (string)($hit['parentId'] ?? '');
            if ($parent !== '') {
                $seen[$parent] = ($seen[$parent] ?? 0) + 1;
                if ($seen[$parent] > $max) {
                    continue;
                }
            }
            $kept[] = $hit;
        }
        return $kept;
    }

    /**
     * Lets listeners swap or drop context documents (RagContextHitsEvent).
     * A failing listener leaves the hits as retrieval found them.
     *
     * @param list<array<string,mixed>> $hits
     * @param array<string,mixed> $searchOptions
     * @return list<array<string,mixed>>
     */
    private function adjustContextHits(Site $site, string $askedAs, array $hits, array $searchOptions): array
    {
        if ($hits === []) {
            return $hits;
        }
        try {
            $event = new RagContextHitsEvent($site, $askedAs, $hits, $searchOptions);
            $this->eventDispatcher->dispatch($event);
        } catch (\Throwable $e) {
            $this->logger?->error('RAG context hits listener failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $hits;
        }

        return $event->getHits();
    }

    /**
     * The text the semantic half of the retrieval is embedded from. On the
     * first turn that is the question as asked (see withVectorQuery()). In a
     * follow-up the visitor's wording is elliptical — "verstehe ich nicht"
     * embeds next to nothing that is about the subject, and with a high
     * semanticRatio that vector decided the context: the rewrite had found the
     * subject again, the vector pulled in unrelated pages anyway (LINEAR test
     * group, fb-17). There the rewritten, self-contained query is the better
     * text to embed.
     */
    private function vectorQuestion(Conversation $conversation, string $question, string $retrievalQuestion): string
    {
        return $conversation->isEmpty() ? $question : $retrievalQuestion;
    }

    /**
     * The retrieval text without the words a BeforeRagQueryEvent listener
     * already turned into a filter (`retrievalStripPatterns`, regex bodies,
     * case-insensitive). "Wie installiere ich LINEAR Solutions für Revit?"
     * filtered to Revit still searched for "Revit" and ranked every page
     * about Revit above the installation pages (LINEAR 2026-11-09). Nothing
     * left after stripping: the text as it was.
     *
     * @param array<string,mixed> $options
     */
    private function withoutFilteredTerms(array $options, string $text): string
    {
        $patterns = $options['retrievalStripPatterns'] ?? [];
        if (!is_array($patterns) || $patterns === []) {
            return $text;
        }
        $stripped = $text;
        foreach ($patterns as $pattern) {
            $result = @preg_replace('/' . str_replace('/', '\\/', (string)$pattern) . '/iu', ' ', $stripped);
            if (is_string($result)) {
                $stripped = $result;
            }
        }
        $stripped = trim((string)preg_replace('/\s+/u', ' ', $stripped));

        return preg_match('/\p{L}/u', $stripped) === 1 ? $stripped : $text;
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private static function withoutStripOption(array $options): array
    {
        unset($options['retrievalStripPatterns']);

        return $options;
    }

    /**
     * Hand the retrieval the visitor's original wording alongside the
     * condensed keyword query, so the semantic half is embedded from the
     * question as asked. See SearchService::vectorQueryFor() for why the two
     * must differ, and what it costs when they do not.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function withVectorQuery(array $options, string $question): array
    {
        $question = trim($question);
        if ($question === '' || isset($options['vectorQuery'])) {
            return $options;
        }
        $options['vectorQuery'] = $question;

        return $options;
    }

    /**
     * Let listeners give each context document a citation label (see
     * RagCitationLabelsEvent). The label rides along on the document as
     * `citationLabel`, so the streamed sources frame and RagAnswer both expose
     * it to their renderers without either of them knowing where it came from
     * — one hook covers the streamed and the server-rendered answer.
     *
     * @param list<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function labelCitations(Site $site, array $hits, ?int $languageId = null): array
    {
        if ($hits === []) {
            return $hits;
        }
        $event = new RagCitationLabelsEvent($site, $hits, $languageId);
        $this->eventDispatcher->dispatch($event);
        $labels = $event->getLabels();
        $media = $event->getMedia();
        if ($labels === [] && $media === []) {
            return $hits;
        }
        foreach ($hits as $index => $hit) {
            $id = (string)($hit['id'] ?? '');
            if ($id !== '' && isset($labels[$id])) {
                $hits[$index]['citationLabel'] = $labels[$id]['label'];
                $hits[$index]['citationQualifier'] = $labels[$id]['qualifier'];
                if ($labels[$id]['note'] !== '') {
                    $hits[$index]['citationNote'] = $labels[$id]['note'];
                }
            }
            if ($id !== '' && isset($media[$id])) {
                $hits[$index]['citationMedia'] = $media[$id];
            }
        }

        return $hits;
    }

    /**
     * Both collapse stages, in order: identical bodies first (cheap, exact),
     * then the release copies that differ by a word but say the same thing.
     *
     * @param iterable<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function collapseContext(iterable $hits, string $askedAs, bool $byBody, bool $byTitle): array
    {
        $kept = $this->collapseIdenticalBodies($hits, $byBody);

        return $byTitle ? $this->collapseReleaseCopies($kept, $askedAs) : $kept;
    }

    /**
     * Keep one copy per topic when the knowledge base documents the same topic
     * for several releases.
     *
     * collapseIdenticalBodies() only catches byte-identical text, and release
     * copies are never quite that — a version number in a sentence, a renamed
     * dialog. Measured on the live corpus: "Woran liegt es, wenn die
     * Einrichtung des Softwareschutzes nicht klappt?" returns 25 hits with
     * five distinct titles, and six copies of one overview page fill the entire
     * five-document context while the checklist that actually answers the
     * question waits at rank seven. That is not duplication the answer can use;
     * it is the answer being crowded out by itself.
     *
     * Grouped by title AND product, because the same title exists per product
     * (a task documented for both CAD platforms) and those are genuinely
     * different answers. Which copy survives, in order:
     *
     *   1. the release the question names — asking about 24 must not be
     *      answered from 26,
     *   2. the release marked current,
     *   3. the best-ranked copy.
     *
     * The version rule is what keeps this compatible with a prompt that asks
     * the model to name the release a statement applies to: a question that
     * names one still gets that one. A question that names none gets the
     * current release instead of six variations of it.
     *
     * @param list<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function collapseReleaseCopies(array $hits, string $askedAs): array
    {
        if (count($hits) < 2) {
            return $hits;
        }
        $wanted = $this->versionsNamedIn($askedAs, $hits);

        $groups = [];
        $order = [];
        foreach ($hits as $hit) {
            $title = mb_strtolower(trim((string)($hit['title'] ?? '')));
            if ($title === '') {
                // No title to group by — keep it under its own key rather than
                // folding every untitled document onto one.
                $order[] = $key = 'untitled:' . count($order);
                $groups[$key] = [$hit];
                continue;
            }
            $key = $title . "\0" . (string)($hit['kbProduct'] ?? '');
            if (!isset($groups[$key])) {
                $groups[$key] = [];
                $order[] = $key;
            }
            $groups[$key][] = $hit;
        }

        $kept = [];
        foreach ($order as $key) {
            $kept[] = $this->pickReleaseCopy($groups[$key], $wanted);
        }

        return $kept;
    }

    /**
     * The best copy of one topic: the named release, else the current one,
     * else whatever ranked highest.
     *
     * @param list<array<string,mixed>> $group in rank order
     * @param list<int> $wanted releases the question named
     * @return array<string,mixed>
     */
    private function pickReleaseCopy(array $group, array $wanted): array
    {
        if ($wanted !== []) {
            foreach ($group as $hit) {
                if (in_array((int)($hit['kbVersion'] ?? 0), $wanted, true)) {
                    return $hit;
                }
            }
        }
        foreach ($group as $hit) {
            if (!empty($hit['kbIsCurrent'])) {
                return $hit;
            }
        }

        return $group[0];
    }

    /**
     * Swap a copy of an older release for the current copy of the same topic,
     * unless the question names that older release.
     *
     * collapseReleaseCopies() can only choose among the copies retrieval
     * returned. The copies of a topic carry the same text and score almost
     * alike, so which of them lands within the fetched candidates is chance:
     * on a production knowledge base a question about the parameter manager
     * retrieved only the release-24 copy of a page that exists in 24, 25 and
     * 26, and the answer cited 24 to a visitor working with 26.
     *
     * The current copy is looked up by title, product and type with the
     * filters of the retrieval (language, access) kept. Without a current copy
     * — the topic was dropped in a later release — the older one stays: it is
     * still the best source there is. At most CURRENT_RELEASE_LOOKUPS side
     * queries per answer; they are keyword-only and stay out of the analytics.
     *
     * @param list<array<string,mixed>> $hits
     * @param array<string,mixed> $searchOptions
     * @return list<array<string,mixed>>
     */
    private function preferCurrentRelease(Site $site, array $hits, string $askedAs, array $searchOptions): array
    {
        $wanted = $this->versionsNamedIn($askedAs, $hits);
        $dropOutdated = (bool)$site->getSettings()->get('meilisearch.rag.dropOutdatedReleases', false);
        $currentKeys = [];
        foreach ($hits as $hit) {
            if (!empty($hit['kbIsCurrent'])) {
                $currentKeys[$this->releaseCopyKey($hit)] = true;
            }
        }
        $ids = array_fill_keys(array_map(static fn (array $hit): string => (string)($hit['id'] ?? ''), $hits), true);

        $lookups = 0;
        $kept = [];
        foreach ($hits as $hit) {
            $version = (int)($hit['kbVersion'] ?? 0);
            $title = trim((string)($hit['title'] ?? ''));
            if ($version === 0 || !empty($hit['kbIsCurrent']) || in_array($version, $wanted, true) || $title === '') {
                $kept[] = $hit;
                continue;
            }
            $key = $this->releaseCopyKey($hit);
            if (isset($currentKeys[$key])) {
                // The current copy is in the context already; this one only
                // repeats it.
                continue;
            }
            if ($lookups >= self::CURRENT_RELEASE_LOOKUPS) {
                $kept[] = $hit;
                continue;
            }
            $current = $this->findCurrentCopy($site, $hit, $searchOptions);
            $lookups++;
            if ($current === null) {
                // A topic the current release no longer has: by default the
                // old copy stays, else such topics would have no source at
                // all. LINEAR 2026-11-09: an old copy describes what the
                // product no longer does ("Modul GEG/EnEV", V24 only) — off.
                if (!$dropOutdated) {
                    $kept[] = $hit;
                }
                continue;
            }
            if (isset($ids[(string)($current['id'] ?? '')])) {
                $kept[] = $hit;
                continue;
            }
            $currentKeys[$key] = true;
            $ids[(string)$current['id']] = true;
            $kept[] = $current;
        }

        return $kept;
    }

    /**
     * @param array<string,mixed> $hit a copy of an older release
     * @param array<string,mixed> $searchOptions
     * @return array<string,mixed>|null the current copy of the same topic
     */
    private function findCurrentCopy(Site $site, array $hit, array $searchOptions): ?array
    {
        $quote = static fn (mixed $value): string => '"' . str_replace(['"', '\\'], '', (string)$value) . '"';
        $filters = is_array($searchOptions['filters'] ?? null) ? $searchOptions['filters'] : [];
        $raw = is_array($filters['__rawFilters'] ?? null) ? $filters['__rawFilters'] : [];
        $raw[] = 'kbIsCurrent = true';
        $raw[] = 'type = ' . $quote($hit['type'] ?? 'page');
        if (trim((string)($hit['kbProduct'] ?? '')) !== '') {
            $raw[] = 'kbProduct = ' . $quote($hit['kbProduct']);
        }
        $filters['__rawFilters'] = $raw;
        $options = $searchOptions;
        unset($options['vectorQuery']);
        $result = $this->searchService->search($site, (string)$hit['title'], array_merge($options, [
            'filters' => $filters,
            'hybrid' => false,
            'recover' => false,
            'matchingStrategy' => 'all',
            'perPage' => 5,
            'page' => 1,
            '__skipAnalytics' => true,
        ]));
        $key = $this->releaseCopyKey($hit);
        foreach ($result->hits as $candidate) {
            $candidate = (array)$candidate;
            if (!empty($candidate['kbIsCurrent']) && $this->releaseCopyKey($candidate) === $key) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Title and product: the key collapseReleaseCopies() groups copies by.
     *
     * @param array<string,mixed> $hit
     */
    private function releaseCopyKey(array $hit): string
    {
        return mb_strtolower(trim((string)($hit['title'] ?? ''))) . "\0" . (string)($hit['kbProduct'] ?? '');
    }

    /**
     * Release numbers the question names, restricted to the ones actually
     * present in the hit set.
     *
     * Matching against the hits rather than against a pattern keeps stray
     * numbers out: "Wie richte ich 3 Stränge ein?" names no release, and a
     * corpus that documents 24 to 26 must not read "3" as one.
     *
     * @param list<array<string,mixed>> $hits
     * @return list<int>
     */
    private function versionsNamedIn(string $askedAs, array $hits): array
    {
        $present = [];
        foreach ($hits as $hit) {
            $version = (int)($hit['kbVersion'] ?? 0);
            if ($version > 0) {
                $present[$version] = true;
            }
        }
        if ($present === []) {
            return [];
        }
        preg_match_all('/\d+/u', $askedAs, $matches);
        $named = [];
        foreach ($matches[0] as $number) {
            $number = (int)$number;
            if (isset($present[$number])) {
                $named[$number] = true;
            }
        }

        return array_map('intval', array_keys($named));
    }

    /**
     * Whether release copies of one topic are collapsed out of the context.
     *
     * On by default: six copies of one page are six times the same answer, and
     * they take the places of the five different documents the context was
     * sized for. A site turns it off when its corpus deliberately carries the
     * same title several times with answers that differ.
     */
    private function collapsesReleaseCopies(Site $site): bool
    {
        return (bool)$site->getSettings()->get('meilisearch.rag.collapseReleaseCopies', true);
    }

    /**
     * Drop hits whose context text is identical to one already kept, keeping the
     * better-ranked copy.
     *
     * The knowledge base is authored in DITA, where one topic is reused across
     * several product areas. One topic exists as eight documents in one release
     * — four modules of one product edition and the same four for a second
     * edition — with
     * byte-identical text behind four different URLs. A question that matches it
     * fills the entire context with copies: the LLM answers from a single source
     * while the operator pays for eight, and nothing else fits alongside.
     *
     * Judged on the text the prompt would carry, never on title or URL: here
     * those differ by design and the text does not. Hits without body text are
     * always kept — an empty key would fold unrelated documents onto each other.
     *
     * One copy per product (kbProduct), though: the same topic is often written
     * once and published for two CAD platforms. Keeping only the first left
     * the model with a source for one platform while the question asked for
     * none — it answered for both anyway, and the answer guard rightly found
     * the second platform without a source and withdrew the whole answer.
     *
     * @param iterable<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function collapseIdenticalBodies(iterable $hits, bool $enabled): array
    {
        $kept = [];
        $seen = [];
        foreach ($hits as $hit) {
            $hit = (array)$hit;
            if (!$enabled) {
                $kept[] = $hit;
                continue;
            }
            $body = PromptBuilder::contextBody($hit);
            if ($body === '') {
                $kept[] = $hit;
                continue;
            }
            $key = md5($body) . "\0" . (string)($hit['kbProduct'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $kept[] = $hit;
        }

        return $kept;
    }

    /**
     * Run only the retrieval half of the pipeline and return the hits that
     * would have been fed to the LLM. No provider call, no answer, no cost.
     *
     * This exists because everything about RAG quality was measured through
     * the finished answer — a metric that needs an LLM call per test and
     * still swings by 0.10 between runs. Whether the right document even
     * reached the context is a yes/no question with zero variance, and it
     * is the first thing to check when an answer is wrong.
     *
     * The query rewrite IS applied. It used to be skippable here because it
     * did nothing on a first turn, but it now condenses the question into a
     * keyword query — which is the single biggest influence on what gets
     * retrieved. Leaving it out would measure a pipeline nobody runs. That
     * costs one short completion per check; the answer call, which is the
     * expensive part, is still avoided.
     *
     * @param array<string,mixed> $options
     * @return list<array<string,mixed>>
     */
    public function retrieveOnly(Site $site, string $question, array $options = []): array
    {
        $question = trim($question);
        if ($question === '') {
            return [];
        }
        $settings = $site->getSettings();
        $maxHits = max(1, (int)$settings->get('meilisearch.rag.maxContextHits', 5));
        $useHybrid = (bool)$settings->get('meilisearch.rag.useHybrid', true)
            && trim((string)$settings->get('meilisearch.embedder.source', '')) !== '';

        $event = new BeforeRagQueryEvent($question, $this->mergeRetrievalOptions(
            $this->buildRetrievalOptions($site, $settings, $useHybrid, $maxHits),
            $options,
        ), $site);
        $this->eventDispatcher->dispatch($event);

        $query = $event->question;
        $providerName = trim((string)$settings->get('meilisearch.rag.provider', ''));
        $provider = $providerName !== '' ? $this->providerRegistry->get($providerName) : null;
        if ($provider !== null) {
            $query = $this->queryRewriter->rewrite(
                $provider,
                $settings,
                Conversation::empty(),
                $event->question,
                $this->buildLlmOptions($settings),
                // Retrieval is filtered to this language; a rewrite in another
                // one cannot match anything.
                $this->resolveLanguageLabel($site, $options),
            );
        }

        $searchOptions = self::withoutStripOption($event->options);
        if ($provider !== null) {
            $searchOptions = $this->withDocumentationQueries($site, $provider, $searchOptions, $event->question, $this->buildLlmOptions($settings), $options);
        }

        return $this->searchForContext(
            $site,
            $this->withoutFilteredTerms($event->options, $query),
            $this->withVectorQuery($searchOptions, $this->withoutFilteredTerms($event->options, $event->question)),
            $maxHits,
            $this->collapsesIdentical($settings),
            true,
        );
    }

    /**
     * Pick the LLM options a caller may override. Deliberately a whitelist:
     * an arbitrary $options array must not be able to swap the API key or the
     * endpoint of a site. The model can be swapped for internal runs only
     * (`internal` => true: CLI, backend test, regression catalogue), so a
     * candidate model is tested against the live knowledge base while the
     * visitor chat keeps the configured one, together with the reasoning
     * effort and thinking budget such a model may need
     * (meilisearch.rag.reasoningEffort, helperReasoningEffort, reasoningTokens). It stays
     * with the configured provider and credentials.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function llmOverridesFrom(array $options): array
    {
        $overrides = [];
        if (array_key_exists('temperature', $options)) {
            $overrides['temperature'] = (float)$options['temperature'];
        }
        $model = trim((string)($options['model'] ?? ''));
        if ($model !== '' && $this->isInternal($options) && preg_match('/^[\w.:\/-]{1,128}$/', $model) === 1) {
            $overrides['model'] = $model;
        }
        foreach (['reasoningEffort', 'helperReasoningEffort'] as $key) {
            $effort = trim((string)($options[$key] ?? ''));
            if ($effort !== '' && $this->isInternal($options) && preg_match('/^[a-z]{1,16}$/', $effort) === 1) {
                $overrides[$key] = $effort;
            }
        }
        if (isset($options['reasoningTokens']) && $this->isInternal($options)) {
            $overrides['reasoningTokens'] = max(0, min(16000, (int)$options['reasoningTokens']));
        }
        return $overrides;
    }

    /**
     * @param array<string,mixed> $overrides caller-supplied LLM options that
     *     win over the site settings. Currently used by the regression test
     *     runner to force temperature 0 — see RagTestRunner for why a
     *     sampled answer cannot be compared against a fixed threshold.
     */
    private function buildLlmOptions(object $settings, array $overrides = []): array
    {
        return LlmOptions::fromSettings($settings, $overrides);
    }

    public function ask(Site $site, string $question, array $options = []): RagAnswer
    {
        $this->lastWithdrawal = null;
        $this->lastAskedInstead = null;
        $this->lastRevision = null;
        $this->lastSearchQuery = null;
        $this->lastContextHits = null;
        $this->lastRawAnswer = null;
        $this->lastEvidence = null;
        $this->startTimings();
        $question = $this->clarificationChoice($site, trim($question), $options);
        $options = $this->withKnowledgeLanguage($site, $this->withQuestionLanguage($site, $question, $options));
        if ($question === '') {
            return RagAnswer::noContext();
        }
        // Frozen context of a comparison run (internal only): no rewrite, no
        // search, no fixed reply and no question back — only the answer step
        // and the guards run, so variants differ in nothing else.
        $frozenHits = $this->isInternal($options) && is_array($options['contextHits'] ?? null)
            ? array_values(array_filter($options['contextHits'], 'is_array'))
            : null;

        $settings = $site->getSettings();
        $providerName = trim((string)$settings->get('meilisearch.rag.provider', ''));
        if ($providerName === '') {
            return RagAnswer::disabled();
        }
        $provider = $this->providerRegistry->get($providerName);
        if ($provider === null) {
            $this->logger?->error('RAG provider "{name}" not registered', ['name' => $providerName]);
            return RagAnswer::failed('provider "' . $providerName . '" not registered');
        }

        $maxHits = max(1, (int)$settings->get('meilisearch.rag.maxContextHits', 5));
        $maxChars = max(100, (int)$settings->get('meilisearch.rag.maxContextChars', 1500));
        $useHybrid = (bool)$settings->get('meilisearch.rag.useHybrid', true)
            && trim((string)$settings->get('meilisearch.embedder.source', '')) !== '';
        $conversation = $options['conversation'] ?? null;
        if (!$conversation instanceof Conversation) {
            $conversation = Conversation::empty();
        }

        $event = new BeforeRagQueryEvent($question, $this->mergeRetrievalOptions(
            $this->buildRetrievalOptions($site, $settings, $useHybrid, $maxHits),
            $options,
        ), $site);
        $this->eventDispatcher->dispatch($event);

        if ($frozenHits === null && ($previous = $this->previousSourcesAnswer($site, $event->question, $conversation, $options)) !== null) {
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $previous, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return $previous;
        }
        $fixed = $frozenHits !== null ? null : ($this->fixedAnswer($site, $event->question, $options, $conversation)
            ?? ($this->repeatedQuestionAnswer($site, $event->question, $conversation, $options)[0] ?? null));
        if ($fixed !== null) {
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $fixed, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return $fixed;
        }

        $llmOptions = $this->buildLlmOptions($settings, $this->llmOverridesFrom($options));
        $this->lastModel = (string)($llmOptions['model'] ?? '');
        // Everything but the answer itself: rewrite, documentation queries,
        // clarification, suggestions (meilisearch.rag.helperReasoningEffort).
        $helperLlmOptions = LlmOptions::forHelpers($llmOptions);
        unset($llmOptions['helperReasoningEffort']);
        // Fold conversation history into the *retrieval* query so a follow-up
        // ("und der Preis?") searches for the right subject. Retrieval only —
        // $event->question (the user's actual wording) still drives the answer
        // prompt below and the analytics, so nothing user-visible changes.
        // A follow-up on a new subject is searched on its own: the rewrite and
        // the kept citations of the previous answer would pull it back to the
        // old one (isTopicChange()). The answer still sees the conversation.
        $searchConversation = $this->isTopicChange($site, $conversation, $event->question) ? Conversation::empty() : $conversation;
        if ($frozenHits !== null) {
            $hits = $frozenHits;
        } else {
            $retrievalQuestion = $this->queryRewriter->rewrite(
                $provider, $settings, $searchConversation, $event->question, $helperLlmOptions,
                $this->resolveLanguageLabel($site, $options),
            );
            if (self::sameWording($retrievalQuestion) !== self::sameWording($event->question)) {
                $this->lastSearchQuery = $retrievalQuestion;
            }
            $this->mark('rewrite');

            $hits = $this->searchForContext(
                $site,
                $this->withoutFilteredTerms($event->options, $retrievalQuestion),
                $this->withVectorQuery(
                    $this->withOwnWording($site, $this->withDocumentationQueries($site, $provider, self::withoutStripOption($event->options), $searchConversation->isEmpty() ? $event->question : $retrievalQuestion, $helperLlmOptions, $options), $searchConversation, $event->question, $retrievalQuestion),
                    $this->withoutFilteredTerms($event->options, $this->vectorQuestion($searchConversation, $event->question, $retrievalQuestion)),
                ),
                $maxHits,
                $this->collapsesIdentical($settings),
                true,
            );
            // Before the empty check: with fixed facts the model still sees a
            // context and answers — an off-topic question finds nothing in the
            // index, and "no context" would hand it the contact card.
            $hits = $this->withPreviousCitations($site, $searchConversation, $hits, $maxHits, $options, $event->options);
            $hits = $this->withContextEntries($site, $event->question, $this->withFixedFacts($site, $event->question, $hits), $options);
        }
        $this->lastContextHits = $hits;
        $this->mark('retrieval');
        $questionTopic = $this->topicFromQuestion($site, $event->question);
        if ($hits === []) {
            $answer = RagAnswer::noContext();
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $answer, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return $answer;
        }

        // Triage before generating: if the question is too ambiguous /
        // underspecified to answer from these hits, ask one clarifying
        // question back instead of guessing. Skips the answer call entirely.
        // A price or training question needs no product: asking "edition A
        // or B?" back only delays the visitor on the way to sales.
        $clarification = $questionTopic === '' && $frozenHits === null
            ? $this->clarification($site, $event->question, $conversation, $hits, $options) ?? $this->queryClassifier->classify(
                $provider,
                $settings,
                $conversation,
                $event->question,
                $hits,
                $helperLlmOptions,
            )
            : Clarification::answerable();
        if ($clarification->needed) {
            $answer = RagAnswer::clarification(
                $clarification->question,
                $this->clarifyChoices($clarification->options, $event->question),
            );
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $answer, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return $answer;
        }

        $hits = $this->publishDateEnricher->enrich($site, $hits);

        $systemPrompt = $this->systemPrompt($site, $options);
        $currentTurnMessages = $this->promptBuilder->build(
            $site,
            $event->question,
            $hits,
            $systemPrompt,
            $maxChars,
            $this->resolveLanguageId($options),
            $this->resolvePromptMetaFields($settings),
            is_int($options['retrievalLanguage'] ?? null) ? $options['retrievalLanguage'] : null,
        );

        // Splice prior turns between the system prompt and the current
        // user message. PromptBuilder always emits [system, user]; we
        // insert the conversation history between those two so the LLM
        // sees: system → history → current user (with fresh context).
        $messages = $this->withConversation($currentTurnMessages, $conversation);

        $before = new BeforeLlmCallEvent($messages, $llmOptions);
        $this->eventDispatcher->dispatch($before);

        try {
            if ($this->isInternal($options) && !empty($options['evidenceFirst']) && $before->response === null) {
                $before->messages = $this->withEvidence($provider, $before->messages, $before->options, $hits);
                $this->mark('evidence');
            }
            $responseText = $before->response ?? $provider->complete($before->messages, $before->options);
            $this->lastRawAnswer = $responseText;
            $this->mark('answer');
        } catch (LlmException $e) {
            $this->logger?->error('RAG LLM call failed: {message}', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
            $answer = RagAnswer::failed($e->getMessage());
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $answer, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return $answer;
        }

        [$responseText, $outOfScope, $topic] = self::splitReplyTags($responseText);
        $responseText = $this->expandFixedReplies($site, $responseText, $this->replyLanguage($site, $event->question, $options), self::conversationOf($options));
        $topic = $this->knownTopic($site, $topic) ?: $questionTopic;
        $outOfScope = $outOfScope && !$this->namesSubject($site, $event->question);
        $citedIds = $outOfScope ? [] : $this->groundedCitations($site, $responseText, $hits);
        if (!$outOfScope) {
            [$responseText, $citedIds, $askBack] = $this->guardAnswer($site, $event->question, $responseText, $hits, $citedIds, $topic, $options) + [2 => null];
            $this->mark('guard');
            if ($askBack !== null) {
                $this->logTimings();
                $answer = RagAnswer::clarification($askBack->question, $this->clarifyChoices($askBack->options, $event->question));
                $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $answer, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
                return $answer;
            }
        }
        $answer = new RagAnswer(
            answer: trim($responseText),
            sources: $hits,
            citedIds: $citedIds,
            status: 'ok',
            outOfScope: $outOfScope,
            topic: $topic,
            withdrawn: $this->lastWithdrawal !== null,
        );
        $after = new AfterRagAnswerEvent($event->question, $answer, $site, $this->resolveLanguageId($options), $this->isInternal($options));
        $this->eventDispatcher->dispatch($after);
        $final = $after->answer;
        if ($final->outOfScope) {
            // No notes and no suggestions: both would point the visitor at
            // documentation for a question that has nothing to do with it.
            return $final;
        }
        $final = $final->withNotes($this->answerNotes($site, $event->question, $final->answer, $hits, $final->citedIds, $options));
        $this->mark('notes');
        if (!$this->offersSuggestions($site, false, $final->citedIds)) {
            $this->logTimings();
            return $final;
        }
        // Decision-support suggestions (followup / refine / recommend),
        // rendered as buttons under the answer. Generated from the final
        // answer + sources; returns [] when disabled or on any error, so it
        // never blocks the answer.
        $final = $final->withSuggestions($this->withScopeOptions(
            $this->withRelatedTopics(
                $this->groundSuggestions(
                    $this->suggestionGenerator->generate($provider, $settings, $event->question, $final, $helperLlmOptions),
                    $site,
                    $provider,
                    $settings,
                    $event->options,
                    $maxHits,
                    $helperLlmOptions,
                    $this->resolveLanguageLabel($site, $options),
                    $hits,
                ),
                $site,
                $settings,
                $event->options,
                $hits,
                $final->citedIds,
            ),
            $site,
            $event->question,
            $hits,
            $final->citedIds,
        ));
        $this->mark('suggestions');
        $this->logTimings();

        return $final;
    }

    /**
     * Streaming variant of ask(): yields RagStreamChunk events instead of
     * returning a single RagAnswer. The first chunk is `sources` (so the
     * UI can render "Searching… found N documents" before tokens start
     * arriving); then a stream of `token` chunks; then a terminal `done`
     * chunk with the full answer + parsed citation IDs. Failure modes
     * (`disabled`, `no_context`, `failed`) yield exactly one terminal
     * chunk and stop.
     *
     * @param array<string,mixed> $options
     * @return iterable<RagStreamChunk>
     */
    public function askStreaming(Site $site, string $question, array $options = []): iterable
    {
        $this->lastWithdrawal = null;
        $this->lastAskedInstead = null;
        $this->lastRevision = null;
        $this->lastSearchQuery = null;
        $this->startTimings();
        $question = $this->clarificationChoice($site, trim($question), $options);
        $options = $this->withKnowledgeLanguage($site, $this->withQuestionLanguage($site, $question, $options));
        if ($question === '') {
            if ($chunk = $this->fallbackChunk($site, $options, $question, 'no_context', [])) {
                yield $chunk;
            }
            yield RagStreamChunk::noContext();
            return;
        }

        $settings = $site->getSettings();
        $providerName = trim((string)$settings->get('meilisearch.rag.provider', ''));
        if ($providerName === '') {
            if ($chunk = $this->fallbackChunk($site, $options, $question, 'disabled', [])) {
                yield $chunk;
            }
            yield RagStreamChunk::disabled();
            return;
        }
        $provider = $this->providerRegistry->get($providerName);
        if ($provider === null) {
            if ($chunk = $this->fallbackChunk($site, $options, $question, 'failed', [])) {
                yield $chunk;
            }
            yield RagStreamChunk::failed('provider "' . $providerName . '" not registered');
            return;
        }

        $maxHits = max(1, (int)$settings->get('meilisearch.rag.maxContextHits', 5));
        $maxChars = max(100, (int)$settings->get('meilisearch.rag.maxContextChars', 1500));
        $useHybrid = (bool)$settings->get('meilisearch.rag.useHybrid', true)
            && trim((string)$settings->get('meilisearch.embedder.source', '')) !== '';
        $conversation = $options['conversation'] ?? null;
        if (!$conversation instanceof Conversation) {
            $conversation = Conversation::empty();
        }

        $event = new BeforeRagQueryEvent($question, $this->mergeRetrievalOptions(
            $this->buildRetrievalOptions($site, $settings, $useHybrid, $maxHits),
            $options,
        ), $site);
        $this->eventDispatcher->dispatch($event);

        if (($previous = $this->previousSourcesAnswer($site, $event->question, $conversation, $options)) !== null) {
            yield RagStreamChunk::sources($previous->sources);
            yield RagStreamChunk::token($previous->answer);
            yield RagStreamChunk::done($previous->answer, $previous->citedIds);
            yield RagStreamChunk::end();
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $previous, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return;
        }
        if (($fixed = $this->fixedAnswer($site, $event->question, $options, $conversation)) !== null) {
            yield RagStreamChunk::token($fixed->answer);
            if (!$this->fixedAnswerWithoutCard && $chunk = $this->fallbackChunk($site, $options, $question, 'ok', [], $fixed->topic)) {
                yield $chunk;
            }
            yield RagStreamChunk::done($fixed->answer, [], [], false, $fixed->topic);
            yield RagStreamChunk::end();
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $fixed, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return;
        }
        if (($repeated = $this->repeatedQuestionAnswer($site, $event->question, $conversation, $options)) !== null) {
            [$repeatedAnswer, $buttons] = $repeated;
            yield RagStreamChunk::token($repeatedAnswer->answer);
            // The support card, whatever the escalation rule says for an
            // answer: it is one of the three ways on LINEAR asked for.
            if ($chunk = $this->fallbackChunk($site, $options, $question, 'repeated', [])) {
                yield $chunk;
            }
            yield RagStreamChunk::done($repeatedAnswer->answer, []);
            if ($buttons !== []) {
                yield RagStreamChunk::suggestions($buttons);
            }
            yield RagStreamChunk::end();
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $repeatedAnswer, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return;
        }

        $llmOptions = $this->buildLlmOptions($settings, $this->llmOverridesFrom($options));
        $this->lastModel = (string)($llmOptions['model'] ?? '');
        // Everything but the answer itself: rewrite, documentation queries,
        // clarification, suggestions (meilisearch.rag.helperReasoningEffort).
        $helperLlmOptions = LlmOptions::forHelpers($llmOptions);
        unset($llmOptions['helperReasoningEffort']);
        yield RagStreamChunk::status(RagStreamChunk::PHASE_SEARCHING);
        // Conversational rewrite for retrieval only (see ask()); the streamed
        // answer still uses $event->question so the user's wording + history
        // drive the reply.
        // A follow-up on a new subject is searched on its own: the rewrite and
        // the kept citations of the previous answer would pull it back to the
        // old one (isTopicChange()). The answer still sees the conversation.
        $searchConversation = $this->isTopicChange($site, $conversation, $event->question) ? Conversation::empty() : $conversation;
        $retrievalQuestion = $this->queryRewriter->rewrite(
            $provider, $settings, $searchConversation, $event->question, $helperLlmOptions,
            $this->resolveLanguageLabel($site, $options),
        );
        if (self::sameWording($retrievalQuestion) !== self::sameWording($event->question)) {
            $this->lastSearchQuery = $retrievalQuestion;
        }
        $this->mark('rewrite');

        // Same retrieval as ask() — including the fallback ladder — so the
        // streaming path cannot degrade differently on identical questions.
        $hits = $this->searchForContext(
            $site,
            $this->withoutFilteredTerms($event->options, $retrievalQuestion),
            $this->withVectorQuery(
                $this->withOwnWording($site, $this->withDocumentationQueries($site, $provider, self::withoutStripOption($event->options), $searchConversation->isEmpty() ? $event->question : $retrievalQuestion, $helperLlmOptions, $options), $searchConversation, $event->question, $retrievalQuestion),
                $this->withoutFilteredTerms($event->options, $this->vectorQuestion($searchConversation, $event->question, $retrievalQuestion)),
            ),
            $maxHits,
            $this->collapsesIdentical($settings),
            true,
        );
        $hits = $this->withPreviousCitations($site, $searchConversation, $hits, $maxHits, $options, $event->options);
        $hits = $this->withContextEntries($site, $event->question, $this->withFixedFacts($site, $event->question, $hits), $options);
        $this->mark('retrieval');
        $questionTopic = $this->topicFromQuestion($site, $event->question);
        if ($hits === []) {
            if ($chunk = $this->fallbackChunk($site, $options, $question, 'no_context', [], $questionTopic)) {
                yield $chunk;
            }
            yield RagStreamChunk::noContext();
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent(
                $event->question,
                RagAnswer::noContext(),
                $site,
                $this->resolveLanguageId($options), $this->isInternal($options),
            ));
            return;
        }

        // Triage before streaming any tokens: an ambiguous / underspecified
        // question gets one clarifying question back instead of a guessed
        // answer. Emitted before the `sources` frame so the UI never shows a
        // "found N documents" preview it then has to pivot away from.
        // A price or training question needs no product: asking "edition A
        // or B?" back only delays the visitor on the way to sales.
        $clarification = $questionTopic === ''
            ? $this->clarification($site, $event->question, $conversation, $hits, $options) ?? $this->queryClassifier->classify(
                $provider,
                $settings,
                $conversation,
                $event->question,
                $hits,
                $helperLlmOptions,
            )
            : Clarification::answerable();
        if ($clarification->needed) {
            if ($chunk = $this->fallbackChunk($site, $options, $question, 'clarify', [])) {
                yield $chunk;
            }
            yield RagStreamChunk::clarify(
                $clarification->question,
                $this->clarifyChoices($clarification->options, $event->question),
            );
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent(
                $event->question,
                RagAnswer::clarification(
                    $clarification->question,
                    $this->clarifyChoices($clarification->options, $event->question),
                ),
                $site,
                $this->resolveLanguageId($options), $this->isInternal($options),
            ));
            return;
        }

        $hits = $this->publishDateEnricher->enrich($site, $hits);

        // Emit sources first so the UI has something to render while
        // tokens start streaming in. Knowledge resources are part of the
        // hits (the LLM grounds in them) but the UI filters them out of
        // the user-visible "Sources" panel — see Rag/Ask.html.
        yield RagStreamChunk::sources($hits);

        $systemPrompt = $this->systemPrompt($site, $options);
        $currentTurnMessages = $this->promptBuilder->build(
            $site,
            $event->question,
            $hits,
            $systemPrompt,
            $maxChars,
            $this->resolveLanguageId($options),
            $this->resolvePromptMetaFields($settings),
            is_int($options['retrievalLanguage'] ?? null) ? $options['retrievalLanguage'] : null,
        );
        $messages = $this->withConversation($currentTurnMessages, $conversation);

        $before = new BeforeLlmCallEvent($messages, $llmOptions);
        $this->eventDispatcher->dispatch($before);

        // BeforeLlmCallEvent listeners may short-circuit by setting a
        // cached response. Honor that path even when streaming — emit
        // the cached text as a single token chunk.
        if ($before->response !== null) {
            [$cachedText, $outOfScope, $topic] = self::splitReplyTags($before->response);
            $cachedText = $this->expandFixedReplies($site, $cachedText, $this->replyLanguage($site, $event->question, $options), self::conversationOf($options));
            $topic = $this->knownTopic($site, $topic) ?: $questionTopic;
            $outOfScope = $outOfScope && !$this->namesSubject($site, $event->question);
            $citedIds = $outOfScope ? [] : $this->groundedCitations($site, $cachedText, $hits);
            if (!$outOfScope) {
                [$cachedText, $citedIds, $askBack] = $this->guardAnswer($site, $event->question, $cachedText, $hits, $citedIds, $topic, $options) + [2 => null];
                if ($askBack !== null) {
                    $choices = $this->clarifyChoices($askBack->options, $event->question);
                    yield RagStreamChunk::clarify($askBack->question, $choices);
                    $this->eventDispatcher->dispatch(new AfterRagAnswerEvent(
                        $event->question,
                        RagAnswer::clarification($askBack->question, $choices),
                        $site,
                        $this->resolveLanguageId($options), $this->isInternal($options),
                    ));
                    return;
                }
            }
            yield RagStreamChunk::token($cachedText);
            if ($chunk = $this->fallbackChunk($site, $options, $question, $outOfScope ? EscalationResolver::STATUS_OFF_TOPIC : 'ok', $citedIds, $topic)) {
                yield $chunk;
            }
            $notes = $outOfScope ? [] : $this->answerNotes($site, $event->question, $cachedText, $hits, $citedIds, $options);
            yield RagStreamChunk::done($cachedText, $citedIds, $notes, $outOfScope, $topic, $this->lastWithdrawal !== null);
            $cachedAnswer = new RagAnswer(
                answer: trim($cachedText),
                sources: $hits,
                citedIds: $citedIds,
                status: 'ok',
                notes: $notes,
                outOfScope: $outOfScope,
                topic: $topic,
                withdrawn: $this->lastWithdrawal !== null,
            );
            $cachedSuggestions = !$this->offersSuggestions($site, $outOfScope, $citedIds) ? [] : $this->withScopeOptions(
                $this->withRelatedTopics(
                    $this->groundSuggestions(
                        $this->suggestionGenerator->generate($provider, $settings, $event->question, $cachedAnswer, $helperLlmOptions),
                        $site,
                        $provider,
                        $settings,
                        $event->options,
                        $maxHits,
                        $helperLlmOptions,
                        $this->resolveLanguageLabel($site, $options),
                        $hits,
                    ),
                    $site,
                    $settings,
                    $event->options,
                    $hits,
                    $citedIds,
                ),
                $site,
                $event->question,
                $hits,
                $citedIds,
            );
            if ($cachedSuggestions !== []) {
                yield RagStreamChunk::suggestions($cachedSuggestions);
            }
            yield RagStreamChunk::end();
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $cachedAnswer, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
            return;
        }

        $accumulated = '';
        // Nothing reaches the screen before the answer guard has run: the
        // visitor waits for the whole answer, but never reads one that is
        // then withdrawn (see RagAnswerGuardEvent).
        $holdBack = (bool)$settings->get('meilisearch.rag.stream.holdBack', false);
        if ($holdBack) {
            yield RagStreamChunk::status(RagStreamChunk::PHASE_WRITING);
        }
        // Start of the reply, held back until it is clear whether it carries
        // reply tags — see OUT_OF_SCOPE_MARKER and TOPIC_TAG_FORMAT.
        $head = '';
        $headDecided = false;
        $started = false;
        try {
            foreach ($provider->streamComplete($before->messages, $before->options) as $delta) {
                if ($delta === '') {
                    continue;
                }
                if ($accumulated === '') {
                    $this->mark('firstToken');
                }
                $accumulated .= $delta;
                if ($holdBack) {
                    continue;
                }
                if (!$headDecided) {
                    $head .= $delta;
                    if (self::mayStillBeTags($head)) {
                        continue;
                    }
                    $headDecided = true;
                    $delta = $this->expandFixedReplies($site, self::splitReplyTags($head)[0], $this->replyLanguage($site, $event->question, $options), self::conversationOf($options));
                }
                // The blank line the model puts after the marker would
                // otherwise open the bubble.
                if (!$started) {
                    $delta = ltrim($delta);
                    if ($delta === '') {
                        continue;
                    }
                    $started = true;
                }
                yield RagStreamChunk::token($delta);
            }
            if (!$holdBack && !$headDecided && trim(self::splitReplyTags($head)[0]) !== '') {
                yield RagStreamChunk::token($this->expandFixedReplies($site, self::splitReplyTags($head)[0], $this->replyLanguage($site, $event->question, $options), self::conversationOf($options)));
            }
        } catch (LlmException $e) {
            $this->logger?->error('RAG streaming failed: {message}', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
            if ($chunk = $this->fallbackChunk($site, $options, $question, 'failed', [])) {
                yield $chunk;
            }
            yield RagStreamChunk::failed($e->getMessage());
            $this->eventDispatcher->dispatch(new AfterRagAnswerEvent(
                $event->question,
                RagAnswer::failed($e->getMessage()),
                $site,
                $this->resolveLanguageId($options), $this->isInternal($options),
            ));
            return;
        }

        $this->mark('answer');
        if ($holdBack) {
            yield RagStreamChunk::status(RagStreamChunk::PHASE_CHECKING);
        }
        [$accumulated, $outOfScope, $topic] = self::splitReplyTags($accumulated);
        $accumulated = $this->expandFixedReplies($site, $accumulated, $this->replyLanguage($site, $event->question, $options), self::conversationOf($options));
        $topic = $this->knownTopic($site, $topic) ?: $questionTopic;
        $outOfScope = $outOfScope && !$this->namesSubject($site, $event->question);
        $citedIds = $outOfScope ? [] : $this->groundedCitations($site, $accumulated, $hits);
        if (!$outOfScope) {
            [$accumulated, $citedIds, $askBack] = $this->guardAnswer($site, $event->question, $accumulated, $hits, $citedIds, $topic, $options) + [2 => null];
            $this->mark('guard');
            if ($askBack !== null) {
                $this->logTimings();
                // The answer was held back (or is replaced on screen by the
                // clarify frame); the visitor sees the question instead.
                if ($chunk = $this->fallbackChunk($site, $options, $question, 'clarify', [])) {
                    yield $chunk;
                }
                $choices = $this->clarifyChoices($askBack->options, $event->question);
                yield RagStreamChunk::clarify($askBack->question, $choices);
                $this->eventDispatcher->dispatch(new AfterRagAnswerEvent(
                    $event->question,
                    RagAnswer::clarification($askBack->question, $choices),
                    $site,
                    $this->resolveLanguageId($options), $this->isInternal($options),
                ));
                return;
            }
        }
        if ($holdBack && trim($accumulated) !== '') {
            yield RagStreamChunk::token(trim($accumulated));
        }
        // Before `done`, because `done` is the terminal frame the client may
        // close on — see RagStreamChunk. An answer that cited nothing is the
        // "ok but ungrounded" case the contact card exists for; an off-topic
        // question is not.
        if ($chunk = $this->fallbackChunk($site, $options, $question, $outOfScope ? EscalationResolver::STATUS_OFF_TOPIC : 'ok', $citedIds, $topic)) {
            yield $chunk;
        }
        $notes = $outOfScope ? [] : $this->answerNotes($site, $event->question, trim($accumulated), $hits, $citedIds, $options);
        $this->mark('notes');
        yield RagStreamChunk::done(trim($accumulated), $citedIds, $notes, $outOfScope, $topic, $this->lastWithdrawal !== null);

        $answer = new RagAnswer(
            answer: trim($accumulated),
            sources: $hits,
            citedIds: $citedIds,
            status: 'ok',
            notes: $notes,
            outOfScope: $outOfScope,
            topic: $topic,
            withdrawn: $this->lastWithdrawal !== null,
        );
        // Decision-support suggestions, same generator as the non-streaming
        // ask(); emitted as a trailing frame so the streaming chat shows the
        // followup / refine / recommend buttons too. None for an off-topic
        // question: product buttons under a recipe only looks confused.
        $suggestions = !$this->offersSuggestions($site, $outOfScope, $citedIds) ? [] : $this->withScopeOptions(
            $this->withRelatedTopics(
                $this->groundSuggestions(
                    $this->suggestionGenerator->generate($provider, $settings, $event->question, $answer, $helperLlmOptions),
                    $site,
                    $provider,
                    $settings,
                    $event->options,
                    $maxHits,
                    $helperLlmOptions,
                    $this->resolveLanguageLabel($site, $options),
                    $hits,
                ),
                $site,
                $settings,
                $event->options,
                $hits,
                $citedIds,
            ),
            $site,
            $event->question,
            $hits,
            $citedIds,
        );
        $this->mark('suggestions');
        $this->logTimings();
        if ($suggestions !== []) {
            yield RagStreamChunk::suggestions($suggestions);
        }
        yield RagStreamChunk::end();
        $this->eventDispatcher->dispatch(new AfterRagAnswerEvent($event->question, $answer, $site, $this->resolveLanguageId($options), $this->isInternal($options)));
    }

    /**
     * Build the search-retrieval option set RAG uses to fetch grounding
     * context. Shared between ask() and askStreaming() so behaviour stays
     * consistent. Honours two RAG-specific tunables:
     *
     *  - meilisearch.rag.semanticRatio — per-RAG semantic-vs-keyword
     *    mix (defaults higher than the FE search; questions like "Wie
     *    gebe ich eine Lizenz frei?" need the vector retriever to bridge
     *    the morphological gap to a KR titled "Lizenzen freigeben").
     *  - meilisearch.rag.restrictToKnowledgeResources — when true, the
     *    retriever filters to `type = knowledge_resource`, keeping
     *    Tika-extracted file bodies from outranking the curated DITA
     *    grounding corpus.
     *
     * Caller-supplied $options merge OVER these defaults via the
     * surrounding array_merge in ask()/askStreaming(), so explicit
     * overrides (CLI flags, BeforeRagQueryEvent listeners) still win.
     *
     * @return array<string,mixed>
     */
    /**
     * Multi-stage retrieval fallback for the no-hits case. Tried in
     * order until one returns hits or all are exhausted:
     *   1) matchingStrategy=last (drop trailing tokens)
     *   2) drop the leading 1-2 tokens (catches verb-led questions
     *      where "gebe"/"siehe"/"nimm" at position 0 prevent
     *      Meilisearch from finding any match, since `last` never
     *      drops leading tokens and `frequency` drops the wrong ones).
     *
     * Skipped when the caller already passed matchingStrategy=last
     * (the loop's stage 1 is then a no-op duplicate) — stage 2 still
     * runs because the token-drop is orthogonal.
     *
     * @param array<string,mixed> $options
     * @return list<array<string,mixed>>
     */
    private function retrieveWithFallbacks(Site $site, string $question, array $options, int $maxHits): array
    {
        $primaryStrategy = (string)($options['matchingStrategy'] ?? '');
        $tried = [];
        if ($primaryStrategy !== 'last') {
            $tried[] = ['q' => $question, 'opts' => ['matchingStrategy' => 'last'] + $options];
        }
        // Token-drop variants. Pre-split on whitespace so "Was ist?" → ["Was","ist?"]
        // tokens count is the same as the human-readable count.
        $tokens = preg_split('/\s+/u', trim($question)) ?: [];
        if (\count($tokens) >= 3) {
            $tried[] = ['q' => implode(' ', \array_slice($tokens, 1)), 'opts' => ['matchingStrategy' => 'last'] + $options];
        }
        if (\count($tokens) >= 5) {
            $tried[] = ['q' => implode(' ', \array_slice($tokens, 2)), 'opts' => ['matchingStrategy' => 'last'] + $options];
        }
        foreach ($tried as $attempt) {
            $r = $this->searchService->search($site, $attempt['q'], $attempt['opts']);
            $hits = array_values(array_slice($r->hits, 0, $maxHits));
            if ($hits !== []) {
                return $hits;
            }
        }
        return [];
    }

    /**
     * Whether identical documents are collapsed out of the retrieval context.
     *
     * On by default: two documents with byte-identical text add nothing to an
     * answer, they only crowd out a different source. A site turns it off only
     * when its corpus deliberately carries the same text under several entries
     * and the answer is supposed to cite each of them.
     */
    private function collapsesIdentical(object $settings): bool
    {
        return (bool)$settings->get('meilisearch.rag.collapseIdenticalContext', true);
    }

    /**
     * Document fields the prompt should expose per context block, on top of id
     * and type. Empty by default — a site opts in only for dimensions the answer
     * must be able to name, e.g. a documentation-release field so the LLM can say
     * which release an instruction belongs to instead of blending several.
     *
     * @return list<string>
     */
    private function resolvePromptMetaFields(object $settings): array
    {
        $fields = $settings->get('meilisearch.rag.promptMetaFields', null);
        if (!is_array($fields)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($f) => trim((string)$f),
            $fields,
        ), static fn (string $f) => $f !== ''));
    }

    private function buildRetrievalOptions(Site $site, object $settings, bool $useHybrid, int $maxHits): array
    {
        $opts = [
            'perPage' => $maxHits,
            'hybrid' => $useHybrid,
            // Don't let the internal retrieval search show up in the
            // search analytics log — the RagAnalyticsLogger records the
            // RAG turn (question + status + cited count) separately.
            // Survives the fallback ladder because those retries reuse
            // this options array.
            '__skipAnalytics' => true,
            // Knowledge resources are the primary grounding corpus and
            // must be retrieved here even though they're hidden from
            // the public FE search results.
            'includeKnowledgeResources' => true,
            // Client-side stop-word stripping: defaults to ON because
            // long natural-language questions ("Wie kann ich die
            // Lizenzdatei automatisch importieren?") otherwise drown
            // the fach-tokens under common-word matches and Meilisearch
            // ranks irrelevant docs (e.g. "Raumbauteilen angrenzenden
            // Raum zuweisen") above the obvious hit ("Lizenzdatei
            // automatisch importieren"). Operator can override via
            // meilisearch.rag.stripStopWords when the stripped form
            // becomes too short for synonym expansion ("gebe frei" →
            // "freigeben") to fire.
            'stripStopWords' => (bool)$settings->get('meilisearch.rag.stripStopWords', true),
            // Drop the most frequent tokens before "last" Meilisearch would
            // otherwise drop the trailing ones. Important for question-shaped
            // queries where the first token is a verb form not present in
            // any KR title ("gebe", "wie") — "last" returns zero hits even
            // though the answer document is right there. Operator can
            // restore the Meilisearch default ("last") via the setting.
            'matchingStrategy' => (string)$settings->get('meilisearch.rag.matchingStrategy', 'frequency'),
        ];
        // RAG-specific stop-words override: narrow the strip set down to
        // generic question / function words. Without this override the
        // FE-tuned index-side stopWords would also nuke brand / domain
        // tokens (a vendor's brand name, a product family, a domain
        // verb) and the query goes empty for short product questions
        // like "Was ist <BrandName> <ProductName>?".
        $ragStopWords = $settings->get('meilisearch.rag.stopWords', null);
        if (is_array($ragStopWords) && $ragStopWords !== []) {
            $opts['stopWords'] = array_values(array_map('strval', $ragStopWords));
        }
        // Default 0.3 mirrors the settings.definitions.yaml default;
        // hard-coding it here too means sites that never opt into a
        // Site Set still get the RAG-tuned ratio (without it, the
        // embedder.semanticRatio fallback at 0.5 in SearchService
        // is too aggressive — generic semantic neighbours drown the
        // actually-relevant KR title).
        $semanticRatio = $settings->get('meilisearch.rag.semanticRatio', 0.3);
        if ($semanticRatio !== null && is_numeric($semanticRatio)) {
            $opts['semanticRatio'] = (float)$semanticRatio;
        }
        if ((bool)$settings->get('meilisearch.rag.restrictToKnowledgeResources', false)) {
            $opts['filters'] = ['type' => ['knowledge_resource']];
        }
        // Raw Meilisearch filter expressions, AND-conjoined into the retrieval.
        // The escape hatch for corpus shapes this extension cannot know about:
        // grounding on a page subtree instead of the curated corpus, pinning to
        // one release of a versioned documentation set, excluding an archive.
        // Kept as raw expressions because the useful ones need operators the
        // field=value shape has no room for (EXISTS, AND, OR).
        $rawFilters = $settings->get('meilisearch.rag.retrievalFilters', null);
        if (is_array($rawFilters)) {
            $expressions = array_values(array_filter(array_map(
                static fn ($f) => trim((string)$f),
                $rawFilters,
            ), static fn (string $f) => $f !== ''));
            // Hand-written knowledge (KnowledgeEntrySchemaProvider) is
            // exempt from these filters: they narrow the *imported* corpus
            // ("only pages of the knowledge base"), and an editor who writes
            // an entry for a question the assistant could not answer expects
            // it to be used — not to vanish behind a filter on a field it
            // does not even have. Language and access filters still apply,
            // they are separate expressions.
            if ($expressions !== [] && (bool)$settings->get('meilisearch.rag.manualKnowledge.bypassRetrievalFilters', true)) {
                $expressions = ['((' . implode(') AND (', $expressions) . ')) OR resourceType = "manual"'];
            }
            if ($expressions !== []) {
                $opts['filters'] ??= [];
                $opts['filters']['__rawFilters'] = array_merge(
                    (array)($opts['filters']['__rawFilters'] ?? []),
                    $expressions,
                );
            }
        }
        return $opts;
    }

    /**
     * Merge RAG defaults with caller-supplied options. Plain top-level keys
     * follow array_merge semantics (caller wins). The `filters` key needs
     * special handling — the controller's language + access filters must
     * combine with the RAG `type` filter, not replace it. Keys collected
     * under `filters` are unioned; `__rawFilters` (used by
     * AccessControlFilter) keeps both sides' raw expressions.
     *
     * @param array<string,mixed> $defaults
     * @param array<string,mixed> $caller
     * @return array<string,mixed>
     */
    private function mergeRetrievalOptions(array $defaults, array $caller): array
    {
        $defaultFilters = isset($defaults['filters']) && is_array($defaults['filters']) ? $defaults['filters'] : [];
        $callerFilters = isset($caller['filters']) && is_array($caller['filters']) ? $caller['filters'] : [];
        unset($defaults['filters'], $caller['filters']);
        $merged = array_merge($defaults, $caller);
        if ($defaultFilters !== [] || $callerFilters !== []) {
            $rawFilters = array_merge(
                (array)($defaultFilters['__rawFilters'] ?? []),
                (array)($callerFilters['__rawFilters'] ?? []),
            );
            unset($defaultFilters['__rawFilters'], $callerFilters['__rawFilters']);
            $filters = array_merge($defaultFilters, $callerFilters);
            if ($rawFilters !== []) {
                $filters['__rawFilters'] = $rawFilters;
            }
            $merged['filters'] = $filters;
        }
        return $merged;
    }

    /**
     * Pick the explicit `language` option (int site-language id) from the
     * caller. Returns null if the caller didn't pass one; PromptBuilder
     * then falls back to inferring from hits[0]. Accept ints and numeric
     * strings since route params often arrive as strings.
     *
     * @param array<string,mixed> $options
     */
    /**
     * The language label pins the rewritten query to the retrieval language.
     * It only makes sense when we actually know the language: the streaming
     * middleware runs on /_ws_meilisearch/rag/stream, a path without a
     * language prefix, so TYPO3 resolves no SiteLanguage and $options carries
     * no 'language'. Retrieval is then unfiltered, and pinning the rewrite to
     * an arbitrary language would contradict it. null means "do not pin".
     */
    /**
     * Answer a question written clearly in another site language than the
     * page in that language: its knowledge, its cards (see QuestionLanguage).
     * Runs before withKnowledgeLanguage(), so that language's knowledge
     * mapping applies. The page language stays in `pageLanguage`.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function withQuestionLanguage(Site $site, string $question, array $options): array
    {
        $conversation = $options['conversation'] ?? null;
        $languageId = $this->questionLanguage->resolve(
            $site,
            $question,
            $conversation instanceof Conversation ? $conversation : Conversation::empty(),
            $this->resolveLanguageId($options),
        );
        if ($languageId === null || $languageId === $this->resolveLanguageId($options)) {
            return $options;
        }
        $options['pageLanguage'] = $this->resolveLanguageId($options);
        $options['language'] = $languageId;
        if (isset($options['filters']['language'])) {
            $options['filters']['language'] = [$languageId];
        }

        return $options;
    }

    /**
     * Retrieval in another language than the page (meilisearch.rag.knowledgeLanguages,
     * entries "<page language id>:<knowledge language id>", e.g. "7:1").
     *
     * A site whose knowledge exists in German and English only still wants
     * the chat on its Polish and Dutch pages (LINEAR 2026-11-02). There the
     * search runs on the English documents and the keyword rewrite writes
     * the query in English; the answer stays in the page language, which
     * `language` keeps deciding. Without an entry nothing changes.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function withKnowledgeLanguage(Site $site, array $options): array
    {
        $languageId = $this->resolveLanguageId($options);
        if ($languageId === null) {
            return $options;
        }
        foreach ((array)$site->getSettings()->get('meilisearch.rag.knowledgeLanguages', []) as $entry) {
            $parts = array_map('trim', explode(':', (string)$entry, 2));
            if (count($parts) !== 2 || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || (int)$parts[0] !== $languageId) {
                continue;
            }
            $knowledge = (int)$parts[1];
            $options['retrievalLanguage'] = $knowledge;
            if (isset($options['filters']['language'])) {
                $options['filters']['language'] = [$knowledge];
            }

            return $options;
        }

        return $options;
    }

    private function resolveLanguageLabel(Site $site, array $options): ?string
    {
        $languageId = is_int($options['retrievalLanguage'] ?? null)
            ? $options['retrievalLanguage']
            : $this->resolveLanguageId($options);

        return $languageId === null ? null : $this->promptBuilder->resolveLanguageLabel($site, $languageId);
    }

    /**
     * meilisearch.rag.retrievalLanes as [filter, hits, triggers], empty when
     * unset. Entries read "<hits>:<filter expression>", e.g.
     * '3:type = "elearning"', or "<hits>@<triggers>:<filter expression>" for a
     * lane that only runs when the question contains one of the
     * comma-separated trigger words (same matching as the fact sheet
     * triggers), e.g. '2@seit wann,release*:type = "whatsnew"'. Release notes
     * in every context got cited next to answers on how to operate a dialog.
     *
     * "<hits>><score>:<filter>" (e.g. '2>0.3:resourceType = "manual"', also
     * with triggers: '2>0.3@word:…') gives a lane a floor: only documents
     * with a ranking score of at least <score> take its places. Without one a
     * lane always delivers its hits, related to the question or not — one
     * knowledge entry (strand schemes) sat in the context of 44 of 69
     * checked answers, almost never related (LINEAR 22.12.2026, 2.3).
     *
     * @return list<array{0:string,1:int,2:list<string>,3:?float}>
     */
    private function retrievalLanes(Site $site): array
    {
        $raw = $site->getSettings()->get('meilisearch.rag.retrievalLanes', []);
        if (!is_array($raw)) {
            return [];
        }
        $lanes = [];
        foreach ($raw as $entry) {
            if (preg_match('/^\s*(\d+)\s*(?:>\s*(\d*\.?\d+)\s*)?(?:@([^:]*))?:\s*(.+)$/s', (string)$entry, $m) === 1 && (int)$m[1] > 0) {
                $triggers = array_values(array_filter(array_map('trim', explode(',', (string)$m[3])), static fn (string $t): bool => $t !== ''));
                $minScore = $m[2] !== '' ? max(0.0, min(1.0, (float)$m[2])) : null;
                $lanes[] = [trim($m[4]), min(20, (int)$m[1]), $triggers, $minScore];
            }
        }

        return $lanes;
    }

    /**
     * The search options plus help-page titles for the question
     * (QueryRewriter::documentationQueries()), searched alongside it by
     * fusedSearch().
     *
     * @param array<string,mixed> $searchOptions
     * @param array<string,mixed> $llmOptions
     * @param array<string,mixed> $options the ask options (language)
     * @return array<string,mixed>
     */
    private function withDocumentationQueries(Site $site, LlmProviderInterface $provider, array $searchOptions, string $question, array $llmOptions, array $options): array
    {
        $queries = $this->queryRewriter->documentationQueries(
            $provider,
            $site->getSettings(),
            $question,
            $llmOptions,
            $this->resolveLanguageLabel($site, $options),
        );
        if ($queries !== []) {
            $searchOptions['documentationQueries'] = $queries;
        }
        if ($this->queryRewriter->lastWasWebsite()) {
            $searchOptions['websiteQuestion'] = true;
        }
        $this->mark('titles');

        return $searchOptions;
    }

    /**
     * In a follow-up, the documents the previous answer cited stay in the
     * context (meilisearch.rag.followUpKeepCited: how many, 0 = off).
     *
     * "ich habe es bereits beantragt" after an answer on the e-learning access
     * with a test licence was searched as "Testlizenz E-Learning beantragt"
     * and found the activation pages, not the page the answer had cited — and
     * the model, without the page it had just answered from, found nothing
     * (Gregor 16.11.2026). A short follow-up is about that page. The kept
     * documents come after the retrieved ones; when the context is full they
     * take the last places. Fixed entries ("site-…") come back on their own.
     *
     * A kept document has to pass the raw filters of this retrieval: after
     * "Ist mit ACAD gezeichnet." the retrieval was narrowed to AutoCAD, the
     * Revit page of the answer before came back anyway, the model wrote its
     * content as "In LINEAR Solutions für AutoCAD …" and the answer was
     * withdrawn for citing across platforms (Gregor 17.11.2026).
     *
     * @param list<array<string,mixed>> $hits
     * @param array<string,mixed> $options
     * @param array<string,mixed> $searchOptions
     * @return list<array<string,mixed>>
     */
    private function withPreviousCitations(Site $site, Conversation $conversation, array $hits, int $maxHits, array $options, array $searchOptions = []): array
    {
        $keep = (int)$site->getSettings()->get('meilisearch.rag.followUpKeepCited', 0);
        $previous = null;
        foreach (array_reverse($conversation->turns) as $turn) {
            if ($turn instanceof Turn && !$turn->isClarification()) {
                $previous = $turn;
                break;
            }
        }
        if ($keep <= 0 || $previous === null) {
            return $hits;
        }
        $present = array_flip(array_map(static fn (array $hit): string => (string)($hit['id'] ?? ''), $hits));
        $missing = array_slice(array_values(array_filter(
            $previous->citedIds,
            static fn (string $id): bool => !str_starts_with($id, 'site-') && !isset($present[$id]),
        )), 0, $keep);
        $filters = array_values(array_filter(
            array_map('strval', (array)($searchOptions['filters']['__rawFilters'] ?? [])),
            static fn (string $expression): bool => trim($expression) !== '',
        ));
        $kept = $this->labelCitations($site, $this->searchService->documents($site, $missing, $filters), $this->resolveLanguageId($options));
        if ($kept === []) {
            return $hits;
        }
        // The kept documents come in addition. Cut to maxContextHits, a
        // follow-up lost half of what the retrieval lanes had found (about
        // ten documents in the first turn, five in every follow-up), and
        // often only one new page was left next to the old ones — the answer
        // came out like the previous one (LINEAR 22.12.2026, 2.1: 3fedfba0,
        // c468ffe0). At most followUpKeepCited documents are added.
        return array_merge($hits, $kept);
    }

    /**
     * A follow-up's own wording as one more query next to the rewritten one
     * (meilisearch.rag.followUpOwnWording).
     *
     * The rewrite completes a follow-up with the subject of the conversation,
     * and for a short question that names a subject of its own that is too
     * much: "Was ist der Breitenfaktor" after a question on the symbol legend
     * became a search for the width factor of the legend, found legend pages
     * only and missed the pages on text styles, where the width factor is
     * (Gregor 16.11.2026). Searched as typed as well, its best hit gets the
     * second place in the fused list (see fuse()): by rank fusion alone the
     * legend pages, found by every other query, kept it out. The rewritten
     * query still decides the first hit.
     *
     * @param array<string,mixed> $searchOptions
     * @return array<string,mixed>
     */
    private function withOwnWording(Site $site, array $searchOptions, Conversation $conversation, string $question, string $retrievalQuestion): array
    {
        if ($conversation->isEmpty() || !(bool)$site->getSettings()->get('meilisearch.rag.followUpOwnWording', false)
            || self::sameWording($question) === self::sameWording($retrievalQuestion) || !self::namesOwnTerm($question, $conversation)) {
            return $searchOptions;
        }
        $searchOptions['ownWordingQuery'] = $this->withoutFilteredTerms($searchOptions, $question);

        return $searchOptions;
    }

    /**
     * Whether a follow-up starts a new subject (meilisearch.rag.followUpTopicChange).
     *
     * "wie kann ich die Lizenzen selbst überprüfen?" after a question on the
     * pipe network calculation found nothing, as a new conversation it found
     * "Details zu Programmlizenzen"; "Can you please let me know Heatload
     * calculations" after a greeting answered with Raumbuch pages kept the
     * Raumbuch pages in the context instead of the heat load pages (Gregor
     * 30.11. P10, 01.12.2026 P6). A follow-up counts as a new subject when it
     * has at least two words of five letters or more that neither the
     * previous question nor the previous answer contains (whole words, no
     * reaction words, no words asking for detail — REQUEST_WORDS) and no word
     * that refers back ("das", "dort", "it").
     * "wie aktiviere ich die Wärmeleistung?" after an answer that named the
     * Wärmeleistung stays a follow-up; so does "edit dach".
     */
    private function isTopicChange(Site $site, Conversation $conversation, string $question): bool
    {
        if ($conversation->isEmpty() || !(bool)$site->getSettings()->get('meilisearch.rag.followUpTopicChange', false)) {
            return false;
        }
        $previous = null;
        foreach (array_reverse($conversation->turns) as $turn) {
            if ($turn instanceof Turn && !$turn->isClarification()) {
                $previous = $turn;
                break;
            }
        }
        // Right after a question back the reply completes the question.
        if ($previous === null || $conversation->lastTurnIsClarification()) {
            return false;
        }
        $lower = mb_strtolower($question);
        preg_match_all('/\p{L}+/u', $lower, $all);
        if (array_intersect($all[0], self::REFERRING_WORDS) !== []) {
            return false;
        }
        preg_match_all('/\p{L}+/u', mb_strtolower($previous->question . ' ' . $previous->answer), $known);
        $known = array_flip($known[0]);
        $own = 0;
        foreach (array_unique($all[0]) as $word) {
            if (mb_strlen($word) >= 5 && !isset($known[$word]) && !in_array($word, self::REACTION_WORDS, true)
                && !in_array($word, self::REQUEST_WORDS, true)) {
                $own++;
            }
        }

        return $own >= 2;
    }

    /**
     * Whether a follow-up brings a word of its own: four letters or more, not
     * a word of the previous question and no word of a reaction ("verstehe ich
     * nicht", "bitte genauer", "bist du sicher?"). Those only refer back; searched as typed they
     * would add pages about nothing to the context.
     */
    private static function namesOwnTerm(string $question, Conversation $conversation): bool
    {
        $previous = '';
        foreach (array_reverse($conversation->turns) as $turn) {
            if ($turn instanceof Turn) {
                $previous = mb_strtolower($turn->question);
                break;
            }
        }
        // Four letters are enough and the previous question is compared word
        // by word: "edit dach" after "Wie baue ich Fenster in ein Schrägdach
        // ein?" names the roof itself — "dach" inside "Schrägdach" made it a
        // mere reaction, and the rewrite alone found nothing (Gregor 30.11.2026, P3).
        preg_match_all('/\p{L}[\p{L}\p{N}-]*/u', $previous, $previousWords);
        $previousWords = array_flip($previousWords[0]);
        preg_match_all('/\p{L}[\p{L}\p{N}-]{3,}/u', mb_strtolower($question), $words);
        foreach ($words[0] as $word) {
            if (!in_array($word, self::REACTION_WORDS, true) && !in_array($word, self::REQUEST_WORDS, true) && !isset($previousWords[$word])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The search for the question, and for each of its documentation queries,
     * merged by reciprocal rank fusion: a document many lists rank high comes
     * first, one that only a documentation query finds still gets a place. The
     * question's own list wins ties and supplies a document's data.
     *
     * @param array<string,mixed> $searchOptions
     * @return list<array<string,mixed>>
     */
    private function fusedSearch(Site $site, string $query, array $searchOptions): array
    {
        $requests = self::fusedRequests($query, $searchOptions);
        try {
            $results = $this->searchService->searchMany($site, $requests);
        } catch (\Throwable $e) {
            $this->logger?->info('RAG documentation query search failed: {message}', ['message' => $e->getMessage()]);
            $results = [$this->searchService->search($site, $requests[0][0], $requests[0][1])];
        }

        return self::fuse(array_map(
            static fn (SearchResult $result): array => array_map(static fn ($hit): array => (array)$hit, $result->hits),
            $results,
        ), self::hasOwnWording($searchOptions) && count($results) === count($requests));
    }

    /**
     * @param array<string,mixed> $searchOptions
     */
    private static function hasOwnWording(array $searchOptions): bool
    {
        return trim((string)($searchOptions['ownWordingQuery'] ?? '')) !== '';
    }

    /**
     * The searches fusedSearch() merges: the question, then one per
     * documentation query (its title as the vector query, out of analytics),
     * last the follow-up as typed (withOwnWording()).
     *
     * @param array<string,mixed> $searchOptions
     * @return list<array{0:string,1:array<string,mixed>}>
     */
    private static function fusedRequests(string $query, array $searchOptions): array
    {
        $queries = array_values(array_filter(array_map('strval', (array)($searchOptions['documentationQueries'] ?? []))));
        $ownWording = trim((string)($searchOptions['ownWordingQuery'] ?? ''));
        unset($searchOptions['documentationQueries'], $searchOptions['ownWordingQuery']);
        $requests = [[$query, $searchOptions]];
        foreach ($queries as $alternative) {
            $alternativeOptions = $searchOptions;
            $alternativeOptions['vectorQuery'] = $alternative;
            $alternativeOptions['__skipAnalytics'] = true;
            $requests[] = [$alternative, $alternativeOptions];
        }
        if ($ownWording !== '') {
            $ownOptions = $searchOptions;
            $ownOptions['vectorQuery'] = $ownWording;
            $ownOptions['__skipAnalytics'] = true;
            $requests[] = [$ownWording, $ownOptions];
        }

        return $requests;
    }

    /**
     * The website lane: the best hit of every title search right behind the
     * question's own best hit. A title written for a website question names
     * the page ("Karriere"), and its first hit is that page; by rank fusion
     * alone pages found by more of the searches — blog posts on a career fair
     * — took the lane's three places and the career page was left out
     * (04.12.2026).
     *
     * @param list<array<string,mixed>> $fused
     * @param list<list<array<string,mixed>>> $lists question first, then the title searches
     * @return list<array<string,mixed>>
     */
    private static function withTitleTops(array $fused, array $lists): array
    {
        if (count($lists) < 2 || $fused === []) {
            return $fused;
        }
        $byId = [];
        foreach ($fused as $hit) {
            $byId[(string)($hit['id'] ?? '')] = $hit;
        }
        $order = [(string)($fused[0]['id'] ?? '')];
        foreach (array_slice($lists, 1) as $list) {
            $top = (string)(array_values($list)[0]['id'] ?? '');
            if ($top !== '' && isset($byId[$top]) && !in_array($top, $order, true)) {
                $order[] = $top;
            }
        }
        foreach (array_keys($byId) as $id) {
            if (!in_array($id, $order, true)) {
                $order[] = $id;
            }
        }

        return array_values(array_map(static fn (string $id): array => $byId[$id], $order));
    }

    /**
     * Reciprocal rank fusion of result lists, the first list winning ties
     * and supplying a document's data. The question's own best hit (first
     * list, rank 1) stays first: the documentation queries add documents the
     * wording of the question misses, they must not push out the one it
     * finds. Several of them agreeing on neighbouring lessons outscored it —
     * "Wie begrenze ich in Revit den sichtbaren Bereich einer
     * Grundrissansicht?" lost the lesson on the crop region, ranked first by
     * the question alone, to three lessons on views (LINEAR 13.11.2026).
     *
     * @param list<list<array<string,mixed>>> $lists
     * @return list<array<string,mixed>>
     */
    private static function fuse(array $lists, bool $pinLast = false): array
    {
        if (count($lists) <= 1) {
            return $lists[0] ?? [];
        }
        $scores = [];
        $byId = [];
        foreach ($lists as $list) {
            foreach (array_values($list) as $rank => $hit) {
                $id = (string)($hit['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $scores[$id] = ($scores[$id] ?? 0.0) + 1.0 / (self::FUSION_K + $rank + 1);
                $byId[$id] ??= $hit;
            }
        }
        arsort($scores);
        $order = array_keys($scores);
        $top = (string)(array_values($lists[0])[0]['id'] ?? '');
        if ($top !== '' && ($order[0] ?? '') !== $top) {
            $order = array_merge([$top], array_values(array_diff($order, [$top])));
        }
        // The follow-up as typed (withOwnWording()): its best hit second.
        $ownTop = $pinLast ? (string)(array_values(end($lists) ?: [])[0]['id'] ?? '') : '';
        if ($ownTop !== '' && $ownTop !== ($order[0] ?? '')) {
            $rest = array_values(array_diff($order, [$ownTop]));
            $order = array_merge(array_slice($rest, 0, 1), [$ownTop], array_slice($rest, 1));
        }

        return array_values(array_map(static fn (string $id): array => $byId[$id], $order));
    }

    /**
     * One retrieval per lane, each with its own filter on top of the
     * configured ones, merged round-robin (best of every lane first).
     *
     * Exists because one ranked list cannot mix corpora of very different
     * size: a knowledge base that holds every topic once per release and
     * product outranks a few hundred course lessons on almost any question,
     * and the lesson that answers it lands at rank 30 or 50 — out of reach
     * for the context and for a reranker alike. Measured on a production
     * corpus: the expected lesson within the top three for 23 of 24 test
     * questions when searched on its own, 12 of 24 in the joint list.
     *
     * @param array<string,mixed> $searchOptions
     * @param list<array{0:string,1:int,2:list<string>,3:?float}> $lanes
     * @return list<array<string,mixed>>
     */
    private function searchLanes(
        Site $site,
        string $query,
        array $searchOptions,
        string $askedAs,
        array $lanes,
        bool $collapseIdentical,
        bool $collapseByTitle,
    ): array {
        // Every search of every lane — the question plus its documentation
        // queries, per lane — goes out as one multi-search: one after another
        // they cost one Meilisearch round trip each, up to sixteen per answer.
        $requests = [];
        $laneRequests = [];
        $website = ($searchOptions['websiteQuestion'] ?? false) === true;
        unset($searchOptions['websiteQuestion']);
        $websiteLanes = [];
        foreach ($lanes as $laneNo => [$filter, $count, $triggers, $minScore]) {
            // "#website" as trigger: the lane searches only for a question the
            // title writer found to be about the company or its website. All
            // pages share one lane otherwise, and among ten thousand help
            // pages the career page never made its three places — "Wo finde
            // ich eure Stellenanzeigen?" got "nichts gefunden" (04.12.2026).
            if (in_array('#website', $triggers, true)) {
                if (!$website) {
                    continue;
                }
                $websiteLanes[$laneNo] = true;
            } elseif ($triggers !== [] && !$this->touchesTriggers($askedAs, $triggers)) {
                continue;
            }
            $laneOptions = $searchOptions;
            $existing = $laneOptions['filters']['__rawFilters'] ?? [];
            $laneOptions['filters']['__rawFilters'] = array_merge(is_array($existing) ? $existing : [], [$filter]);
            $factor = $collapseByTitle ? self::TITLE_COLLAPSE_OVERFETCH : self::COLLAPSE_OVERFETCH;
            $laneOptions['perPage'] = min($count * $factor, self::COLLAPSE_MAX_FETCH);
            if ($minScore !== null) {
                $laneOptions['rankingScoreThreshold'] = $minScore;
                // Nothing above the floor is an answer, not a typo to recover from.
                $laneOptions['recover'] = false;
            }
            foreach (self::fusedRequests($query, $laneOptions) as $request) {
                $laneRequests[$laneNo][] = count($requests);
                $requests[] = $request;
            }
        }
        try {
            $results = $this->searchService->searchMany($site, $requests);
        } catch (\Throwable $e) {
            $this->logger?->info('RAG lane search failed: {message}', ['message' => $e->getMessage()]);
            $results = [];
        }

        $perLane = [];
        foreach ($laneRequests as $laneNo => $positions) {
            $lists = [];
            foreach ($positions as $position) {
                if (isset($results[$position])) {
                    $lists[] = array_map(static fn ($hit): array => (array)$hit, $results[$position]->hits);
                }
            }
            $fused = self::fuse($lists, self::hasOwnWording($searchOptions) && count($lists) === count($positions));
            if (isset($websiteLanes[$laneNo])) {
                $fused = self::withTitleTops($fused, $lists);
            }
            $perLane[] = array_values(array_slice(
                $this->limitPerParent($site, $this->collapseContext($fused, $askedAs, $collapseIdentical, $collapseByTitle)),
                0,
                $lanes[$laneNo][1],
            ));
        }

        $merged = [];
        $seen = [];
        for ($rank = 0, $max = $perLane === [] ? 0 : max(array_map('count', $perLane)); $rank < $max; $rank++) {
            foreach ($perLane as $laneHits) {
                $hit = $laneHits[$rank] ?? null;
                $id = (string)($hit['id'] ?? '');
                if ($hit !== null && $id !== '' && !isset($seen[$id])) {
                    $seen[$id] = true;
                    $merged[] = $hit;
                }
            }
        }

        return $merged;
    }

    /**
     * Candidates handed to the reranker, 0 when reranking is off. Never fewer
     * than the context keeps, capped so the rerank prompt stays short.
     */
    private function rerankCandidates(Site $site, int $maxHits): int
    {
        $settings = $site->getSettings();
        if (!(bool)$settings->get('meilisearch.rag.rerank.enabled', false)) {
            return 0;
        }

        return min(40, max($maxHits, (int)$settings->get('meilisearch.rag.rerank.candidates', 20)));
    }

    /**
     * @param list<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function rerankHits(Site $site, string $question, array $hits): array
    {
        $settings = $site->getSettings();
        $provider = $this->providerRegistry->get(trim((string)$settings->get('meilisearch.rag.provider', '')));
        if ($provider === null) {
            return $hits;
        }
        $model = trim((string)$settings->get('meilisearch.rag.rerank.model', ''));

        return $this->reranker->rerank(
            $provider,
            $this->buildLlmOptions($settings, $model !== '' ? ['model' => $model] : []),
            $question,
            $hits,
        );
    }

    /**
     * Whether the clarify step may run for this turn — see RagClarificationEvent.
     *
     * @param list<array<string,mixed>> $hits
     */
    /**
     * What RagClarificationEvent listeners decided: a clarification they ask
     * for, answerable() when they ruled the question out, or null to leave it
     * to the classifier (which still honours meilisearch.rag.clarify.enabled).
     *
     * @param list<array<string,mixed>> $hits
     * @param array<string,mixed> $options
     */
    private function clarification(Site $site, string $question, Conversation $conversation, array $hits, array $options): ?Clarification
    {
        $event = new RagClarificationEvent($site, $question, $conversation, $hits, true, $this->resolveLanguageId($options));
        $this->eventDispatcher->dispatch($event);
        if ($event->clarification !== null) {
            return $event->clarification;
        }

        return $event->allowed ? null : Clarification::answerable();
    }

    /**
     * The contact-card frame for a streamed turn, or null when it does not
     * apply. See EscalationResolver for the rule and for why the streamed
     * path needed its own entry point at all. The conversation id rides in
     * via $options so a listener can link the card to the stored protocol.
     *
     * @param array<string,mixed> $options
     * @param list<string> $citedIds
     */
    private function fallbackChunk(Site $site, array $options, string $question, string $status, array $citedIds, string $topic = ''): ?RagStreamChunk
    {
        $conversation = $options['conversation'] ?? null;
        $escalation = $this->escalationResolver->resolve(
            $site,
            $this->resolveLanguageId($options),
            EscalationResolver::CONTEXT_STREAM,
            $status,
            $citedIds,
            $question,
            $conversation instanceof Conversation ? $conversation->id : '',
            $topic,
        );

        return $escalation instanceof Escalation ? RagStreamChunk::fallback($escalation) : null;
    }

    /**
     * Drop the followup / refine suggestions that would land on "I have no
     * information about that".
     *
     * Why this is needed at all: SuggestionGenerator writes its buttons from
     * the answer text plus the source titles. It never touches the index, so
     * it cannot know whether the question it just invented is retrievable —
     * and clicking a button starts a completely fresh retrieval round.
     * Measured on the live corpus (2026-09-08, three questions, four
     * followup/refine buttons): two clicks answered "the context excerpts
     * contain no information about that", a third "no detailed step-by-step
     * instructions". One of four was usable.
     *
     * Two rejection rules, because the failures come in two shapes:
     *
     *  1. NOTHING is retrieved. The suggestion paraphrased a title out of
     *     matchability — "Lizenzlaufzeiten überprüfen" ranks the right
     *     document first, "Wie prüfe ich die Laufzeiten meiner
     *     Lizenzen?" does not retrieve it at all.
     *  2. The SAME documents are retrieved. The suggestion asked something
     *     adjacent that the corpus does not cover ("… without the Admin
     *     Control Center", "what if Disconnect does not work"), so retrieval
     *     hands the model the very excerpts it just answered from — and it
     *     answers "not in there" a second time. A zero-hit check alone does
     *     not catch this one, which is why novelty is checked as well: the
     *     probe has to surface at least one document that was not already in
     *     this turn's context, within the top `noveltyDepth` ranks. Anything
     *     deeper is retrieval tail, not a new topic.
     *
     * `recommend` suggestions are passed through untouched — they already
     * resolve to a real source URL and cannot fail this way.
     *
     * Cost: one short rewrite completion plus one search per followup/refine
     * suggestion, no answer call. Fails OPEN — a probe that throws keeps its
     * suggestion, so a flaky search never strips the whole button row.
     *
     * @param list<array{type:string,label:string,value:string}> $suggestions
     * @param array<string,mixed> $searchOptions the retrieval options of this
     *        turn, so the probe is filtered exactly like the click would be
     * @param array<string,mixed> $llmOptions
     * @param list<array<string,mixed>> $contextHits this turn's context
     * @return list<array{type:string,label:string,value:string}>
     */
    private function groundSuggestions(
        array $suggestions,
        Site $site,
        LlmProviderInterface $provider,
        object $settings,
        array $searchOptions,
        int $maxHits,
        array $llmOptions,
        ?string $languageLabel,
        array $contextHits,
    ): array {
        if ($suggestions === [] || !(bool)$settings->get('meilisearch.rag.suggestions.validate', true)) {
            return $suggestions;
        }

        $noveltyDepth = max(0, (int)$settings->get('meilisearch.rag.suggestions.noveltyDepth', 3));
        // Only as deep as the novelty rule looks — a probe that fetches the
        // full context size would pay for ranks nobody reads. Without the
        // novelty rule one hit is enough to answer "is anything there?".
        $probeHits = max(1, $noveltyDepth > 0 ? min($maxHits, $noveltyDepth) : 1);

        $contextIds = [];
        foreach ($contextHits as $hit) {
            $id = (string)($hit['id'] ?? '');
            if ($id !== '') {
                $contextIds[$id] = true;
            }
        }

        $kept = [];
        foreach ($suggestions as $suggestion) {
            $type = (string)($suggestion['type'] ?? '');
            $value = trim((string)($suggestion['value'] ?? ''));
            if ($type === 'recommend' || $value === '') {
                $kept[] = $suggestion;
                continue;
            }

            try {
                // The rewrite belongs in the probe: it is what a click runs,
                // and it is the single biggest influence on what gets
                // retrieved. An empty conversation is the friendliest case
                // (the keyword condensation only fires on a first turn), so
                // what fails here fails on a click too.
                $query = $this->queryRewriter->rewrite(
                    $provider,
                    $settings,
                    Conversation::empty(),
                    $value,
                    $llmOptions,
                    $languageLabel,
                );
                $probe = $this->searchForContext(
                    $site,
                    $query,
                    $this->withVectorQuery($searchOptions, $value),
                    $probeHits,
                    $this->collapsesIdentical($settings),
                );
            } catch (\Throwable $e) {
                $this->logger?->info('RAG suggestion probe failed, keeping suggestion: {message}', [
                    'message' => $e->getMessage(),
                    'suggestion' => $value,
                ]);
                $kept[] = $suggestion;
                continue;
            }

            if ($probe === []) {
                $this->logger?->info('RAG suggestion dropped, retrieves nothing: {suggestion}', [
                    'suggestion' => $value,
                    'query' => $query,
                ]);
                continue;
            }
            if ($noveltyDepth > 0 && !$this->hasNewSource($probe, $contextIds, $noveltyDepth)) {
                $this->logger?->info('RAG suggestion dropped, retrieves only the current context: {suggestion}', [
                    'suggestion' => $value,
                    'query' => $query,
                ]);
                continue;
            }
            $kept[] = $suggestion;
        }

        return $kept;
    }

    /**
     * Top up the button row with grounded related-topic suggestions.
     *
     * The probe in groundSuggestions() can only remove, and a question whose
     * generated followups were all unretrievable ends up with an empty row —
     * which is a worse answer page than one with two buttons that work. These
     * come out of the index instead of out of the model (see
     * NeighbourSuggestions), so they cannot fail retrieval.
     *
     * They only fill what is free: the total never exceeds
     * meilisearch.rag.suggestions.max, so enabling this does not make the row
     * longer, only fuller. Set meilisearch.rag.suggestions.related to 0 to
     * switch it off.
     *
     * @param list<array{type:string,label:string,value:string}> $suggestions
     * @param array<string,mixed> $searchOptions
     * @param list<array<string,mixed>> $hits
     * @param list<string> $citedIds
     * @return list<array{type:string,label:string,value:string}>
     */
    private function withRelatedTopics(
        array $suggestions,
        Site $site,
        object $settings,
        array $searchOptions,
        array $hits,
        array $citedIds,
    ): array {
        $related = max(0, (int)$settings->get('meilisearch.rag.suggestions.related', 2));
        if ($related === 0) {
            return $suggestions;
        }
        $max = max(1, min(8, (int)$settings->get('meilisearch.rag.suggestions.max', 4)));
        $room = min($related, $max - count($suggestions));
        if ($room < 1) {
            return $suggestions;
        }

        return array_merge($suggestions, $this->neighbourSuggestions->forContext(
            $site,
            $hits,
            $citedIds,
            $this->withContentLanguage($site, $searchOptions),
            $room,
        ));
    }

    /**
     * The search options plus a filter on the detected text language of the
     * site language the retrieval is restricted to — the same layer the
     * search plugin adds.
     *
     * The language filter alone matches the page tree, not the text: an
     * English or Dutch blog post kept in the German tree passed it, and a customer's
     * test found the English and Dutch versions of a release article offered
     * as "related" under a German answer. Unknown language (detection declined)
     * still passes.
     *
     * @param array<string,mixed> $searchOptions
     * @return array<string,mixed>
     */
    private function withContentLanguage(Site $site, array $searchOptions): array
    {
        $languageId = $searchOptions['filters']['language'][0] ?? null;
        if (!is_int($languageId) && !(is_string($languageId) && ctype_digit($languageId))) {
            return $searchOptions;
        }
        try {
            $isoCode = $site->getLanguageById((int)$languageId)->getLocale()->getLanguageCode();
        } catch (\Throwable) {
            return $searchOptions;
        }
        if ($isoCode === '') {
            return $searchOptions;
        }
        $searchOptions['filters']['__rawFilters'][] = sprintf(
            '(contentLanguage = "%s" OR contentLanguage IS NULL OR contentLanguage IS EMPTY)',
            str_replace('"', '\\"', $isoCode),
        );

        return $searchOptions;
    }

    /**
     * Whether buttons go under this answer at all.
     *
     * Never under an off-topic reply. With meilisearch.rag.suggestions.
     * requireCitation also never under an answer that cites nothing: buttons
     * under "nothing found" lead from one dead end to the next — a customer's test
     * found platform buttons under a recipe and a Polish conference report
     * under a question about macOS.
     *
     * @param list<string> $citedIds
     */
    private function offersSuggestions(Site $site, bool $outOfScope, array $citedIds): bool
    {
        if ($outOfScope) {
            return false;
        }

        return $citedIds !== [] || !(bool)$site->getSettings()->get('meilisearch.rag.suggestions.requireCitation', false);
    }

    /**
     * Whether a probe surfaced a document that was not already in this turn's
     * context, looking no deeper than $depth ranks.
     *
     * @param list<array<string,mixed>> $hits
     * @param array<string,true> $contextIds
     */
    private function hasNewSource(array $hits, array $contextIds, int $depth): bool
    {
        foreach (\array_slice($hits, 0, $depth) as $hit) {
            $id = (string)($hit['id'] ?? '');
            if ($id !== '' && !isset($contextIds[$id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the answer guard withdrew the answer of the last ask() call and the
     * withdrawn text, or null.
     */
    public function lastWithdrawal(): ?string
    {
        return $this->lastWithdrawal;
    }

    /**
     * Why the last answer was replaced by a question back, and the answer it
     * replaced — the regression catalogue tells the rules apart by it.
     */
    public function lastAskedInstead(): ?string
    {
        return $this->lastAskedInstead;
    }

    /**
     * What the protocol keeps on how the last answer came about, beyond the
     * answer itself: the withdrawal or question back with the model's draft,
     * otherwise the cuts of the guard listeners with the draft, and the
     * rewritten search query. Every intervention is visible there — a cut
     * sentence used to leave no trace (LINEAR 22.12.2026, 2.5). Empty when
     * nothing happened.
     */
    public function protocolNote(): string
    {
        $lines = [];
        if ($this->lastWithdrawal !== null) {
            $lines[] = $this->lastWithdrawal;
        } elseif ($this->lastAskedInstead !== null) {
            $lines[] = $this->lastAskedInstead;
        } elseif ($this->lastRevision !== null) {
            $lines[] = 'revised: ' . $this->lastRevision;
        }
        if ($this->lastSearchQuery !== null) {
            $lines[] = 'search query: ' . mb_substr($this->lastSearchQuery, 0, 300);
        }

        return implode("\n", $lines);
    }

    /** @return list<array<string,mixed>>|null see $lastContextHits */
    public function lastContextHits(): ?array
    {
        return $this->lastContextHits;
    }

    public function lastRawAnswer(): ?string
    {
        return $this->lastRawAnswer;
    }

    /** @return array{raw:string,quotes:list<array{id:string,quote:string,found:bool}>}|null */
    public function lastEvidence(): ?array
    {
        return $this->lastEvidence;
    }

    /**
     * Evidence first (LINEAR 22.12.2026, Vergleichstest variant C): the model
     * first names verbatim quotes from the entries, the program keeps only
     * those that stand word for word in the entry they name, and the answer
     * is then written from these quotes alone. Only for internal comparison
     * runs; the visitor chat never takes this path.
     *
     * @param list<array{role:string,content:string}> $messages
     * @param array<string,mixed> $llmOptions
     * @param list<array<string,mixed>> $hits
     * @return list<array{role:string,content:string}>
     */
    private function withEvidence(LlmProviderInterface $provider, array $messages, array $llmOptions, array $hits): array
    {
        $last = count($messages) - 1;
        $ask = $messages;
        $ask[$last]['content'] .= "\n\n---\n\nSchritt 1 von 2: Schreibe noch keine Antwort. Nenne nur die Stellen aus den Einträgen oben, die die Frage beantworten, "
            . "jede wörtlich und ohne Änderung, eine pro Zeile im Format:\n[id] \"wörtliches Zitat\"\n"
            . "id ist nur der Wert hinter id= des Eintrags, aus dem das Zitat stammt (z. B. [pages-123]). Zitiere Sätze aus dem Text, nicht nur den Titel. Höchstens 8 Zitate, je höchstens 2 Sätze. "
            . "Steht die Antwort in keinem Eintrag, schreibe nur: KEINE";
        $raw = $provider->complete($ask, $llmOptions);

        $bodies = [];
        foreach ($hits as $hit) {
            $bodies[(string)($hit['id'] ?? '')] = self::evidenceText((string)($hit['title'] ?? '') . "\n" . PromptBuilder::contextBody($hit) . "\n" . (string)($hit['content'] ?? ''));
        }
        $quotes = [];
        if (preg_match_all('/^\s*(?:[-*]\s*)?\[([^\]]+)\]\s*(.+?)\s*$/mu', $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                // Models copy the whole entry header ("id=pages-1 | type=page | …").
                $id = preg_match('/\bid=([^\s|\]]+)/', $match[1], $idMatch) === 1 ? $idMatch[1] : trim($match[1]);
                $quote = trim($match[2], " \t\"„“”»«");
                $needle = self::evidenceText(trim($quote, " .…\t"));
                $found = mb_strlen($needle) >= 8 && isset($bodies[$id]) && str_contains($bodies[$id], $needle);
                $quotes[] = ['id' => $id, 'quote' => $quote, 'found' => $found];
            }
        }
        $this->lastEvidence = ['raw' => $raw, 'quotes' => $quotes];

        $kept = array_values(array_filter($quotes, static fn (array $q): bool => $q['found']));
        $list = $kept === []
            ? '(keine geprüften Belegstellen)'
            : implode("\n", array_map(static fn (array $q): string => '[' . $q['id'] . '] "' . $q['quote'] . '"', $kept));
        $messages[$last]['content'] .= "\n\n---\n\nGeprüfte Belegstellen (wörtlich in den Einträgen gefunden):\n" . $list
            . "\n\nSchreibe die Antwort nur aus diesen Belegstellen und nenne die Quelle wie gewohnt mit ihrer id. "
            . "Was dort nicht steht, behauptest du nicht. Gibt es keine geprüfte Belegstelle, sagst du, dass die Dokumentation das nicht beschreibt.";

        return $messages;
    }

    /** Lower case, single spaces, no markdown emphasis or quote marks — for the verbatim check of a quote. */
    private static function evidenceText(string $text): string
    {
        $text = str_replace(['**', '__', '`', '„', '“', '”', '"', '»', '«'], '', $text);

        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)));
    }

    /** Why guard listeners cut the last answer, with the draft; null when nobody did. */
    public function lastRevision(): ?string
    {
        return $this->lastRevision;
    }

    public function lastModel(): string
    {
        return $this->lastModel;
    }

    /**
     * Phase timings of the last ask()/askStreaming() call (see $timings).
     *
     * @return array<string,int>
     */
    public function lastTimings(): array
    {
        return $this->timings;
    }

    private function startTimings(): void
    {
        $this->timings = [];
        $this->timingStart = microtime(true);
    }

    private function mark(string $phase): void
    {
        $this->timings[$phase] = (int)round((microtime(true) - $this->timingStart) * 1000);
    }

    private function logTimings(): void
    {
        if ($this->timings !== []) {
            $this->logger?->info('RAG timings (ms since start): {timings}', ['timings' => json_encode($this->timings)]);
        }
    }

    /**
     * A typed answer to the question back of the previous turn counts like
     * its button: "revit" after "AutoCAD oder Revit?" becomes the original
     * question with "(Revit)" appended, the value the button sends
     * (ClarificationReply; LINEAR 30.11.2026). Aliases of the labels come from
     * meilisearch.rag.clarification.aliases ("acad=AutoCAD,rvt=Revit").
     *
     * @param array<string,mixed> $options
     */
    private function clarificationChoice(Site $site, string $question, array $options): string
    {
        $conversation = $options['conversation'] ?? null;
        if (!$conversation instanceof Conversation || !$conversation->lastTurnIsClarification()) {
            return $question;
        }
        $last = $conversation->turns[array_key_last($conversation->turns)];
        $choices = array_values(array_filter(
            $last->suggestions,
            static fn (array $s): bool => ($s['type'] ?? '') === 'clarify',
        ));
        $value = ClarificationReply::match(
            $question,
            $choices,
            ClarificationReply::parseAliases((string)$site->getSettings()->get('meilisearch.rag.clarification.aliases', '')),
        );

        return $value ?? $question;
    }

    /**
     * Lets listeners withdraw a finished answer (RagAnswerGuardEvent). Returns
     * the answer and its citations — unchanged, or the expanded replacement
     * without citations. A failing listener leaves the answer as it was.
     *
     * @param list<array<string,mixed>> $hits
     * @param list<string> $citedIds
     * @return array{0:string,1:list<string>,2:?Clarification} the third entry
     *         when a listener asks back instead (RagAnswerGuardEvent::askInstead());
     *         $topic changes when a listener routes the answer (routeTo())
     */
    private function guardAnswer(Site $site, string $question, string $answer, array $hits, array $citedIds, string &$topic, array $options): array
    {
        if (trim($answer) === '') {
            return [$answer, $citedIds];
        }
        try {
            $conversation = $options['conversation'] ?? null;
            $event = new RagAnswerGuardEvent(
                $site,
                $question,
                $answer,
                $hits,
                array_values(array_map('strval', $citedIds)),
                $topic,
                $this->resolveLanguageId($options),
                $conversation instanceof Conversation ? $conversation : null,
            );
            $this->eventDispatcher->dispatch($event);
            if (($routed = $event->getRoutedTopic()) !== null) {
                $topic = $this->knownTopic($site, $routed);
            }
            if (($clarification = $event->getClarification()) !== null) {
                $this->lastAskedInstead = $event->getReason() . ' — ' . mb_substr($answer, 0, 600);
                $this->logger?->info('RAG answer replaced by a question back ({reason}): {question}', [
                    'reason' => $event->getReason(),
                    'question' => mb_substr($question, 0, 200),
                ]);

                return [$answer, $citedIds, $clarification];
            }
            $replacement = $event->getReplacement();
            if ($replacement === null) {
                $revised = $event->getRevisedAnswer();
                if ($revised !== null) {
                    $this->lastRevision = implode('; ', $event->getRevisionReasons()) . ' — ' . mb_substr($answer, 0, 600);
                }
                // A revision may take out or add citation markers; the cited
                // sources follow the text that is shown.
                return $revised === null ? [$answer, $citedIds] : [$revised, $this->groundedCitations($site, $revised, $hits)];
            }
            $this->lastWithdrawal = $event->getReason() . ' — ' . mb_substr($answer, 0, 600);
            // Visitors only, like the rest of the usage statistics: a test
            // run on the CLI would otherwise trip the withdrawal alert.
            if (!$this->isInternal($options)) {
                $this->usageCounter->increment($site->getIdentifier(), UsageCounter::WITHDRAWN);
            }
            $this->logger?->notice('RAG answer withdrawn ({reason}): {question}', [
                'reason' => $event->getReason(),
                'question' => mb_substr($question, 0, 200),
            ]);

            return [$this->expandFixedReplies($site, $replacement, '', self::conversationOf($options)), []];
        } catch (\Throwable $e) {
            $this->logger?->error('RAG answer guard failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return [$answer, $citedIds];
        }
    }

    /**
     * Fixed notes for under the answer, from RagAnswerNotesEvent listeners.
     * A failing listener costs the notes, never the answer.
     *
     * @param list<array<string,mixed>> $hits
     * @param list<string> $citedIds
     * @param array<string,mixed> $options
     * @return list<string>
     */
    private function answerNotes(Site $site, string $question, string $answer, array $hits, array $citedIds, array $options): array
    {
        if (trim($answer) === '') {
            return [];
        }
        try {
            $conversation = $options['conversation'] ?? null;
            $event = new RagAnswerNotesEvent(
                $site,
                $question,
                $answer,
                $hits,
                array_values(array_map('strval', $citedIds)),
                $this->resolveLanguageId($options),
                $conversation instanceof Conversation ? $conversation : null,
            );
            $this->eventDispatcher->dispatch($event);

            return $event->getNotes();
        } catch (\Throwable $e) {
            $this->logger?->error('RAG answer notes failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return [];
        }
    }

    /**
     * meilisearch.rag.suggestions.links = false: the row under an answer holds
     * only buttons that ask in the chat. A link there looks exactly like a
     * question button, and a visitor who expected a follow-up question landed
     * on another page instead (LINEAR, 25.11.2026). The pages stay reachable
     * through the source list and the video cards, where they read as links.
     *
     * @param list<array<string,mixed>> $suggestions
     * @return list<array<string,mixed>>
     */
    private function withoutLinks(Site $site, array $suggestions): array
    {
        if ((bool)$site->getSettings()->get('meilisearch.rag.suggestions.links', true)) {
            return $suggestions;
        }
        return array_values(array_filter(
            $suggestions,
            static fn(array $s): bool => ($s['type'] ?? '') !== 'recommend',
        ));
    }

    /**
     * Put the scopes the question could be re-asked in (see
     * RagScopeOptionsEvent) in front of the generated suggestions: the reader
     * gets the answer first and switches product, edition or release with one
     * click instead of retyping the question.
     *
     * They lead the list because they are grounded in what was actually
     * retrieved, while the generated followups are the model's idea of a next
     * step. Both end up in the same suggestion frame, so client and template
     * render them without knowing the difference.
     *
     * @param list<array<string,mixed>> $suggestions
     * @param list<array<string,mixed>> $hits
     * @param list<string> $citedIds
     * @return list<array<string,mixed>>
     */
    private function withScopeOptions(array $suggestions, Site $site, string $question, array $hits, array $citedIds = []): array
    {
        $suggestions = $this->withoutLinks($site, $suggestions);
        if ($hits === []) {
            return $suggestions;
        }
        $event = new RagScopeOptionsEvent($site, $question, $hits, array_values(array_map('strval', $citedIds)));
        $this->eventDispatcher->dispatch($event);
        $options = $event->getOptions();
        if ($options === []) {
            return $suggestions;
        }
        $question = trim($question);
        $scope = [];
        foreach ($options as $option) {
            $scope[] = [
                'type' => 'scope',
                'label' => $option['label'],
                'value' => $question === ''
                    ? $option['choice']
                    : sprintf('%s (%s)', $question, $option['choice']),
            ];
        }

        return array_merge($scope, $suggestions);
    }

    /**
     * Turn the choices of a clarifying question into label/value pairs for the
     * client: the button reads just the choice, but asking it sends the
     * original question along with it.
     *
     * Sending the bare choice would leave it to the conversational rewriter to
     * reattach the topic, and that is not reliable enough to build a button
     * on. Measured locally: "How do I start the calculation?" followed
     * by the choice "Product 26 · Edition B" came back with an answer about
     * a different calculation — right product, wrong subject. Composing the value
     * here removes the guesswork and makes the transcript readable on its own.
     *
     * @param list<string> $options
     * @return list<array{label:string,value:string}>
     */
    private function clarifyChoices(array $options, string $question): array
    {
        $question = trim($question);
        $choices = [];
        foreach ($options as $option) {
            $choices[] = [
                'label' => $option,
                'value' => $question === '' ? $option : sprintf('%s (%s)', $question, $option),
            ];
        }

        return $choices;
    }

    /**
     * Whether the call comes from tooling rather than a visitor — the RAG
     * test runner, the backend test module, the CLI, the MCP interface.
     * Callers set `internal => true` in the ask options; it rides on
     * AfterRagAnswerEvent so the usage statistics leave those turns out.
     *
     * @param array<string,mixed> $options
     */
    private function isInternal(array $options): bool
    {
        return ($options['internal'] ?? false) === true;
    }

    private function resolveLanguageId(array $options): ?int
    {
        if (!array_key_exists('language', $options)) {
            return null;
        }
        $value = $options['language'];
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            return (int)$value;
        }
        return null;
    }

    /**
     * Splice the conversation history between the system prompt (first
     * message PromptBuilder emits) and the new user turn (everything
     * after). Caller (controller) is responsible for capping the history
     * via Conversation::withTurn() before passing it in here.
     *
     * @param list<array{role:string,content:string}> $currentTurnMessages
     * @return list<array{role:string,content:string}>
     */
    private function withConversation(array $currentTurnMessages, Conversation $conversation): array
    {
        if ($conversation->isEmpty()) {
            return $currentTurnMessages;
        }
        if ($currentTurnMessages === []) {
            return $conversation->toMessages();
        }
        // First element is the system prompt; the rest is the new user
        // turn. Insert history between them.
        $system = array_slice($currentTurnMessages, 0, 1);
        $rest = array_slice($currentTurnMessages, 1);
        return array_merge($system, $conversation->toMessages(), $rest);
    }

    /**
     * Entries listeners add after retrieval (RagContextEntriesEvent), e.g.
     * the result of a lookup no search can do. An entry whose id is already
     * in the context is skipped. A failing listener costs its entries only.
     *
     * @param list<array<string,mixed>> $hits
     * @param array<string,mixed> $options
     * @return list<array<string,mixed>>
     */
    private function withContextEntries(Site $site, string $question, array $hits, array $options): array
    {
        try {
            $conversation = $options['conversation'] ?? null;
            $event = new RagContextEntriesEvent(
                $site,
                $question,
                $this->resolveLanguageId($options),
                $conversation instanceof Conversation ? $conversation : null,
            );
            $this->eventDispatcher->dispatch($event);
        } catch (\Throwable $e) {
            $this->logger?->error('RAG context entries failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $hits;
        }
        $known = array_flip(array_map(static fn (array $hit): string => (string)($hit['id'] ?? ''), $hits));
        foreach ($event->getEntries() as $entry) {
            if (!isset($known[(string)$entry['id']])) {
                $hits[] = $entry;
                $known[(string)$entry['id']] = true;
            }
        }

        return $hits;
    }

    /**
     * The site's fixed facts (meilisearch.rag.fixedFacts) as one more context
     * entry, appended right after retrieval — also when retrieval found
     * nothing, so such a question still reaches the model.
     *
     * Retrieval can only find what a page states, and no page states what
     * the product does not do. Asked to confirm a plugin for a platform the
     * product does not support, the model therefore answered "no information" instead of "No".
     * As a context entry the facts are citable: the "No" is a grounded answer
     * and does not trigger the contact card. Typed as a knowledge resource,
     * so it never shows up in the visible source list.
     *
     * The fact sheet (meilisearch.rag.factSheet) works the same way for the
     * longer, positive half — company, product lines, which module does what.
     * It is passed in full: cut at maxContextChars like a page, its second
     * half would silently never reach the model.
     *
     * @param list<array<string,mixed>> $hits
     * @return list<array<string,mixed>>
     */
    private function withFixedFacts(Site $site, string $question, array $hits): array
    {
        $settings = $site->getSettings();
        $entries = [
            [self::FIXED_FACTS_ID, 'Fixed facts', 'meilisearch.rag.fixedFacts', 'meilisearch.rag.fixedFactsTriggers'],
            [self::FACT_SHEET_ID, 'Fact sheet', 'meilisearch.rag.factSheet', 'meilisearch.rag.factSheetTriggers'],
        ];
        foreach ($entries as [$id, $title, $contentKey, $triggersKey]) {
            $facts = trim($this->siteText($site, $contentKey));
            if ($facts === '' || !$this->touchesTriggers($question, $settings->get($triggersKey, []))) {
                continue;
            }
            $hits[] = [
                'id' => $id,
                'type' => 'knowledge_resource',
                'resourceType' => 'manual',
                'title' => $title,
                'content' => $facts,
                PromptBuilder::FULL_TEXT => true,
            ];
        }

        return $hits;
    }

    /**
     * The site's system prompt, or for an internal run (CLI, regression
     * catalogue) the one the caller passes as `systemPrompt`: a prompt
     * variant, e.g. one tuned for a candidate model, is tested against the
     * live knowledge base while the visitor chat keeps the configured one.
     *
     * @param array<string,mixed> $options
     */
    private function systemPrompt(Site $site, array $options): string
    {
        $override = $options['systemPrompt'] ?? null;
        if (is_string($override) && trim($override) !== '' && $this->isInternal($options)) {
            return $override;
        }
        return $this->siteText($site, 'meilisearch.rag.systemPrompt');
    }

    /**
     * A long text setting (system prompt, fixed facts, fact sheet), either
     * inline or as "file:<path>" relative to the site's configuration
     * directory (config/sites/<identifier>/).
     *
     * TYPO3 also exports every site setting as a TypoScript constant
     * ("key = value"), unescaped. A multi-line value turns into TypoScript
     * lines of its own, and a line like "Unternehmen (Stand …)" opens a
     * multi-line value that is never closed: every constant after it is
     * lost, unrelated templates render "{$...}" literally. Texts with line
     * breaks therefore belong in a file.
     */
    private function siteText(Site $site, string $key): string
    {
        $value = (string)$site->getSettings()->get($key, '');
        if (!str_starts_with($value, 'file:')) {
            return $value;
        }
        $relativePath = trim(substr($value, 5));
        $siteDirectory = Environment::getConfigPath() . '/sites/' . $site->getIdentifier();
        $file = realpath($siteDirectory . '/' . $relativePath);
        if ($file === false || !str_starts_with($file, realpath($siteDirectory) . '/') || !is_file($file)) {
            $this->logger?->error('RAG text setting points to a missing file', ['setting' => $key, 'file' => $relativePath, 'site' => $site->getIdentifier()]);
            return '';
        }

        return (string)file_get_contents($file);
    }

    /**
     * Whether the question contains one of the trigger words; no triggers:
     * always. Only when the question touches them: offered on every
     * question, a model starts weaving "the product runs on platforms A, B
     * and C" into answers about unrelated settings (measured locally).
     * Whole words, so "mac" finds "Mac?" but not "machen"; a trailing "*"
     * makes a prefix ("modul*" finds "Modul", "Module", "Modulen").
     */
    /**
     * A fixed reply for questions that match a pattern, without retrieval and
     * without the model (meilisearch.rag.fixedAnswers, entries
     * "<reply key>|<topic>|<regex body>", case-insensitive).
     *
     * For questions the knowledge base will never answer and that still have
     * one right reply. "Hat LINEAR eine öffentliche Schnittstelle für
     * Entwickler?" came four times in three days and got "nichts gefunden"
     * each time; LINEAR wants a fixed sentence pointing to its consultants
     * (Gregor 16.11.2026). The topic picks the card under the reply, as a
     * [topic:…] tag of the model would.
     *
     * The topic "-" shows no contact card under the reply at all.
     *
     * meilisearch.rag.fixedFollowUpAnswers, same format, are for follow-ups
     * that only the turn before explains: "ich habe es bereits beantragt"
     * after an answer on the e-learning access got a price sentence (Gregor
     * 17.11.2026). Their pattern is matched against the previous question and
     * answer, a line "---" and the question; they are tried first.
     *
     * @param array<string,mixed> $options
     */
    private function fixedAnswer(Site $site, string $question, array $options, ?Conversation $conversation = null): ?RagAnswer
    {
        $this->fixedAnswerWithoutCard = false;
        $previous = null;
        foreach (array_reverse($conversation?->turns ?? []) as $turn) {
            if ($turn instanceof Turn && !$turn->isClarification()) {
                $previous = $turn;
                break;
            }
        }
        $candidates = [];
        if ($previous !== null) {
            $followUp = $previous->question . "\n" . $previous->answer . "\n---\n" . $question;
            foreach ((array)$site->getSettings()->get('meilisearch.rag.fixedFollowUpAnswers', []) as $entry) {
                $candidates[] = [(string)$entry, $followUp];
            }
        }
        // Only for the first message: "52", "revit" or "funktioniert nicht"
        // open no subject, and the search answered them with whatever it
        // found or "nichts gefunden" (protocol 10–12/2026). In a conversation
        // the same words answer a question ("52" is the postcode the
        // consultant lookup asked for) and must not be caught.
        if (($conversation === null || $conversation->isEmpty())) {
            foreach ((array)$site->getSettings()->get('meilisearch.rag.fixedFirstAnswers', []) as $entry) {
                $candidates[] = [(string)$entry, $question];
            }
        }
        foreach ((array)$site->getSettings()->get('meilisearch.rag.fixedAnswers', []) as $entry) {
            $candidates[] = [(string)$entry, $question];
        }
        foreach ($candidates as [$entry, $text]) {
            $parts = explode('|', $entry, 3);
            if (count($parts) !== 3 || trim($parts[0]) === '' || trim($parts[2]) === '') {
                continue;
            }
            $matches = @preg_match('/' . str_replace('/', '\\/', trim($parts[2])) . '/iu', $text);
            if ($matches !== 1) {
                continue;
            }

            // Topic "-": a pointer that needs no contact card under it
            // ("Was ist neu in V26.2?" → the What's-New page, LINEAR 18.11.2026).
            $this->fixedAnswerWithoutCard = trim($parts[1]) === '-';

            return new RagAnswer(
                answer: $this->expandFixedReplies($site, '[reply:' . trim($parts[0]) . ':' . $this->languageCode($site, $options) . ']', '', $conversation),
                sources: [],
                citedIds: [],
                status: 'ok',
                topic: $this->knownTopic($site, trim($parts[1])),
            );
        }

        return null;
    }

    /**
     * The reply to a question asked again word for word in the same
     * conversation: a pointer to the answer above instead of a second, nearly
     * identical one (meilisearch.rag.repeatedQuestion.enabled).
     *
     * Asked twice ("Details zu LINEAR Anschluss-Definitionen editieren"),
     * LINA answered twice in almost the same words (Gregor 16.11.2026). The
     * visitor who asks again did not find what they were looking for in the
     * first answer; the same text once more does not help them. Instead:
     * "the answer is above, what is missing?" and three ways on — the main
     * source of that answer, a more detailed explanation, the support. Only
     * the same wording counts (case, spaces and closing punctuation aside); a
     * similar question is a new question.
     *
     * @param array<string,mixed> $options
     * @return array{0:RagAnswer,1:list<array{type:string,label:string,value:string}>}|null
     */
    private function repeatedQuestionAnswer(Site $site, string $question, Conversation $conversation, array $options): ?array
    {
        if (!(bool)$site->getSettings()->get('meilisearch.rag.repeatedQuestion.enabled', false)) {
            return null;
        }
        $previous = null;
        foreach (array_reverse($conversation->turns) as $turn) {
            if ($turn instanceof Turn && !$turn->isClarification()) {
                $previous = $turn;
                break;
            }
        }
        if ($previous === null || self::sameWording($previous->question) !== self::sameWording($question)) {
            return null;
        }
        $language = $this->languageCode($site, $options);
        $buttons = [];
        foreach ($previous->citations as $citation) {
            $uri = trim((string)($citation['uri'] ?? ''));
            if ((string)($citation['type'] ?? '') !== 'knowledge_resource' && $uri !== '') {
                $buttons[] = ['type' => 'recommend', 'label' => $this->expandFixedReplies($site, '[reply:repeated-open:' . $language . ']'), 'value' => $uri];
                break;
            }
        }
        $buttons[] = [
            'type' => 'followup',
            'label' => $this->expandFixedReplies($site, '[reply:repeated-detail:' . $language . ']'),
            'value' => $this->expandFixedReplies($site, '[reply:repeated-detail-question:' . $language . ']'),
        ];
        $buttons = array_values(array_filter($buttons, static fn (array $b): bool => $b['label'] !== '' && $b['value'] !== ''));

        return [
            new RagAnswer(
                answer: $this->expandFixedReplies($site, '[reply:repeated-question:' . $language . ']'),
                sources: [],
                citedIds: [],
                status: 'ok',
                suggestions: $buttons,
            ),
            $buttons,
        ];
    }

    private static function sameWording(string $question): string
    {
        return trim((string)preg_replace(['/\s+/u', '/[\s?!.…]+$/u'], [' ', ''], mb_strtolower(trim($question))));
    }

    /**
     * The answer to "Woher weißt du das?": the sources the previous answer
     * cited, without a new search. Null when the question is no such request
     * (meilisearch.rag.sourceQuestion.triggers, empty = off) or there is no
     * previous answer.
     *
     * Retrieval cannot answer it. The rewrite turns the question into one
     * about the previous subject at best, and the model then cites what this
     * turn found — not what the previous answer was based on. At worst
     * nothing is found and the visitor reads "nichts gefunden" right under an
     * answer (LINEAR 2026-11-05). The previous turn's citations are what the
     * answer demonstrably used, so they are repeated as they were.
     *
     * Only sources the visitor can open count: a knowledge resource is
     * internal grounding and never shown. Without a visible one the reply is
     * the configured "previous-sources-none" sentence (fixedReplies).
     *
     * @param array<string,mixed> $options
     */
    private function previousSourcesAnswer(Site $site, string $question, Conversation $conversation, array $options): ?RagAnswer
    {
        $settings = $site->getSettings();
        $triggers = $settings->get('meilisearch.rag.sourceQuestion.triggers', []);
        $maxChars = max(1, (int)$settings->get('meilisearch.rag.sourceQuestion.maxChars', 80));
        if (!is_array($triggers) || $triggers === [] || mb_strlen($question) > $maxChars
            || !$this->touchesTriggers($question, $triggers)) {
            return null;
        }
        $previous = null;
        foreach (array_reverse($conversation->turns) as $turn) {
            if ($turn instanceof Turn && !$turn->isClarification()) {
                $previous = $turn;
                break;
            }
        }
        if ($previous === null) {
            return null;
        }
        $visible = array_values(array_filter(
            $previous->citations,
            static fn (array $citation): bool => (string)($citation['type'] ?? '') !== 'knowledge_resource'
                && trim((string)($citation['uri'] ?? '')) !== '',
        ));
        $language = $this->languageCode($site, $options);
        if ($visible === []) {
            return new RagAnswer(
                answer: $this->expandFixedReplies($site, '[reply:previous-sources-none:' . $language . ']'),
                sources: [],
                citedIds: [],
                status: 'ok',
            );
        }
        $ids = array_map(static fn (array $citation): string => (string)$citation['id'], $visible);

        return new RagAnswer(
            answer: $this->expandFixedReplies($site, '[reply:previous-sources:' . $language . ']') . ' [' . implode(', ', $ids) . ']',
            sources: $visible,
            citedIds: $ids,
            status: 'ok',
        );
    }

    /**
     * Two-letter code of the language the visitor asks in: the page language.
     *
     * @param array<string,mixed> $options
     */
    private function languageCode(Site $site, array $options): string
    {
        $languageId = $this->resolveLanguageId($options);
        try {
            $language = $languageId !== null ? $site->getLanguageById($languageId) : $site->getDefaultLanguage();
        } catch (\InvalidArgumentException) {
            $language = $site->getDefaultLanguage();
        }

        return strtolower($language->getLocale()->getLanguageCode());
    }

    private function touchesTriggers(string $question, mixed $triggers): bool
    {
        if (!is_array($triggers) || $triggers === []) {
            return true;
        }
        foreach ($triggers as $trigger) {
            $trigger = trim((string)$trigger);
            $prefix = str_ends_with($trigger, '*');
            $trigger = rtrim($trigger, '*');
            if ($trigger === '') {
                continue;
            }
            $pattern = '/(?<!\p{L})' . preg_quote($trigger, '/') . ($prefix ? '' : '(?!\p{L})') . '/iu';
            if (preg_match($pattern, $question) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the question names the assistant's subject
     * (meilisearch.rag.outOfScope.subjectTerms, case-insensitive substring).
     *
     * Such a question is never off-topic, whatever the model marked: a
     * product question mistaken for small talk would lose its contact card
     * and drop out of the knowledge-gap list — the worse of the two errors.
     * Measured locally with a smaller model: a question
     * about a default pipe roughness, naming the product, came back marked
     * out of scope.
     */
    private function namesSubject(Site $site, string $question): bool
    {
        $terms = $site->getSettings()->get('meilisearch.rag.outOfScope.subjectTerms', []);
        if (!is_array($terms)) {
            return false;
        }
        $question = mb_strtolower($question);
        foreach ($terms as $term) {
            $term = mb_strtolower(trim((string)$term));
            if ($term !== '' && str_contains($question, $term)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reply without its tags, whether it was marked out of scope, and the
     * topic it was tagged with ('' for none).
     *
     * @return array{0:string,1:bool,2:string}
     */
    public static function splitReplyTags(string $text): array
    {
        $topic = '';
        if (preg_match(self::TOPIC_PATTERN, $text, $match) === 1) {
            $topic = strtolower($match[1]);
        }
        $clean = preg_replace([self::OUT_OF_SCOPE_PATTERN, self::TOPIC_PATTERN], '', $text, -1, $count);
        if (!is_string($clean) || $count === 0) {
            return [$text, false, ''];
        }

        return [trim($clean), preg_match(self::OUT_OF_SCOPE_PATTERN, $text) === 1, $topic];
    }

    /**
     * Replaces "[reply:<key>:<lang>]" with the configured sentence
     * (meilisearch.rag.fixedReplies, entries "<key>:<lang>:<sentence>").
     * Unknown language: the English sentence, else the first one of the key;
     * unknown key: the tag is dropped, never shown. $language (see
     * replyLanguage()) replaces the language the tag names.
     */
    private function expandFixedReplies(Site $site, string $text, string $language = '', ?Conversation $conversation = null): string
    {
        if (stripos($text, 'reply') === false) {
            return $text;
        }
        $replies = [];
        foreach ((array)$site->getSettings()->get('meilisearch.rag.fixedReplies', []) as $entry) {
            $parts = array_map('trim', explode(':', (string)$entry, 3));
            if (count($parts) === 3 && $parts[0] !== '' && $parts[2] !== '') {
                $replies[strtolower($parts[0])][strtolower($parts[1])] = $parts[2];
            }
        }
        // The second "nothing found" of a conversation (Gregor 09.12.2026,
        // R-SUP-11): the first one offers to ask again in other words, the
        // later ones only point to the support card.
        $again = isset($replies['no-answer-again']) && $conversation !== null && $this->hadNoAnswer($site, $conversation);

        // A tag the model appends to its last sentence ("… [pages-5360].[reply:thumb:de]")
        // becomes a paragraph of its own: expanded in place, the sentence on
        // the thumbs ran on in the last line of the answer (LINEAR 01.12.2026).
        // The same inside the answer, and a sentence the tag cut off gets its
        // full stop: "… über die Vorlage gesteuert [reply:autodesk-acad:de]"
        // read "… gesteuert Ihre Frage betrifft vermutlich …" (Gregor 07.12.2026).
        $tag = trim(self::REPLY_PATTERN, '/i');
        $text = (string)preg_replace_callback('/([^\n]*?\S)[ \t]*(' . $tag . ')/i', static function (array $m): string {
            $before = $m[1];
            // Citations after the last word do not end the sentence ("gesteuert [pages-1]").
            $words = rtrim((string)preg_replace('/(?:\s*\[[^\]\n]*\])+$/u', '', $before));
            $ended = $words === '' || preg_match('/[.!?:…;)"“”»«]$/u', $words) === 1
                || preg_match('/\[\s*reply\s*:[^\]]*\]$/i', $before) === 1;

            return $before . ($ended ? '' : '.') . "\n\n" . $m[2];
        }, $text);
        $text = (string)preg_replace('/(' . $tag . ')[ \t]*(?=[^\s\[])/i', "$1\n\n", $text);

        return (string)preg_replace_callback(self::REPLY_PATTERN, static function (array $m) use ($replies, $language, $again): string {
            $key = strtolower($m[1]);
            $byLanguage = $replies[$again && $key === 'no-answer' ? 'no-answer-again' : $key] ?? [];
            return $byLanguage[$language !== '' && isset($byLanguage[$language]) ? $language : strtolower($m[2])]
                ?? $byLanguage['en'] ?? (reset($byLanguage) ?: '');
        }, $text);
    }

    /** The conversation of a request, if it has one. */
    private static function conversationOf(array $options): ?Conversation
    {
        $conversation = $options['conversation'] ?? null;

        return $conversation instanceof Conversation ? $conversation : null;
    }

    /** Whether an earlier answer of the conversation said it found nothing (meilisearch.rag.noAnswerPhrases). */
    private function hadNoAnswer(Site $site, Conversation $conversation): bool
    {
        $phrases = array_filter(array_map(static fn ($p): string => mb_strtolower(trim((string)$p)), (array)$site->getSettings()->get('meilisearch.rag.noAnswerPhrases', [])));
        foreach ($conversation->turns as $turn) {
            $answer = mb_strtolower($turn->answer);
            foreach ($phrases as $phrase) {
                if (str_contains($answer, $phrase)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Language of the fixed replies in the model's answer, '' to keep the one
     * its tag names.
     *
     * The model names it ("[reply:no-answer:en]") and gets it wrong when the
     * question quotes another language: "Was bedeutet die Meldung „Non-intended
     * routine is being used“?" got the English sentence (sup-06, Gregor
     * 26.11.2026). A question clearly written in one language decides (function
     * words, QuestionLanguage::detectCode()); one without any letter ("?", rob-K4)
     * is in the language of the turn. Short or mixed questions keep the tag.
     *
     * @param array<string,mixed> $options
     */
    private function replyLanguage(Site $site, string $question, array $options): string
    {
        $code = $this->questionLanguage->detectCode($site, $question);
        if ($code !== '') {
            return $code;
        }

        return preg_match('/\pL/u', $question) === 1 ? '' : $this->languageCode($site, $options);
    }

    /**
     * Whether the start of a streamed reply could still turn into reply tags:
     * nothing but bracketed lowercase words, colons and hyphens so far. A
     * citation ("[pages-12]", "[id=…]") breaks the pattern at its digit or
     * "=", so an answer that opens with one is held back by a few characters
     * at most.
     */
    private static function mayStillBeTags(string $head): bool
    {
        if (strlen($head) > 80) {
            return false;
        }

        return preg_match('/^\s*(?:\[[a-z:_\s-]*(?:\]\s*)?)*$/i', $head) === 1;
    }

    /**
     * The topic of the first meilisearch.rag.topicTerms entry ("sales:preis",
     * the term matched as a word beginning, so "preis" finds "Preise") that
     * occurs in the question; '' for none.
     *
     * The deterministic half of topic routing: the model's tag is the other
     * half and wins when present, but a smaller model drops tags, and the
     * classifier runs before the model ever sees the question.
     */
    private function topicFromQuestion(Site $site, string $question): string
    {
        $settings = $site->getSettings();
        $topics = $settings->get('meilisearch.rag.topics', []);
        $entries = $settings->get('meilisearch.rag.topicTerms', []);
        if (!is_array($topics) || !is_array($entries)) {
            return '';
        }
        foreach ($entries as $entry) {
            [$topic, $term] = array_map('trim', explode(':', (string)$entry, 2) + [1 => '']);
            if ($term === '' || !in_array($topic, array_map('strval', $topics), true)) {
                continue;
            }
            if (preg_match('/(?<!\p{L})' . preg_quote($term, '/') . '/iu', $question) === 1) {
                return $topic;
            }
        }

        return '';
    }

    /**
     * The topic if the site lists it in meilisearch.rag.topics, else ''.
     */
    private function knownTopic(Site $site, string $topic): string
    {
        $topics = $site->getSettings()->get('meilisearch.rag.topics', []);

        return $topic !== '' && is_array($topics) && in_array($topic, array_map('strval', $topics), true) ? $topic : '';
    }

    /**
     * The citations of an answer, or none when the answer says it found
     * nothing (meilisearch.rag.noAnswerPhrases).
     *
     * The prompt prescribes a fixed sentence for "the knowledge base does not
     * cover this". A model that adds a marker to it anyway — measured: the
     * fixed-facts entry cited under "Dazu habe ich in unserer Wissensdatenbank
     * nichts gefunden." — would turn the knowledge gap into a grounded answer:
     * no contact card, and the protocol would not list it among the gaps.
     * The sentence is the stronger signal, so it wins.
     *
     * @param list<array<string,mixed>> $hits
     * @return list<string>
     */
    private function groundedCitations(Site $site, string $responseText, array $hits): array
    {
        $phrases = $site->getSettings()->get('meilisearch.rag.noAnswerPhrases', []);
        if (is_array($phrases)) {
            $haystack = mb_strtolower($responseText);
            foreach ($phrases as $phrase) {
                $phrase = mb_strtolower(trim((string)$phrase));
                if ($phrase !== '' && str_contains($haystack, $phrase)) {
                    return [];
                }
            }
        }

        return $this->extractCitations($responseText, $hits);
    }

    /**
     * @param list<array<string,mixed>> $hits
     * @return list<string>
     */
    private function extractCitations(string $responseText, array $hits): array
    {
        $validIds = [];
        foreach ($hits as $hit) {
            if (isset($hit['id']) && (is_string($hit['id']) || is_int($hit['id']))) {
                $validIds[(string)$hit['id']] = true;
            }
        }
        if ($validIds === []) {
            return [];
        }

        $found = [];
        if (preg_match_all(self::CITATION_BLOCK_PATTERN, $responseText, $blocks) && isset($blocks[1])) {
            foreach ($blocks[1] as $inner) {
                if (!preg_match_all(self::CITATION_TOKEN_PATTERN, $inner, $tokens) || !isset($tokens[0])) {
                    continue;
                }
                foreach ($tokens[0] as $token) {
                    if (isset($validIds[$token]) && !in_array($token, $found, true)) {
                        $found[] = $token;
                    }
                }
            }
        }
        return $found;
    }
}
