<?php

namespace App\Services\Linda\Answers;

use App\Models\User;
use App\Services\Linda\Guides\LindaGuide;
use App\Services\Linda\Guides\LindaGuides;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaMenu;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaVisibility;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Tools\Packs\LindaPacks;

/**
 * "How do I add a member?", "Where is the trial balance?": where the page is
 * in the side menu (LindaMenu), with a link to it. Only pages the caller may
 * open are named; when every page found is closed to them, the reply says
 * so in words. A how or where question about nothing in the menu (one the
 * model read as how_to) gets the "not yet" reply with what Linda answers.
 * While the `guides` pack is on, a question one of the guides covers
 * (LindaGuides) gets that guide's steps instead of only the page's place.
 * Never free text, and never a figure, so no branch scope applies.
 */
final class HowToAnswer
{
    public function answer(User $user, #[\SensitiveParameter] ?string $question): LindaReply
    {
        $visibility = app(LindaVisibility::class);
        $guide = $question !== null && isset(app(LindaPacks::class)->active()['guides']) ? LindaGuides::find($question) : null;

        if ($guide !== null) {
            return $this->guided($user, $guide, $visibility);
        }

        $pages = $question === null ? null : LindaMenu::find($question);

        if ($pages === null) {
            return new LindaReply(LindaIntent::HowTo->value, LindaWording::notYet($visibility->hidden()), 'not_yet', answerFunction: $this->name());
        }

        // A page of a module hidden in Menu Visibility is never linked or
        // named; when every page asked for is hidden, it is turned off here.
        $pages = array_values(array_filter($pages, fn (array $page) => ! $visibility->hidesPage($page['url'])));

        if ($pages === []) {
            return $visibility->turnedOff(LindaIntent::HowTo);
        }

        $open = array_values(array_filter($pages, fn (array $page) => LindaMenu::canOpen($user, $page)));

        if ($open === []) {
            return new LindaReply(LindaIntent::HowTo->value, LindaWording::menuDenied(), 'denied', answerFunction: $this->name());
        }

        return new LindaReply(
            LindaIntent::HowTo->value,
            LindaWording::menuPlaces(array_column($open, 'path')),
            'answered',
            links: array_map(fn (array $page) => ['label' => 'Open '.$page['title'], 'url' => $page['url']], $open),
            answerFunction: $this->name(),
        );
    }

    /** A guide's steps, under the same two refusals as a page: hidden first, then closed to the caller. */
    private function guided(User $user, LindaGuide $guide, LindaVisibility $visibility): LindaReply
    {
        if ($visibility->hidesPage($guide::PAGE['route'])) {
            return $visibility->turnedOff(LindaIntent::HowTo);
        }

        if (! $guide->canOpen($user)) {
            return new LindaReply(LindaIntent::HowTo->value, LindaWording::menuDenied(), 'denied', answerFunction: $this->name());
        }

        return new LindaReply(
            LindaIntent::HowTo->value,
            $guide->text(),
            'answered',
            links: [['label' => 'Open '.$guide::PAGE['title'], 'url' => $guide::PAGE['route']]],
            answerFunction: $this->name(),
        );
    }

    public function name(): string
    {
        return class_basename(self::class);
    }
}
