<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Event;

use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Dispatched by the MCP tool document_list for one page of index documents.
 * A site package adds what only it knows about a document — the unit id of
 * a knowledge delivery, the lesson, when it was imported — to the rows
 * (keyed by document id); it never removes a row.
 */
final class McpDocumentListEvent
{
    /**
     * @param array<string,array<string,mixed>> $rows document id => fields
     */
    public function __construct(
        private readonly Site $site,
        private array $rows,
    ) {}

    public function getSite(): Site
    {
        return $this->site;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function getRows(): array
    {
        return $this->rows;
    }

    /**
     * Adds fields to the row of $id; fields the row has already are kept.
     *
     * @param array<string,mixed> $fields
     */
    public function addFields(string $id, array $fields): void
    {
        if (isset($this->rows[$id])) {
            $this->rows[$id] += $fields;
        }
    }
}
