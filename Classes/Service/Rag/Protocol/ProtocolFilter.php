<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag\Protocol;

/**
 * Selection of conversations for the protocol list in the backend.
 *
 * All criteria apply to the conversation as a whole: "escalated" and
 * "problems" match a conversation in which at least ONE turn qualifies, and
 * the list then shows the whole conversation — a reviewer needs the turns
 * leading up to the dead end, not the dead end alone.
 */
final class ProtocolFilter
{
    /**
     * A turn counts as a problem when the assistant did not deliver a
     * grounded answer: these statuses, or `ok` without a single citation.
     */
    public const PROBLEM_STATUSES = ['no_context', 'failed', 'clarify', 'aborted', 'withdrawn'];

    public function __construct(
        public readonly ?string $siteIdentifier = null,
        public readonly ?int $languageId = null,
        public readonly bool $onlyEscalated = false,
        public readonly bool $onlyProblems = false,
        /** Only conversations with a turn the visitor rated "not helpful". */
        public readonly bool $onlyNegative = false,
        /** Substring of any question or answer in the conversation. */
        public readonly string $search = '',
        /** Exact conversation id (as quoted in a contact-form mail). */
        public readonly string $conversationId = '',
        /** Only conversations with a turn at or after this timestamp. */
        public readonly int $since = 0,
        /** Only conversations with a turn rated down for this reason key. */
        public readonly string $feedbackReason = '',
        /** Only conversations with a free-text comment after "not helpful". */
        public readonly bool $onlyWithComment = false,
        /** Only conversations of this channel (web | mcp), '' = all. */
        public readonly string $channel = '',
        /** Only conversations asked through this MCP access token (uid), 0 = any. */
        public readonly int $clientUid = 0,
        /** Only conversations with a turn on a page whose path contains this. */
        public readonly string $pageUrl = '',
        /** Only conversations that came through this campaign (utm_source), '' = all. */
        public readonly string $source = '',
        /** internal | visitor | '' (all): internal traffic of the site owner (see TrafficOrigin). */
        public readonly string $traffic = '',
        /** One of ChatProtocolRecorder::STATUSES: conversations with at least one turn of that status. */
        public readonly string $status = '',
    ) {}
}
