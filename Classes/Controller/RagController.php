<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use WapplerSystems\Meilisearch\Service\AccessControlFilter;
use WapplerSystems\Meilisearch\Service\Rag\Conversation;
use WapplerSystems\Meilisearch\Service\Rag\ConversationStore;
use WapplerSystems\Meilisearch\Service\Rag\Escalation\EscalationResolver;
use WapplerSystems\Meilisearch\Service\Rag\FeedbackReasons;
use WapplerSystems\Meilisearch\Service\Rag\Protection\RagRequestGuard;
use WapplerSystems\Meilisearch\Service\Rag\Protocol\ChatProtocolRecorder;
use WapplerSystems\Meilisearch\Service\Rag\RagAnswer;
use WapplerSystems\Meilisearch\Service\Rag\RagService;
use WapplerSystems\Meilisearch\Service\Rag\CitationRenderer;
use WapplerSystems\Meilisearch\Service\Rag\Turn;

/**
 * Frontend-facing RAG controller. Mirrors SearchController's GET-only, PRG
 * conventions so the chat URL is bookmarkable and the back button never
 * triggers re-submission warnings.
 *
 * Two actions:
 *  - form: empty input (initial render)
 *  - ask:  question submitted → calls RagService::ask and assigns the answer
 */
final class RagController extends ActionController
{
    public function __construct(
        private readonly RagService $ragService,
        private readonly SiteFinder $siteFinder,
        private readonly ConversationStore $conversationStore,
        private readonly AccessControlFilter $accessControlFilter,
        private readonly EscalationResolver $escalationResolver,
        private readonly ChatProtocolRecorder $protocolRecorder,
        private readonly RagRequestGuard $requestGuard,
    ) {}

    private function resolveSite(): ?Site
    {
        $site = $this->request->getAttribute('site');
        if ($site instanceof Site) {
            return $site;
        }
        $globalRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($globalRequest !== null) {
            $site = $globalRequest->getAttribute('site');
            if ($site instanceof Site) {
                return $site;
            }
            $pageInfo = $globalRequest->getAttribute('frontend.page.information');
            if ($pageInfo !== null && method_exists($pageInfo, 'getId')) {
                try {
                    return $this->siteFinder->getSiteByPageId((int)$pageInfo->getId());
                } catch (\Throwable) {
                    return null;
                }
            }
        }
        return null;
    }

    public function formAction(string $q = ''): ResponseInterface
    {
        $site = $this->resolveSite();
        $conversation = $this->loadConversation($site);
        // The initial form has no answer to anchor a card on, so only the
        // always-on card renders here. In onlyEmpty mode the streamed path
        // decides per answer instead (EscalationResolver::CONTEXT_STREAM).
        // The conversation id is the stored one if there is a conversation —
        // a fresh visitor has none yet, and generating one for every page
        // view would open a session per visitor just to fill a placeholder.
        $escalation = $this->escalationResolver->resolve(
            $site,
            $this->resolveCurrentLanguageId(),
            EscalationResolver::CONTEXT_STATIC,
            conversationId: $conversation->id,
        );
        $this->view->assignMultiple([
            'question' => $q,
            'conversation' => $conversation->turns,
            'conversationId' => $conversation->id,
            'conversationEnabled' => $this->conversationEnabled($site),
            'escalation' => $escalation?->toArray(),
            'pageType' => $this->currentPageType(),
            'streamEndpoint' => $this->streamEndpoint(),
            'feedback' => $this->feedbackConfig($site),
        ]);
        return $this->htmlResponse();
    }

