<?php

declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Domain\RecordSource;

use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Optional addition to PluginRecordSourceInterface: the frontend groups a
 * record inherits from the pages that display it.
 *
 * A record (news, product, …) usually has no fe_group of its own — it is
 * protected by sitting in a list on an access-restricted page and linking to
 * an access-restricted detail page. Without this the search would show it to
 * every anonymous visitor.
 */
interface AccessAwarePluginRecordSourceInterface
{
    /**
     * accessGroups the record inherits from its displaying pages ([] =
     * public), same value format as the index documents. Combined (AND) with
     * the record's own fe_group by the schema provider.
     *
     * @return list<int>
     */
    public function accessGroupsFor(Site $site, int $uid): array;
}
