<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The changelog of the chat of a site: what changed for the visitors, when,
 * and which finds of the site owner it covers.
 *
 * The site owner reads the protocol every day and asked after every deploy
 * whether it was live, since when and what it covered (LINEAR 07.12.2026).
 * The changelog is a Markdown file that ships with the site package, so an
 * entry goes live with the change it describes. It is shown in the protocol
 * module ("Änderungen") and returned by the MCP tool "changelog".
 *
 * Setting meilisearch.rag.changelog: "EXT:<ext>/…/file.md" or
 * "file:<name>" (relative to config/sites/<site>/). Entries are second-level
 * headings "## YYYY-MM-DD HH:MM – title", newest first in the file or not;
 * text before the first entry is the introduction.
 */
final class Changelog
{
    private const HEADING = '/^##[ \t]+(\d{4}-\d{2}-\d{2})(?:[ \t]+(\d{1,2}:\d{2}))?[ \t]*(?:[–—-][ \t]*(.*?))?[ \t]*$/mu';

    /** Absolute path of the changelog of $site, or null when none is configured or readable. */
    public function file(Site $site): ?string
    {
        $value = trim((string)$site->getSettings()->get('meilisearch.rag.changelog', ''));
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, 'file:')) {
            $directory = realpath(Environment::getConfigPath() . '/sites/' . $site->getIdentifier());
            $file = $directory !== false ? realpath($directory . '/' . trim(substr($value, 5))) : false;

            return $directory !== false && $file !== false && str_starts_with($file, $directory . '/') && is_file($file) ? $file : null;
        }
        if (!str_starts_with($value, 'EXT:')) {
            return null;
        }
        $file = GeneralUtility::getFileAbsFileName($value);

        return $file !== '' && is_file($file) ? $file : null;
    }

    /**
     * @return array{changed: string, intro: string, entries: list<array{date: string, time: string, title: string, body: string}>}|null
     */
    public function read(Site $site): ?array
    {
        $file = $this->file($site);
        if ($file === null) {
            return null;
        }

        return self::parse((string)file_get_contents($file)) + ['changed' => date('c', (int)filemtime($file))];
    }

    /**
     * @return array{intro: string, entries: list<array{date: string, time: string, title: string, body: string}>}
     */
    public static function parse(string $markdown): array
    {
        $markdown = str_replace("\r\n", "\n", $markdown);
        $count = preg_match_all(self::HEADING, $markdown, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($count === 0 || $count === false) {
            return ['intro' => trim($markdown), 'entries' => []];
        }
        $entries = [];
        foreach ($matches as $index => $match) {
            $start = $match[0][1] + strlen($match[0][0]);
            $end = isset($matches[$index + 1]) ? $matches[$index + 1][0][1] : strlen($markdown);
            $entries[] = [
                'date' => $match[1][0],
                'time' => (string)($match[2][0] ?? ''),
                'title' => trim((string)($match[3][0] ?? '')),
                'body' => trim(substr($markdown, $start, $end - $start)),
            ];
        }
        // Newest first, whatever the order in the file.
        usort($entries, static fn (array $a, array $b): int => strcmp($b['date'] . ' ' . str_pad($b['time'], 5, '0', STR_PAD_LEFT), $a['date'] . ' ' . str_pad($a['time'], 5, '0', STR_PAD_LEFT)));

        return ['intro' => trim(substr($markdown, 0, $matches[0][0][1])), 'entries' => $entries];
    }

    /**
     * Entries on or after $since (YYYY-MM-DD) that contain $search (case-insensitive).
     *
     * @param list<array{date: string, time: string, title: string, body: string}> $entries
     * @return list<array{date: string, time: string, title: string, body: string}>
     */
    public static function filter(array $entries, string $since = '', string $search = ''): array
    {
        $search = mb_strtolower(trim($search));

        return array_values(array_filter($entries, static function (array $entry) use ($since, $search): bool {
            if ($since !== '' && strcmp($entry['date'], $since) < 0) {
                return false;
            }

            return $search === '' || str_contains(mb_strtolower($entry['title'] . "\n" . $entry['body']), $search);
        }));
    }

    /**
     * Minimal Markdown for the backend view: paragraphs, "- " lists (one
     * level of indent), **bold**, `code`, ### headings. Everything is
     * escaped first; no links or raw HTML get through.
     */
    public static function toHtml(string $markdown): string
    {
        $html = '';
        $list = 0;
        $paragraph = [];
        $flush = static function () use (&$html, &$paragraph): void {
            if ($paragraph !== []) {
                $html .= '<p>' . implode('<br>', $paragraph) . '</p>';
                $paragraph = [];
            }
        };
        $inline = static function (string $text): string {
            $text = htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = (string)preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $text);

            return (string)preg_replace('/`([^`]+)`/u', '<code>$1</code>', $text);
        };
        foreach (explode("\n", str_replace("\r\n", "\n", $markdown)) as $line) {
            if (preg_match('/^(\s*)[-*][ \t]+(.*)$/u', $line, $m) === 1) {
                $flush();
                $depth = strlen(str_replace("\t", '  ', $m[1])) >= 2 ? 2 : 1;
                while ($list < $depth) {
                    $html .= '<ul>';
                    $list++;
                }
                while ($list > $depth) {
                    $html .= '</ul>';
                    $list--;
                }
                $html .= '<li>' . $inline($m[2]) . '</li>';
                continue;
            }
            while ($list > 0) {
                $html .= '</ul>';
                $list--;
            }
            if (trim($line) === '') {
                $flush();
                continue;
            }
            if (preg_match('/^#{3,6}[ \t]+(.*)$/u', $line, $m) === 1) {
                $flush();
                $html .= '<h4>' . $inline($m[1]) . '</h4>';
                continue;
            }
            $paragraph[] = $inline(trim($line));
        }
        while ($list > 0) {
            $html .= '</ul>';
            $list--;
        }
        $flush();

        return $html;
    }
}
