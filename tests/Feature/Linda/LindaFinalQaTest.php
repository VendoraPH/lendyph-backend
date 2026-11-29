<?php

namespace Tests\Feature\Linda;

use App\Models\Branch;
use App\Models\LindaQuestion;
use App\Models\User;
use App\Services\Linda\LindaAnswerer;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording;
use Carbon\CarbonImmutable;
use ReflectionClassConstant;

/**
 * Linda's Final QA (2026-11-29, ClickUp 86d4ayq5v): a branch named with a
 * hyphen, dot or apostrophe is found, a period is never called a branch,
 * quarters are periods, and the "not yet" reply links its page and lists
 * exactly the topics Linda answers.
 */
class LindaFinalQaTest extends LindaAnswersTestCase
{
    private const URL = '/api/linda/chat';

    private User $asker;

    private Branch $tawi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Asia/Manila'));
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'none');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        $this->asker = $this->headOffice(['reports:view', 'loans:view', 'borrowers:view', 'linda:use']);
        $this->tawi = Branch::factory()->create(['name' => 'Tawi-tawi', 'code' => 'TAWI']);
    }

    private function ask(string $message): string
    {
        return (string) $this->actingAs($this->asker)->postJson(self::URL, ['message' => $message])->assertOk()->json('data.answer');
    }

    /** The QA question: a branch whose name holds a hyphen, named as staff type it. */
    public function test_a_hyphenated_branch_name_is_found(): void
    {
        foreach ([
            'Magkano ang nakolekta ngayong buwan sa Tawi-tawi?',
            'How much did we collect last month in Tawi-tawi?',
            'How much did we collect last month in tawi tawi?',
            'How much did we collect last month in Tawi–Tawi?',
            'How much did we collect last month in TAWI-TAWI?',
        ] as $question) {
            $answer = $this->ask($question);

            $this->assertStringNotContainsString('is not among your branches', $answer, $question);
            $this->assertStringContainsString('This covers Tawi-tawi.', $answer, $question);
            $this->assertSame($this->tawi->id, LindaQuestion::query()->latest('id')->firstOrFail()->branch_id, $question);
        }
    }

    public function test_both_sides_of_a_branch_name_are_read_the_same_way(): void
    {
        $staCruz = Branch::factory()->create(['name' => 'Sta. Cruz', 'code' => 'STC']);
        $lapu = Branch::factory()->create(['name' => 'Lapu-Lapu Branch', 'code' => 'LPL']);
        $nino = Branch::factory()->create(['name' => 'Sto. Niño', 'code' => 'STN']);
        $dmall = Branch::factory()->create(['name' => "D'Mall", 'code' => 'DML']);

        foreach ([
            'Tawi-tawi' => $this->tawi, 'tawi tawi' => $this->tawi, 'Tawi–Tawi' => $this->tawi, 'TAWI-TAWI' => $this->tawi,
            'sta cruz' => $staCruz, 'Sta. Cruz' => $staCruz, 'STA.CRUZ' => $staCruz,
            'lapu lapu' => $lapu, 'Lapu-Lapu branch' => $lapu,
            'sto nino' => $nino, 'Sto. Niño' => $nino,
            'dmall' => $dmall, "D'Mall" => $dmall, 'D’Mall' => $dmall,
        ] as $typed => $branch) {
            $scope = LindaScope::resolve($this->asker, $typed);
            $this->assertTrue($scope->ok(), $typed);
            $this->assertSame($branch->id, $scope->branchId, $typed);
        }

        // Whole names only: a different name sharing a word is never matched.
        $this->assertSame('not_found', LindaScope::resolve($this->asker, 'Cruz')->problem);
        $this->assertSame('not_found', LindaScope::resolve($this->asker, 'Santa Cruz')->problem);

        // The model's path finds the hyphenated name in the question too.
        $this->assertSame('tawi tawi', LindaScope::visibleBranchIn($this->asker, 'Why did collections drop in Tawi–Tawi?'));
        $this->assertSame('sta cruz', LindaScope::visibleBranchIn($this->asker, 'Why did collections drop sa Sta. Cruz?'));
    }

    /** The QA question: a quarter is a period, never a branch. */
    public function test_a_quarter_is_read_as_a_period_and_never_as_a_branch(): void
    {
        $response = $this->actingAs($this->asker)->postJson(self::URL, ['message' => 'How much did we collect in Q3 2026?'])->assertOk();

        $this->assertStringNotContainsString('is not among your branches', (string) $response->json('data.answer'));
        $this->assertStringContainsString('July 1 to September 30, 2026', (string) $response->json('data.answer'));
        $this->assertContains('/reports/daily_collection?from=2026-07-01&to=2026-09-30', array_column($response->json('data.links'), 'url'));

        $log = LindaQuestion::query()->latest('id')->firstOrFail();
        $this->assertSame('collection_summary', $log->intent);
        $this->assertSame(['2026-07-01', '2026-09-30'], [$log->period_from?->toDateString(), $log->period_to?->toDateString()]);
        $this->assertNull($log->branch_id);
    }

    public function test_a_quarter_follows_up_the_earlier_topic(): void
    {
        $response = $this->actingAs($this->asker)->postJson(self::URL, [
            'message' => 'What about Q3?',
            'history' => [
                ['role' => 'user', 'content' => 'How much did we release this month?'],
                ['role' => 'assistant', 'content' => '', 'intent' => 'disbursement_summary'],
            ],
        ])->assertOk();

        $this->assertSame('disbursement_summary', $response->json('data.intent'));
        $this->assertStringContainsString('July 1 to September 30, 2026', (string) $response->json('data.answer'));
        $this->assertContains('/reports/disbursement_report?from=2026-07-01&to=2026-09-30', array_column($response->json('data.links'), 'url'));
    }

    public function test_a_period_linda_cannot_read_is_never_called_a_branch(): void
    {
        foreach (['How much did we collect in Q5 2026?', 'How much did we collect in 2026?', 'Magkano ang nakolekta sa quarter?'] as $question) {
            $this->assertStringNotContainsString('is not among your branches', $this->ask($question), $question);
        }
    }

    /**
     * Every topic the answerer still answers "not yet" (NotYetAnswer) links
     * its page, and NOT_YET_PAGES holds no topic that has its own answer.
     */
    public function test_every_not_yet_topic_links_its_page(): void
    {
        $admin = $this->headOffice(['reports:view', 'loans:view', 'borrowers:view', 'linda:use']);
        $notYet = [];

        foreach (LindaIntent::cases() as $intent) {
            $reply = app(LindaAnswerer::class)->answer($admin, $intent, null, null);

            if ($reply->answerFunction === 'NotYetAnswer') {
                $notYet[] = $intent->value;
                $this->assertNotSame([], $reply->links, $intent->value);
                $this->assertStringEndsWith('The report linked below may help.', $reply->answer);
            }
        }

        $pages = (new ReflectionClassConstant(LindaLinks::class, 'NOT_YET_PAGES'))->getValue();
        $this->assertEqualsCanonicalizing($notYet, array_keys($pages));
        $this->assertSame([['label' => 'Open Reports', 'url' => '/reports']], LindaLinks::forNotYet($admin, LindaIntent::OpenQuestion));

        // A user who can't open the page gets the reply without a link.
        $noReports = $this->headOffice(['loans:view', 'linda:use']);
        $this->assertSame([], LindaLinks::forNotYet($noReports, LindaIntent::OpenQuestion));
    }

    public function test_the_help_list_names_every_topic_linda_answers(): void
    {
        $this->assertSame(
            'I can\'t answer that yet. I can help with collections, payments, collection efficiency, disbursements, loans, '
            .'overdue payments, members, the portfolio, income, expenses, savings, share capital, credit scoring, '
            .'payment reminders, CDA, branch and officer performance, a member, a loan or a receipt, and finding a page.',
            LindaWording::notYet(),
        );

        $hidden = LindaWording::notYet(['credit_scoring', 'loans.reminders']);
        $this->assertStringNotContainsString('credit scoring', $hidden);
        $this->assertStringNotContainsString('reminders', $hidden);
    }
}
