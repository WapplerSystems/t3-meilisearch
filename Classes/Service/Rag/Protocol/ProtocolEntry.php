<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag\Protocol;

/**
 * One stored chat turn: what the visitor asked, what the assistant answered,
 * on which documents, and whether the visitor was offered a way to a human.
 *
 * $sources holds every context hit the model saw, not only the cited ones —
 * for quality control the interesting case is exactly the answer that had
 * the right document in front of it and still did not use it.
 */
final class ProtocolEntry
{
    public const TABLE = 'tx_wsmeilisearch_rag_protocol';

    /**
     * @param list<string> $citedIds
     * @param list<array{id:string,type:string,title:string,uri:string}> $sources
     */
    public function __construct(
        public readonly string $siteIdentifier,
        public readonly int $languageId,
        public readonly string $conversationId,
        public readonly string $question,
        public readonly string $answer,
        public readonly string $status,
        public readonly array $citedIds = [],
        public readonly array $sources = [],
        public readonly bool $escalated = false,
        public readonly int $crdate = 0,
        public readonly int $uid = 0,
        /** web | mcp — see ChatProtocolRecorder::CHANNEL_* */
        public readonly string $channel = 'web',
        /** Key the visitor rates this turn with, see ChatProtocolRecorder. */
        public readonly string $turnKey = '',
        /** 1 helpful, -1 not helpful, 0 not rated. */
        public readonly int $rating = 0,
        /** @var list<string> reason keys ticked after "not helpful" */
        public readonly array $feedbackReasons = [],
        public readonly string $feedbackComment = '',
        /** MCP access token that asked (uid + title at the time), 0/'' for the web chat. */
        public readonly int $clientUid = 0,
        public readonly string $clientTitle = '',
        /** Path of the page the chat was opened on, '' when unknown. */
        public readonly string $pageUrl = '',
        /** Campaign the visitor arrived through (utm_source), '' for a direct visit. */
        public readonly string $source = '',
        /** backend | network for internal traffic, '' for a visitor. */
        public readonly string $internal = '',
        /** Reason of a withdrawal or question back plus the start of the model's answer, see ext_tables.sql. */
        public readonly string $guardNote = '',
    ) {}

    /**
     * @param array<string,mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            siteIdentifier: (string)($row['site_identifier'] ?? ''),
            languageId: (int)($row['language_id'] ?? 0),
            conversationId: (string)($row['conversation_id'] ?? ''),
            question: (string)($row['question'] ?? ''),
            answer: (string)($row['answer'] ?? ''),
            status: (string)($row['status'] ?? ''),
            citedIds: array_values(array_map('strval', self::decodeList($row['cited_ids'] ?? null))),
            sources: array_values(array_filter(self::decodeList($row['sources'] ?? null), 'is_array')),
            escalated: (bool)($row['escalated'] ?? false),
            crdate: (int)($row['crdate'] ?? 0),
            uid: (int)($row['uid'] ?? 0),
            channel: (string)($row['channel'] ?? 'web'),
            turnKey: (string)($row['turn_key'] ?? ''),
            rating: (int)($row['rating'] ?? 0),
            feedbackReasons: self::decodeReasons((string)($row['feedback_reasons'] ?? '')),
            feedbackComment: (string)($row['feedback_comment'] ?? ''),
            clientUid: (int)($row['client_uid'] ?? 0),
            clientTitle: (string)($row['client_title'] ?? ''),
            pageUrl: (string)($row['page_url'] ?? ''),
            source: (string)($row['source'] ?? ''),
            internal: (string)($row['internal'] ?? ''),
            guardNote: (string)($row['guard_note'] ?? ''),
        );
    }

    /**
     * @return array<string,int|string>
     */
    public function toRow(): array
    {
        return [
            'crdate' => $this->crdate > 0 ? $this->crdate : time(),
            'site_identifier' => mb_substr($this->siteIdentifier, 0, 64),
            'language_id' => $this->languageId,
            'conversation_id' => $this->conversationId,
            'question' => $this->question,
            'answer' => $this->answer,
            'status' => mb_substr($this->status, 0, 16),
            'cited_ids' => (string)json_encode($this->citedIds, JSON_UNESCAPED_UNICODE),
            'sources' => (string)json_encode($this->sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'escalated' => $this->escalated ? 1 : 0,
            'channel' => mb_substr($this->channel, 0, 16),
            'turn_key' => $this->turnKey,
            'rating' => max(-1, min(1, $this->rating)),
            'feedback_reasons' => self::encodeReasons($this->feedbackReasons),
            'feedback_comment' => $this->feedbackComment,
            'client_uid' => max(0, $this->clientUid),
            'client_title' => mb_substr($this->clientTitle, 0, 255),
            'page_url' => mb_substr($this->pageUrl, 0, 255),
            'source' => mb_substr($this->source, 0, 64),
            'internal' => mb_substr($this->internal, 0, 16),
            'guard_note' => mb_substr($this->guardNote, 0, 2000),
        ];
    }

    public function wasCited(string $sourceId): bool
    {
        return in_array($sourceId, $this->citedIds, true);
    }

    /**
     * @param list<string> $reasons
     */
    public static function encodeReasons(array $reasons): string
    {
        $reasons = array_values(array_unique(array_filter(array_map('strval', $reasons), static fn (string $r): bool => $r !== '')));

        return $reasons === [] ? '' : mb_substr(',' . implode(',', $reasons) . ',', 0, 255);
    }

    /**
     * @return list<string>
     */
    public static function decodeReasons(string $stored): array
    {
        return array_values(array_filter(explode(',', $stored), static fn (string $r): bool => $r !== ''));
    }

    /**
     * @return list<mixed>
     */
    private static function decodeList(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }
}
