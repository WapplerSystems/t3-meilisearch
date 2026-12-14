<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use WapplerSystems\Meilisearch\Service\Llm\LlmProviderInterface;

/**
 * Conversational query rewriting for multi-turn RAG.
 *
 * The retrieval step searches the index with the user's latest message.
 * In a follow-up ("und der Preis?", "und auf Englisch?") that message is
 * elliptical — on its own it retrieves the wrong context, or none, because
 * the real subject lives in earlier turns. This service makes one cheap,
 * deterministic LLM call that folds the conversation history into a single
 * self-contained search query. It is used for retrieval ONLY; the answer
 * prompt still receives the user's original wording plus the full history.
 *
 * On the FIRST turn there is no history to fold in, but the question still
 * needs work: a natural-language question makes a poor keyword query. The
 * stop-word filter alone does not get there — measured against a
 * help corpus, "Wie gebe ich eine nicht mehr benötigte Lizenz wieder
 * frei?" strips to "gebe benötigte Lizenz frei" and retrieves
 * NOTHING, after which the fallback ladder serves unrelated topics. The
 * same question as "Lizenz freigeben" puts the correct document at rank 1.
 * Reaching that form means turning "gebe … wieder frei" into the infinitive
 * "freigeben" — German lemmatisation, which no word list does reliably, so
 * the model does it.
 *
 * Degrades to the original question on any failure or when disabled via
 * setting — so a flaky rewrite never breaks retrieval.
 */
