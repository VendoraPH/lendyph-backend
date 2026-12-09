<?php

use App\Models\Loan;
use App\Models\Repayment;
use App\Services\Cic\Records\CicRecord;
use App\Services\Cic\Records\CicRecordBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Cic\Records\CicRecordsFixtures;
use Tests\TestCase;

uses(TestCase::class, CicRecordsFixtures::class);

/*
 * Existing Loans plan §6.1: CIC reports a registered existing loan as it
 * reports an imported one, and its last payment (CI17, CI28) is the latest
 * of its past payments and Lendy's own, on or before the reference date.
 */

beforeEach(fn () => $this->cicOn());

/** The CIC fixture loan's overrides for a registered existing loan. */
const REGISTERED_CIC_LOAN = [
    'loan_account_number' => null,
    'external_loan_no' => 'OLD-77',
    'imported_arrears_baseline' => '2026-10-31',
    'registration_source' => Loan::REGISTRATION_SOURCE_EXISTING_LOAN,
];

/**
 * Registers `$loan` with past payments (Y-m-d => pesos).
 *
 * @param  array<string, string>  $payments
 */
function registeredCicLoan(Loan $loan, array $payments): Loan
{
    $registrationId = DB::table('existing_loan_registrations')->insertGetId([
        'status' => 'registered',
        'branch_id' => $loan->branch_id,
        'borrower_id' => $loan->borrower_id,
        'loan_id' => $loan->id,
        'as_of_date' => '2026-10-31',
        'registered_at' => '2026-11-02 09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('loans')->where('id', $loan->id)->update(['registration_id' => $registrationId, 'registered_at' => '2026-11-02 09:00:00']);

    $sequence = 0;
    foreach ($payments as $date => $amount) {
        DB::table('historical_payments')->insert([
            'loan_id' => $loan->id,
            'registration_id' => $registrationId,
            'sequence' => ++$sequence,
            'payment_date' => $date,
            'amount' => $amount,
            'method' => 'cash',
            'principal_applied' => $amount,
            'allocations' => '[]',
            'created_at' => now(),
        ]);
    }

    return $loan->fresh();
}

function registeredCicValues(string $key, string $date = '2026-11-30'): array
{
    $set = app(CicRecordBuilder::class)->build(Carbon::parse($date));

    return collect($set->ofType('CI'))->first(fn (CicRecord $r) => $r->key === $key)->values;
}

it('reports a registered loan\'s latest past payment as its last payment, like an imported loan with no request date', function () {
    registeredCicLoan($this->cicLoan(overrides: REGISTERED_CIC_LOAN), ['2026-09-20' => '500.00', '2026-10-20' => '777.40']);

    $v = registeredCicValues('OLD-77');

    expect($v['CI7'])->toBe('OLD-77')
        ->and($v)->not->toHaveKey('CI14')
        ->and($v['CI17'])->toBe('20102026')
        ->and($v['CI28'])->toBe('777');

    // Only payments on or before the reference date.
    expect(registeredCicValues('OLD-77', '2026-09-30')['CI17'])->toBe('20092026');
});

it('reports a Lendy payment after the past ones as the last payment', function () {
    $loan = registeredCicLoan($this->cicLoan(overrides: REGISTERED_CIC_LOAN), ['2026-10-20' => '777.40']);
    Repayment::factory()->create(['loan_id' => $loan->id, 'payment_date' => '2026-11-05', 'amount_paid' => 1200, 'status' => 'posted']);

    $v = registeredCicValues('OLD-77');

    expect($v['CI17'])->toBe('05112026')->and($v['CI28'])->toBe('1200');
});
