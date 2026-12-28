<?php

namespace App\Services\Linda\Tools;

use App\Services\Linda\LindaIntent;

/**
 * What a tool says about itself (Answer::tool()). LindaToolRegistry builds the
 * classifier's instructions, the answer map and the open questions' topics
 * from these, and the answer's own permission check reads `permissions`, so
 * what a tool declares is what is enforced.
 */
final readonly class LindaTool
{
    /**
     * @param  LindaIntent  $intent  the topic it answers, one tool each: its name for the model and the question log
     * @param  string  $module  its side-menu module: while that is hidden, the topic is turned off
     * @param  list<string>  $permissions  every permission its screen needs, all of them held
     * @param  string  $subject  what it shows, in a refusal's words ("collection figures")
     * @param  string  $promptLine  its line for the classifier: what it covers, with short examples; no date, name or figure
     * @param  bool  $anyPermission  one of $permissions is enough, for a tool two screens share: build() must then check which
     * @param  bool  $takesBranch  false when it always covers the whole cooperative, so a named branch is never credited with it
     * @param  bool  $inOpenQuestions  whether an open question's facts pack may read its summary figures
     * @param  list<string>  $phrases  a pack tool's question phrases for the free matcher, in cleaned text (LindaText::clean()); the longest one found wins, and no two tools share one
     * @param  ?string  $help  a pack tool's words in the help lists ("loan applications"), shown while its pack is on and its module isn't hidden
     */
    public function __construct(
        public LindaIntent $intent,
        public string $module,
        public array $permissions,
        public string $subject,
        public string $promptLine,
        public LindaToolPeriod $period = LindaToolPeriod::None,
        public bool $anyPermission = false,
        public bool $takesBranch = true,
        public bool $inOpenQuestions = false,
        public array $phrases = [],
        public ?string $help = null,
    ) {}
}
