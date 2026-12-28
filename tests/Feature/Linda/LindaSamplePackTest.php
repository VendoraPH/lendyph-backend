<?php

namespace Tests\Feature\Linda;

use App\Models\LindaQuestion;
use App\Models\User;
use App\Services\Linda\LindaAnswerer;
use App\Services\Linda\LindaIntent;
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

    private const ASKED = 'How many field visits were planned last month?';

    /** Words the matcher doesn't know, so only the model path can read it. */
    private const FOR_THE_MODEL = 'Kindly forecast field visits last month';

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

    private function allowed(): User
    {
        return $this->headOffice(['savings:view', 'reports:view', 'linda:use']);
    }

    public function test_with_the_pack_on_the_matcher_answers_for_a_user_who_may_see_it(): void
    {
        $this->samplePack();
        $data = $this->chat($this->allowed(), self::ASKED);

        $this->assertSame('savings_maturities', $data['intent']);
        $this->assertSame('Field visits, October 1 to 31, 2026.', $data['answer']);
        $this->assertSame([['label' => 'Open Daily Collection Report', 'url' => '/reports/daily_collection?from=2026-10-01&to=2026-10-31']], $data['links']);
        $this->assertSame([], $this->fake->requests);

        $log = LindaQuestion::query()->latest('id')->firstOrFail();
        $this->assertSame(['matcher', 'answered', 'SampleAnswer'], [$log->source, $log->outcome, $log->answer_function]);
    }

    public function test_the_model_path_gives_the_same_answer(): void
    {
        $this->samplePack();
        $data = $this->chat($this->allowed(), self::FOR_THE_MODEL);

        $this->assertCount(1, $this->fake->requests);
        $this->assertSame('Field visits, October 1 to 31, 2026.', $data['answer']);
    }

    public function test_a_follow_up_stays_on_the_topic(): void
    {
        $this->samplePack();
        $history = [
            ['role' => 'user', 'content' => 'field visits last month'],
            ['role' => 'assistant', 'content' => '', 'intent' => 'savings_maturities'],
        ];

        $this->assertSame('Field visits, November 9 to 15, 2026.', $this->chat($this->allowed(), 'how about last week?', $history)['answer']);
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
}
