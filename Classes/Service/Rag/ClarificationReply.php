<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag;

/**
 * A typed answer to a question back counts like its button.
 *
 * A button sends the original question with the choice appended ("… (Revit)").
 * Visitors often type the choice instead: after "AutoCAD oder Revit?" a
 * visitor typed "revit", got an empty answer, then "linear" and "nichts
 * gefunden", and started over to use the button (LINEAR 30.11.2026, P17).
 * Matched are short replies only (up to four words), so a new question that
 * happens to name a platform stays a new question.
 *
 * Written by DeepSeek against a contract test (03.12.2026), reviewed.
 */
final class ClarificationReply
{
    /**
     * Determine which option a user's typed reply selects.
     *
     * Normalization and whole‑word matching are essential because users add
     * punctuation, upper/lower case differences, and extra words like “bitte”.
     * Limiting to four words prevents accidentally interpreting a new question
     * as a simple choice.
     */
    public static function match(string $reply, array $options, array $aliases): ?string
    {
        $normalizedReply = self::normalize($reply);
        if ($normalizedReply === '') {
            return null;
        }

        $words = preg_split('/\s+/u', $normalizedReply, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || count($words) > 4) {
            return null;
        }

        $chosenValues = [];
        foreach ($options as $option) {
            if (!isset($option['label'], $option['value'])) {
                continue;
            }
            $value = $option['value'];
            if (trim((string)$value) === '') {
                continue;
            }

            $normalizedLabel = self::normalize((string)$option['label']);
            if ($normalizedLabel === '') {
                continue;
            }

            $chosen = false;

            // Whole‑word occurrence of the label in the reply.
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($normalizedLabel, '/') . '(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $normalizedReply) === 1) {
                $chosen = true;
            }

            // Alias lookup: a reply word is an alias key whose target label matches this option.
            if (!$chosen) {
                foreach ($words as $word) {
                    if (isset($aliases[$word])) {
                        $normalizedTarget = self::normalize($aliases[$word]);
                        if ($normalizedTarget === $normalizedLabel) {
                            $chosen = true;
                            break;
                        }
                    }
                }
            }

            if ($chosen) {
                $chosenValues[] = $value;
            }
        }

        return count($chosenValues) === 1 ? $chosenValues[0] : null;
    }

    /**
     * Parse a raw alias definition string into a map.
     *
     * The format is “key=value” pairs separated by commas. Parts without an
     * equals sign or with empty key/value are ignored so that incomplete
     * configuration does not crash the application.
     */
    public static function parseAliases(string $raw): array
    {
        $result = [];
        if (trim($raw) === '') {
            return $result;
        }

        $parts = explode(',', $raw);
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $eqPos = strpos($part, '=');
            if ($eqPos === false) {
                continue;
            }

            $key = trim(substr($part, 0, $eqPos));
            $value = trim(substr($part, $eqPos + 1));
            if ($key === '' || $value === '') {
                continue;
            }

            $result[mb_strtolower($key)] = $value;
        }

        return $result;
    }

    /**
     * Normalize a string for comparison: trim, lowercase, replace non‑alphanumeric
     * characters with spaces, collapse whitespace, trim again.
     *
     * This removes punctuation and typographic quotes, making “Revit 2025”,
     * “revit!”, and “Revit” all comparable.
     */
    private static function normalize(string $input): string
    {
        $input = trim($input);
        $input = mb_strtolower($input);
        $input = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $input);
        $input = preg_replace('/\s+/u', ' ', $input);
        return trim($input);
    }
}