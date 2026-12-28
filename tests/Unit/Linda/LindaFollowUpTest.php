<?php

namespace Tests\Unit\Linda;

use App\Services\Linda\LindaFollowUp;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaPeriod;
use Tests\Unit\Linda\Packs\WithSamplePack;

/**
 * What a follow-up keeps from the conversation (money review M1): it walks
 * back only through follow-ups, and stops at the first question that wasn't
 * one. That question's period (or its this-month default) and its branch,
 * none included, are what the follow-up keeps. One rule for the endpoint and
 * `linda:evaluate`.
 */
class LindaFollowUpTest extends LindaTestCase
{
    use WithSamplePack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atManila('2026-11-16 09:00');
    }

    public function test_a_follow_up_after_a_question_with_no_period_keeps_its_this_month_not_an_older_month(): void
    {
        [$period, $branch] = LindaFollowUp::carry(LindaIntent::CollectionSummary, null, 'cabadbaran', true, [
            ['question' => 'How much did we collect last month?', 'intent' => 'collection_summary'],
            ['question' => 'How much did we collect?', 'intent' => 'collection_summary'],
        ]);

        $this->assertSame('this_month', $period?->key);
        $this->assertSame('cabadbaran', $branch);
    }

    public function test_a_follow_up_after_a_question_for_all_branches_keeps_all_branches_not_an_older_branch(): void
    {
        [$period, $branch] = LindaFollowUp::carry(LindaIntent::DisbursementSummary, LindaPeriod::named('last_month'), null, true, [
            ['question' => 'How much did we collect in Main branch?', 'intent' => 'collection_summary'],
            ['question' => 'How much have we disbursed?', 'intent' => 'disbursement_summary'],
        ]);

        $this->assertSame('last_month', $period?->key);
        $this->assertNull($branch);
    }

    public function test_it_walks_back_through_follow_ups_to_the_question_they_follow(): void
    {
        [$period, $branch] = LindaFollowUp::carry(LindaIntent::CollectionSummary, LindaPeriod::named('yesterday'), null, true, [
            ['question' => 'How much did we collect last month?', 'intent' => 'collection_summary'],
            ['question' => 'how about sa Riverside?', 'intent' => 'collection_summary'],
        ]);

        $this->assertSame('yesterday', $period?->key);
        $this->assertSame('riverside', $branch);

        [$period, $branch] = LindaFollowUp::carry(LindaIntent::CollectionSummary, null, null, true, [
            ['question' => 'How much did we collect last month?', 'intent' => 'collection_summary'],
            ['question' => 'how about sa Riverside?', 'intent' => 'collection_summary'],
        ]);

        $this->assertSame('last_month', $period?->key);
        $this->assertSame('riverside', $branch);
    }

    public function test_a_new_subject_keeps_the_branch_but_never_the_earlier_period(): void
    {
        [$period, $branch] = LindaFollowUp::carry(LindaIntent::OverdueAccounts, null, null, true, [
            ['question' => 'How much did we collect last month in Main branch?', 'intent' => 'collection_summary'],
        ]);

        $this->assertNull($period);
        $this->assertSame('main', $branch);
    }

    public function test_a_question_that_isnt_a_follow_up_keeps_nothing_and_gets_its_default(): void
    {
        $earlier = [['question' => 'How much did we collect last month in Main branch?', 'intent' => 'collection_summary']];

        [$period, $branch] = LindaFollowUp::carry(LindaIntent::CollectionSummary, null, null, false, $earlier);
        $this->assertSame('this_month', $period?->key);
        $this->assertNull($branch);

        [$period, $branch] = LindaFollowUp::carry(LindaIntent::LoanSummary, null, null, false, $earlier);
        $this->assertNull($period);
        $this->assertNull($branch);
    }

    public function test_an_earlier_question_the_matcher_cant_read_ends_the_walk_with_its_own_period(): void
    {
        [$period, $branch] = LindaFollowUp::carry(LindaIntent::CollectionSummary, null, null, true, [
            ['question' => 'How much did we collect in Main branch last month?', 'intent' => 'collection_summary'],
            ['question' => 'What did the cooperative take in last week?', 'intent' => 'collection_summary'],
        ]);

        $this->assertSame('last_week', $period?->key);
        $this->assertNull($branch);
    }

    public function test_the_period_search_stops_at_a_change_of_subject(): void
    {
        [$period] = LindaFollowUp::carry(LindaIntent::DisbursementSummary, null, null, true, [
            ['question' => 'disbursed last year', 'intent' => 'disbursement_summary'],
            ['question' => 'how about collected?', 'intent' => 'collection_summary'],
        ]);

        $this->assertSame('this_month', $period?->key);
    }

    public function test_a_follow_up_on_a_past_only_topic_never_reads_the_future(): void
    {
        $this->samplePack();

        foreach ([
            // The matcher reads this one as the sample topic, whose period may be to come.
            'field visits next month' => ['2026-11-01', '2026-11-16'],
            'field visits in December' => ['2025-12-01', '2025-12-31'],
            // The matcher can't read these: only their period words are used.
            'What will the cooperative take in next month?' => ['2026-11-01', '2026-11-16'],
            'What will the cooperative take in during December?' => ['2025-12-01', '2025-12-31'],
        ] as $question => $dates) {
            [$period] = LindaFollowUp::carry(LindaIntent::CollectionSummary, null, 'main', true, [
                ['question' => $question, 'intent' => 'collection_summary'],
            ]);

            $this->assertSame($dates, [$period?->from->toDateString(), $period?->to->toDateString()], $question);
        }
    }

    public function test_a_follow_up_on_a_topic_that_takes_the_future_keeps_it_and_defaults_to_the_whole_month(): void
    {
        $this->samplePack();

        foreach (['field visits next month' => '2026-12-31', 'field visits' => '2026-11-30', 'Anything about field visits soonest?' => '2026-11-30'] as $question => $to) {
            [$period] = LindaFollowUp::carry(LindaIntent::SavingsMaturities, null, 'main', true, [
                ['question' => $question, 'intent' => 'savings_maturities'],
            ]);

            $this->assertSame($to, $period?->to->toDateString(), $question);
        }
    }

    public function test_borrowers_covered_are_those_of_the_loan_total_before_it(): void
    {
        config()->set('linda.packs', ['loans']);
        $carried = fn (?string $choice, bool $followUp, array ...$earlier): array => array_slice(LindaFollowUp::carry(
            LindaIntent::LoanApplications, null, null, $followUp,
            array_map(fn (array $entry): array => ['question' => $entry[0], 'intent' => $entry[1]], $earlier), null, $choice,
        ), 1);
        $active = ['How many active loans are there in Main branch?', 'loan_summary'];
        $covers = ['How many borrowers does that cover?', 'loan_applications'];
        $rejected = ['How many rejected loans are there?', 'loan_applications'];

        // It follows by itself, over a lookup and over another "that", with the total's branch.
        $this->assertSame(['main', 'borrowers'], $carried('borrowers', false, $active));
        $this->assertSame(['main', 'borrowers'], $carried('borrowers', false, $active, $covers, ['Find member code M-0012', 'borrower_lookup']));
        $this->assertSame(['main', 'borrowers'], $carried('borrowers', false, $active, ['how about outstanding?', 'loan_summary']));
        $this->assertSame([null, 'rejected'], $carried('borrowers', false, $active, $rejected));
        $this->assertSame([null, 'for_approval'], $carried('borrowers', false, ['Show the loan applications', 'loan_applications']));
        // A follow-up may bring the applications in; only their branch is then further back.
        $this->assertSame(['main', 'for_approval'], $carried('borrowers', false, $active, ['how about loan applications?', 'loan_applications']));

        // No loan total before it, or one that can't be read: no choice, never a guess.
        $this->assertSame([null, null], $carried('borrowers', false));
        $this->assertSame([null, null], $carried('borrowers', false, $active, ['How much have we collected?', 'collection_summary']));
        $this->assertSame([null, null], $carried('borrowers', false, ['Kindly tabulate the queue', 'loan_applications']));
        $this->assertSame([null, null], $carried('borrowers', false, ['how about rejected?', 'loan_applications']));

        // A question that names no status is about those waiting for approval.
        $this->assertSame([null, 'for_approval'], $carried(null, false, $rejected));
        $this->assertSame([null, 'rejected'], $carried(null, true, $rejected));
    }

    public function test_a_choice_is_never_carried_over_a_change_of_subject(): void
    {
        $this->samplePack();
        $asked = ['question' => 'field visits by method next month', 'intent' => 'savings_maturities'];

        $this->assertSame('method', LindaFollowUp::carry(LindaIntent::SavingsMaturities, null, 'main', true, [$asked])[2]);
        $this->assertNull(LindaFollowUp::carry(LindaIntent::SavingsMaturities, null, 'main', true, [
            $asked,
            ['question' => 'how about collections?', 'intent' => 'collection_summary'],
        ])[2]);
        $this->assertNull(LindaFollowUp::carry(LindaIntent::CollectionSummary, null, 'main', true, [$asked])[2]);
    }
}
