<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag;

use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * The visitor's "stop" for a running answer.
 *
 * A stream that loses its connection is no longer a stop: the visitor who
 * clicks a source link mid-answer leaves the page, and the answer must still
 * be finished, checked and stored so the next page shows it (LINEAR,
 * 25.11.2026). Only an explicit stop — the stop button or Esc, sent to
 * RagCancelEndpoint with the turn key of the running stream — ends the model
 * call early.
 *
 * The flag lives in ws_meilisearch_ratelimit (a file cache every PHP worker
 * shares) for ten minutes, keyed by the random turn key the stream handed out
 * to this one client. The stream polls it at most twice a second.
 */
final class StreamCancellation
{
    private const CACHE = 'ws_meilisearch_ratelimit';
    private const LIFETIME = 600;
    private const POLL_INTERVAL = 0.5;

    private ?FrontendInterface $cache = null;
    /** @var array<string,float> */
    private array $lastPoll = [];

    public function __construct(private readonly CacheManager $cacheManager) {}

    public function request(string $turnKey): void
    {
        $this->cache()->set($this->entry($turnKey), 1, [], self::LIFETIME);
    }

    /**
     * Whether the visitor stopped this turn. Throttled: between two polls
     * it answers false without touching the cache.
     */
    public function isRequested(string $turnKey): bool
    {
        if ($turnKey === '') {
            return false;
        }
        $now = microtime(true);
        if ($now - ($this->lastPoll[$turnKey] ?? 0.0) < self::POLL_INTERVAL) {
            return false;
        }
        $this->lastPoll[$turnKey] = $now;
        return $this->cache()->has($this->entry($turnKey));
    }

    public function forget(string $turnKey): void
    {
        unset($this->lastPoll[$turnKey]);
        if ($turnKey !== '') {
            $this->cache()->remove($this->entry($turnKey));
        }
    }

    private function entry(string $turnKey): string
    {
        return 'rag_cancel_' . $turnKey;
    }

    private function cache(): FrontendInterface
    {
        return $this->cache ??= $this->cacheManager->getCache(self::CACHE);
    }
}
