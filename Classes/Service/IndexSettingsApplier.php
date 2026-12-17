<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service;

use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\TimeOutException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Meilisearch\Configuration\SearchConfigurationProvider;

/**
 * Push the index-level Meilisearch settings (rankingRules,
 * typoTolerance, stopWords, synonyms, filterableAttributes,
 * sortableAttributes, …) from Site Settings to a named index. Shared
 * by the ApplyMeilisearchSettingsCommand and by the zero-downtime
 * reindex flow in IndexerService — the latter must push the same
 * settings to the draft index before swapping, because Meilisearch's
 * swap-indexes API also swaps all index settings, so a draft that
 * never got its rankingRules / filterableAttributes pushed would
 * silently roll the engine back to engine defaults on swap.
 *
 * Distinct from EmbedderConfigurator: that one only manages the
 * embedder entry (which has its own dedicated REST endpoint and a
 * separate diff/no-op pass).
 */
final class IndexSettingsApplier implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /** Oldest engine with every feature the extension uses (README); older ones work with reduced settings. */
    public const MIN_ENGINE_VERSION_RECOMMENDED = '1.12.0';

    /** Settings keys newer than some supported engines: key path => first engine version that accepts it. */
    private const MIN_ENGINE_VERSION = [
        'typoTolerance.disableOnNumbers' => '1.12.0',
    ];

    private ?string $lastError = null;

    /** @var array<string, string> engine version per Meilisearch URL */
    private array $engineVersions = [];

    public function __construct(
        private readonly SearchEngineFactory $engineFactory,
        private readonly SearchConfigurationProvider $configProvider,
    ) {}

    /**
     * Why the last applyTo() failed, null after a success. Meilisearch rejects the WHOLE settings payload for a
     * single unknown key, and then the filterable attributes are missing too: every search that filters on a field
     * added since the index was created fails with "Attribute … is not filterable" and the page shows "no results".
     * Callers surface this instead of leaving it in the log.
     */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * The payload applyTo() pushes: site settings plus the attribute lists of the SEAL schema, without keys the
     * engine is too old for.
     *
     * @return array<string, mixed>
     */
    public function payload(Site $site, string $indexName, ?Client $client = null): array
    {
        $payload = $this->configProvider->indexSettings($site)->toMeilisearchPayload();
        $payload = $this->mergeSchemaAttributes($payload, $site);
        return $client !== null ? $this->dropUnsupported($payload, $client, $indexName) : $payload;
    }

    /**
     * Filterable attributes the code relies on (from the SEAL schema). The doctor compares them with the engine.
     *
     * @return list<string>
     */
    public function expectedFilterable(Site $site): array
    {
        return $this->mergeSchemaAttributes([], $site)['filterableAttributes'] ?? [];
    }

    /**
     * Push the configured settings to the given index, creating the
     * index first if it doesn't exist. Returns whether the engine
     * accepted the settings; logs + returns false on error.
     */
    public function applyTo(Site $site, string $indexName, bool $wait = true): bool
    {
        $client = $this->engineFactory->createClientForSite($site);
        if ($client === null) {
            return false;
        }
        $this->lastError = null;
        try {
            $payload = $this->payload($site, $indexName, $client);
            $this->ensureIndexExists($client, $indexName, $wait);
            $task = $client->index($indexName)->updateSettings($payload);
            $taskUid = (int)($task['taskUid'] ?? 0);
            if ($wait && $taskUid > 0) {
                $task = $client->index($indexName)->waitForTask($taskUid);
                // updateSettings only enqueues: an invalid payload comes back as a failed task, not an exception
                if (($task['status'] ?? '') === 'failed') {
                    throw new \RuntimeException((string)($task['error']['message'] ?? 'settings task failed'), 1797600001);
                }
            }
            return true;
        } catch (TimeOutException) {
            // a large index takes longer to re-index its filterable attributes than waitForTask() waits; the task
            // keeps running in the engine, that is no failure
            $this->logger?->info('Meilisearch settings task for index {index} still running', ['index' => $indexName]);
            return true;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->logger?->error(
                'Failed to apply Meilisearch settings to index {index}: {msg}',
                ['index' => $indexName, 'msg' => $e->getMessage(), 'exception' => $e],
            );
            return false;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function dropUnsupported(array $payload, Client $client, string $indexName): array
    {
        $version = $this->engineVersion($client);
        if ($version === '') {
            return $payload;
        }
        foreach (self::MIN_ENGINE_VERSION as $path => $minimum) {
            [$group, $key] = explode('.', $path, 2);
            if (!isset($payload[$group]) || !is_array($payload[$group]) || !array_key_exists($key, $payload[$group])
                || version_compare($version, $minimum, '>=')) {
                continue;
            }
            if ($payload[$group][$key]) {
                $this->logger?->warning(
                    'Meilisearch {version} does not support {setting} (needs {minimum}), not applied to index {index}',
                    ['version' => $version, 'setting' => $path, 'minimum' => $minimum, 'index' => $indexName],
                );
            }
            unset($payload[$group][$key]);
        }
        return $payload;
    }

    /**
     * Filterable attributes the schema needs but the site's index lacks. Throws when the engine cannot be asked.
     *
     * @return list<string>
     */
    public function missingFilterable(Site $site, Client $client): array
    {
        $actual = $client->index($this->engineFactory->getIndexName($site))->getFilterableAttributes();
        return array_values(array_diff($this->expectedFilterable($site), $actual));
    }

    /** pkgVersion of the engine, '' when it cannot be read. */
    public function engineVersion(Client $client): string
    {
        $key = spl_object_id($client);
        if (!isset($this->engineVersions[$key])) {
            try {
                $this->engineVersions[$key] = (string)($client->version()['pkgVersion'] ?? '');
            } catch (\Throwable) {
                $this->engineVersions[$key] = '';
            }
        }
        return $this->engineVersions[$key];
    }

    private function ensureIndexExists(Client $client, string $indexName, bool $wait): void
    {
        try {
            $client->getIndex($indexName);
            return;
        } catch (ApiException $e) {
            if ($e->httpStatus !== 404) {
                throw $e;
            }
        }
        $task = $client->createIndex($indexName, ['primaryKey' => 'id']);
        $taskUid = (int)($task['taskUid'] ?? 0);
        if ($wait && $taskUid > 0) {
            $client->waitForTask($taskUid);
        }
    }

    /**
     * Same merge as in ApplyMeilisearchSettingsCommand —
     * searchableAttributes / filterableAttributes / sortableAttributes
     * derived from the SEAL schema, since SEAL only pushes them on
     * initial createIndex() and a draft index needs the current shape
     * applied explicitly.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function mergeSchemaAttributes(array $payload, Site $site): array
    {
        $schema = $this->engineFactory->getSchemaForSite($site);
        $indexName = $this->engineFactory->getIndexName($site);
        $index = $schema->indexes[$indexName] ?? null;
        if ($index === null) {
            return $payload;
        }
        $filterable = array_values(array_unique(array_merge(
            $index->filterableFields,
            $index->distinctFields,
            $index->facetFields,
        )));
        $payload['searchableAttributes'] = $index->searchableFields;
        $payload['filterableAttributes'] = $filterable;
        $payload['sortableAttributes']   = $index->sortableFields;
        return $payload;
    }
}
