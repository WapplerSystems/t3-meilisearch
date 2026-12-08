<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder as BackendUriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use WapplerSystems\Meilisearch\Controller\Backend\Support\BackendContext;
use WapplerSystems\Meilisearch\Service\Rag\CitationRenderer;
use WapplerSystems\Meilisearch\Service\Rag\Protocol\ChatProtocolRecorder;
use WapplerSystems\Meilisearch\Service\Rag\Protocol\ChatProtocolRepository;
use WapplerSystems\Meilisearch\Service\Rag\Protocol\ChatProtocolTranscript;
use WapplerSystems\Meilisearch\Service\Rag\FeedbackReasons;
use WapplerSystems\Meilisearch\Service\Rag\Protocol\ProtocolFilter;

/**
 * Backend "Chat-Protokoll" tab — quality-control and support lookup for the RAG chatbot.
 *
 * Editors can browse stored conversations, filter for escalations/problems,
 * open a conversation and download its plain-text transcript. A visitor
 * quoting the 32-char conversation id in a contact-form mail can be looked
 * up directly via the prominent id field.
 *
 * This controller is intentionally read-only: protocol rows are removed
 * exclusively by the retention command ws_meilisearch:rag:protocol:prune,
 * not through the backend UI.
 */
final class ProtocolController
{
    private const PER_PAGE = 50;

    private string $pageFilter = '';
    private string $sourceFilter = '';
    private bool $worklistFilter = false;