    public function askAction(string $q = ''): ResponseInterface
    {
        if (strtoupper($this->request->getMethod()) === 'POST') {
            return $this->redirect('ask', null, null, ['q' => $q]);
        }

        $site = $this->resolveSite();
        if (!$site instanceof Site) {
            $this->view->assign('question', $q);
            return $this->htmlResponse();
        }

        $conversation = $this->loadConversation($site)->withId();

        // Same limits as the streamed chat (RagRequestGuard): a refused
        // question shows a fixed sentence and costs no model call.
        $psrRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $refusal = $psrRequest instanceof ServerRequestInterface && trim($q) !== ''
            ? $this->requestGuard->refuse($site, $psrRequest, trim($q), $conversation->id)
            : null;
        if ($refusal !== null) {
            $key = match ($refusal) {
                RagRequestGuard::TOO_LONG => 'rag.protection.tooLong',
                RagRequestGuard::SITE_LIMIT => 'rag.protection.unavailable',
                default => 'rag.protection.rateLimited',
            };
            $message = sprintf(
                (string)\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('LLL:EXT:ws_meilisearch/Resources/Private/Language/locallang.xlf:' . $key),
                (int)$site->getSettings()->get('meilisearch.rag.protection.maxQuestionLength', 0),
            );
            $this->view->assignMultiple([
                'question' => $q,
                'answer' => new RagAnswer($message, [], [], 'ok'),
                'conversation' => [],
                'conversationEnabled' => false,
                'pageType' => $this->currentPageType(),
                'streamEndpoint' => $this->streamEndpoint(),
            ]);
            return $this->htmlResponse();
        }
        $options = ['conversation' => $conversation];

        // Scope retrieval to the active site language. Without it, FileSchema-
        // Provider's per-(file, language) documents flood the top-K context
        // with N copies of the same record — same gotcha the CLI AskCommand
        // has to address. Honour meilisearch.restrictToCurrentLanguage when
        // explicitly set; otherwise default to the active language so the
        // editor's UX is always the obvious one (the answer comes from
        // documents matching the visitor's language).
        $languageId = $this->resolveCurrentLanguageId();
        $restrict = (bool)$site->getSettings()->get('meilisearch.restrictToCurrentLanguage', true);
        if ($restrict && $languageId !== null) {
            $options['filters'] = ['language' => [$languageId]];
        }
        // Pin the LLM answer language to the active FE site language so
        // the model doesn't drift to English when context excerpts come
        // back in a mix of languages or when the question itself is
        // short / language-ambiguous. Independent of the retrieval
        // language filter above (a visitor on /de/ wants a German answer
        // even when restrictToCurrentLanguage is off).
        if ($languageId !== null) {
            $options['language'] = $languageId;
        }
        // FE-access-control: retrieval is scoped to docs the visitor is
        // allowed to see, so the LLM never grounds in restricted
        // material it then re-emits as a citation. Same filter the FE
        // search uses; uses the global PSR-7 request because Extbase
        // strips request attributes before the controller sees them.
        $accessReq = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $existingFilters = isset($options['filters']) && is_array($options['filters']) ? $options['filters'] : [];
        $options['filters'] = $this->accessControlFilter->applyTo($existingFilters, $site, $accessReq);

        $answer = $this->ragService->ask($site, $q, $options);
        $escalation = $this->escalationResolver->resolve(
            $site,
            $languageId,
            EscalationResolver::CONTEXT_ANSWER,
            $answer->outOfScope ? EscalationResolver::STATUS_OFF_TOPIC : $answer->status,
            $answer->citedIds,
            $q,
            $conversation->id,
            $answer->topic,
        );
        $this->protocolRecorder->record(
            $site,
            $languageId,
            $conversation->id,
            $q,
            $answer->answer,
            ChatProtocolRecorder::statusOf($answer),
            $answer->citedIds,
            $answer->sources,
            $escalation !== null,
            request: $psrRequest instanceof ServerRequestInterface ? $psrRequest : null,
            guardNote: $this->ragService->lastWithdrawal() ?? $this->ragService->lastAskedInstead() ?? '',
        );

        // Persist answered turns and clarification turns alike: the reply to a
        // clarifying question needs the question in history so the query
        // rewriter can resolve it on the next turn. The kind lets the triage
        // step avoid asking for clarification twice in a row.
        if (($answer->status === 'ok' || $answer->status === 'clarify') && $this->conversationEnabled($site)) {
            $kind = $answer->status === 'clarify' ? Turn::KIND_CLARIFICATION : Turn::KIND_ANSWER;
            $turn = new Turn(
                $q,
                $answer->answer,
                $answer->citedIds,
                $kind,
                // Only the cited documents, so the transcript can render its
                // references again after a reload.
                CitationRenderer::citationsFor($answer->sources, $answer->citedIds),
                // Same for the buttons under the answer.
                $answer->suggestions,
                $answer->notes,
            );
            $maxTurns = max(1, (int)$site->getSettings()->get('meilisearch.rag.conversation.maxTurns', 3));
            $conversation = $conversation->withTurn($turn, $maxTurns);
            $sessionKey = $this->sessionKey($site);
            $this->conversationStore->save($this->request, $sessionKey, $conversation);
        } elseif ($this->conversationEnabled($site) && trim($q) !== '') {
            // No turn to keep, but the id has to survive: the protocol already
            // holds this question under it, and the next one belongs to the
            // same conversation. The streamed path gets this from establish().
            $this->conversationStore->save($this->request, $this->sessionKey($site), $conversation);
        }

        $this->view->assignMultiple([
            'question' => $q,
            'answer' => $answer,
            'conversation' => $conversation->turns,
            'conversationId' => $conversation->id,
            'conversationEnabled' => $this->conversationEnabled($site),
            'escalation' => $escalation?->toArray(),
            'pageType' => $this->currentPageType(),
            'streamEndpoint' => $this->streamEndpoint(),
        ]);
        return $this->htmlResponse();
    }

