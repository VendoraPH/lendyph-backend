<?php

namespace Tests\Feature\Linda;

use App\Models\Role;
use App\Models\User;
use App\Services\Linda\Answers\HowToAnswer;
use App\Services\Linda\Guides\LindaGuides;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Model\FakeModel;
use App\Services\MenuVisibility\MenuVisibility;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The step-by-step guides (pack `guides`): eight how-to questions answered
 * with the website's own steps, only for staff who may open the page, and
 * nothing changed while the pack is off. tests/Fixtures/linda/menu-list.json
 * is a copy of lendyph-frontend src/constants/menu-list.json; copy it again
 * when the website's menu changes.
 */
class LindaGuidesTest extends LindaAnswersTestCase
{
    private FakeModel $fake;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'fake');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        config()->set('linda.packs', ['guides']);
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);
    }

    private function howTo(User $user, string $question): LindaReply
    {
        return app(HowToAnswer::class)->answer($user, $question);
    }

    /** @return array<string, mixed> */
    private function chat(User $user, string $question): array
    {
        return $this->actingAs($user)->postJson('/api/linda/chat', ['message' => $question])->assertOk()->json('data');
    }

    /**
     * [the place in the menu, its route, the permissions that open it, the
     * module Menu Visibility hides, what the first question got before the
     * guides (null: "not yet"), the questions].
     *
     * @return array<string, array{0: list<string>, 1: string, 2: list<string>, 3: string, 4: ?string, 5: list<string>}>
     */
    public static function guides(): array
    {
        return [
            'share capital ledger' => [['Share Capital', 'Subsidiary Ledger'], '/share-capital/ledger', ['share_capital:view'], 'share_capital', null, [
                'How do I generate a Share Capital Subsidiary Ledger?', 'How to print the subsidiary ledger of a member?',
                'Paano gumawa ng share capital subsidiary ledger?', 'Unsaon pag-print sa subsidiary ledger sa share capital?',
            ]],
            'new member' => [['Members', 'New Member'], '/borrowers/new', ['borrowers:view', 'borrowers:create'], 'members', 'Go to Members → New Member in the side menu.', [
                'How do I add a new member?', 'How can I register a member?', 'Paano magdagdag ng bagong miyembro?', 'Unsaon nako pagdugang og bag-ong miyembro?',
            ]],
            'new loan application' => [['Loans', 'New Application'], '/loans/new', ['loans:view', 'loans:create'], 'loans', 'Go to Loans → New Application in the side menu.', [
                'How do I make a new loan application?', 'How to create a loan?', 'Paano gumawa ng loan application?', 'Unsaon paghimo og bag-ong loan application?',
            ]],
            'payment' => [['Payments', 'New Payment'], '/payments', ['payments:view', 'loans:view'], 'payments', 'Go to Payments → New Payment in the side menu.', [
                'How do I record a payment?', 'How do I post a loan payment from a member?', 'Paano mag-record ng bayad?', 'Unsaon pagrekord sa bayad?',
            ]],
            'approve and release' => [['Loans', 'All Loans'], '/loans', ['loans:view'], 'loans', null, [
                'How do I approve and release a loan?', 'How do I approve a loan application?', 'Paano aprubahan at i-release ang loan?', 'Unsaon pag-approve ug pag-release sa loan?',
            ]],
            'time deposit' => [['Savings', 'Time Deposits'], '/savings/time-deposits', ['savings:view'], 'savings', 'Go to Savings → Time Deposits in the side menu.', [
                'How do I open a Time Deposit?', 'How do I place a time deposit for a member?', 'Paano magbukas ng time deposit?', 'Unsaon pag-abli og time deposit?',
            ]],
            'expense' => [['Accounting', 'Expenses & Payables'], '/accounting/expenses', ['accounting:view', 'expenses:view'], 'accounting', 'Go to Accounting → Expenses & Payables in the side menu.', [
                'How do I record an expense?', 'How to add a new expense?', 'Paano magtala ng gastos?', 'Unsaon pagrekord sa gasto?',
            ]],
            'report' => [['Reports'], '/reports', ['reports:view'], 'reports', null, [
                'How do I export a report?', 'How do I download a report to Excel?', 'Paano mag-export ng report?', 'Unsaon pag-download sa report?',
            ]],
        ];
    }

    public function test_the_example_question_gets_its_steps_and_a_link(): void
    {
        $reply = $this->chat($this->headOffice(['linda:use', 'share_capital:view']), 'How do I generate a Share Capital Subsidiary Ledger?');

        $this->assertSame('how_to', $reply['intent']);
        $this->assertSame(implode("\n", [
            '1. Go to Share Capital → Subsidiary Ledger in the side menu.',
            '2. Type the member\'s name or ID in the search box.',
            '3. Click the member\'s row.',
            '4. Pick the dates in Date. For every entry, leave the dates empty.',
            '5. Click Download PDF to save the ledger, or Print Document to print it.',
        ]), $reply['answer']);
        $this->assertSame([['label' => 'Open Subsidiary Ledger', 'url' => '/share-capital/ledger']], $reply['links']);
    }

    /**
     * @param  list<string>  $place
     * @param  list<string>  $needs
     * @param  list<string>  $questions
     */
    #[DataProvider('guides')]
    public function test_each_guide_is_understood_in_three_languages(array $place, string $route, array $needs, string $module, ?string $before, array $questions): void
    {
        $staff = $this->headOffice(['linda:use', ...$needs]);
        $answers = [];

        foreach ($questions as $question) {
            $reply = $this->chat($staff, $question);
            $answers[] = $reply['answer'];
            $this->assertStringStartsWith('1. Go to '.implode(' → ', $place)." in the side menu.\n2. ", $reply['answer'], $question);
            $this->assertSame([['label' => 'Open '.end($place), 'url' => $route]], $reply['links'], $question);
        }

        $this->assertCount(1, array_unique($answers));

        // Each step on its own numbered line, with no figure of anyone's in it.
        foreach (explode("\n", $answers[0]) as $i => $line) {
            $this->assertStringStartsWith(($i + 1).'. ', $line);
            $this->assertDoesNotMatchRegularExpression('/₱|\d/u', substr($line, 2));
        }
    }

    /**
     * @param  list<string>  $place
     * @param  list<string>  $needs
     */
    #[DataProvider('guides')]
    public function test_each_guide_names_a_page_of_the_websites_menu_and_its_permissions(array $place, string $route, array $needs, string $module, ?string $before, array $questions): void
    {
        $guide = LindaGuides::find($questions[0]);
        $page = $guide::PAGE;
        $menu = json_decode((string) file_get_contents(base_path('tests/Fixtures/linda/menu-list.json')), true, flags: JSON_THROW_ON_ERROR);

        // Titles and routes repeat in the menu; a title under its parents doesn't.
        $rows = array_values(array_filter($menu, fn (array $row): bool => [...$row['parents'], $row['title']] === $place));

        $this->assertCount(1, $rows);
        $this->assertEquals($rows[0], $page);
        $this->assertSame($route, $page['route']);
        $this->assertEqualsCanonicalizing($needs, [...$page['needsAnyOf'], ...$page['needsAllOf'], ...$guide::ALSO_NEEDS]);
    }

    /**
     * @param  list<string>  $needs
     * @param  list<string>  $questions
     */
    #[DataProvider('guides')]
    public function test_a_user_without_any_one_permission_is_refused(array $place, string $route, array $needs, string $module, ?string $before, array $questions): void
    {
        foreach ($needs as $missing) {
            $reply = $this->howTo($this->headOffice(array_values(array_diff($needs, [$missing]))), $questions[0]);

            $this->assertSame(['denied', LindaWording::menuDenied(), []], [$reply->outcome, $reply->answer, $reply->links], $missing);
        }
    }

    public function test_every_seeded_role_gets_the_steps_exactly_when_it_can_open_the_page(): void
    {
        $outcomes = [];

        foreach (Role::query()->with('permissions')->get() as $role) {
            $user = User::factory()->inBranches($this->branch)->create();
            $user->assignRole($role);
            $held = $role->permissions->pluck('name')->all();

            foreach (self::guides() as $name => [, , $needs, , , $questions]) {
                $opens = $role->name === 'super_admin' || array_diff($needs, $held) === [];
                $outcomes[] = $outcome = $this->howTo($user, $questions[0])->outcome;

                $this->assertSame($opens ? 'answered' : 'denied', $outcome, "{$role->name}: {$name}");
            }
        }

        $this->assertContains('answered', $outcomes);
        $this->assertContains('denied', $outcomes);
    }

    /** @param  list<string>  $questions */
    #[DataProvider('guides')]
    public function test_a_guide_of_a_hidden_module_is_turned_off(array $place, string $route, array $needs, string $module, ?string $before, array $questions): void
    {
        app(MenuVisibility::class)->save([$module], $this->admin);

        $reply = $this->howTo($this->admin, $questions[0]);

        $this->assertSame(['turned_off', LindaWording::turnedOff(), []], [$reply->outcome, $reply->answer, $reply->links]);
    }

    /**
     * @param  list<string>  $needs
     * @param  list<string>  $questions
     */
    #[DataProvider('guides')]
    public function test_with_the_pack_off_the_answer_is_the_one_from_before(array $place, string $route, array $needs, string $module, ?string $before, array $questions): void
    {
        config()->set('linda.packs', ['loans', 'savings', 'payments', 'settings']);

        $reply = $this->chat($this->headOffice(['linda:use', ...$needs]), $questions[0]);

        $this->assertSame($before ?? LindaWording::notYet(), $reply['answer']);
        $this->assertSame($before === null ? [] : [['label' => 'Open '.end($place), 'url' => $route]], $reply['links']);
        $this->assertCount($before === null ? 1 : 0, $this->fake->requests);
    }

    /** @param  list<string>  $questions */
    #[DataProvider('guides')]
    public function test_a_guide_is_found_on_the_server_without_the_model(array $place, string $route, array $needs, string $module, ?string $before, array $questions): void
    {
        $staff = $this->headOffice(['linda:use', ...$needs]);

        foreach (['fake', 'none'] as $driver) {
            config()->set('linda.driver', $driver);

            foreach ($questions as $question) {
                $this->assertStringStartsWith('1. Go to ', $this->chat($staff, $question)['answer'], "{$driver}: {$question}");
            }
        }

        $this->assertCount(0, $this->fake->requests);
    }

    public function test_how_to_release_a_loan_gets_the_steps_and_the_amounts_released_stay_a_figure(): void
    {
        $staff = $this->headOffice(['linda:use', 'loans:view', 'reports:view']);

        $this->assertStringStartsWith("1. Go to Loans → All Loans in the side menu.\n", $this->chat($staff, 'How do I release a loan?')['answer']);
        $this->assertSame('disbursement_summary', $this->chat($staff, 'How much did we release this month?')['intent']);
    }

    public function test_the_help_list_names_the_guides_only_while_they_are_on(): void
    {
        $on = $this->chat($this->admin, 'What can you do?')['answer'];
        config()->set('linda.packs', []);
        $off = $this->chat($this->admin, 'What can you do?')['answer'];

        $this->assertStringContainsString(', finding a page, and step-by-step guides. ', $on);
        $this->assertStringContainsString(', and finding a page. ', $off);
    }

    /** @return array<string, array{0: string}> */
    public static function nearMisses(): array
    {
        return array_map(fn (string $question): array => [$question], [
            'where, not how' => 'Where do I add a member?',
            'where, in Tagalog' => 'Saan magdagdag ng miyembro?',
            'another action' => 'How do I void a payment?',
            'another record' => 'How do I approve a loan adjustment?',
            'an existing loan' => 'How do I add an existing loan?',
            'a named person' => 'How do I record a payment for Juan Reyes?',
            'a count' => 'How many new member',
            'only the page' => 'How do I see the subsidiary ledger?',
            'another report' => 'How do I generate a CIC report?',
            'no action' => 'How is the loan?',
            'not a question' => 'Record a payment',
        ]);
    }

    #[DataProvider('nearMisses')]
    public function test_a_question_that_isnt_one_of_the_eight_is_answered_as_before(string $question): void
    {
        $on = $this->howTo($this->admin, $question);
        config()->set('linda.packs', []);
        $off = $this->howTo($this->admin, $question);

        // Only the help list differs: it names the guides while they are on.
        $before = str_replace(', and finding a page.', ', finding a page, and step-by-step guides.', $off->answer);

        $this->assertStringStartsNotWith('1. ', $on->answer);
        $this->assertSame([$before, $off->outcome, $off->links], [$on->answer, $on->outcome, $on->links]);
    }
}