final class QueryRewriter implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * First turn: there is nothing to resolve, only to condense. Asking for
     * "topic noun + action verb in the infinitive" is not stylistic — it is
     * the shape that was measured to work: three of four regression
     * questions land their expected document at rank 1 in that form and
     * miss entirely as a full sentence.
     */
    private const KEYWORD_PROMPT = 'You turn a question into a short search query for a document search engine. Keep the topic noun and the action, with the verb in the infinitive: "Wie gebe ich eine Lizenz wieder frei?" becomes "Lizenz freigeben", and "How do I install software packages?" becomes "install software packages". Drop question words, articles, pronouns and filler. Keep domain and product terms verbatim, but drop a product name when it is not part of what is being asked about. Two to four words is usually right. Output ONLY the query text — no quotes, no labels, no explanation.';

    /**
     * The last sentence covers replies that react to the previous answer
     * without naming a subject ("verstehe ich nicht", "genauer bitte"). Left
     * to "output it unchanged", the model searched for "verstehe ich nicht",
     * retrieved unrelated pages and the answer fell back to "nothing found"
     * (LINEAR test group, 16.10.2026). Searching the previous subject again
     * gives the answer model the context it needs to explain it more simply.
     */
    private const SYSTEM_PROMPT = 'You rewrite the user\'s latest message into a single, self-contained search query for a document search engine. Use the conversation so far only to resolve pronouns, ellipsis and the implicit subject. Keep the user\'s domain/product terms verbatim. Output ONLY the query text — no quotes, no labels, no explanation. If the latest message is already self-contained, output it unchanged. If the latest message only reacts to the previous answer without naming a subject of its own (it says it did not understand, asks for simpler words, more detail or an example, or just thanks), output the search query for the previous user question instead. If the latest message only names a platform, product or version for the previous question ("ich benutze AutoCAD, ist das relevant?", "und in Revit?", "V25"), output the search query for the previous user question with that platform, product or version, without the one the previous answer was about.';

    /**
     * Appended to both prompts when the caller names the retrieval language.
     *
     * "in the same language as the question" was already in the prompt and was
     * NOT enough: the single German one-shot example anchored the output
     * language harder than the trailing instruction, so English questions came
     * back as German keyword queries — "How do I install software packages in
     * the Pro edition?" became "Softwarepakete installieren Pro", which was then
     * searched with `language = 1` and matched nothing. Measured against the
     * live corpus, every English question failed that way, while German always
     * worked. Naming the target language explicitly removes the guesswork; the
     * examples now cover both languages so neither anchors the other away.
     */
    /**
     * Help-page titles for a question, in the documentation's own wording.
     * Visitors and documentation name the same task differently: "Wie
     * übernehme ich das Gebäudemodell in die Heizlast?" against the page
     * "Gebäude aus einem CAD-Programm erfassen". Keyword and vector search on
     * the question both found "Überschlägige Leistungen aus Raumvorlagen
     * übernehmen" first (LINEAR, 12.11.2026); a title written the way a help
     * names the task closes that gap. %1$d = number of titles, %2$s = the
     * site's own context sentence.
     *
     * The same gap exists for the company's own pages: "Wo finde ich eure
     * Stellenanzeigen?" found a lesson "Reports auswerten und betroffene
     * Stellen anzeigen" and blog posts on a career fair, never the page
     * "Karriere" — the website does not say "Stellenanzeigen" (LINEAR,
     * 04.12.2026). For such questions the titles are those of website pages.
     */
    private const DOCUMENTATION_PROMPT = 'You help a search engine find the page that answers a question.%2$s Most questions are about the software: then write the titles its help pages would have, in the documentation\'s own wording: the task as the help names it, with the verb in the infinitive at the end ("Gebäude aus einem CAD-Programm erfassen", "Lizenz freigeben", "install software packages"). Name what the help would name, including where something comes from or the step before the asked one when the question implies it. If the question is about the company or its website instead (jobs, contact, events, trade fairs, news, training dates, downloads, newsletter), write the titles such pages of a company website would have, in the words a company website uses for them, not the visitor\'s ("Karriere" and "Stellenangebote" for job ads, "Kontakt" for how to reach someone, "Messen und Veranstaltungen" for trade fairs, "Registrierung" and "Freischaltung" for an account or access to e-learning courses), and start the first line with "WEBSITE: ". The examples only show the form: never write one of them unless the question is about exactly that, and every title must be about the subject of the question. Write %1$d titles, one per line, nothing else.';

    private const LANGUAGE_SUFFIX = ' The query MUST be written in %s, whatever language the question uses — it is matched against documents in %s only.';

    /**
     * @param object $settings Site settings (->get()).
     * @param array<string,mixed> $baseLlmOptions provider connection options
     *        (model, apiKey, url, timeout, …). temperature + maxTokens are
     *        overridden here for a short, deterministic rewrite.
     */
    public function rewrite(
        LlmProviderInterface $provider,
        object $settings,
        Conversation $conversation,
        string $question,
        array $baseLlmOptions,
        ?string $languageLabel = null,
    ): string {
        if (!(bool)$settings->get('meilisearch.rag.conversationalRewrite', true)) {
            return $question;
        }

        $pin = $languageLabel !== null && $languageLabel !== ''
            ? sprintf(self::LANGUAGE_SUFFIX, $languageLabel, $languageLabel)
            : '';

        if ($conversation->isEmpty()) {
            if (!(bool)$settings->get('meilisearch.rag.keywordRewrite', true)) {
                return $question;
            }
            $messages = [
                ['role' => 'system', 'content' => self::KEYWORD_PROMPT . $pin],
                ['role' => 'user', 'content' => $question . "\n\nSearch query:"],
            ];
            return self::keepIdentifiers($question, $this->callProvider($provider, $messages, $baseLlmOptions, $question), $settings);
        }

        $historyTurns = max(1, (int)$settings->get('meilisearch.rag.rewriteHistoryTurns', 3));
        $messages = [
            ['role' => 'system', 'content' => self::SYSTEM_PROMPT . $pin],
            ['role' => 'user', 'content' =>
                "Conversation so far:\n" . $this->renderHistory($conversation, $historyTurns)
                . "\n\nLatest message: " . $question
                . "\n\nStandalone search query:",
            ],
        ];

        // Short + deterministic: our temperature/maxTokens win over the
        // RAG answer settings; the provider connection bits (model, apiKey,
        // url, timeout) come from the caller's options.
        return self::keepIdentifiers($question, $this->callProvider($provider, $messages, $baseLlmOptions, $question), $settings);
    }

    /**
     * Puts back what names the device: a product name of the site
     * (meilisearch.rag.clarify.productTerms) or a model designation (a token
     * with a digit and a letter, hyphen or slash: "14-60", "AL-GW300",
     * "DN100") that the question has and the rewrite dropped.
     *
     * The prompt tells the model to drop a product name that is not what is
     * asked about, and the model reads the part as the subject: "Wie entlüfte
     * ich die Pumpe der PROFI 14-60?" became "Pumpe entlüften", which found the
     * venting pages of every other manual and none of the PROFI 14-60 one —
     * "Wie entlüfte ich die PROFI 14-60?" found page 11 of it first (INTEWA,
     * 14.12.2026). Which manual applies is decided by exactly these tokens.
     */
    public static function keepIdentifiers(string $question, string $rewritten, object $settings): string
    {
        if ($rewritten === $question) {
            return $rewritten;
        }
        $have = mb_strtolower($rewritten);
        $missing = [];
        $terms = $settings->get('meilisearch.rag.clarify.productTerms', []);
        foreach (is_array($terms) ? $terms : [] as $term) {
            $term = trim((string)$term);
            if ($term === '' || str_contains($have, mb_strtolower($term))) {
                continue;
            }
            if (preg_match('/(?<![\p{L}\d])' . preg_quote($term, '/') . '(?![\p{L}\d])/iu', $question, $m, PREG_OFFSET_CAPTURE) === 1) {
                $missing[$m[0][1]] = $m[0][0];
            }
        }
        preg_match_all('/[^\s?!,;:"„“”()\[\]]+/u', $question, $tokens, PREG_OFFSET_CAPTURE);
        foreach ($tokens[0] as [$token, $offset]) {
            $token = rtrim($token, '.');
            if (preg_match('/\d/', $token) !== 1 || preg_match('/[\p{L}\/-]/u', $token) !== 1
                || preg_match('/^\d+([.,]\d+)?(m²|m2|m³|m3|l|mm|cm|m|kg|kw|w|bar|h|%)$/iu', $token) === 1
                || str_contains($have, mb_strtolower($token))) {
                continue;
            }
            $missing[$offset] = $token;
        }
        if ($missing === []) {
            return $rewritten;
        }
        ksort($missing);

        return $rewritten . ' ' . implode(' ', array_unique(array_values($missing)));
    }

    /**
     * Further search queries for the question, written like help-page titles
     * (meilisearch.rag.documentationQueries). Empty when switched off or when
     * the model fails — retrieval then runs on the question alone.
     *
     * $question is the standalone question: the rewrite of a follow-up, the
     * visitor's wording otherwise.
     *
     * @return list<string>
     */
    private bool $lastWasWebsite = false;

    /**
     * Whether the last documentationQueries() call found the question to be
     * about the company or its website (jobs, contact, trade fairs …) rather
     * than the software. RagService then also searches the website's own
     * pages in a lane of their own (meilisearch.rag.retrievalLanes "@#website").
     */
    public function lastWasWebsite(): bool
    {
        return $this->lastWasWebsite;
    }

    public function documentationQueries(
        LlmProviderInterface $provider,
        object $settings,
        string $question,
        array $baseLlmOptions,
        ?string $languageLabel = null,
    ): array {
        $this->lastWasWebsite = false;
        if (!(bool)$settings->get('meilisearch.rag.documentationQueries.enabled', false) || trim($question) === '') {
            return [];
        }
        $count = max(1, min(3, (int)$settings->get('meilisearch.rag.documentationQueries.count', 2)));
        $context = trim((string)$settings->get('meilisearch.rag.documentationQueries.context', ''));
        $pin = $languageLabel !== null && $languageLabel !== ''
            ? sprintf(self::LANGUAGE_SUFFIX, $languageLabel, $languageLabel)
            : '';
        $messages = [
            ['role' => 'system', 'content' => sprintf(self::DOCUMENTATION_PROMPT, $count, $context !== '' ? ' The software: ' . $context . '.' : '') . $pin],
            ['role' => 'user', 'content' => $question],
        ];
        try {
            $text = $provider->complete($messages, ['temperature' => 0.0, 'maxTokens' => 32 * $count] + $baseLlmOptions);
        } catch (\Throwable $e) {
            $this->logger?->info('RAG documentation queries failed: {message}', ['message' => $e->getMessage()]);
            return [];
        }
        $queries = [];
        // "WEBSITE: " in front of the first title: the question is about the
        // company or its website, not the software (lastWasWebsite()).
        $this->lastWasWebsite = preg_match('/^\s*WEBSITE\s*:/iu', trim($text)) === 1;
        $text = (string)preg_replace('/^\s*WEBSITE\s*:\s*/imu', '', $text);
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
            // Bullets, numbering and quotes, Unicode-aware (trim() works on bytes).
            $line = trim((string)preg_replace(['/^\s*(?:[-*•]|\d+[.)])\s*/u', '/^["\'`„“”]+|["\'`„“”]+$/u'], '', trim($line)));
            if ($line !== '' && mb_strlen($line) <= 120 && mb_strtolower($line) !== mb_strtolower(trim($question))) {
                $queries[mb_strtolower($line)] = $line;
            }
        }

        return array_slice(array_values($queries), 0, $count);
    }

    /**
     * One short, deterministic completion, with the original question as the
     * safety net. Shared by both rewrite modes so a failure degrades the same
     * way in each: retrieval continues with what the user actually typed.
     *
     * @param list<array{role:string,content:string}> $messages
     * @param array<string,mixed> $baseLlmOptions
     */
    private function callProvider(
        LlmProviderInterface $provider,
        array $messages,
        array $baseLlmOptions,
        string $question,
    ): string {
        $options = ['temperature' => 0.0, 'maxTokens' => 64] + $baseLlmOptions;

        try {
            $rewritten = $provider->complete($messages, $options);
        } catch (\Throwable $e) {
            $this->logger?->info('RAG query rewrite failed, using original question: {message}', [
                'message' => $e->getMessage(),
            ]);
            return $question;
        }

        $rewritten = $this->sanitize($rewritten);
        // Guard against a model that ignored the instruction (empty output,
        // or a verbose paragraph instead of a query) — fall back to original.
        if ($rewritten === '' || mb_strlen($rewritten) > 240) {
            return $question;
        }
        return $rewritten;
    }

    private function renderHistory(Conversation $conversation, int $maxTurns): string
    {
        $turns = $conversation->turns;
        if (count($turns) > $maxTurns) {
            $turns = array_slice($turns, -$maxTurns);
        }
        $lines = [];
        foreach ($turns as $turn) {
            $lines[] = 'User: ' . $turn->question;
            $answer = trim($turn->answer);
            if (mb_strlen($answer) > 300) {
                $answer = mb_substr($answer, 0, 300) . '…';
            }
            $lines[] = 'Assistant: ' . $answer;
        }
        return implode("\n", $lines);
    }

    private function sanitize(string $text): string
    {
        $text = trim($text);
        // Collapse to the first non-empty line — models sometimes prepend a
        // "Here is the query:" line or append trailing notes.
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $text = $line;
                break;
            }
        }
        // Strip wrapping quotes/backticks added despite the instruction.
        return trim($text, " \t\"'`");
    }
}
