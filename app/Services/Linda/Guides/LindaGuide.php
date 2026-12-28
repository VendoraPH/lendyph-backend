<?php

namespace App\Services\Linda\Guides;

use App\Models\User;

/**
 * One how-to guide: the page it starts from, the words that ask for it and its
 * steps, with every menu, field and button name as the website shows it. A
 * step only some roles can do says so, and names no role: each cooperative
 * names its own.
 */
abstract class LindaGuide
{
    /** Words for making something new. Matching drops "new" itself, so "How are the new members?" asks for no guide. */
    protected const ADDING = [
        'add', 'create', 'make', 'record', 'register', 'encode', 'enter', 'start',
        'gumawa', 'gawa', 'gawin', 'magdagdag', 'dagdag', 'idagdag', 'dagdagan', 'maglagay', 'ilagay', 'itala', 'magtala', 'irecord', 'magrecord',
        'himo', 'maghimo', 'mohimo', 'paghimo', 'himoon', 'dugang', 'idugang', 'magdugang', 'pagdugang', 'rekord', 'irekord', 'pagrekord', 'magrekord',
    ];

    /**
     * The page's row in the website's menu list (its src/constants/menu-list.json):
     * any one of `needsAnyOf` and all of `needsAllOf` open it.
     *
     * @var array{title: string, parents: list<string>, route: string, needsAnyOf: list<string>, needsAllOf: list<string>}
     */
    public const PAGE = ['title' => '', 'parents' => [], 'route' => '', 'needsAnyOf' => [], 'needsAllOf' => []];

    /** @var list<string> permissions this guide needs besides its page's in the menu list */
    public const ALSO_NEEDS = [];

    /** @var list<string> the words for what is done; a question has at least one */
    protected const ACTIONS = [];

    /** @var list<string> the phrases for what it is done to, in the singular */
    protected const THINGS = [];

    /** @var list<string> the steps after "Go to … in the side menu." */
    protected const STEPS = [];

    /** @param  list<string>  $words  the question's words, without its fillers */
    final public function answers(#[\SensitiveParameter] array $words): bool
    {
        $rest = array_diff($words, static::ACTIONS);

        return count($rest) < count($words) && in_array(implode(' ', array_map(self::singular(...), $rest)), static::THINGS, true);
    }

    private static function singular(string $word): string
    {
        return mb_strlen($word) > 3 && str_ends_with($word, 's') ? mb_substr($word, 0, -1) : $word;
    }

    final public function canOpen(User $user): bool
    {
        return $user->canAny(static::PAGE['needsAnyOf'])
            && collect([...static::PAGE['needsAllOf'], ...static::ALSO_NEEDS])->every(fn (string $permission): bool => $user->can($permission));
    }

    final public function text(): string
    {
        $steps = ['Go to '.implode(' → ', [...static::PAGE['parents'], static::PAGE['title']]).' in the side menu.', ...static::STEPS];

        return implode("\n", array_map(fn (int $i, string $step): string => ($i + 1).'. '.$step, array_keys($steps), $steps));
    }
}
