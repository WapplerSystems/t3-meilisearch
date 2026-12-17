<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Integration\ZabbixClient;

use Meilisearch\Contracts\TasksQuery;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Meilisearch\Service\IndexSettingsApplier;
use WapplerSystems\Meilisearch\Service\Rag\Statistics\UsageCounter;
use WapplerSystems\Meilisearch\Service\SearchEngineFactory;
use WapplerSystems\ZabbixClient\Attribute\MonitoringOperation;
use WapplerSystems\ZabbixClient\Operation\IOperation;
use WapplerSystems\ZabbixClient\OperationResult;

/**
 * zabbix_client operation "GetMeilisearchHealth": the search engine as the
 * TYPO3 server sees it. Monitoring asks from here because the engine is
 * often reachable only from the web server (IP allow list).
 *
 * Parameter: site (identifier, default the first site with meilisearch.url).
 * healthy is 0 when the engine does not answer; the other figures are -1 then.
 * tasks_failed_24h counts failed tasks of the site's index finished in the
 * last 24 hours — the total keeps growing until someone deletes old tasks.
 * filterable_missing counts filterable attributes the code needs but the
 * index lacks (names in filterable_missing_names): above 0 every search
 * filtering on one fails and the search page shows "no results". The
 * deployment repairs it (ApplyMissingIndexSettings), so a value above 0
 * means that failed — run ws_meilisearch:apply-settings. engine_outdated is
 * 1 when the engine is older than the recommended version.
 * search_failed_2h counts visitor searches the engine did not answer in the
 * current and the previous clock hour (the page then says the search is
 * unavailable); it is counted even when the engine is down.
 *
 * Registered in Configuration/Services.php only when zabbix_client is
 * installed.
 */
#[MonitoringOperation('GetMeilisearchHealth')]
final class GetMeilisearchHealth implements IOperation
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly SearchEngineFactory $engineFactory,
        private readonly IndexSettingsApplier $settingsApplier,
        private readonly UsageCounter $usageCounter,
    ) {}

    public function execute(array $parameter = []): OperationResult
    {
        $site = $this->resolveSite(trim((string)($parameter['site'] ?? '')));
        if ($site === null) {
            return new OperationResult(false, ['error' => 'no site with meilisearch.url']);
        }
        $result = [
            'site' => $site->getIdentifier(),
            'healthy' => 0,
            'response_ms' => -1,
            'documents' => -1,
            'is_indexing' => -1,
            'tasks_enqueued' => -1,
            'tasks_processing' => -1,
            'tasks_failed_24h' => -1,
            'filterable_missing' => -1,
            'filterable_missing_names' => '',
            'engine_version' => '',
            'engine_outdated' => -1,
            'error' => '',
        ];
        $result['search_failed_2h'] = (int)($this->usageCounter->sumSince($site->getIdentifier(), time() - 3600)[UsageCounter::SEARCH_FAILED] ?? 0);
        $client = $this->engineFactory->createClientForSite($site);
        if ($client === null) {
            $result['error'] = 'client could not be created';
            return new OperationResult(true, $result);
        }
        $indexName = $this->engineFactory->getIndexName($site);
        try {
            $start = microtime(true);
            $stats = $client->index($indexName)->stats();
            $result['response_ms'] = (int)round((microtime(true) - $start) * 1000);
            $result['healthy'] = $client->isHealthy() ? 1 : 0;
            $result['documents'] = (int)($stats['numberOfDocuments'] ?? 0);
            $result['is_indexing'] = !empty($stats['isIndexing']) ? 1 : 0;
            $count = static fn(TasksQuery $query): int => $client->getTasks($query->setIndexUids([$indexName])->setLimit(1))->getTotal();
            $result['tasks_enqueued'] = $count((new TasksQuery())->setStatuses(['enqueued']));
            $result['tasks_processing'] = $count((new TasksQuery())->setStatuses(['processing']));
            $result['tasks_failed_24h'] = $count((new TasksQuery())->setStatuses(['failed'])
                ->setAfterFinishedAt(new \DateTimeImmutable('-24 hours')));
            $missing = $this->settingsApplier->missingFilterable($site, $client);
            $result['filterable_missing'] = count($missing);
            $result['filterable_missing_names'] = implode(',', $missing);
            $result['engine_version'] = $this->settingsApplier->engineVersion($client);
            $result['engine_outdated'] = $result['engine_version'] === ''
                ? -1
                : (version_compare($result['engine_version'], IndexSettingsApplier::MIN_ENGINE_VERSION_RECOMMENDED, '<') ? 1 : 0);
        } catch (\Throwable $e) {
            $result['error'] = mb_substr($e->getMessage(), 0, 250);
        }

        return new OperationResult(true, $result);
    }

    private function resolveSite(string $identifier): ?Site
    {
        foreach ($this->siteFinder->getAllSites() as $site) {
            if ($identifier !== '' && $site->getIdentifier() !== $identifier) {
                continue;
            }
            if (trim((string)$site->getSettings()->get('meilisearch.url', '')) !== '') {
                return $site;
            }
        }

        return null;
    }
}
