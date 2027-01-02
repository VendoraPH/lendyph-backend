<?php

namespace App\Services\Linda\Answers;

use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Tools\LindaTool;

/**
 * One of the questions Linda answers from the reports' own figures: a tool,
 * registered in LindaToolRegistry. Each describes itself in tool(), checks
 * the permissions of the screen it mirrors, then reads the report services
 * for the caller's scope and words the result.
 */
abstract class Answer
{
    /** The choice the question named (LindaTool::$choices), for build(); null when it named none. */
    protected ?string $choice = null;

    /**
     * What this tool is, needs and covers. Static, and the same on every call,
     * so the registry reads it without building the answer.
     */
    abstract public static function tool(): LindaTool;

    /** The intent this answer serves. */
    final public function intent(): LindaIntent
    {
        return static::tool()->intent;
    }

    /**
     * Whether $user may see what this answer shows: the permissions the tool
     * declares, and nobody when it declares none.
     */
    final public function allows(User $user): bool
    {
        $tool = static::tool();

        if ($tool->anyPermission) {
            return $user->canAny($tool->permissions);
        }

        return $tool->permissions !== [] && self::holdsAll($user, $tool->permissions);
    }

    /** Take the question's choice, only when it is one the tool declares. */
    final public function choose(?string $choice): static
    {
        $this->choice = static::tool()->choice($choice);

        return $this;
    }

    /**
     * The answer, for a user it allows and a scope that resolved. $period is
     * null only for an answer that is as of today. $question is the text as
     * typed, read only by an answer that ranks or names within its figures
     * (performance); it is never stored or logged.
     */
    abstract public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply;

    /** The name the question log records for this answer. */
    public function name(): string
    {
        return class_basename(static::class);
    }

    public function denied(): LindaReply
    {
        return new LindaReply($this->intent()->value, LindaWording::denied(static::tool()->subject), 'denied', answerFunction: $this->name());
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<array{label: string, url: string}>  $links
     * @param  list<int>  $memberIds
     * @param  list<int>  $loanIds
     */
    protected function reply(string $answer, array $blocks, array $links, array $memberIds = [], array $loanIds = []): LindaReply
    {
        return new LindaReply($this->intent()->value, $answer, 'answered', $blocks, $links, $memberIds, $this->name(), loanIds: $loanIds);
    }

    /** @param  list<string>  $permissions */
    protected static function holdsAll(User $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (! $user->can($permission)) {
                return false;
            }
        }

        return true;
    }

    /** The upper-cased first letter of a sentence. */
    protected static function sentence(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }
}
