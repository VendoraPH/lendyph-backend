<?php

namespace Tests\Feature\Linda;

use App\Models\Branch;
use App\Models\LindaQuestion;
use App\Models\Role;
use App\Models\SavingsProduct;
use App\Models\TimeDeposit;
use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Model\FakeModel;
use App\Services\Linda\Model\LindaPrompt;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Savings\Reports\SavingsReports;

/**
 * "Which time deposits are maturing next month?" against the Time Deposit
 * Maturities report's own API, on the same placements, user, period and
 * branch.
 */
class LindaSavingsMaturitiesAnswerTest extends LindaTopicTestCase
{
    private const URL = '/api/linda/chat';

    private const REPORT = '/api/reports/savings/time-deposit-maturities';

    private const ASKED = 'Which Time Deposits are maturing next month?';

    /** "Forecast" is no word the matcher knows, so only the model path can read it. */
    private const FOR_THE_MODEL = 'Kindly forecast which time deposits are maturing next month';

    private FakeModel $fake;

    private SavingsProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-17 10:00:00');
        config()->set('linda.packs', ['savings']);
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'fake');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);
        $this->product = SavingsProduct::factory()->timeDeposit()->create();
    }

    private function place(Branch $branch, string $matures, string $instruction = 'payout', string $status = 'active', string $first = 'Ana'): TimeDeposit
    {
        return TimeDeposit::factory()->create([
            'borrower_id' => $this->member($branch, $first, 'Halimbawa')->id,
            'product_id' => $this->product->id,
            'principal' => '10000.00', 'net_interest' => '100.00', 'maturity_amount' => '10100.00',
            'maturity_instruction' => $instruction, 'maturity_date' => $matures, 'status' => $status,
        ]);
    }

    /** Placements before, in and after next month, in two branches, some of last month's settled. */
    private function placements(): void
    {
        $this->place($this->branch, '2026-10-05', status: 'matured');
        $this->place($this->branch, '2026-10-06', status: 'withdrawn');
        $this->place($this->branch, '2026-10-07', 'rollover_principal', 'rolled_over');
        $this->place($this->branch, '2026-10-08', status: 'preterminated');
        $this->place($this->far, '2026-10-09', status: 'withdrawn');
        $this->place($this->branch, '2026-11-30');
        $this->place($this->branch, '2026-12-31', 'rollover_all');
        $this->place($this->branch, '2026-12-01');
        $this->place($this->far, '2026-12-15', 'rollover_principal');
        $this->place($this->far, '2027-01-01');
    }

    /** @param  list<string>  $extra */
    private function allowed(array $extra = []): User
    {
        return $this->headOffice(['savings:view', 'reports:view', 'linda:use', ...$extra]);
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return array<string, mixed>
     */
    private function chat(User $user, string $message, array $history = []): array
    {
        return $this->actingAs($user)->postJson(self::URL, ['message' => $message, 'history' => $history])->assertOk()->json('data');
    }

    private function maturities(User $user, ?LindaPeriod $period = null, ?string $branch = null): LindaReply
    {
        return $this->ask($user, LindaIntent::SavingsMaturities, $period, $branch);
    }

    /** @return list<string> the certificates an answer lists, in its order */
    private function listed(LindaReply $reply): array
    {
        $lists = array_values(array_filter($reply->blocks, fn (array $block): bool => $block['type'] === 'list'));

        return array_column($lists[0]['items'] ?? [], 'title');
    }

    public function test_the_example_question_is_answered_on_both_paths_with_the_reports_figures(): void
    {
        $this->placements();
        $user = $this->allowed();
        $expected = 'From December 1 to 31, 2026, 3 time deposits mature across all branches: ₱30,300.00 due at maturity, '
            .'₱30,000.00 principal and ₱300.00 net interest. To pay out: ₱10,200.00. They are listed below, earliest maturity first.';

        $data = $this->chat($user, self::ASKED);
        $this->assertSame(['savings_maturities', $expected], [$data['intent'], $data['answer']]);
        $this->assertSame([], $this->fake->requests);

        $log = LindaQuestion::query()->latest('id')->firstOrFail();
        $this->assertSame(['matcher', 'answered', 'SavingsMaturitiesAnswer'], [$log->source, $log->outcome, $log->answer_function]);

        $this->assertSame($expected, $this->chat($user, self::FOR_THE_MODEL)['answer']);
        $this->assertCount(1, $this->fake->requests);
    }

    public function test_the_figures_and_the_list_equal_the_reports_for_each_user_period_and_branch(): void
    {
        $this->placements();
        $compared = 0;

        foreach ([$this->allowed(), $this->branchUser(['savings:view', 'reports:view'])] as $user) {
            foreach (['next_month', 'this_month', 'last_month', 'next_quarter', 'this_year', 'tomorrow'] as $key) {
                foreach ([null, $this->branch, $this->far] as $branch) {
                    if ($branch?->is($this->far) && ! $user->can('branches:view_all')) {
                        continue;
                    }

                    $period = LindaPeriod::named($key, true);
                    $report = $this->actingAs($user)->getJson(self::REPORT.'?'.http_build_query(array_filter([
                        'date_from' => $period->from->toDateString(), 'date_to' => $period->to->toDateString(), 'branch_id' => $branch?->id, 'per_page' => 100,
                    ])))->assertOk()->json();
                    $reply = $this->maturities($user, $period, $branch?->name);

                    $this->assertEquals([
                        'Listed' => $report['totals']['listed_count'],
                        'Still owed' => $report['totals']['count'],
                        'Principal' => (float) $report['totals']['total_principal'],
                        'Net Interest' => (float) $report['totals']['total_net_interest'],
                        'Due at Maturity' => (float) $report['totals']['total_maturity_amount'],
                        'To Pay Out' => (float) $report['totals']['payout_amount'],
                    ], $this->stats($reply), "{$key} {$branch?->name}");
                    $this->assertSame(array_column($report['data'], 'certificate_number'), $this->listed($reply));
                    $compared += $report['totals']['listed_count'];
                }
            }
        }

        $this->assertGreaterThan(30, $compared);
    }

    public function test_with_no_period_it_covers_this_month_to_its_end_as_the_report_opens(): void
    {
        $this->placements();
        $user = $this->allowed();
        $report = $this->actingAs($user)->getJson(self::REPORT)->assertOk()->json();

        $this->assertSame(1, $report['totals']['listed_count']);
        $this->assertSame(1, $this->stats($this->maturities($user))['Listed']);
        $this->assertStringStartsWith('From November 1 to 30, 2026, 1 time deposit matures', $this->chat($user, 'Which time deposits are maturing?')['answer']);
    }

    public function test_when_some_are_settled_it_says_which_count_the_amounts_cover(): void
    {
        $this->placements();
        $user = $this->allowed();
        $period = LindaPeriod::named('last_month');

        $this->assertSame(
            'From October 1 to 31, 2026, 3 time deposits matured for Main Branch. 1 is still owed, and the amounts count only that one: '
            .'₱10,100.00 due at maturity, ₱10,000.00 principal and ₱100.00 net interest. To pay out: ₱10,100.00. '
            .'They are listed below, earliest maturity first.',
            $this->maturities($user, $period, 'Main')->answer,
        );
        $this->assertSame(
            'From October 1 to 31, 2026, 1 time deposit matured for Far Branch. None is still owed: all are already settled. It is listed below.',
            $this->maturities($user, $period, 'Far')->answer,
        );
    }

    public function test_an_empty_period_and_savings_not_set_up_say_so_in_words(): void
    {
        $user = $this->allowed();
        $reply = $this->maturities($user, LindaPeriod::named('next_month', true), 'Far');

        $this->assertSame('No time deposits mature from December 1 to 31, 2026 for Far Branch.', $reply->answer);
        $this->assertSame([], $this->listed($reply));

        $this->product->delete();
        SavingsProduct::query()->delete();
        $reply = $this->maturities($user);
        $this->assertSame([W::savingsNotSetUp(), 'not_yet', []], [$reply->answer, $reply->outcome, $reply->blocks]);
    }

    public function test_a_long_list_stops_at_the_limit_and_says_so(): void
    {
        $this->placements();
        config()->set('linda.list_max', 2);
        $reply = $this->maturities($this->allowed(), LindaPeriod::named('next_month', true));

        $this->assertStringEndsWith('The first 2 to mature are listed below; open Time Deposit Maturities for the rest.', $reply->answer);
        $this->assertCount(2, $this->listed($reply));
        $this->assertCount(2, $reply->memberIds);
        $this->assertSame(3, $this->stats($reply)['Listed']);
    }

    public function test_a_row_shows_the_placement_as_the_report_does(): void
    {
        $deposit = $this->place($this->branch, '2026-12-05', status: 'active', first: 'Berta');
        $reply = $this->maturities($this->allowed(), LindaPeriod::named('next_month', true));
        $row = $reply->blocks[1]['items'][0];

        $this->assertSame($deposit->certificate_number, $row['title']);
        $this->assertSame($deposit->borrower->full_name.' ('.$deposit->borrower->borrower_code.')', $row['subtitle']);
        $this->assertSame(
            ['Maturity' => '2026-12-05', 'Principal' => 10000.0, 'Due at Maturity' => 10100.0, 'Status' => 'Active'],
            array_column($row['fields'], 'value', 'label'),
        );
        $this->assertSame('/savings/time-deposits/'.$deposit->id, $row['url']);
    }

    public function test_it_links_the_reports_page_on_the_same_dates_and_branch(): void
    {
        $user = $this->allowed();
        $url = '/reports/time_deposit_maturities?from=2026-12-01&to=2026-12-31';

        $this->assertSame([['label' => 'Open Time Deposit Maturities', 'url' => $url]], $this->chat($user, self::ASKED)['links']);
        $this->assertSame([$url.'&branch='.$this->far->id], array_column($this->chat($user, 'Time deposits maturing in Far branch next month')['links'], 'url'));
    }

    public function test_every_seeded_role_is_answered_or_refused_as_the_report_is(): void
    {
        $seen = [];

        foreach (Role::query()->where('guard_name', 'web')->get() as $role) {
            $user = User::factory()->inBranches($this->branch)->create();
            $user->assignRole($role);
            $status = $this->actingAs($user->fresh())->getJson(self::REPORT)->status();
            $outcome = $this->maturities($user->fresh())->outcome;

            $this->assertSame([200 => 'answered', 403 => 'denied'][$status] ?? "status {$status}", $outcome, $role->name);
            $seen[$outcome] = true;
        }

        $this->assertEqualsCanonicalizing(['answered', 'denied'], array_keys($seen));
    }

    public function test_a_user_missing_one_permission_is_refused_on_both_paths(): void
    {
        $this->placements();

        foreach (['reports:view', 'savings:view'] as $held) {
            foreach ([self::ASKED, self::FOR_THE_MODEL] as $question) {
                $data = $this->chat($this->headOffice([$held, 'linda:use']), $question);
                $this->assertSame([W::denied('time deposit maturities'), [], []], [$data['answer'], $data['blocks'], $data['links']]);
            }
        }
    }

    public function test_a_branch_user_never_reads_another_branch(): void
    {
        $this->placements();
        $user = $this->branchUser(['savings:view', 'reports:view']);

        $this->assertSame(W::branchNotFound('Far'), $this->assistantReply($user, 'Which time deposits are maturing in Far branch next month?')['answer']);
        $this->assertStringContainsString('2 time deposits mature for '.$this->branch->name, $this->assistantReply($user, self::ASKED)['answer']);
    }

    public function test_a_hidden_savings_menu_turns_it_off_before_the_model(): void
    {
        app(MenuVisibility::class)->save(['savings'], $this->admin);

        foreach ([self::ASKED, self::FOR_THE_MODEL] as $question) {
            $data = $this->chat($this->allowed(), $question);
            $this->assertSame([W::turnedOff(), [], []], [$data['answer'], $data['blocks'], $data['links']]);
        }

        $this->assertSame([], $this->fake->requests);
    }

    public function test_a_failed_read_gives_the_polite_error_and_no_figure(): void
    {
        $this->mock(SavingsReports::class)->shouldReceive('maturityTotals')->andThrow(new \RuntimeException('read failed'));

        $response = $this->actingAs($this->allowed())->postJson(self::URL, ['message' => self::ASKED, 'history' => []])->assertStatus(503);

        $this->assertStringNotContainsString('₱', $response->getContent());
        $this->assertStringNotContainsString('read failed', $response->getContent());
        $this->assertSame('data_unavailable', LindaQuestion::query()->latest('id')->value('error_code'));
    }

    public function test_the_provider_gets_the_question_and_topics_and_nothing_from_a_record(): void
    {
        $this->placements();
        $user = $this->allowed();
        $first = $this->chat($user, self::ASKED);

        $this->chat($user, self::FOR_THE_MODEL, [
            ['role' => 'user', 'content' => self::ASKED],
            ['role' => 'assistant', 'content' => $first['answer'].' '.$first['blocks'][1]['items'][0]['title'].' '.$first['blocks'][1]['items'][0]['subtitle'], 'intent' => 'savings_maturities'],
        ]);

        $this->assertCount(1, $this->fake->requests);
        $request = $this->fake->requests[0];
        $this->assertSame([self::FOR_THE_MODEL, ['savings_maturities']], [$request->question, $request->topics]);

        $sent = LindaPrompt::system().LindaPrompt::userMessage($request->question, $request->topics).json_encode(LindaPrompt::schema());
        foreach (['Halimbawa', 'TD-2026-', 'BRW-', '10,000', '30,300', '10100', $this->far->name] as $private) {
            $this->assertStringNotContainsString($private, $sent);
        }
    }

    public function test_dates_are_read_as_coming_or_past_and_a_past_month_with_no_year_is_asked_back(): void
    {
        $this->placements();
        $user = $this->allowed();

        $this->assertStringStartsWith('From November 17, 2026 to March 31, 2027, 5 time deposits mature', $this->chat($user, 'Which time deposits mature by March?')['answer']);
        $this->assertStringStartsWith('From October 1 to 31, 2026, 4 time deposits matured', $this->chat($user, 'Which time deposits matured in October 2026?')['answer']);
        $this->assertSame(W::unclearPeriod(), $this->chat($user, 'Which time deposits matured in October?')['answer']);
        $this->assertSame(W::periodRefused(LindaPeriod::REFUSED_TOO_FAR), $this->chat($user, 'Which time deposits are maturing in December 2030?')['answer']);
    }

    public function test_with_the_pack_off_the_question_never_reaches_it(): void
    {
        $this->placements();
        config()->set('linda.packs', []);
        $user = $this->allowed();

        $this->assertNotSame('savings_maturities', $this->chat($user, self::ASKED)['intent']);
        $this->assertSame('savings_summary', $this->chat($user, 'How many time deposits mature this month?')['intent']);
        $this->assertSame('unsupported_question', $this->maturities($user)->intent);
    }
}
