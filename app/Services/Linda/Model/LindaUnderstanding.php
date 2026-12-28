<?php

namespace App\Services\Linda\Model;

use App\Services\Linda\LindaFacts;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaText;
use App\Services\Linda\Tools\LindaToolRegistry;

/**
 * What a model understood in a question.
 *
 * The model only returns words. The period's dates are worked out here, on
 * the server, by LindaPeriod in Manila: `period` is set when the words name
 * one, `periodRefused` says why when LindaPeriod refuses it (not started yet,
 * over 10 years, impossible), and `periodUnclear` is set when the words name
 * no period it can read. The branch is the name as written, cleaned, never
 * looked up here.
 */
final class LindaUnderstanding
{
    /**
     * Words a model may leave around a period ("so far", "the month of",
     * "noong", "niadtong sa") that don't change it, in English, Tagalog and
     * Bisaya.
     */
    private const PERIOD_FILLERS = [
        'the', 'of', 'for', 'in', 'on', 'during', 'from', 'so', 'far', 'po', 'month',
        'noong', 'nung', 'ng', 'na', 'ang', 'sa', 'nga', 'niadtong', 'sadtong', 'ba', 'lang', 'ra', 'pa',
    ];

    public function __construct(
        public readonly LindaIntent $intent,
        public readonly ?LindaPeriod $period,
        public readonly ?string $periodWords,
        public readonly bool $periodUnclear,
        public readonly ?string $periodRefused,
        public readonly ?string $branchName,
        public readonly bool $followUp,
        public readonly bool $refused,
        public readonly LindaUsage $usage,
        /** @var list<LindaIntent> the topics an open question's facts pack reads */
        public readonly array $topics = [],
        /** One of the topic's own choices (LindaTool::$choices), when it named one. */
        public readonly ?string $choice = null,
    ) {}

    /**
     * From a model's answer: the intent, the period words, the branch name,
     * the follow-up flag and, for an open question, the topics its answer
     * needs (only the facts pack's own topics are kept, at most
     * LindaFacts::MAX_TOPICS, in order; anything else is dropped). A choice
     * the topic's tool doesn't declare is dropped too.
     *
     * @param  list<mixed>  $topics
     */
    public static function fromAnswer(LindaIntent $intent, ?string $periodWords, ?string $branch, bool $followUp, LindaUsage $usage, array $topics = [], ?string $choice = null): self
    {
        $picked = [];
        foreach ($intent === LindaIntent::OpenQuestion ? $topics : [] as $topic) {
            $found = is_string($topic) ? LindaIntent::tryFrom(strtolower(trim($topic))) : null;

            if ($found !== null && in_array($found, LindaFacts::topics(), true) && ! in_array($found, $picked, true)) {
                $picked[] = $found;
            }
        }

        $periodWords = $periodWords === null || trim($periodWords) === '' ? null : trim($periodWords);
        [$period, $refusal] = $periodWords === null ? [null, null] : self::readPeriod($periodWords, $intent->takesFuture());

        return new self(
            $intent,
            $period,
            $periodWords,
            $periodWords !== null && $period === null && $refusal === null,
            $refusal,
            self::branch($branch),
            $followUp,
            false,
            $usage,
            array_slice($picked, 0, LindaFacts::MAX_TOPICS),
            LindaToolRegistry::tool($intent)?->choice($choice),
        );
    }

    /** A model that declined to answer: read as an unsupported question. */
    public static function refusal(LindaUsage $usage): self
    {
        return new self(LindaIntent::UnsupportedQuestion, null, null, false, null, null, false, true, $usage);
    }

    /**
     * Whether the period has to be asked back: its words name none, or the
     * question is about the past and the model copied only its month ("March"
     * from "matured in March"), which a topic that takes the future reads as
     * the next one.
     */
    public function periodUnclearIn(#[\SensitiveParameter] string $question): bool
    {
        if ($this->periodUnclear || ! $this->intent->takesFuture()) {
            return $this->periodUnclear;
        }

        $found = LindaPeriod::extract(LindaText::clean($question), true);

        return $found['refused'] && $found['reason'] === null;
    }

    /**
     * @return array{?LindaPeriod, ?string} the period, or why it is refused
     */
    private static function readPeriod(string $words, bool $future): array
    {
        $period = LindaPeriod::parse($words, $future);

        if ($period !== null) {
            return [$period, null];
        }

        $found = LindaPeriod::extract(LindaText::clean($words), $future);
        $rest = array_diff(LindaText::words($found['rest']), self::PERIOD_FILLERS);

        if ($rest !== []) {
            return [null, null];
        }

        return [$found['period'], $found['reason']];
    }

    /** The branch name, cleaned, without the word "branch"; null when empty. */
    private static function branch(?string $branch): ?string
    {
        $words = array_values(array_filter(
            LindaText::words(LindaText::clean((string) $branch)),
            fn (string $word) => $word !== 'branch',
        ));

        return $words === [] ? null : implode(' ', $words);
    }
}
