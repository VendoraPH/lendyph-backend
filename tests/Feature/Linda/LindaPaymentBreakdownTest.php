<?php

namespace Tests\Feature\Linda;

use App\Models\LindaQuestion;
use App\Models\Loan;
use App\Models\Repayment;
use App\Models\Role;
use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\Linda\Answers\PaymentBreakdownAnswer;
use App\Services\Linda\LindaAnswerer;
use App\Services\Linda\LindaFacts;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Model\FakeModel;
use App\Services\Linda\Tools\LindaToolRegistry;
use App\Services\MenuVisibility\MenuVisibility;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The payments pack's tool against its screen, Payment History
 * (GET /api/repayments): the total, its parts by date and by method, and who
 * recorded the latest payment, for the same user on the same payments.
 */
class LindaPaymentBreakdownTest extends LindaTopicTestCase
{
    private const URL = '/api/linda/chat';

    private const TOTAL = 'Pila ang total collections karong bulana?';

    private const RECORDER = 'Who recorded the most recent payment?';

    /** Words the matcher doesn't know, so only the model path can read it. */
    private const FOR_THE_MODEL = 'Kindly chart the collections by method this month';

    private FakeModel $fake;

    private Loan $main;

    private Loan $other;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-17 10:00:00');
        config()->set(['linda.enabled' => true, 'linda.driver' => 'fake', 'linda.model' => 'claude-haiku-5-5', 'linda.monthly_cap' => '1000.00', 'linda.usd_to_php' => '62.00', 'linda.packs' => ['payments']]);
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);

        $this->cashier = User::factory()->create(['first_name' => 'Zenaida', 'last_name' => 'Quimbo']);
        $this->main = $this->releaseTo($this->member($this->branch, 'Ana', 'Cruz'));
        $this->other = $this->releaseTo($this->member($this->far, 'Ben', 'Reyes'));

        // Amounts whose sum drifts in floats, over three days, two branches and three methods.
        $this->paid($this->main, '2026-11-03', '1000.10', 'cash');
        $this->paid($this->main, '2026-11-03', '200.20', 'gcash');
        $this->paid($this->main, '2026-11-10', '0.70', 'cash');
        $this->paid($this->other, '2026-11-10', '333.33', 'bank_transfer', $this->cashier);
        $this->paid($this->main, '2026-10-20', '75.00', 'cash');
        // Voided, and the newest: in the list, never in the total.
        $this->paid($this->main, '2026-11-12', '999.99', 'maya', $this->cashier, ['status' => 'voided']);
    }

    /** @param  array<string, mixed>  $extra */
    private function paid(Loan $loan, string $date, string $amount, string $method, ?User $by = null, array $extra = []): Repayment
    {
        return Repayment::factory()->create([
            'loan_id' => $loan->id, 'payment_date' => $date, 'amount_paid' => $amount, 'method' => $method,
            'received_by' => ($by ?? $this->admin)->id, 'insurance_applied' => 0, 'principal_applied' => $amount,
            'interest_applied' => 0, 'penalty_applied' => 0, 'status' => 'posted', ...$extra,
        ]);
    }

    private function asker(): User
    {
        return $this->headOffice(['payments:view', 'reports:view', 'linda:use']);
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return array<string, mixed>
     */
    private function chat(User $user, string $message, array $history = []): array
    {
        return $this->actingAs($user)->postJson(self::URL, ['message' => $message, 'history' => $history])->assertOk()->json('data');
    }

    /** @return list<array<string, mixed>> the conversation after the total was asked */
    private function afterTotal(string $question = self::TOTAL): array
    {
        return [['role' => 'user', 'content' => $question], ['role' => 'assistant', 'content' => '', 'intent' => 'payment_breakdown']];
    }

    /**
     * The Payment History screen's own answer for $user.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function screen(User $user, array $filters = []): array
    {
        return $this->actingAs($user)->getJson('/api/repayments?'.http_build_query(['per_page' => 100, ...$filters]))->assertOk()->json();
    }

    /**
     * @param  array<string, mixed>  $data  a reply as sent
     * @return array<string, array{amount: int, payments: int}> each part in centavos, by its title
     */
    private function parts(array $data): array
    {
        $list = array_column($data['blocks'], null, 'type')['list']['items'];

        return array_map(function (array $item): array {
            $fields = array_column($item['fields'], 'value', 'label');

            return ['amount' => Money::toCentavos((float) $fields['Amount']), 'payments' => $fields['Payments']];
        }, array_column($list, null, 'title'));
    }

    public function test_the_total_is_payment_historys_and_offers_the_two_ways_to_split_it(): void
    {
        $user = $this->asker();
        $data = $this->chat($user, self::TOTAL);
        $screen = $this->screen($user, ['status' => 'posted', 'date_from' => '2026-11-01', 'date_to' => '2026-11-17']);

        $this->assertSame('payment_breakdown', $data['intent']);
        $this->assertSame(
            '₱1,534.33 was collected from November 1 to 17, 2026 across all branches, from 4 payments. Would you like to see it by date or by method?',
            $data['answer'],
        );
        $stats = array_column($data['blocks'][0]['items'], 'value', 'label');
        $this->assertEquals($screen['meta']['totals']['collected'], $stats['Total Collected']);
        $this->assertSame($screen['meta']['total'], $stats['Payments']);
        $this->assertSame(['/payments/history', '/reports/repayments_list?from=2026-11-01&to=2026-11-17'], array_column($data['links'], 'url'));
        $this->assertSame([], $this->fake->requests);
    }

    public function test_the_parts_add_up_to_the_screens_total_and_the_existing_collection_answers(): void
    {
        $period = LindaPeriod::parse('November 1 to 17, 2026');
        $dates = ['date_from' => '2026-11-01', 'date_to' => '2026-11-17'];
        $permissions = ['payments:view', 'reports:view'];
        $askers = [
            [$this->headOffice($permissions), null, 153433],
            [$this->headOffice($permissions), 'Far', 33333],
            [$this->branchUser($permissions), null, 120100],
            [$this->userWith($permissions, $this->branch, $this->far), 'Main', 120100],
        ];

        foreach ($askers as $at => [$user, $branch, $expected]) {
            $rows = collect($this->screen($user, ['status' => 'posted', ...$dates])['data'])
                ->when($branch !== null, fn ($rows) => $rows->where('loan_id', $branch === 'Far' ? $this->other->id : $this->main->id));

            foreach (['date' => 'payment_date', 'method' => 'method'] as $choice => $column) {
                $reply = $this->askSplit($user, $period, $branch, $choice);
                $parts = $this->parts($reply);
                $total = Money::toCentavos((float) array_column($reply['blocks'][0]['items'], 'value', 'label')['Total Collected']);

                $this->assertSame([$expected, $expected], [$total, Money::sum(array_column($parts, 'amount'))], "asker {$at} by {$choice}");

                // Each part is that date's or method's own payments on the screen.
                $this->assertEquals(
                    $rows->groupBy($column)->mapWithKeys(fn ($rows, string $key) => [
                        $choice === 'date' ? LindaWording::date($key) : LindaWording::paymentMethod($key) => ['amount' => $rows->sum(fn ($row) => Money::toCentavos((float) $row['amount_paid'])), 'payments' => $rows->count()],
                    ])->all(),
                    $parts,
                    "asker {$at} by {$choice}",
                );
            }

            $this->assertSame($expected, Money::toCentavos($this->stats($this->ask($user, LindaIntent::CollectionSummary, $period, $branch))['Total Received']));
            $this->assertSame($expected, Money::toCentavos($this->stats($this->ask($user, LindaIntent::CollectionDetails, $period, $branch))['Total Collected']));

            if ($branch === null) {
                $this->assertSame($expected, Money::toCentavos((float) $this->screen($user, $dates)['meta']['totals']['collected']));
            }
        }
    }

    /** @return array<string, mixed> */
    private function askSplit(User $user, LindaPeriod $period, ?string $branch, ?string $choice): array
    {
        return app(LindaAnswerer::class)->answer($user, LindaIntent::PaymentBreakdown, $period, $branch, null, $choice)->toArray();
    }

    public function test_insurance_premium_explains_the_gap_to_the_daily_collection_figure(): void
    {
        $this->paid($this->main, '2026-11-11', '600.00', 'cash', null, ['insurance_applied' => '500.00', 'principal_applied' => '100.00']);
        $user = $this->asker();
        $data = $this->chat($user, self::TOTAL);
        $stats = array_column($data['blocks'][0]['items'], 'value', 'label');
        $totals = $this->screen($user, ['date_from' => '2026-11-01', 'date_to' => '2026-11-17'])['meta']['totals'];
        $received = $this->stats($this->ask($user, LindaIntent::CollectionSummary, LindaPeriod::named('this_month')))['Total Received'];

        $this->assertStringContainsString('It includes ₱500.00 of insurance premium, which the Daily Collection Report leaves out.', $data['answer']);
        $this->assertEquals([$totals['collected'], $totals['total_insurance_applied']], [$stats['Total Collected'], $stats['Insurance Premium Collected']]);
        $this->assertSame(Money::toCentavos($stats['Total Collected']), Money::toCentavos($received) + 50000);
    }

    public function test_by_date_and_by_method_follow_the_total_in_the_same_period_and_branch(): void
    {
        $user = $this->asker();

        $byDate = $this->chat($user, 'by date', $this->afterTotal());
        $this->assertSame(['November 10, 2026', 'November 3, 2026'], array_keys($this->parts($byDate)));
        $this->assertStringContainsString('It is split by date below.', $byDate['answer']);

        $byMethod = $this->chat($user, 'by method', $this->afterTotal('Pila ang total collections sa Main niaging bulan?'));
        $this->assertSame(['Cash' => ['amount' => 7500, 'payments' => 1]], $this->parts($byMethod));
        $this->assertStringContainsString('from October 1 to 31, 2026 for Main Branch, from 1 payment.', $byMethod['answer']);
        $this->assertSame([], $this->fake->requests);
    }

    public function test_a_longer_period_is_split_by_month_then_by_year(): void
    {
        $user = $this->headOffice(['payments:view']);

        foreach ([['this_year', ['November 2026', 'October 2026'], 'by month'], [null, ['2026'], 'by year']] as [$key, $titles, $words]) {
            $period = $key === null ? LindaPeriod::parse('January 1, 2025 to November 17, 2026') : LindaPeriod::named($key);
            $reply = $this->askSplit($user, $period, null, 'date');
            $this->assertSame($titles, array_map(strval(...), array_keys($this->parts($reply))));
            $this->assertSame(160933, Money::sum(array_column($this->parts($reply), 'amount')));
            $this->assertStringContainsString("It is split {$words} below.", $reply['answer']);
        }
    }

    public function test_the_recorder_is_the_one_payment_history_shows_that_user_first(): void
    {
        $head = $this->asker();
        $data = $this->chat($head, self::RECORDER);
        $first = $this->screen($head)['data'][0];

        // The newest payment is voided, and Payment History lists it first.
        $this->assertSame('voided', $first['status']);
        $this->assertSame('Zenaida Quimbo', $first['collected_by']);
        $this->assertSame($first['collected_by'].' recorded the most recent payment across all branches, dated November 12, 2026. That payment has been voided.', $data['answer']);
        $item = $data['blocks'][0]['items'][0];
        $this->assertSame([$first['receipt_number'], '/payments/'.$first['id']], [$item['title'], $item['url']]);
        $this->assertSame(
            ['Recorded By' => $first['collected_by'], 'Amount' => 999.99, 'Date' => '2026-11-12', 'Method' => 'Maya', 'Status' => 'Voided'],
            array_column($item['fields'], 'value', 'label'),
        );

        // Two payments on one day: the later row wins, as on the screen.
        $late = User::factory()->create(['first_name' => 'Late', 'last_name' => 'Entry']);
        $this->paid($this->main, '2026-11-12', '10.00', 'cash', $late);
        // One recorded after them but dated earlier is not the most recent.
        $this->paid($this->main, '2026-11-01', '10.00', 'cash');
        $this->assertSame('Late Entry', $this->screen($head)['data'][0]['collected_by']);
        $this->assertSame('Late Entry recorded the most recent payment across all branches, dated November 12, 2026.', $this->chat($head, self::RECORDER)['answer']);
    }

    public function test_a_user_limited_to_a_branch_never_learns_another_branchs_recorder(): void
    {
        $this->paid($this->other, '2026-11-16', '50.00', 'cash', User::factory()->create(['first_name' => 'Far', 'last_name' => 'Recorder']));
        $user = $this->branchUser(['payments:view']);
        $reply = $this->assistantReply($user, self::RECORDER);

        $this->assertStringStartsWith($this->screen($user)['data'][0]['collected_by'].' recorded the most recent payment for Main Branch,', $reply['answer']);
        $this->assertStringNotContainsString('Far Recorder', json_encode($reply));
        $this->assertStringContainsString('is not among your branches', $this->assistantReply($user, 'Who recorded the most recent payment in Far branch?')['answer']);
    }

    public function test_every_seeded_role_is_answered_exactly_when_the_screen_opens(): void
    {
        $opened = [];

        foreach (Role::query()->pluck('name') as $role) {
            $user = User::factory()->inBranches($this->branch)->create();
            $user->assignRole($role);
            $screen = $this->actingAs($user)->getJson('/api/repayments?date_from=2026-11-01&date_to=2026-11-17');
            $reply = $this->ask($user, LindaIntent::PaymentBreakdown, LindaPeriod::named('this_month'));

            $this->assertSame($screen->status() === 200 ? 'answered' : 'denied', $reply->outcome, $role);
            $opened[$screen->status()][] = $role;

            if ($screen->status() === 200) {
                $this->assertEquals($screen->json('meta.totals.collected'), $this->stats($reply)['Total Collected'], $role);
            }
        }

        $this->assertEqualsCanonicalizing([200, 403], array_keys($opened));
    }

    public function test_nothing_about_a_payment_reaches_the_provider_or_the_log(): void
    {
        $user = $this->asker();
        $receipt = $this->screen($user)['data'][0]['receipt_number'];
        $history = [['role' => 'user', 'content' => self::RECORDER], ['role' => 'assistant', 'content' => "Zenaida Quimbo {$receipt} ₱999.99", 'intent' => 'payment_breakdown']];

        $this->chat($user, self::RECORDER);
        $this->assertSame([], $this->fake->requests);
        $this->assertSame('payment_breakdown', $this->chat($user, self::FOR_THE_MODEL, $history)['intent']);
        $this->assertCount(1, $this->fake->requests);

        $kept = serialize($this->fake->requests).LindaQuestion::query()->get()->toJson();
        foreach (['Zenaida', 'Quimbo', $receipt, '999.99', '1534.33', '1,534.33', 'Ana', $this->main->borrower->borrower_code] as $private) {
            $this->assertStringNotContainsString($private, $kept);
        }

        $log = LindaQuestion::query()->oldest('id')->firstOrFail();
        $this->assertSame(['payment_breakdown', 'PaymentBreakdownAnswer', 'answered', [$this->main->id], null], [$log->intent, $log->answer_function, $log->outcome, $log->loan_ids, $log->member_ids]);
    }

    public function test_an_empty_period_says_so_and_a_failed_read_is_never_a_zero(): void
    {
        $user = $this->asker();
        $this->assertSame('No payments were recorded from September 1 to 30, 2026 across all branches.', $this->chat($user, 'Pila ang total collections sa Setyembre 2026?')['answer']);
        $this->assertSame('No payments were recorded from September 1 to 30, 2026 across all branches.', $this->chat($user, 'Who recorded the most recent payment in September 2026?')['answer']);

        $this->beforeTheSum(fn () => throw new RuntimeException('The database is away.'));
        $response = $this->actingAs($user)->postJson(self::URL, ['message' => 'collections by method this month'])
            ->assertStatus(503)->assertJsonPath('error_code', 'data_unavailable');
        $this->assertStringNotContainsString('₱', $response->getContent());
    }

    /** Run $then once, just before the answer sums the payments. */
    private function beforeTheSum(\Closure $then): void
    {
        $done = false;
        DB::beforeExecuting(function (string $query) use (&$done, $then): void {
            if (! $done && str_contains($query, 'group by') && str_contains($query, 'repayments')) {
                $done = true;
                $then();
            }
        });
    }

    public function test_a_payment_saved_while_the_answer_is_read_is_in_the_total_and_its_part(): void
    {
        $user = $this->asker();
        $this->beforeTheSum(fn () => $this->paid($this->main, '2026-11-11', '50.05', 'maya'));

        $data = $this->chat($user, 'collections by method this month');
        $screen = $this->screen($user, ['status' => 'posted', 'date_from' => '2026-11-01', 'date_to' => '2026-11-17']);
        $stats = array_column($data['blocks'][0]['items'], 'value', 'label');

        $this->assertSame(['amount' => 5005, 'payments' => 1], $this->parts($data)['Maya']);
        $this->assertEquals([1584.38, 5], [$stats['Total Collected'], $stats['Payments']]);
        $this->assertEquals([$screen['meta']['totals']['collected'], $screen['meta']['total']], [$stats['Total Collected'], $stats['Payments']]);
        $this->assertSame([158438, 5], [Money::sum(array_column($this->parts($data), 'amount')), array_sum(array_column($this->parts($data), 'payments'))]);
    }

    public function test_the_first_and_last_days_of_a_period_count(): void
    {
        $user = $this->headOffice(['payments:view']);

        foreach (['November 3 to 10, 2026' => [153433, 4], 'November 4 to 10, 2026' => [33403, 2], 'November 3 to 9, 2026' => [120030, 2]] as $words => [$centavos, $payments]) {
            $period = LindaPeriod::parse($words);
            $totals = $this->screen($user, ['status' => 'posted', 'date_from' => $period->from->toDateString(), 'date_to' => $period->to->toDateString()])['meta'];
            $stats = $this->stats($this->ask($user, LindaIntent::PaymentBreakdown, $period));

            $this->assertSame([$centavos, $payments], [Money::toCentavos($stats['Total Collected']), $stats['Payments']], $words);
            $this->assertEquals([$totals['totals']['collected'], $totals['total']], [$stats['Total Collected'], $stats['Payments']], $words);
        }

        $recorder = fn (string $words): string => app(LindaAnswerer::class)->answer($user, LindaIntent::PaymentBreakdown, LindaPeriod::parse($words), null, null, 'latest')->answer;
        $this->assertStringContainsString('dated November 12, 2026.', $recorder('November 1 to 12, 2026'));
        $this->assertStringContainsString('dated November 10, 2026.', $recorder('November 1 to 11, 2026'));
    }

    public function test_days_are_listed_up_to_31_and_months_up_to_366(): void
    {
        $user = $this->headOffice(['payments:view']);

        foreach ([
            'October 18 to November 17, 2026' => 'date',
            'October 17 to November 17, 2026' => 'month',
            'November 17, 2025 to November 17, 2026' => 'month',
            'November 16, 2025 to November 17, 2026' => 'year',
        ] as $words => $split) {
            $this->assertStringEndsWith("It is split by {$split} below.", $this->askSplit($user, LindaPeriod::parse($words), null, 'date')['answer'], $words);
        }
    }

    public function test_methods_are_listed_from_the_largest_amount(): void
    {
        $reply = $this->askSplit($this->headOffice(['payments:view']), LindaPeriod::named('this_month'), null, 'method');

        $this->assertSame(['Cash', 'Bank Transfer', 'GCash'], array_keys($this->parts($reply)));
    }

    public function test_a_recorder_with_no_name_is_said_in_words(): void
    {
        $this->cashier->update(['first_name' => '', 'last_name' => '']);
        $data = $this->chat($this->asker(), self::RECORDER);

        $this->assertSame('The most recent payment across all branches, dated November 12, 2026, doesn\'t show who recorded it. That payment has been voided.', $data['answer']);
        $this->assertSame('—', array_column($data['blocks'][0]['items'][0]['fields'], 'value', 'label')['Recorded By']);
    }

    /** An open question's facts go to the AI provider, so this topic's figures must never be among them. */
    public function test_an_open_question_never_reads_this_topic(): void
    {
        $this->assertFalse(PaymentBreakdownAnswer::tool()->inOpenQuestions);
        $this->assertNotContains(LindaIntent::PaymentBreakdown, LindaToolRegistry::openQuestionTopics());

        $facts = app(LindaFacts::class)->build($this->asker(), LindaPeriod::named('this_month'), null, [LindaIntent::PaymentBreakdown])['facts'];
        $this->assertNotContains('payment_breakdown', array_column($facts['topics'], 'topic'));
    }

    public function test_the_payment_history_link_needs_the_screens_permission(): void
    {
        $this->assertSame([], LindaLinks::for($this->headOffice(['reports:view', 'loans:view']), 'payment_history'));
        $this->assertSame([['label' => 'Open Payment History', 'url' => '/payments/history']], LindaLinks::for($this->headOffice(['payments:view']), 'payment_history'));
    }

    public function test_a_hidden_payments_menu_turns_it_off(): void
    {
        app(MenuVisibility::class)->save(['payments'], $this->admin);

        foreach ([self::TOTAL, self::RECORDER, self::FOR_THE_MODEL] as $question) {
            $data = $this->chat($this->asker(), $question);
            $this->assertSame([LindaWording::turnedOff(), [], []], [$data['answer'], $data['blocks'], $data['links']]);
        }

        $this->assertSame([], $this->fake->requests);
    }

    /** @return array<string, array{string, string}> */
    public static function olderTopicsQuestions(): array
    {
        return [
            'branches, Bisaya' => ['Pila ang total collections matag branch karong bulana?', 'branch_performance'],
            'branches, Tagalog' => ['Magkano ang total collections bawat branch ngayong buwan?', 'branch_performance'],
            'officers, Bisaya' => ['Pila ang total collections matag officer karong bulana?', 'officer_performance'],
            'officers, Tagalog' => ['Magkano ang total collection ng bawat collector ngayong buwan?', 'officer_performance'],
            'collection rate' => ['Pila ang total collection rate karong bulana?', 'collection_efficiency'],
            'best branch per day' => ['Which branch has the highest collections per day this month?', 'branch_performance'],
        ];
    }

    #[DataProvider('olderTopicsQuestions')]
    public function test_an_older_topics_question_keeps_its_answer_with_the_ai_off(string $question, string $topic): void
    {
        config()->set('linda.driver', 'none');
        $user = $this->asker();

        foreach ([[], ['payments']] as $hidden) {
            app(MenuVisibility::class)->save($hidden, $this->admin);

            config()->set('linda.packs', []);
            $before = $this->chat($user, $question);
            config()->set('linda.packs', ['payments']);
            $after = $this->chat($user, $question);

            $this->assertSame($topic, $before['intent']);
            $this->assertNotSame(LindaWording::turnedOff(), $before['answer']);
            $this->assertSame([$before['intent'], $before['answer'], $before['blocks']], [$after['intent'], $after['answer'], $after['blocks']]);
        }
    }

    /** The collection questions the pack moves from the older answer, and the English one it leaves there. */
    public function test_which_collection_questions_move_with_the_pack_on(): void
    {
        $user = $this->asker();

        foreach ([
            self::TOTAL => 'payment_breakdown',
            'Magkano ang total collections ngayong buwan?' => 'payment_breakdown',
            'Collections by day this month' => 'payment_breakdown',
            'How much are the total collections this month?' => 'collection_summary',
        ] as $question => $topic) {
            config()->set('linda.packs', []);
            $this->assertSame('collection_summary', $this->chat($user, $question)['intent'], $question);
            config()->set('linda.packs', ['payments']);
            $this->assertSame($topic, $this->chat($user, $question)['intent'], $question);
        }

        $this->assertSame([], $this->fake->requests);
    }

    public function test_with_the_pack_off_each_question_is_answered_as_today(): void
    {
        config()->set('linda.packs', []);
        $user = $this->asker();

        $total = $this->chat($user, self::TOTAL);
        $this->assertSame('collection_summary', $total['intent']);
        $this->assertStringStartsWith('From November 1 to 17, 2026, we received ₱1,534.33 from 4 payments', $total['answer']);
        $this->assertSame([], $this->fake->requests);

        $this->assertStringNotContainsString('Zenaida', json_encode($this->chat($user, self::RECORDER)));
        $this->assertNotSame('payment_breakdown', $this->chat($user, 'Breakdown of collections by payment method this week')['intent']);
    }
}
