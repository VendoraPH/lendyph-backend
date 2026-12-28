<?php

namespace Tests\Feature\Linda;

use App\Models\Borrower;
use App\Models\Branch;
use App\Models\LindaQuestion;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Model\FakeModel;
use App\Services\Linda\Tools\LindaToolRegistry;
use App\Services\LoanStatusCounts;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\ReportService;
use RuntimeException;

/**
 * "How many loan applications are waiting for approval?" against the Loans
 * screen's own counts (GET /loans `meta.stats`), and "How many borrowers does
 * that cover?" against the loans of the total before it.
 */
class LindaLoanApplicationsAnswerTest extends LindaTopicTestCase
{
    private const URL = '/api/linda/chat';

    private const ASKED = 'How many loan applications are waiting for approval?';

    /** The owner's own words; the free matcher can't read them. */
    private const OUTSTANDING = 'How much is our total outstanding loan balance?';

    private const COVERS = 'How many borrowers does that cover?';

    private FakeModel $fake;

    private Borrower $ana;

    private Borrower $ben;

    private Borrower $far1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-17 10:00:00');
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'fake');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        config()->set('linda.packs', ['loans']);
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);

        // "Far" is an ordinary word to the free matcher ("so far").
        $this->far->update(['name' => 'Riverside Branch']);
        $this->ana = $this->member($this->branch, 'Ana', 'Alcantarilla');
        $this->ben = $this->member($this->branch, 'Ben', 'Bustamantillo');
        $this->far1 = $this->member($this->far, 'Fe', 'Fortunatillo');
        $product = LoanProduct::factory()->create();

        // Ana holds two loans of most kinds, so people and loans never count alike.
        foreach ([
            [$this->ana, ['for_review', 'for_review', 'approved', 'approved', 'rejected', 'rejected', 'rejected', 'released', 'ongoing', 'completed']],
            [$this->ben, ['for_review', 'draft', 'defaulted', 'restructured', 'void']],
            [$this->far1, ['for_review', 'approved', 'ongoing', 'ongoing']],
        ] as [$borrower, $statuses]) {
            foreach ($statuses as $status) {
                Loan::factory()->create(['borrower_id' => $borrower->id, 'branch_id' => $borrower->branch_id, 'loan_product_id' => $product->id, 'created_by' => $this->admin->id, 'status' => $status]);
            }
        }
    }

    /**
     * @param  list<array{string, string}>  $earlier  question and topic, oldest first
     * @return array<string, mixed>
     */
    private function chat(User $user, string $message, array $earlier = []): array
    {
        $history = [];
        foreach ($earlier as [$question, $intent]) {
            array_push($history, ['role' => 'user', 'content' => $question], ['role' => 'assistant', 'content' => '', 'intent' => $intent]);
        }

        return $this->actingAs($user)->postJson(self::URL, ['message' => $message, 'history' => $history])->assertOk()->json('data');
    }

    private function officer(): User
    {
        return $this->headOffice(['loans:view', 'linda:use']);
    }

    /** @return array<string, int> what the Loans screen shows this user */
    private function screen(User $user, ?Branch $branch = null): array
    {
        return $this->actingAs($user)->getJson('/api/loans'.($branch === null ? '' : "?branch_id={$branch->id}"))->assertOk()->json('meta.stats');
    }

    /** @param  array<string, mixed>  $data */
    private function assertScreenFigures(array $data, array $screen): void
    {
        $this->assertSame(
            ['For Approval' => $screen['for_review'], 'Draft' => $screen['draft'], 'Approved' => $screen['approved'], 'Rejected' => $screen['rejected']],
            array_column($data['blocks'][0]['items'], 'value', 'label'),
        );
    }

    public function test_it_gives_the_loans_screens_own_counts_for_the_same_user_and_branch(): void
    {
        $user = $this->officer();
        $data = $this->chat($user, self::ASKED);

        $this->assertSame('loan_applications', $data['intent']);
        $this->assertSame(
            'As of today, November 17, 2026, 4 loan applications from 3 members are waiting for approval across all branches. '
            .'This is every loan under For Approval on the Loans screen, whoever approves it next.',
            $data['answer'],
        );
        $this->assertSame(4, $this->screen($user)['for_review']);
        $this->assertScreenFigures($data, $this->screen($user));
        $this->assertSame([['label' => 'Open For Approval', 'url' => '/loans?tab=for_review']], $data['links']);

        foreach ([[$this->branch, 'Main', '3 loan applications from 2 members are'], [$this->far, 'Riverside', '1 loan application from 1 member is']] as [$branch, $name, $words]) {
            $data = $this->chat($user, "How many loan applications are waiting for approval in {$name} branch?");
            $this->assertStringContainsString("{$words} waiting for approval for {$branch->name}.", $data['answer']);
            $this->assertScreenFigures($data, $this->screen($user, $branch));
        }

        $this->assertSame([], $this->fake->requests);
        $log = LindaQuestion::query()->oldest('id')->firstOrFail();
        $this->assertSame(['matcher', 'answered', 'LoanApplicationsAnswer'], [$log->source, $log->outcome, $log->answer_function]);
    }

    public function test_a_user_limited_to_a_branch_gets_only_its_loans(): void
    {
        $user = $this->branchUser(['loans:view', 'linda:use']);

        $this->assertScreenFigures($this->assistantReply($user, self::ASKED), $this->screen($user));
        $this->assertSame(3, $this->screen($user)['for_review']);

        $far = $this->assistantReply($user, 'How many loan applications are waiting for approval in Riverside branch?');
        $this->assertSame([], $far['blocks']);
        $this->assertStringContainsString('not among your branches', $far['answer']);

        $covered = $this->assistantReply($user, self::COVERS, [
            ['role' => 'user', 'content' => self::OUTSTANDING],
            ['role' => 'assistant', 'content' => '', 'intent' => 'loan_summary'],
        ]);
        $this->assertSame([2, 1], array_column($covered['blocks'][0]['items'], 'value'));
    }

    public function test_another_status_leads_with_its_own_count_and_page(): void
    {
        $user = $this->officer();

        foreach ([
            'How many approved loans are there?' => ['3 loan applications from 2 members are approved and not yet released', 'approved'],
            'How many rejected loans do we have?' => ['3 loan applications from 1 member are rejected', 'rejected'],
            'Show the draft loans' => ['1 loan application from 1 member is still in draft', 'draft'],
        ] as $question => [$words, $tab]) {
            $data = $this->chat($user, $question);
            $this->assertSame("As of today, November 17, 2026, {$words} across all branches.", $data['answer']);
            $this->assertSame("/loans?tab={$tab}", $data['links'][0]['url']);
            $this->assertScreenFigures($data, $this->screen($user));
        }

        // A follow-up may change the status, and another keeps it.
        $asked = [self::ASKED, 'loan_applications'];
        $this->assertStringContainsString('are rejected across all branches', $this->chat($user, 'how about rejected?', [$asked])['answer']);
        $this->assertStringContainsString('are rejected for Main Branch', $this->chat($user, 'in Main branch', [$asked, ['how about rejected?', 'loan_applications']])['answer']);
    }

    public function test_a_count_of_none_says_so_and_a_period_is_never_passed_off_as_covered(): void
    {
        $note = 'I can\'t count the loan applications received in a period, only where they stand today. ';

        foreach (['How many loan applications did we get this month?', 'How many loan applications did we get today?'] as $received) {
            $this->assertStringStartsWith("{$note}As of today, November 17, 2026, 4 loan applications", $this->chat($this->officer(), $received)['answer']);
        }

        Loan::query()->where('status', 'for_review')->update(['status' => 'draft']);
        $none = 'No loan applications are waiting for approval across all branches as of today, November 17, 2026.';

        $this->assertSame($note.$none, $this->chat($this->officer(), 'How many loan applications are waiting for approval last month?')['answer']);
        $this->assertSame($none, $this->chat($this->officer(), 'How many loan applications are waiting for approval today?')['answer']);
    }

    public function test_how_many_members_is_that_is_not_taken_after_another_topic(): void
    {
        $this->assertNotSame('loan_applications', $this->chat($this->officer(), 'How many members is that?', [['How much have we collected this month?', 'collection_summary']])['intent']);
    }

    public function test_the_model_is_offered_only_choices_a_question_can_name(): void
    {
        $this->assertSame(['loan_applications' => ['for_approval', 'draft', 'approved', 'rejected', 'borrowers']], LindaToolRegistry::choices());
    }

    public function test_every_seeded_role_is_answered_or_refused_as_the_loans_screen_does(): void
    {
        $opened = ['as seeded' => [], 'without loans:view' => []];

        foreach (array_keys($opened) as $state) {
            foreach (Role::query()->orderBy('id')->get() as $role) {
                if ($state === 'without loans:view') {
                    $role->revokePermissionTo('loans:view');
                }

                $user = User::factory()->inBranches($this->branch, $this->far)->create();
                $user->assignRole($role);
                $user = $user->fresh();
                $reply = $this->assistantReply($user, self::ASKED);

                if ($this->actingAs($user)->getJson('/api/loans')->status() === 200) {
                    $opened[$state][] = $role->name;
                    $this->assertScreenFigures($reply, $this->screen($user));
                } else {
                    $this->assertSame([LindaWording::denied('loan application figures'), [], []], [$reply['answer'], $reply['blocks'], $reply['links']], $role->name);
                }
            }
        }

        // Every seeded role may open the Loans screen; without its permission only the super admin still does.
        $this->assertSame(Role::query()->orderBy('id')->pluck('name')->all(), $opened['as seeded']);
        $this->assertSame(['super_admin'], $opened['without loans:view']);
    }

    public function test_borrowers_are_counted_once_over_the_loans_of_the_total_before_it(): void
    {
        $user = $this->officer();
        $total = [self::OUTSTANDING, 'loan_summary'];
        $data = $this->chat($user, self::COVERS, [$total]);

        // Outstanding: Ana's 2 loans, Ben's defaulted one and Fe's 2. Active leaves Ben out.
        $this->assertSame(
            'As of today, November 17, 2026, the outstanding amount covers 3 members and the active loans cover 2 across all branches. '
            .'Each member is counted once. Outstanding includes defaulted loans.',
            $data['answer'],
        );
        $this->assertSame(['Members With Outstanding Loans' => 3, 'Members With Active Loans' => 2], array_column($data['blocks'][0]['items'], 'value', 'label'));
        $this->assertSame([], $this->fake->requests);

        // The same people the Member Report counts, over the summary's own loans.
        $scope = ['branch_ids' => null, 'date_from' => '2026-11-01', 'date_to' => '2026-11-17'];
        $this->assertSame(3, app(ReportService::class)->borrowerReport($scope)['total_active_borrowers']);
        $this->assertSame(4, app(ReportService::class)->loanBalanceSummary(['branch_ids' => null])['active_loans']);

        // After the active loans, and after the portfolio, whose figures are over the same loans.
        $this->assertSame($data['answer'], $this->chat($user, self::COVERS, [['How many active loans do we have?', 'loan_summary']])['answer']);
        $this->assertSame($data['answer'], $this->chat($user, self::COVERS, [['What is our PAR 30?', 'portfolio_summary']])['answer']);

        // Only defaulted loans left: said so, never "the active loans cover 0".
        Loan::query()->whereIn('status', Loan::ACTIVE_STATUSES)->update(['status' => 'completed']);
        $this->assertSame(
            'As of today, November 17, 2026, the outstanding amount covers 1 member across all branches, all with defaulted loans. '
            .'There are no active loans. Each member is counted once.',
            $this->chat($user, self::COVERS, [$total])['answer'],
        );
    }

    public function test_the_borrower_count_keeps_the_totals_branch_and_can_move_to_another(): void
    {
        $user = $this->officer();
        $main = ['How much is our total outstanding loan balance in Main branch?', 'loan_summary'];
        $covers = [self::COVERS, 'loan_applications'];
        $counts = fn (array $data): array => array_column($data['blocks'][0]['items'], 'value');

        $this->assertSame([2, 1], $counts($this->chat($user, self::COVERS, [$main])));
        $this->assertSame([1, 1], $counts($this->chat($user, self::COVERS, [$main, ['how about Riverside branch?', 'loan_summary']])));
        $this->assertSame([1, 1], $counts($this->chat($user, 'how about Riverside branch?', [$main, $covers])));
        // Asked twice, it still covers the first total and its branch.
        $this->assertSame([2, 1], $counts($this->chat($user, self::COVERS, [$main, $covers])));
    }

    public function test_after_the_applications_it_counts_the_borrowers_of_the_same_applications(): void
    {
        $user = $this->officer();

        $data = $this->chat($user, self::COVERS, [[self::OUTSTANDING, 'loan_summary'], [self::ASKED, 'loan_applications']]);
        $this->assertStringContainsString('4 loan applications from 3 members are waiting for approval across all branches', $data['answer']);

        $data = $this->chat($user, self::COVERS, [['How many rejected loans are there in Main branch?', 'loan_applications']]);
        $this->assertStringContainsString('3 loan applications from 1 member are rejected for Main Branch', $data['answer']);
    }

    public function test_with_no_loan_total_before_it_asks_instead_of_guessing(): void
    {
        foreach ([[], [[self::OUTSTANDING, 'loan_summary'], ['How much have we collected this month?', 'collection_summary']]] as $earlier) {
            $data = $this->chat($this->officer(), self::COVERS, $earlier);
            $this->assertStringStartsWith('Which loans do you mean?', $data['answer']);
            $this->assertSame([[], []], [$data['blocks'], $data['links']]);
        }
    }

    /**
     * "That" after $earlier: which loans it stands for isn't certain, so no
     * figure is shown. Asked again with the branch in full, it is counted.
     *
     * @param  list<array{string, string}>  $earlier
     */
    private function assertAsksWhichLoans(array $earlier): void
    {
        $data = $this->chat($this->officer(), self::COVERS, $earlier);

        $this->assertStringStartsWith('Which loans do you mean?', $data['answer']);
        $this->assertSame([[], []], [$data['blocks'], $data['links']]);
    }

    public function test_a_total_for_part_of_a_branch_name_is_never_followed_by_a_count_of_every_branch(): void
    {
        $this->far->update(['name' => 'Cabadbaran City Branch']);
        $asked = 'How much is our total outstanding loan balance in Cabadbaran';

        $this->assertStringContainsString('is outstanding for Cabadbaran City Branch', $this->chat($this->officer(), $asked)['answer']);
        $this->assertAsksWhichLoans([[$asked, 'loan_summary']]);

        // The full name is found in the words, so it is counted.
        $data = $this->chat($this->officer(), self::COVERS, [["{$asked} City", 'loan_summary']]);
        $this->assertSame([1, 1], array_column($data['blocks'][0]['items'], 'value'));
    }

    public function test_a_branch_with_no_place_word_before_it_is_never_dropped(): void
    {
        $this->assertAsksWhichLoans([['How much is our total outstanding loan balance, Main', 'loan_summary']]);
    }

    public function test_a_follow_up_only_the_model_could_read_may_have_kept_an_earlier_branch(): void
    {
        $main = ['How many active loans are there in Main branch?', 'loan_summary'];

        $this->assertAsksWhichLoans([$main, ['And the outstanding balance?', 'loan_summary']]);
        // The owner's words may stand alone or follow: after a branch, that isn't certain either.
        $this->assertAsksWhichLoans([$main, [self::OUTSTANDING, 'loan_summary']]);
    }

    public function test_after_a_branch_that_isnt_the_users_there_is_no_total_to_follow(): void
    {
        $asked = 'How much is our total outstanding loan balance in Riverview?';
        $this->assertStringContainsString('not among your branches', $this->chat($this->officer(), $asked)['answer']);
        $this->assertAsksWhichLoans([[$asked, 'loan_summary']]);

        // A name the matcher read is said to be wrong again, which gives no figure either.
        $data = $this->chat($this->officer(), self::COVERS, [['How many active loans are there in Riverview branch?', 'loan_summary']]);
        $this->assertSame(['"Riverview" is not among your branches. Please check the branch name and ask again.', []], [$data['answer'], $data['blocks']]);

        // A branch that exists but isn't theirs reads the same.
        $covered = $this->assistantReply($this->branchUser(['loans:view', 'linda:use']), self::COVERS, [
            ['role' => 'user', 'content' => 'How much is our total outstanding loan balance in Riverside?'],
            ['role' => 'assistant', 'content' => '', 'intent' => 'loan_summary'],
        ]);
        $this->assertStringStartsWith('Which loans do you mean?', $covered['answer']);
    }

    public function test_a_follow_up_whose_first_question_is_no_longer_kept_may_have_lost_its_branch(): void
    {
        $this->assertAsksWhichLoans([['how about active loans?', 'loan_summary']]);

        // Five are kept, so the oldest may itself have followed one that wasn't.
        $covers = [self::COVERS, 'loan_applications'];
        $this->assertAsksWhichLoans([[self::OUTSTANDING, 'loan_summary'], $covers, $covers, $covers, $covers]);
    }

    public function test_the_owners_two_questions_are_counted_over_every_branch_whatever_was_asked_before(): void
    {
        foreach ([
            [],
            [['How much have we collected this month?', 'collection_summary']],
            [['Will it rain tomorrow?', 'unsupported_question']],
            // She had asked which loans, so the total was asked for next.
            [[self::COVERS, 'loan_applications']],
        ] as $before) {
            $data = $this->chat($this->officer(), self::COVERS, [...$before, [self::OUTSTANDING, 'loan_summary']]);
            $this->assertSame([3, 2], array_column($data['blocks'][0]['items'], 'value'));
            $this->assertStringContainsString('across all branches', $data['answer']);
        }
    }

    public function test_a_question_the_model_reads_follows_the_same_total_and_sends_no_record(): void
    {
        $data = $this->chat($this->officer(), 'Kindly specify how many borrowers does that cover', [[self::OUTSTANDING, 'loan_summary']]);

        $this->assertSame(['Members With Outstanding Loans', 'Members With Active Loans'], array_column($data['blocks'][0]['items'], 'label'));
        $this->assertCount(1, $this->fake->requests);
        $sent = serialize($this->fake->requests[0]);
        foreach (['Alcantarilla', 'Bustamantillo', $this->ana->borrower_code, self::OUTSTANDING, $this->branch->name] as $private) {
            $this->assertStringNotContainsString($private, $sent);
        }
    }

    public function test_a_hidden_loans_module_turns_it_off(): void
    {
        app(MenuVisibility::class)->save(['loans'], $this->admin);

        foreach ([[self::ASKED, []], [self::COVERS, [[self::OUTSTANDING, 'loan_summary']]]] as [$question, $earlier]) {
            $data = $this->chat($this->officer(), $question, $earlier);
            $this->assertSame([LindaWording::turnedOff(), []], [$data['answer'], $data['blocks']]);
        }
        $this->assertSame([], $this->fake->requests);
    }

    public function test_figures_that_cant_be_read_are_a_polite_error_never_a_zero(): void
    {
        $this->app->bind(LoanStatusCounts::class, fn () => throw new RuntimeException('secret-figure-text'));

        $response = $this->actingAs($this->officer())->postJson(self::URL, ['message' => self::ASKED])
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'data_unavailable');
        $this->assertStringNotContainsString('secret-figure-text', $response->getContent());
    }

    public function test_with_the_pack_off_nothing_changes(): void
    {
        config()->set('linda.packs', []);

        $this->assertSame('unsupported_question', $this->chat($this->officer(), self::ASKED)['intent']);
        $this->assertSame('unsupported_question', $this->chat($this->officer(), self::COVERS, [[self::OUTSTANDING, 'loan_summary']])['intent']);
    }
}
