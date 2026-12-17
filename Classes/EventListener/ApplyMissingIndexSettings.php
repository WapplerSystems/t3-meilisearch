<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\EventListener;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Package\Event\PackageInitializationEvent;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Meilisearch\Service\IndexSettingsApplier;
use WapplerSystems\Meilisearch\Service\SearchEngineFactory;

/**
 * After an update (`typo3 extension:setup`, part of every deployment) push the index settings to every site whose
 * index lacks a filterable attribute the code now filters on. SEAL sets filterable attributes only when it creates
 * an index; a field added in a later release (accessGroups, …) is otherwise missing, Meilisearch rejects every
 * search filtering on it and the search page shows "no results".
 *
 * Only sites with drift are touched, and pushing the settings is lossless (the engine re-indexes the attribute in
 * the background, the index stays searchable). An unreachable engine or a rejected payload is logged and never
 * stops the deployment; the doctor command and the zabbix_client operation GetMeilisearchHealth report what is
 * left.
 */
final readonly class ApplyMissingIndexSettings
{
    public function __construct(
        private SiteFinder $siteFinder,
        private SearchEngineFactory $engineFactory,
        private IndexSettingsApplier $settingsApplier,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener('ws_meilisearch/apply-missing-index-settings')]
    public function __invoke(PackageInitializationEvent $event): void
    {
        if ($event->getExtensionKey() !== 'ws_meilisearch') {
            return;
        }
        foreach ($this->siteFinder->getAllSites() as $site) {
            if (trim((string)$site->getSettings()->get('meilisearch.url', '')) === '') {
                continue;
            }
            $indexName = $this->engineFactory->getIndexName($site);
            try {
                $client = $this->engineFactory->createClientForSite($site);
                if ($client === null) {
                    continue;
                }
                $missing = $this->settingsApplier->missingFilterable($site, $client);
            } catch (\Throwable $e) {
                // engine down or index not created yet: nothing to repair now, the next reindex creates it
                $this->logger->notice('Index settings of {index} not checked: {msg}', ['index' => $indexName, 'msg' => $e->getMessage()]);
                continue;
            }
            if ($missing === []) {
                continue;
            }
            if ($this->settingsApplier->applyTo($site, $indexName)) {
                // warning, not notice: the default log threshold is warning, and the search of this site was broken
                $this->logger->warning('Index {index} lacked filterable attributes {missing}, settings applied', [
                    'index' => $indexName,
                    'missing' => implode(', ', $missing),
                ]);
            } else {
                $this->logger->error('Index {index} lacks filterable attributes {missing}, applying the settings failed: {msg}', [
                    'index' => $indexName,
                    'missing' => implode(', ', $missing),
                    'msg' => (string)$this->settingsApplier->lastError(),
                ]);
            }
        }
    }
}
