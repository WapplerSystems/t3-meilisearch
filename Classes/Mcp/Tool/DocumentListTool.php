<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Mcp\Tool;

use Meilisearch\Contracts\DocumentsQuery;
use Psr\EventDispatcher\EventDispatcherInterface;
use WapplerSystems\Meilisearch\Event\McpDocumentListEvent;
use WapplerSystems\Meilisearch\Mcp\McpClient;
use WapplerSystems\Meilisearch\Mcp\McpContext;
use WapplerSystems\Meilisearch\Mcp\McpToolException;
use WapplerSystems\Meilisearch\Mcp\McpToolInterface;
use WapplerSystems\Meilisearch\Service\AccessControlFilter;
use WapplerSystems\Meilisearch\Service\SearchEngineFactory;

/**
 * Which documents the index holds, page by page, filtered by type, language
 * and course: id, title, URL, language, docHash and the labels of each, no
 * text (document_get has that). LINEAR checks with it whether a knowledge
 * delivery arrived complete and whether replaced units are gone (Gregor
 * 03.12.2026) — document_get answers for one id it already knows, not for
 * the ones that are missing or left over. Site packages add their own fields
 * through McpDocumentListEvent. Documents behind a login stay out, as in the
 * other read tools.
 */
final class DocumentListTool implements McpToolInterface
{
    /** Index fields of a row, as far as a document has them. */
    private const FIELDS = ['id', 'type', 'language', 'contentLanguage', 'title', 'uri', 'docHash', 'indexedAt', 'elCourse', 'elSource', 'kbProduct', 'kbVersion', 'refKind', 'resourceType'];

    public function __construct(
        private readonly SearchEngineFactory $engineFactory,
        private readonly AccessControlFilter $accessControlFilter,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    public function getName(): string
    {
        return 'document_list';
    }

    public function getDescription(): string
    {
        return 'Lists the documents in the chat\'s index page by page, without their text: id, type, title, URL, language, docHash and labels such as the course (elCourse) of an e-learning unit; site packages add their own fields (for LINEAR: unitId of the delivery, courseId, lessonId, delivery, importedAt, and leftover: true for a unit no longer in the database). Filter by type (elearning, knowledge_resource, page, whatsnew, file …), language (site language id, 0 = default), course (elCourse of e-learning units) and refKind (programmmeldung, produktbeschreibung: the reference units, ids "reference-…"). Use it to check that a delivery arrived complete and that replaced units are gone; document_get returns the full text of one id.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'pattern' => '^[a-z_]{1,40}$', 'description' => 'Document type, e.g. "elearning", "reference", "knowledge_resource", "page".'],
                'language' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Site language id (0 = default language).'],
                'course' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,64}$', 'description' => 'Course key of e-learning units (elCourse), e.g. "ave".'],
                'refKind' => ['type' => 'string', 'pattern' => '^[a-z_]{1,40}$', 'description' => 'Kind of a reference unit (field refKind), e.g. "programmmeldung" or "produktbeschreibung"; reference units have the type knowledge_resource and ids "reference-…".'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            ],
            'additionalProperties' => false,
        ];
    }

    public function getScope(): string
    {
        return McpClient::SCOPE_INDEX_READ;
    }

    public function isWriting(): bool
    {
        return false;
    }

    public function call(array $arguments, McpContext $context): array
    {
        $filters = [];
        $fieldOf = ['type' => 'type', 'course' => 'elCourse', 'refKind' => 'refKind'];
        foreach (['type' => '/^[a-z_]{1,40}$/', 'course' => '/^[A-Za-z0-9_-]{1,64}$/', 'refKind' => '/^[a-z_]{1,40}$/'] as $name => $pattern) {
            if (!array_key_exists($name, $arguments)) {
                continue;
            }
            if (!is_string($arguments[$name]) || preg_match($pattern, $arguments[$name]) !== 1) {
                throw new McpToolException($name . ' has an invalid value.');
            }
            $filters[] = $fieldOf[$name] . ' = "' . $arguments[$name] . '"';
        }
        if (array_key_exists('language', $arguments)) {
            if (!is_int($arguments['language']) || $arguments['language'] < 0) {
                throw new McpToolException('language must be a site language id (0 or more).');
            }
            $filters[] = 'language = ' . $arguments['language'];
        }
        $limit = $this->intArgument($arguments, 'limit', 50, 1, 200);
        $offset = $this->intArgument($arguments, 'offset', 0, 0, PHP_INT_MAX);
        foreach ((array)($this->accessControlFilter->applyTo([], $context->site, $context->request)['__rawFilters'] ?? []) as $access) {
            $filters[] = (string)$access;
        }

        $client = $this->engineFactory->createClientForSite($context->site);
        if ($client === null) {
            throw new McpToolException('This site has no search index.');
        }
        $query = (new DocumentsQuery())->setFields(self::FIELDS)->setLimit($limit)->setOffset($offset);
        if ($filters !== []) {
            $query->setFilter($filters);
        }
        try {
            $result = $client->index($this->engineFactory->getIndexName($context->site))->getDocuments($query);
        } catch (\Throwable $e) {
            throw new McpToolException('The index could not be read: ' . $e->getMessage());
        }

        $rows = [];
        foreach ($result->getResults() as $document) {
            $document = (array)$document;
            if (isset($document['indexedAt']) && is_numeric($document['indexedAt'])) {
                $document['indexedAt'] = date('c', (int)$document['indexedAt']);
            }
            $rows[(string)($document['id'] ?? '')] = $document;
        }
        $event = $this->eventDispatcher->dispatch(new McpDocumentListEvent($context->site, $rows));

        return [
            'total' => $result->getTotal(),
            'offset' => $offset,
            'limit' => $limit,
            'documents' => array_values($event->getRows()),
        ];
    }

    /**
     * @param array<string,mixed> $arguments
     */
    private function intArgument(array $arguments, string $name, int $default, int $min, int $max): int
    {
        if (!array_key_exists($name, $arguments)) {
            return $default;
        }
        if (!is_int($arguments[$name]) || $arguments[$name] < $min || $arguments[$name] > $max) {
            throw new McpToolException($name . ' must be an integer from ' . $min . ($max < PHP_INT_MAX ? ' to ' . $max : '') . '.');
        }

        return $arguments[$name];
    }
}
