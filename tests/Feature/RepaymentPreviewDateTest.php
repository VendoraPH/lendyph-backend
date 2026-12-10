<?php

namespace Tests\Feature;

use App\Models\Repayment;
use Illuminate\Support\Carbon;
use Tests\Feature\BrowserMoneyRound\Concerns\BuildsReleasedLoans;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The payment preview takes `payment_date` by the record rule
 * (StoreRepaymentRequest::paymentDateRules()): a date after today is refused
 * with the same 422 POST /repayments answers, and today is allowed. Today is
 * the app timezone's (Asia/Manila) day.
 */
class RepaymentPreviewDateTest extends TestCase
{
    use BuildsReleasedLoans, SetupLendyPH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    public function test_a_preview_dated_tomorrow_is_refused_as_record_refuses_it(): void
    {
        $this->travelTo(Carbon::parse('2026-03-01 09:00', 'Asia/Manila'));
        $loan = $this->releasedLoanFor(startDate: '2026-03-01');
        $this->travelTo(Carbon::parse('2026-03-10 09:00', 'Asia/Manila'));

        $body = ['amount_paid' => 1000, 'payment_date' => '2026-03-11'];

        $recorded = $this->postJson("/api/loans/{$loan->id}/repayments", $body)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_date'])
            ->json('errors.payment_date');

        $previewed = $this->postJson("/api/loans/{$loan->id}/repayments/preview", $body)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_date'])
            ->json('errors.payment_date');

        $this->assertSame($recorded, $previewed);
        $this->assertSame(0, Repayment::where('loan_id', $loan->id)->count());
    }

    public function test_a_preview_dated_today_is_allowed(): void
    {
        $this->travelTo(Carbon::parse('2026-03-01 09:00', 'Asia/Manila'));
        $loan = $this->releasedLoanFor(startDate: '2026-03-01');
        $this->travelTo(Carbon::parse('2026-03-10 09:00', 'Asia/Manila'));

        $this->postJson("/api/loans/{$loan->id}/repayments/preview", ['amount_paid' => 1000, 'payment_date' => '2026-03-10'])
            ->assertOk();
    }

    public function test_just_after_midnight_today_is_the_manila_day(): void
    {
        $this->travelTo(Carbon::parse('2026-03-01 09:00', 'Asia/Manila'));
        $loan = $this->releasedLoanFor(startDate: '2026-03-01');

        // 00:30 in Manila on the 10th is still 16:30 on the 9th in UTC.
        $this->travelTo(Carbon::parse('2026-03-10 00:30', 'Asia/Manila'));
        $this->assertSame('2026-03-09', now()->utc()->toDateString(), 'setup: still the 9th in UTC');

        $this->postJson("/api/loans/{$loan->id}/repayments/preview", ['amount_paid' => 1000, 'payment_date' => '2026-03-10'])
            ->assertOk();

        $recorded = $this->postJson("/api/loans/{$loan->id}/repayments", ['amount_paid' => 1000, 'payment_date' => '2026-03-11'])
            ->assertStatus(422)
            ->json('errors.payment_date');

        $this->postJson("/api/loans/{$loan->id}/repayments/preview", ['amount_paid' => 1000, 'payment_date' => '2026-03-11'])
            ->assertStatus(422)
            ->assertJsonPath('errors.payment_date', $recorded);
    }
}
