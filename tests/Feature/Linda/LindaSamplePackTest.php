<?php

namespace Tests\Feature\Linda;

use App\Models\LindaQuestion;
use App\Models\User;
use App\Services\Linda\LindaAnswerer;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Model\FakeModel;
use App\Services\MenuVisibility\MenuVisibility;
use Tests\Unit\Linda\Packs\WithSamplePack;

/**
 * A pack end to end, through the endpoint, with the test-only sample pack: on
 * and off, for a user with and without its permissions, and with its module
 * hidden in Menu Visibility.
 */
class LindaSamplePackTest extends LindaAnswersTestCase
{
    use WithSamplePack;

    private const URL = '/api/linda/chat';

    private const ASKED = 'How many field visits are planned next month?';

    /** Words the matcher doesn't know, so only the model path can read it. */
    private const FOR_THE_MODEL = 'Kindly forecast field visits by method next month';

    private FakeModel $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-17 10:00:00');
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'fake');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return array<string, mixed>
     */
    private function chat(User $user, string $message, array $history = []): array
    {
        return $this->actingAs($user)->postJson(self::URL, ['message' => $message, 'history' => $history])->assertOk()->json('data');
    }

    /** @param  list<string>  $extra */
    private function allowed(array $extra = []): User
    {
        return $this->headOffice(['savings:view', 'reports:view', 'linda:use', ...$extra]);
    }

    public function test_with_the_pack_on_the_matcher_answers_for_a_user_who_may_see_it(): void
    {
        $this->samplePack();
        $data = $this->chat($this->allowed(), self::ASKED);

        $this->assertSame('savings_maturities', $data['intent']);
        $this->assertSame('Field visits, December 1 to 31, 2026, by nothing.', $data['answer']);
        $this->assertSame([], $this->fake->requests);

        $log = LindaQuestion::query()->latest('id')->firstOrFail();
        $this->assertSame(['matcher', 'answered', 'SampleAnswer'], [$log->source, $log->outcome, $log->answer_function]);
        $this->assertSame('2026-12-31', LindaPeriod::parse('December 31', true)?->to->toDateString());
        $this->assertStringStartsWith('2026-12-31', (string) $log->getRawOriginal('period_to'));
    }

    public function test_the_model_path_gives_the_same_answer_with_its_choice(): void
    {
        $this->samplePack();
        $data = $this->chat($this->allowed(), self::FOR_THE_MODEL);

        $this->assertCount(1, $this->fake->requests);
        $this->assertSame('Field visits, December 1 to 31, 2026, by method.', $data['answer']);
    }

    public function test_a_follow_up_keeps_the_period_and_the_choice(): void
    {
        $this->samplePack();
        $history = [
            ['role' => 'user', 'content' => 'field visits by method next month'],
            ['role' => 'assistant', 'content' => '', 'intent' => 'savings_maturities'],
        ];

        $this->assertSame('Field visits, December 1 to 31, 2026, by date.', $this->chat($this->allowed(), 'by date', $history)['answer']);
        $this->assertSame('Field visits, November 23 to 29, 2026, by method.', $this->chat($this->allowed(), 'how about next week?', $history)['answer']);
        // One that starts afresh keeps nothing.
        $this->assertSame('Field visits, November 23 to 29, 2026, by nothing.', $this->chat($this->allowed(), 'field visits next week', $history)['answer']);
    }

    public function test_the_page_links_follow_their_own_permission_period_and_branch(): void
    {
        $this->samplePack();
        $own = ['label' => 'Open Field Visits', 'url' => '/savings/field-visits?from=2026-12-01&to=2026-12-31'];
        $core = ['label' => 'Open Daily Collection Report', 'url' => '/reports/daily_collection?from=2026-12-01&to=2026-12-31'];

        $this->assertSame([$own, $core], $this->chat($this->allowed(), self::ASKED)['links']);

        $rules = ['label' => 'Open Field Visit Rules', 'url' => '/settings/loans'];
        $this->assertSame([$own, $rules, $core], $this->chat($this->allowed(['settings:update']), self::ASKED)['links']);

        $inFar = $this->chat($this->allowed(), 'field visits in Far branch next month')['links'];
        $this->assertSame("/savings/field-visits?from=2026-12-01&to=2026-12-31&branch={$this->far->id}", $inFar[0]['url']);
    }

    public function test_a_user_missing_one_permission_is_refused_on_both_paths(): void
    {
        $this->samplePack();

        foreach ([['reports:view'], ['savings:view']] as $permissions) {
            $user = $this->headOffice([...$permissions, 'linda:use']);

            foreach ([self::ASKED, self::FOR_THE_MODEL] as $question) {
                $data = $this->chat($user, $question);
                $this->assertSame(LindaWording::denied('field visit figures'), $data['answer']);
                $this->assertSame([[], []], [$data['blocks'], $data['links']]);
            }
        }
    }

    public function test_a_hidden_module_turns_it_off_before_the_model(): void
    {
        $this->samplePack();
        app(MenuVisibility::class)->save(['savings'], $this->admin);

        foreach ([self::ASKED, self::FOR_THE_MODEL] as $question) {
            $data = $this->chat($this->allowed(), $question);
            $this->assertSame(LindaWording::turnedOff(), $data['answer']);
            $this->assertSame([], $data['links']);
        }

        $this->assertSame([], $this->fake->requests);
        $this->assertStringNotContainsString('field visits', $this->chat($this->allowed(), 'What can you do?')['answer']);
    }

    public function test_help_names_it_only_while_the_pack_is_on(): void
    {
        foreach ([false, true] as $on) {
            $this->samplePack($on);
            $answer = $this->chat($this->allowed(), 'What can you do?')['answer'];
            $this->assertSame($on, str_contains($answer, 'field visits'));
        }
    }

    public function test_with_the_pack_off_it_is_an_unsupported_question_and_never_an_error(): void
    {
        $this->samplePack(false);
        $user = $this->allowed();

        $this->assertSame('unsupported_question', $this->chat($user, 'Are the field visits planned?')['intent']);

        // A made-up answer, or an old conversation, that names the topic anyway.
        foreach ([LindaIntent::SavingsMaturities, LindaIntent::LoanApplications, LindaIntent::PaymentBreakdown, LindaIntent::LoanSettingChanges] as $intent) {
            $reply = app(LindaAnswerer::class)->answer($user, $intent, null, null);
            $this->assertSame(['unsupported_question', LindaWording::unsupported()], [$reply->intent, $reply->answer]);

            $this->assertSame('unsupported_question', $this->chat($user, 'how about last month?', [
                ['role' => 'user', 'content' => 'field visits this month'],
                ['role' => 'assistant', 'content' => '', 'intent' => $intent->value],
            ])['intent']);
        }
    }

    public function test_a_period_too_far_ahead_says_so(): void
    {
        $this->samplePack();

        $this->assertSame(LindaWording::periodRefused(LindaPeriod::REFUSED_TOO_FAR), $this->chat($this->allowed(), 'field visits in December 2027')['answer']);
    }

    public function test_dates_that_dont_work_get_their_own_words_and_the_eighteen_keep_theirs(): void
    {
        $this->samplePack();

        foreach (['field visits in the next 0 days', 'field visits on February 29'] as $question) {
            $this->assertSame('I couldn\'t work out those dates. Please give the start and end dates.', $this->chat($this->allowed(), $question)['answer'], $question);
        }

        $this->assertSame(LindaWording::periodRefused(LindaPeriod::REFUSED_INVALID), $this->chat($this->allowed(), 'collections on February 30')['answer']);
    }

    public function test_a_past_month_with_no_year_is_asked_back_never_answered_for_next_year(): void
    {
        $this->samplePack();

        $this->assertSame(LindaWording::unclearPeriod(), $this->chat($this->allowed(), 'How many field visits did we do in October?')['answer']);
        $this->assertCount(1, $this->fake->requests);
        $this->assertSame('Field visits, October 1 to 31, 2026, by nothing.', $this->chat($this->allowed(), 'How many field visits did we do in October 2026?')['answer']);
    }
}