    private string $trafficFilter = '';
    private string $statusFilter = '';

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly ChatProtocolRepository $repository,
        private readonly ChatProtocolTranscript $transcript,
        private readonly SiteFinder $siteFinder,
        private readonly BackendContext $context,
        private readonly BackendUriBuilder $backendUriBuilder,
        private readonly \WapplerSystems\Meilisearch\Service\Rag\Protocol\ProtocolWorklist $worklist,
        private readonly \WapplerSystems\Meilisearch\Service\Rag\Changelog $changelog,
    ) {}

    public function handle(ServerRequestInterface $request, string $action): ResponseInterface
    {
        if ($action === 'protocolDownload') {
            return $this->downloadTranscript($request);
        }
        if ($action === 'changelog') {
            return $this->changelogView($request);
        }

        return $this->listOrDetail($request);
    }

    /**
     * The changelog of the chat per site (meilisearch.rag.changelog): what
     * changed for the visitors and since when (LINEAR 08.12.2026).
     */
    private function changelogView(ServerRequestInterface $request): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $sites = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $data = $this->changelog->read($site);
            if ($data === null) {
                continue;
            }
            $entries = [];
            foreach ($data['entries'] as $entry) {
                $entries[] = $entry + ['html' => \WapplerSystems\Meilisearch\Service\Rag\Changelog::toHtml($entry['body'])];
            }
            $sites[] = [
                'identifier' => $site->getIdentifier(),
                'changed' => $data['changed'],
                'intro' => \WapplerSystems\Meilisearch\Service\Rag\Changelog::toHtml($data['intro']),
                'entries' => $entries,
            ];
        }
        $moduleTemplate->assignMultiple([
            'sites' => $sites,
            ...$this->context->tabNavData(),
            'protocolUrl' => $this->context->route('protocol'),
            'active' => 'protocol',
        ]);

        return $moduleTemplate->renderResponse('Backend/Overview/Changelog');
    }

    /** Whether any site publishes a changelog (link above the protocol list). */
    private function hasChangelog(): bool
    {
        foreach ($this->siteFinder->getAllSites() as $site) {
            if ($this->changelog->file($site) !== null) {
                return true;
            }
        }

        return false;
    }

    private function listOrDetail(ServerRequestInterface $request): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $params = $request->getQueryParams();

        $availableSites = [];
        $protocolEnabledSites = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $availableSites[] = $site->getIdentifier();
            if ((bool)$site->getSettings()->get('meilisearch.rag.protocol.enabled', false) === true) {
                $protocolEnabledSites[] = $site->getIdentifier();
            }
        }

        $siteFilter = (string)($params['site'] ?? '');
        if (!in_array($siteFilter, $availableSites, true)) {
            $siteFilter = '';
        }

        $days = in_array((int)($params['days'] ?? 30), [0, 1, 7, 30, 90], true)
            ? (int)($params['days'] ?? 30)
            : 30;
        $onlyEscalated = ($params['escalated'] ?? '') === '1';
        $onlyProblems = ($params['problems'] ?? '') === '1';
        $onlyNegative = ($params['negative'] ?? '') === '1';
        $search = trim((string)($params['q'] ?? ''));
        $search = mb_substr($search, 0, 200);
        $reasonOptions = $this->reasonOptions($siteFilter);
        $reason = strtolower(trim((string)($params['reason'] ?? '')));
        if (!isset($reasonOptions[$reason])) {
            $reason = '';
        }
        $onlyWithComment = ($params['comment'] ?? '') === '1';
        // Origin filter: '' all, 'web' site chat, 'mcp' any MCP access,
        // 'mcp:<uid>' one MCP access token.
        $clientOptions = $this->repository->findClients($siteFilter !== '' ? $siteFilter : null);
        $origin = strtolower(trim((string)($params['origin'] ?? '')));
        $originChannel = '';
        $originClient = 0;
        if (in_array($origin, [ChatProtocolRecorder::CHANNEL_WEB, ChatProtocolRecorder::CHANNEL_MCP], true)) {
            $originChannel = $origin;
        } elseif (preg_match('/^mcp:(\d+)$/', $origin, $m) === 1 && isset($clientOptions[(int)$m[1]])) {
            $originChannel = ChatProtocolRecorder::CHANNEL_MCP;
            $originClient = (int)$m[1];
        } else {
            $origin = '';
        }
        // Page and traffic filters (LINEAR 18.11.2026: test page, internal traffic).
        $this->pageFilter = mb_substr(trim((string)($params['pageUrl'] ?? '')), 0, 255);
        $source = strtolower(trim((string)($params['source'] ?? '')));
        $this->sourceFilter = preg_match('/^[a-z0-9._-]{1,64}$/', $source) === 1 ? $source : '';
        // Work list (LINEAR 01./04.12.2026): conversations worth reading in full, with reasons.
        $this->worklistFilter = (string)($params['worklist'] ?? '') === '1';
        $this->trafficFilter = in_array($params['traffic'] ?? '', ['internal', 'visitor'], true) ? (string)$params['traffic'] : '';
        // Status filter (LINEAR 25.11.2026: "stopped by the visitor" apart from page change and error).
        $this->statusFilter = in_array($params['status'] ?? '', ChatProtocolRecorder::STATUSES, true) ? (string)$params['status'] : '';
        $conversationParam = strtolower(trim((string)($params['conversation'] ?? '')));
        $page = max(1, (int)($params['page'] ?? 1));

        $conversationEntries = [];
        $isValidConversationId = preg_match('/^[0-9a-f]{32}$/', $conversationParam) === 1;
        if ($isValidConversationId) {
            $conversationEntries = $this->repository->findByConversation(
                $conversationParam,
                $siteFilter !== '' ? $siteFilter : null
            );
        }

        if ($conversationEntries !== []) {
            $entryRows = $this->buildDetailEntries($conversationEntries);
            $detailSiteIdentifier = $siteFilter !== '' ? $siteFilter : $conversationEntries[0]->siteIdentifier;

            $moduleTemplate->assignMultiple([
                'entries' => $entryRows,
                'conversationId' => $conversationParam,
                'siteIdentifier' => $detailSiteIdentifier,
                'downloadUrl' => $this->context->route('protocolDownload', ['conversation' => $conversationParam]),
                'backUrl' => $this->listUrl($page, $siteFilter, $days, $onlyEscalated, $onlyProblems, $onlyNegative, $search, $reason, $onlyWithComment, $origin),
                ...$this->context->tabNavData(),
                'protocolUrl' => $this->context->route('protocol'),
                'active' => 'protocol',
                'baseUrl' => $this->context->route('protocol'),
            ]);

            return $moduleTemplate->renderResponse('Backend/Overview/Protocol');
        }

        if ($conversationParam !== '') {
            $this->context->addFlash(
                $this->context->label('be.flash.protocolNotFound'),
                ContextualFeedbackSeverity::WARNING
            );
        }

        $filter = new ProtocolFilter(
            siteIdentifier: $siteFilter !== '' ? $siteFilter : null,
            onlyEscalated: $onlyEscalated,
            onlyProblems: $onlyProblems,
            onlyNegative: $onlyNegative,
            search: $search,
            since: $days > 0 ? time() - ($days * 86400) : 0,
            feedbackReason: $reason,
            onlyWithComment: $onlyWithComment,
            channel: $originChannel,
            clientUid: $originClient,
            pageUrl: $this->pageFilter,
            source: $this->sourceFilter,
            traffic: $this->trafficFilter,
            status: $this->statusFilter,
        );

        $worklistRows = $this->worklistFilter ? $this->worklist->conversations($filter) : null;
        $total = $worklistRows !== null ? count($worklistRows) : $this->repository->countConversations($filter);
        $pages = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * self::PER_PAGE;

        $rows = [];
        $pageRows = $worklistRows !== null
            ? array_slice($worklistRows, $offset, self::PER_PAGE)
            : $this->repository->findConversations($filter, self::PER_PAGE, $offset);
        foreach ($pageRows as $row) {
            $row['worklistLabels'] = array_map(
                fn (string $key): string => ($label = $this->context->label('be.protocol.worklist.' . $key)) === 'be.protocol.worklist.' . $key ? $key : $label,
                (array)($row['worklist'] ?? []),
            );
            $row['detailUrl'] = $this->listUrl(
                $page,
                $siteFilter,
                $days,
                $onlyEscalated,
                $onlyProblems,
                $onlyNegative,
                $search,
                $reason,
                $onlyWithComment,
                $origin,
                ['conversation' => $row['conversationId']]
            );
            $rows[] = $row;
        }

        $prevUrl = $page > 1
            ? $this->listUrl($page - 1, $siteFilter, $days, $onlyEscalated, $onlyProblems, $onlyNegative, $search, $reason, $onlyWithComment, $origin)
            : '';
        $nextUrl = $page < $pages
            ? $this->listUrl($page + 1, $siteFilter, $days, $onlyEscalated, $onlyProblems, $onlyNegative, $search, $reason, $onlyWithComment, $origin)
            : '';

        $moduleTemplate->assignMultiple([
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'prevUrl' => $prevUrl,
            'nextUrl' => $nextUrl,
            'siteFilter' => $siteFilter,
            'days' => $days,
            'onlyEscalated' => $onlyEscalated,
            'onlyProblems' => $onlyProblems,
            'onlyNegative' => $onlyNegative,
            'reason' => $reason,
            'reasonOptions' => $reasonOptions,
            'onlyWithComment' => $onlyWithComment,
            'origin' => $origin,
            'pageFilter' => $this->pageFilter,
            'sourceFilter' => $this->sourceFilter,
            'worklistFilter' => $this->worklistFilter,
            'trafficFilter' => $this->trafficFilter,
            'statusFilter' => $this->statusFilter,
            'statusOptions' => ChatProtocolRecorder::STATUSES,
            'clientOptions' => array_map(
                static fn (int $uid, string $title): array => ['value' => 'mcp:' . $uid, 'title' => $title],
                array_keys($clientOptions),
                $clientOptions,
            ),
            'search' => $search,
            'conversationParam' => $conversationParam,
            'availableSites' => $availableSites,
            'changelogUrl' => $this->hasChangelog() ? $this->context->route('changelog') : '',
            'protocolEnabledSites' => $protocolEnabledSites,
            ...$this->context->tabNavData(),
            'protocolUrl' => $this->context->route('protocol'),
            'active' => 'protocol',
            'baseUrl' => $this->context->route('protocol'),
        ]);

        return $moduleTemplate->renderResponse('Backend/Overview/Protocol');
    }

    /**
     * @param list<\WapplerSystems\Meilisearch\Service\Rag\Protocol\ProtocolEntry> $protocolEntries
     * @return list<array<string, mixed>>
     */
    private function buildDetailEntries(array $protocolEntries): array
    {
        $sitesByIdentifier = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $sitesByIdentifier[$site->getIdentifier()] = $site;
        }

        $entries = [];
        foreach ($protocolEntries as $entry) {
            $languageTitle = '#' . $entry->languageId;
            if (isset($sitesByIdentifier[$entry->siteIdentifier])) {
                try {
                    $languageTitle = $sitesByIdentifier[$entry->siteIdentifier]
                        ->getLanguageById($entry->languageId)
                        ->getTitle();
                } catch (\Throwable) {
                    // Keep the fallback when the site or language vanished.
                }
            }

            $sources = [];
            foreach ($entry->sources as $source) {
                $sourceId = (string)($source['id'] ?? '');
                $sources[] = [
                    'id' => $sourceId,
                    'type' => (string)($source['type'] ?? ''),
                    'title' => (string)($source['title'] ?? ''),
                    'uri' => (string)($source['uri'] ?? ''),
                    'cited' => $entry->wasCited($sourceId),
                ];
            }

            $entries[] = [
                'uid' => $entry->uid,
                'crdate' => $entry->crdate,
                'languageId' => $entry->languageId,
                'languageTitle' => $languageTitle,
                'question' => $entry->question,
                'answerHtml' => CitationRenderer::render($entry->answer, $entry->sources),
                'status' => $entry->status,
                'escalated' => $entry->escalated,
                'channel' => $entry->channel,
                'clientTitle' => $entry->clientTitle,
                'pageUrl' => $entry->pageUrl,
                'source' => $entry->source,
                'internal' => $entry->internal,
                'rating' => $entry->rating,
                'feedbackReasons' => array_map(
                    fn (string $key): string => $this->reasonLabel($entry->siteIdentifier, $key),
                    $entry->feedbackReasons,
                ),
                'feedbackComment' => $entry->feedbackComment,
                'guardNote' => $entry->guardNote,
                'isProblem' => in_array($entry->status, ProtocolFilter::PROBLEM_STATUSES, true)
                    || ($entry->status === 'ok' && $entry->citedIds === []),
                'sources' => $sources,
                // The way from an unanswered question to the knowledge that
                // answers it next time: opens a new knowledge entry with the
                // question, language and conversation pre-filled.
                'knowledgeUrl' => (string)$this->backendUriBuilder->buildUriFromRoute('site_wsmeilisearch_knowledge', [
                    'action' => 'new',
                    'site' => $entry->siteIdentifier,
                    'language' => $entry->languageId,
                    'title' => mb_substr($entry->question, 0, 255),
                    'conversation' => $entry->conversationId,
                ]),
            ];
        }

        return $entries;
    }

    private function downloadTranscript(ServerRequestInterface $request): ResponseInterface
    {
        $id = strtolower(trim((string)($request->getQueryParams()['conversation'] ?? '')));
        $entries = [];
        if (preg_match('/^[0-9a-f]{32}$/', $id) === 1) {
            $entries = $this->repository->findByConversation($id);
        }

        if ($entries === []) {
            $this->context->addFlash(
                $this->context->label('be.flash.protocolNotFound'),
                ContextualFeedbackSeverity::WARNING
            );

            return $this->context->redirect('protocol');
        }

        $labels = ChatProtocolTranscript::labels($GLOBALS['LANG']);

        $transcript = $this->transcript->toText($entries, $labels);

        // Response's first argument is a stream identifier, not the body —
        // a string there would be opened as a file path.
        $response = new Response('php://temp', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="chat-protocol-' . $id . '.txt"',
        ]);
        $response->getBody()->write($transcript);

        return $response;
    }

    /**
     * Reasons of meilisearch.rag.feedback.reasons for the filter, labelled in
     * the backend user's language (else English). Without a site filter the
     * reasons of all sites are offered.
     *
     * @return array<string, string> key → label
     */
    private function reasonOptions(string $siteFilter): array
    {
        $options = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            if ($siteFilter !== '' && $site->getIdentifier() !== $siteFilter) {
                continue;
            }
            foreach (FeedbackReasons::forLanguage($site, $this->backendLanguage()) as $reason) {
                $options[$reason['key']] ??= $reason['label'];
            }
        }

        return $options;
    }

    private function reasonLabel(string $siteIdentifier, string $key): string
    {
        try {
            $site = $this->siteFinder->getSiteByIdentifier($siteIdentifier);
        } catch (\Throwable) {
            return $key;
        }
        foreach (FeedbackReasons::forLanguage($site, $this->backendLanguage()) as $reason) {
            if ($reason['key'] === $key) {
                return $reason['label'];
            }
        }

        return $key;
    }

    private function backendLanguage(): string
    {
        $lang = (string)($GLOBALS['BE_USER']->user['lang'] ?? '');

        return $lang === '' || $lang === 'default' ? 'en' : $lang;
    }

    /**
     * Builds a list URL while keeping the current filter values.
     *
     * @param array<string, string> $additional
     */
    private function listUrl(
        int $page,
        string $siteFilter,
        int $days,
        bool $onlyEscalated,
        bool $onlyProblems,
        bool $onlyNegative,
        string $search,
        string $reason,
        bool $onlyWithComment,
        string $origin,
        array $additional = []
    ): string {
        $extra = [
            'page' => $page,
            'days' => $days,
        ];

        if ($siteFilter !== '') {
            $extra['site'] = $siteFilter;
        }
        if ($onlyEscalated) {
            $extra['escalated'] = '1';
        }
        if ($onlyProblems) {
            $extra['problems'] = '1';
        }
        if ($onlyNegative) {
            $extra['negative'] = '1';
        }
        if ($search !== '') {
            $extra['q'] = $search;
        }
        if ($reason !== '') {
            $extra['reason'] = $reason;
        }
        if ($onlyWithComment) {
            $extra['comment'] = '1';
        }
        if ($origin !== '') {
            $extra['origin'] = $origin;
        }
        if ($this->pageFilter !== '') {
            $extra['pageUrl'] = $this->pageFilter;
        }
        if ($this->sourceFilter !== '') {
            $extra['source'] = $this->sourceFilter;
        }
        if ($this->trafficFilter !== '') {
            $extra['traffic'] = $this->trafficFilter;
        }
        if ($this->worklistFilter) {
            $extra['worklist'] = '1';
        }
        if ($this->statusFilter !== '') {
            $extra['status'] = $this->statusFilter;
        }

        return $this->context->route('protocol', array_merge($extra, $additional));
    }
}
