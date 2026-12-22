<?php
declare(strict_types=1);

namespace WapplerSystems\Meilisearch\Service\Rag\Protocol;

use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Meilisearch\Event\ProtocolWorklistEvent;
use WapplerSystems\Meilisearch\Service\Rag\QuestionLanguage;

/**
 * Why a conversation belongs on the work list of the protocol: the
 * conversations worth reading in full, each with its reasons.
 *
 * LINEAR reads the whole protocol every day and asked for a list of what
 * needs reading (Gregor 01.12.2026): the worst finds ran with status ok — a
 * wrong tolerance, a wrong Revit version, mangled answers. Criteria:
 * - problem: a turn withdrawn, failed, without context, "nichts gefunden"
 *   (meilisearch.rag.noAnswerPhrases) or a longer answer without a source
 * - clarify: the assistant asked back (platform question)
 * - cancelled / aborted / empty: stopped, cut off or no answer text
 * - long: four turns or more
 * - rated_down (the contact card alone is no reason: it comes with every
 *   answer without a source, which "problem" already covers)
 * and, with the finds of 04.12.2026 (a–d; e and f come from the site
 * package through ProtocolWorklistEvent):
 * - fragment_start: the answer (or its first list) begins at step 2 or
 *   later, or with a word that continues something ("Alternativ"), in lower
 *   case or with punctuation
 * - no_sentence_end: the answer stops without a sentence end
 * - repeated_answer: two nearly identical answers in one conversation
 * - language_mismatch: question and answer clearly in different languages
 * - guard_cut: the answer guard cut sentences out of the answer (protocol
 *   note "revised: cut: …"); the cut answers that read as whole were invisible
 *   before (LINEAR 21./22.12.2026, 773875f7 „LINEAR bietet jedoch …")
 */
final class ProtocolWorklist
{
    /** Conversations looked at per call at most (newest first). */
    public const MAX_CONVERSATIONS = 1000;

    public const REASONS = [
        'problem', 'clarify', 'cancelled', 'aborted', 'empty', 'long', 'rated_down',
        'fragment_start', 'no_sentence_end', 'repeated_answer', 'language_mismatch', 'guard_cut',
    ];

