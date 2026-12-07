<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag\Protocol;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Service\Rag\Conversation;
use WapplerSystems\Meilisearch\Service\Rag\Escalation\EscalationResolver;
use WapplerSystems\Meilisearch\Service\Rag\RagAnswer;

/**
 * Writes every finished chat turn into the chat protocol — opt-in per site
 * via meilisearch.rag.protocol.enabled.
 *
 * Called explicitly by the two places that finish a turn (RagController and
 * RagStreamMiddleware) rather than from AfterRagAnswerEvent: only those know
 * the conversation id and whether the escalation card was actually shown,
 * and the streamed path additionally knows when the visitor dropped the
 * connection mid-answer, which the event never hears about.
 *
 * The protocol is independent of meilisearch.rag.conversation.enabled. With
 * conversation memory off every question simply becomes its own
 * one-turn conversation.
 */
final class ChatProtocolRecorder implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /** Status for a streamed answer the visitor cancelled before it finished. */
    public const STATUS_ABORTED = 'aborted';
    /** Stopped by the visitor with the stop button or Esc (not a page change, not an error). */
    public const STATUS_CANCELLED = 'cancelled';

    /** Every status a protocol row can carry, for the status filter. */
    public const STATUSES = ['ok', 'no_context', 'failed', 'clarify', 'aborted', 'cancelled', 'off_topic', 'withdrawn', 'disabled'];
    /**
     * Answered, but the question was outside the assistant's subject. Kept
     * apart from `ok` so a recipe or a jailbreak attempt neither counts as an
     * answered product question nor shows up among the knowledge gaps.
     */
    public const STATUS_OFF_TOPIC = EscalationResolver::STATUS_OFF_TOPIC;
    /**
     * The answer guard withdrew the model's reply; the visitor saw the
     * replacement text. Kept apart from `ok` so withdrawals can be reviewed
     * in the protocol.
     */
    public const STATUS_WITHDRAWN = 'withdrawn';

    /** A visitor in the chat on the site. */
    public const CHANNEL_WEB = 'web';
    /** An AI client through the MCP endpoint. */
    public const CHANNEL_MCP = 'mcp';
    /** Format of the key a visitor rates a turn with: 32 hex digits. */
    public const TURN_KEY_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(
        private readonly ChatProtocolRepository $repository,
        private readonly TrafficOrigin $trafficOrigin,
    ) {}

    /**
     * Visitor feedback (thumbs under each answer) is on: it needs the
     * protocol, which is where the verdict is stored.
     */
    public function isFeedbackEnabled(?Site $site): bool
    {
        return $this->isEnabled($site)
            && (bool)$site->getSettings()->get('meilisearch.rag.feedback.enabled', false);
    }

    public static function newTurnKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Protocol status of an answer from RagService::ask(). */
    public static function statusOf(RagAnswer $answer): string
    {
        return match (true) {
            $answer->outOfScope => self::STATUS_OFF_TOPIC,
            $answer->withdrawn => self::STATUS_WITHDRAWN,
            default => $answer->status,
        };
    }

    public function isEnabled(?Site $site): bool
    {
        return $site instanceof Site
            && (bool)$site->getSettings()->get('meilisearch.rag.protocol.enabled', false);
    }

    /**
     * @param list<string> $citedIds
     * @param list<array<string,mixed>> $hits the context hits the model saw
     */
    public function record(
        Site $site,
        ?int $languageId,
        string $conversationId,
        string $question,
        string $answer,
        string $status,
        array $citedIds,
        array $hits,
        bool $escalated,
        string $channel = self::CHANNEL_WEB,
        string $turnKey = '',
        int $clientUid = 0,
        string $clientTitle = '',
        ?ServerRequestInterface $request = null,
        string $guardNote = '',
    ): void {
        if (!$this->isEnabled($site) || preg_match(Conversation::ID_PATTERN, $conversationId) !== 1) {
            return;
        }
        if (trim($question) === '' || $status === 'disabled') {
            return;
        }

        $sources = [];
        foreach ($hits as $hit) {
            $id = (string)($hit['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $sources[] = [
                'id' => $id,
                'type' => (string)($hit['type'] ?? ''),
                'title' => (string)($hit['title'] ?? ''),
                'uri' => (string)($hit['uri'] ?? ''),
            ];
        }

        try {
            $this->repository->add(new ProtocolEntry(
                siteIdentifier: $site->getIdentifier(),
                languageId: $languageId ?? 0,
                conversationId: $conversationId,
                question: $question,
                answer: $answer,
                status: $status,
                citedIds: array_values(array_map('strval', $citedIds)),
                sources: $sources,
                escalated: $escalated,
                channel: $channel,
                turnKey: preg_match(self::TURN_KEY_PATTERN, $turnKey) === 1 ? $turnKey : '',
                clientUid: $clientUid,
                clientTitle: $clientTitle,
                pageUrl: $request !== null ? $this->trafficOrigin->pageUrl($request) : '',
                source: $request !== null ? $this->trafficOrigin->source($request) : '',
                internal: $request !== null ? $this->trafficOrigin->internal($site, $request) : '',
                guardNote: $guardNote,
            ));
        } catch (\Throwable $e) {
            // A protocol that cannot be written must never cost the visitor
            // the answer they already received.
            $this->logger?->warning('Chat protocol insert skipped: {msg}', ['msg' => $e->getMessage()]);
        }
    }
}
