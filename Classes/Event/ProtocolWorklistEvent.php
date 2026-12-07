<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Event;

use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Service\Rag\Protocol\ProtocolEntry;

/**
 * Dispatched for every conversation the protocol work list looks at, after
 * the built-in criteria (ProtocolWorklist). A site package adds reasons of
 * its own — a cited page of the wrong platform, a source off the topic —
 * as short keys ("platform_mismatch"); the backend shows the key when it has
 * no label for it (be.protocol.worklist.<key>).
 */
final class ProtocolWorklistEvent
{
    /**
     * @param list<ProtocolEntry> $turns the conversation, oldest first
     * @param list<string> $reasons
     */
    public function __construct(
        private readonly ?Site $site,
        private readonly array $turns,
        private array $reasons,
    ) {}

    public function getSite(): ?Site
    {
        return $this->site;
    }

    /**
     * @return list<ProtocolEntry>
     */
    public function getTurns(): array
    {
        return $this->turns;
    }

    /**
     * @return list<string>
     */
    public function getReasons(): array
    {
        return $this->reasons;
    }

    public function addReason(string $reason): void
    {
        if ($reason !== '' && !in_array($reason, $this->reasons, true)) {
            $this->reasons[] = $reason;
        }
    }
}
