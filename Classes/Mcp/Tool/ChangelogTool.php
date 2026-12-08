<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Mcp\Tool;

use WapplerSystems\Meilisearch\Mcp\McpClient;
use WapplerSystems\Meilisearch\Mcp\McpContext;
use WapplerSystems\Meilisearch\Mcp\McpToolException;
use WapplerSystems\Meilisearch\Mcp\McpToolInterface;
use WapplerSystems\Meilisearch\Service\Rag\Changelog;

/**
 * The changelog of the chat: what changed for the visitors and since when,
 * with the finds it covers (meilisearch.rag.changelog, see Changelog).
 *
 * Read next to protocol_list: a conversation before an entry's time ran
 * without that change.
 */
final class ChangelogTool implements McpToolInterface
{
    public function __construct(
        private readonly Changelog $changelog,
    ) {}

    public function getName(): string
    {
        return 'changelog';
    }

    public function getDescription(): string
    {
        return 'Returns the changelog of the chat of this site: each entry with the date and time it went live, a title and a Markdown text — what changed for the visitors, which reported finds (conversation ids, regression case ids) it covers and what is still open. Newest first. Use it to tell whether a conversation in the protocol ran before or after a change (compare the entry time with the conversation time). Narrow with since (YYYY-MM-DD, inclusive) or search (text in title or body, e.g. a conversation id or a term); page with limit/offset.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Only entries on or after this date (YYYY-MM-DD).'],
                'search' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Only entries whose title or text contains this (case-insensitive).'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            ],
            'additionalProperties' => false,
        ];
    }

    public function getScope(): string
    {
        return McpClient::SCOPE_CONFIG_READ;
    }

    public function isWriting(): bool
    {
        return false;
    }

    public function call(array $arguments, McpContext $context): array
    {
        $since = trim((string)($arguments['since'] ?? ''));
        if ($since !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
            throw new McpToolException('since must be a date YYYY-MM-DD.');
        }
        $data = $this->changelog->read($context->site);
        if ($data === null) {
            throw new McpToolException('No changelog is published for this site (meilisearch.rag.changelog).');
        }
        $entries = Changelog::filter($data['entries'], $since, mb_substr((string)($arguments['search'] ?? ''), 0, 200));
        $limit = max(1, min(100, (int)($arguments['limit'] ?? 20)));
        $offset = max(0, (int)($arguments['offset'] ?? 0));

        return [
            'changed' => $data['changed'],
            'intro' => $data['intro'],
            'total' => count($entries),
            'offset' => $offset,
            'entries' => array_slice($entries, $offset, $limit),
        ];
    }
}
