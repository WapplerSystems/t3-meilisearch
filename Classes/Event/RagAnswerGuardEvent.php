<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Event;

use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Service\Rag\Clarification;
use WapplerSystems\Meilisearch\Service\Rag\Conversation;

/**
 * Dispatched once the model's answer is complete and before it is final: a
 * listener may withdraw it and put a fixed reply in its place.
 *
 * The prompt asks the model to answer only from the context, and it mostly
 * does — but not always. Asked whether the hydraulic balancing also works
 * "nach Verfahren B", it answered "Ja, … wählen Sie Verfahren B" with
 * citation markers of the previous turn and nothing in this turn's context
 * that mentions a "Verfahren B". A note under such an answer (see
 * RagAnswerNotesEvent) does not help: the visitor reads the claim first. The
 * check has to replace the answer itself.
 *
 * Runs before the contact card is decided and before the `done` frame, so a
 * replaced answer gets the card of an unanswered question. A streamed answer
 * has been on screen while it was generated; the `done` frame swaps it for
 * the replacement (meilisearch.rag.stream.holdBack keeps it off screen).
 *
 * withdraw() takes the replacement as written, reply tags included
 * ("[reply:no-answer:de]" — expanded afterwards like the model's own) and
 * drops every citation. revise() instead keeps the answer and rewrites it —
 * a product or button name the model left in the wrong language, a block
 * without a source taken out, a citation added; the cited sources are read
 * from the revised text again. A revision reaches the visitor as written only with
 * holdBack; a streamed answer gets it with the `done` frame. askInstead()
 * replaces the answer by a question back with buttons, for when the answer
 * shows that it depends on something the visitor has not said — decided on
 * the finished answer, where a decision before it can only guess from the
 * retrieved documents. Nothing changes without a listener.
 */
final class RagAnswerGuardEvent
{
    private ?string $replacement = null;

    private string $reason = '';

    private ?string $revised = null;

    /** @var list<string> why the answer was revised, in order */
    private array $revisionReasons = [];

    private ?Clarification $clarification = null;

    private ?string $routedTopic = null;

    /**
     * @param list<array<string,mixed>> $sources the documents the model saw
     * @param list<string> $citedIds ids of the sources the answer cites
     */
    public function __construct(
        private readonly Site $site,
        private readonly string $question,
        private readonly string $answer,
        private readonly array $sources,
        private readonly array $citedIds,
        private readonly string $topic = '',
        private readonly ?int $languageId = null,
        private readonly ?Conversation $conversation = null,
    ) {}

    public function getSite(): Site
    {
        return $this->site;
    }

    public function getQuestion(): string
    {
        return $this->question;
    }

    /**
     * The answer with fixed replies expanded and citation markers included.
     */
    public function getAnswer(): string
    {
        return $this->revised ?? $this->answer;
    }

    /**
     * Rewrite the wording of the answer, keeping its citations. Later
     * listeners see the revised text in getAnswer(). Ignored once the answer
     * is withdrawn.
     *
     * $reason names the rule for the protocol: a cut sentence was invisible
     * there, only withdrawals had a reason (LINEAR 22.12.2026, 69c6bf31 —
     * the answer began with "jedoch", and nobody could tell which filter
     * had taken the sentence before it).
     */
    public function revise(string $answer, string $reason = ''): void
    {
        if ($this->isWithdrawn()) {
            return;
        }
        if ($answer !== $this->getAnswer()) {
            $this->revisionReasons[] = $reason !== '' ? $reason : 'revised';
        }
        $this->revised = $answer;
    }

    /**
     * Why listeners revised the answer, in order; empty when nobody did or the
     * revisions left the text as it was.
     *
     * @return list<string>
     */
    public function getRevisionReasons(): array
    {
        return $this->getRevisedAnswer() === null ? [] : $this->revisionReasons;
    }

    /**
     * The model's answer as it came in, before any revision.
     */
    public function getOriginalAnswer(): string
    {
        return $this->answer;
    }

    /**
     * The revised answer, null when no listener revised it.
     */
    public function getRevisedAnswer(): ?string
    {
        return $this->revised !== null && $this->revised !== $this->answer ? $this->revised : null;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function getSources(): array
    {
        return $this->sources;
    }

    /**
     * The sources the answer cites, in retrieval order.
     *
     * @return list<array<string,mixed>>
     */
    public function getCitedSources(): array
    {
        $cited = array_flip($this->citedIds);

        return array_values(array_filter(
            $this->sources,
            static fn (array $source): bool => isset($cited[(string)($source['id'] ?? '')]),
        ));
    }

    /**
     * @return list<string>
     */
    public function getCitedIds(): array
    {
        return $this->citedIds;
    }

    /**
     * The topic the answer was routed to ("sales", …), '' for none.
     */
    public function getTopic(): string
    {
        return $this->topic;
    }

    public function getLanguageId(): ?int
    {
        return $this->languageId;
    }

    public function getConversation(): Conversation
    {
        return $this->conversation ?? Conversation::empty();
    }

    /**
     * Replace the answer. The first listener to withdraw wins; later ones see
     * isWithdrawn() and should leave it.
     *
     * @param string $reason short id for the log ("ungrounded", "price", …)
     */
    public function withdraw(string $replacement, string $reason): void
    {
        if ($this->isWithdrawn()) {
            return;
        }
        $this->replacement = $replacement;
        $this->reason = $reason;
    }

    public function isWithdrawn(): bool
    {
        return $this->replacement !== null || $this->clarification !== null;
    }

    /**
     * Ask back instead of answering ("AutoCAD or Revit?"). Like withdraw(),
     * the first listener wins.
     *
     * @param string $reason short id for the log
     */
    public function askInstead(Clarification $clarification, string $reason): void
    {
        if ($this->isWithdrawn() || !$clarification->needed) {
            return;
        }
        $this->clarification = $clarification;
        $this->reason = $reason;
    }

    public function getClarification(): ?Clarification
    {
        return $this->clarification;
    }

    public function getReplacement(): ?string
    {
        return $this->replacement;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * Send the answer to a topic (meilisearch.rag.topics) as a [topic:…] tag
     * of the model would — the card under it follows the topic. For an answer
     * a listener cut down: what is left still helps, the part taken out needs
     * a person ("support"). An empty topic takes the answer off the topic
     * the model chose.
     */
    public function routeTo(string $topic): void
    {
        $this->routedTopic = $topic;
    }

    public function getRoutedTopic(): ?string
    {
        return $this->routedTopic;
    }
}
