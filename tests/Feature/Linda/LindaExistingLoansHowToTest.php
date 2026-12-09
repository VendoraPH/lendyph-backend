<?php

namespace Tests\Feature\Linda;

use App\Models\User;
use App\Services\Linda\Model\FakeModel;
use App\Services\MenuVisibility\MenuVisibility;

/**
 * Linda's "How do I…" answer for Loans → Existing Loans (plan §6.2): answered
 * from the menu with a link, only while the wizard is switched on
 * (`EXISTING_LOANS_ENABLED`) and Menu Visibility shows it, and only to a
 * caller who can open the page. Never the model.
 */
class LindaExistingLoansHowToTest extends LindaAnswersTestCase
{
    private const URL = '/api/linda/chat';

    private FakeModel $fake;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'fake');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        config()->set('existing_loans.enabled', true);
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);
    }

    /** @return array<string, mixed> */
    private function chat(User $user, string $message): array
    {
        return $this->actingAs($user)->postJson(self::URL, ['message' => $message])->assertOk()->json('data') ?? [];
    }

    public function test_it_answers_with_the_page_and_its_link(): void
    {
        $staff = $this->branchUser(['linda:use', 'loans:view', 'existing_loans:view']);

        foreach (['How do I register an existing loan?', 'Where are the existing loans?', 'Paano mag-add ng existing loan?', 'Unsaon pag-register og existing loan?'] as $question) {
            $reply = $this->chat($staff, $question);

            $this->assertSame('how_to', $reply['intent'], $question);
            $this->assertSame('Go to Loans → Existing Loans in the side menu.', $reply['answer'], $question);
            $this->assertSame([['label' => 'Open Existing Loans', 'url' => '/loans/existing']], $reply['links'], $question);
        }

        $this->assertSame([], $this->fake->requests);
    }

    public function test_a_caller_without_the_permission_is_refused(): void
    {
        $reply = $this->chat($this->branchUser(['linda:use', 'loans:view']), 'How do I register an existing loan?');

        $this->assertSame('Your role doesn\'t have access to that page. Please ask your administrator if you need it.', $reply['answer']);
        $this->assertSame([], $reply['links']);
    }

    public function test_switched_off_or_hidden_it_is_never_named_or_linked(): void
    {
        $staff = $this->branchUser(['linda:use', 'loans:view', 'existing_loans:view']);

        config()->set('existing_loans.enabled', false);
        $off = $this->chat($staff, 'How do I register an existing loan?');
        $this->assertSame('That part of the app is turned off here.', $off['answer']);
        $this->assertSame([], $off['links']);

        config()->set('existing_loans.enabled', true);
        app(MenuVisibility::class)->save(['loans.existing_loans'], User::query()->where('username', 'super_admin')->firstOrFail());
        $hidden = $this->chat($staff, 'Where are the existing loans?');
        $this->assertSame('That part of the app is turned off here.', $hidden['answer']);
        $this->assertStringNotContainsString('/loans/existing', json_encode($hidden, JSON_THROW_ON_ERROR));

        // The rest of Loans still answers.
        $staff->givePermissionTo('loans:create');
        $this->assertSame('Go to Loans → New Application in the side menu.', $this->chat($staff, 'How do I add a loan application?')['answer']);
    }
}
