<?php

namespace Tests\Feature;

use App\Models\Borrower;
use App\Models\Loan;
use App\Models\LoanProduct;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * A double click on New Loan → Submit created two identical applications
 * (ClickUp 14zfbg0fydb). The form sends both clicks with one Idempotency-Key,
 * as the savings posts do, so the server creates one loan and answers the
 * second request with the first one's reply.
 */
class LoanCreateIdempotencyTest extends TestCase
{
    use SetupLendyPH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    public function test_the_same_create_sent_twice_with_one_idempotency_key_creates_one_loan(): void
    {
        $borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);
        $payload = [
            'borrower_id' => $borrower->id,
            'loan_product_id' => LoanProduct::factory()->create()->id,
            'principal_amount' => 10000,
            'start_date' => now()->toDateString(),
        ];
        $key = (string) Str::uuid();

        $first = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();
        $second = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        $this->assertSame(
            1,
            Loan::query()->where('borrower_id', $borrower->id)->count(),
            'Two requests with one Idempotency-Key created applications '
                .$first->json('data.application_number').' and '.$second->json('data.application_number').'.',
        );
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $second->assertHeader('Idempotent-Replayed', 'true');
    }
}