    private const CONNECTIVE = '/^(?:Alternativ|Alternativen?weise|Außerdem|Zusätzlich|Ebenso|Ebenfalls|Darüber\s+hinaus|Ansonsten|Andernfalls|Alternatively|Additionally|Also|Furthermore|Moreover|Otherwise|Likewise)\b/iu';

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly QuestionLanguage $questionLanguage,
        private readonly ChatProtocolRepository $repository,
        private readonly SiteFinder $siteFinder,
    ) {}

    /**
     * The conversations of $filter (newest first, at most MAX_CONVERSATIONS)
     * that have a reason, each with `worklist` (list of reason keys).
     *
     * @return list<array<string,mixed>>
     */
    public function conversations(ProtocolFilter $filter): array
    {
        $rows = $this->repository->findConversations($filter, self::MAX_CONVERSATIONS, 0);
        $turns = $this->repository->findByConversations(array_column($rows, 'conversationId'));
        $sites = [];
        $result = [];
        foreach ($rows as $row) {
            $identifier = (string)$row['siteIdentifier'];
            if (!array_key_exists($identifier, $sites)) {
                try {
                    $sites[$identifier] = $this->siteFinder->getSiteByIdentifier($identifier);
                } catch (SiteNotFoundException) {
                    $sites[$identifier] = null;
                }
            }
            $reasons = $this->reasons($turns[$row['conversationId']] ?? [], $sites[$identifier]);
            if ($reasons !== []) {
                $result[] = $row + ['worklist' => $reasons];
            }
        }

        return $result;
    }

    /**
     * @param list<ProtocolEntry> $turns one conversation, oldest first
     * @return list<string>
     */
    public function reasons(array $turns, ?Site $site): array
    {
        if ($turns === []) {
            return [];
        }
        $reasons = [];
        $add = static function (string $reason) use (&$reasons): void {
            if (!in_array($reason, $reasons, true)) {
                $reasons[] = $reason;
            }
        };
        if (count($turns) >= 4) {
            $add('long');
        }
        $answers = [];
        $noAnswer = $site !== null ? self::noAnswerPhrases($site) : [];
        $fixedLanguages = $site !== null ? self::fixedReplyLanguages($site) : [];
        foreach ($turns as $turn) {
            $status = $turn->status;
            if (in_array($status, ['withdrawn', 'failed', 'no_context'], true)
                || ($status === 'ok' && $turn->citedIds === [] && trim($turn->answer) !== ''
                    && (self::containsAny($turn->answer, $noAnswer) || !self::isFixedReplyLike($turn->answer)))) {
                $add('problem');
            }
            if ($status === 'clarify') {
                $add('clarify');
            }
            if ($status === 'cancelled' || $status === 'aborted') {
                $add($status);
            }
            if ($turn->rating < 0) {
                $add('rated_down');
            }
            if (str_starts_with($turn->guardNote, 'revised: ') && str_contains(strtok($turn->guardNote, "\n") ?: '', 'cut: ')) {
                $add('guard_cut');
            }
            $prose = self::prose($turn->answer);
            if ($prose === '' && in_array($status, ['ok', 'withdrawn'], true)) {
                $add('empty');
            }
            if ($prose === '' || in_array($status, ['clarify', 'cancelled', 'aborted'], true)) {
                continue;
            }
            if (self::startsAsFragment($prose)) {
                $add('fragment_start');
            }
            if (!self::endsAsSentence($prose)) {
                $add('no_sentence_end');
            }
            foreach ($answers as $earlier) {
                if (self::nearlyIdentical($earlier, $prose)) {
                    $add('repeated_answer');
                }
            }
            $answers[] = $prose;
            if ($site !== null) {
                // Quotes are someone else's words (an English message in a French question).
                // An opening quote without its closing one runs to the end (pasted and cut off).
                $question = (string)preg_replace(['/["“„«»][^"“”„«»]{3,}["”“«»]/u', '/["“„«»][^"“”„«»]{3,}$/u'], ' ', $turn->question);
                $asked = $this->questionLanguage->detectCode($site, $question);
                // A fixed reply is too short to detect; its language is in the configuration.
                $answered = $fixedLanguages[self::normalized($prose)] ?? $this->questionLanguage->detectCode($site, $prose);
                if ($asked !== '' && $answered !== '' && $asked !== $answered) {
                    $add('language_mismatch');
                }
            }
        }
        $event = new ProtocolWorklistEvent($site, $turns, $reasons);
        $this->eventDispatcher->dispatch($event);

        return $event->getReasons();
    }

    /** Answer text without citations and markup. */
    public static function prose(string $answer): string
    {
        $text = (string)preg_replace('/\[[^\]\n]*\]/u', ' ', $answer);
        $text = str_replace(['**', '__', '`'], '', $text);

        return trim((string)preg_replace('/[ \t]+/u', ' ', $text));
    }

    public static function startsAsFragment(string $prose): bool
    {
        if (preg_match('/^\s*(\d{1,2})[.)]\s/u', $prose, $m) === 1 && (int)$m[1] >= 2) {
            return true;
        }
        if (preg_match(self::CONNECTIVE, $prose) === 1) {
            return true;
        }
        // The first numbered list of the answer does not begin at 1: its
        // first step was taken out ("beginnt bei 2.", Gregor 04.12.2026).
        if (preg_match('/^[ \t]*(\d{1,2})[.)][ \t]/mu', $prose, $m) === 1 && (int)$m[1] >= 2) {
            return true;
        }

        // Lower case or punctuation where a sentence should begin.
        return preg_match('/^[\p{Ll},;:.)\]]/u', $prose) === 1;
    }

    public static function endsAsSentence(string $prose): bool
    {
        $last = trim((string)preg_replace('/\s+$/u', '', $prose));
        // The last line of a list or a table may end without a full stop.
        $lines = preg_split('/\R/u', $last) ?: [$last];
        $line = trim((string)end($lines));
        if (preg_match('/^(?:[-*•]|\d{1,2}[.)]|\|)\s?/u', $line) === 1) {
            return true;
        }

        return preg_match('/[.!?…)"“”»«\x{201C}\x{201D}]$/u', $line) === 1 || preg_match('/https?:\/\/\S+$/u', $line) === 1;
    }

    public static function nearlyIdentical(string $a, string $b): bool
    {
        if (mb_strlen($a) < 60 || mb_strlen($b) < 60) {
            return false;
        }
        $words = static function (string $text): array {
            preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($text), $m);

            return array_fill_keys($m[0], true);
        };
        $x = $words($a);
        $y = $words($b);
        if ($x === [] || $y === []) {
            return false;
        }
        $shared = count(array_intersect_key($x, $y));

        return $shared / max(count($x), count($y)) >= 0.8;
    }

    /**
     * @return list<string>
     */
    private static function noAnswerPhrases(Site $site): array
    {
        $phrases = $site->getSettings()->get('meilisearch.rag.noAnswerPhrases', []);

        return array_values(array_filter(array_map(
            static fn ($p): string => mb_strtolower(trim((string)$p)),
            is_array($phrases) ? $phrases : explode(',', (string)$phrases),
        )));
    }

    /**
     * Text of every fixed reply => its language ("no-answer:en:I couldn't …").
     *
     * @return array<string,string>
     */
    private static function fixedReplyLanguages(Site $site): array
    {
        $map = [];
        foreach ((array)$site->getSettings()->get('meilisearch.rag.fixedReplies', []) as $entry) {
            $parts = explode(':', (string)$entry, 3);
            if (count($parts) === 3 && preg_match('/^[a-z]{2}$/', $parts[1]) === 1) {
                $map[self::normalized($parts[2])] = $parts[1];
            }
        }

        return $map;
    }

    private static function normalized(string $text): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }

    /**
     * @param list<string> $phrases lower case
     */
    private static function containsAny(string $text, array $phrases): bool
    {
        $text = mb_strtolower($text);
        foreach ($phrases as $phrase) {
            if ($phrase !== '' && str_contains($text, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A short fixed sentence without a source (greeting, "nichts gefunden",
     * identity): no problem of its own, the fixed replies are known.
     */
    private static function isFixedReplyLike(string $answer): bool
    {
        return mb_strlen(trim($answer)) <= 120 && substr_count(trim($answer), "\n") === 0;
    }
}