    public function resetAction(): ResponseInterface
    {
        $site = $this->resolveSite();
        if ($site instanceof Site && $this->conversationEnabled($site)) {
            $this->conversationStore->clear($this->request, $this->sessionKey($site));
        }
        // Preserve the current page type so a reset inside the bare chat-widget
        // embed stays in the embed instead of bouncing to the full page (type 0).
        $pageType = $this->currentPageType();
        if ($pageType > 0) {
            $uri = $this->uriBuilder->reset()->setTargetPageType($pageType)->uriFor('form');
            return $this->redirectToUri($uri);
        }
        return $this->redirect('form');
    }

    /**
     * Current frontend page type (typeNum). Used to keep the bare chat-widget
     * embed (a dedicated typeNum) sticky across the plugin's own GET form
     * submit and action links — otherwise they default to type 0 and the
     * iframe reloads the full page. Read from the global request because
     * Extbase strips routing attributes off $this->request.
     */
    /**
     * Streaming endpoint for the rendered shell, prefixed with the active
     * language base ("/de/_ws_meilisearch/rag/stream"). The path is what tells
     * RagStreamMiddleware which language to retrieve in — without it the site
     * resolver finds no SiteLanguage and the stream searches across every
     * language, ignoring meilisearch.restrictToCurrentLanguage.
     */
    private function streamEndpoint(): string
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $language = $request instanceof ServerRequestInterface ? $request->getAttribute('language') : null;
        $prefix = $language instanceof SiteLanguage ? rtrim($language->getBase()->getPath(), '/') : '';

        return $prefix . '/_ws_meilisearch/rag/stream';
    }

    /**
     * Thumbs under each streamed answer (meilisearch.rag.feedback.*): the
     * endpoint shares the stream's language prefix.
     *
     * Reasons and comment field for "not helpful" come in the language of the
     * page.
     *
     * @return array{enabled: bool, endpoint: string, supportLink: string, conversationParameter: string, reasonsJson: string, commentMaxLength: int}
     */
    private function feedbackConfig(?Site $site): array
    {
        $settings = $site?->getSettings();
        $enabled = $site instanceof Site
            && (bool)$settings->get('meilisearch.rag.protocol.enabled', false)
            && (bool)$settings->get('meilisearch.rag.feedback.enabled', false);

        return [
            'enabled' => $enabled,
            'endpoint' => substr($this->streamEndpoint(), 0, -strlen('/stream')) . '/feedback',
            'supportLink' => $enabled ? trim((string)$settings->get('meilisearch.rag.feedback.supportLink', '')) : '',
            'conversationParameter' => $enabled ? trim((string)$settings->get('meilisearch.rag.feedback.supportConversationParameter', '')) : '',
            'reasonsJson' => $enabled
                ? (string)json_encode(FeedbackReasons::forLanguage($site, $this->currentLanguageCode()), JSON_UNESCAPED_UNICODE)
                : '[]',
            'commentMaxLength' => $enabled ? FeedbackReasons::commentMaxLength($site) : 0,
        ];
    }

    private function currentLanguageCode(): string
    {
        $language = $this->request->getAttribute('language') ?? ($GLOBALS['TYPO3_REQUEST'] ?? null)?->getAttribute('language');

        return $language instanceof SiteLanguage ? $language->getLocale()->getLanguageCode() : 'en';
    }

    private function currentPageType(): int
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $routing = $request instanceof ServerRequestInterface ? $request->getAttribute('routing') : null;
        if ($routing instanceof PageArguments) {
            return (int)$routing->getPageType();
        }
        return 0;
    }

    private function conversationEnabled(?Site $site): bool
    {
        if (!$site instanceof Site) {
            return false;
        }
        return (bool)$site->getSettings()->get('meilisearch.rag.conversation.enabled', false);
    }

    private function sessionKey(Site $site): string
    {
        $key = trim((string)$site->getSettings()->get(
            'meilisearch.rag.conversation.sessionKey',
            'ws_meilisearch_rag_conversation',
        ));
        return $key !== '' ? $key : 'ws_meilisearch_rag_conversation';
    }

    private function loadConversation(?Site $site): Conversation
    {
        if (!$this->conversationEnabled($site)) {
            return Conversation::empty();
        }
        return $this->conversationStore->load($this->request, $this->sessionKey($site));
    }

    /**
     * Active site-language id. Extbase wraps the request and may strip
     * the `language` attribute, so fall back to the global PSR-7 request
     * (same pattern as SearchController::resolveCurrentLanguageId).
     */
    private function resolveCurrentLanguageId(): ?int
    {
        $language = $this->request->getAttribute('language');
        if ($language instanceof SiteLanguage) {
            return $language->getLanguageId();
        }
        $globalRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($globalRequest !== null) {
            $language = $globalRequest->getAttribute('language');
            if ($language instanceof SiteLanguage) {
                return $language->getLanguageId();
            }
        }
        return null;
    }
}
