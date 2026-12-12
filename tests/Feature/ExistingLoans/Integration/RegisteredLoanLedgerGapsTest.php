<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Services\Accounting\OpeningBalancePoster;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;
use Tests\Traits\PostsJournals;

/**
 * Plan §3.5: the ledger-gaps report lists registered existing loans as
 * registered, with whether the opening position posted, and the ones
 * registered before the opening balances were finalised (nothing posted)
 * for the accountant. CSV imports keep reading as imported.
 */
class RegisteredLoanLedgerGapsTest extends TestCase
{
    use BuildsRegistrations;
    use PostsJournals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->seedChartOfAccounts();
    }

    public function test_it_lists_each_registered_loan_with_whether_its_opening_position_posted(): void
    {
        // Registered before the opening balances were finalised: nothing posted.
        $early = $this->registered(['external_loan_no' => 'OLD-0001']);

        app(OpeningBalancePoster::class)->post(
            [
                ['account_id' => $this->account('1010'), 'debit' => 100000, 'credit' => 0],
                ['account_id' => $this->account(OpeningBalancePoster::OPENING_EQUITY_CODE), 'debit' => 0, 'credit' => 100000],
            ],
            '2026-06-30',
            ['reference' => OpeningBalancePoster::REFERENCE],
            null,
            $this->admin->id,
        );

        $id = $this->draft(['external_loan_no' => 'OLD-0002', 'confirm_duplicate' => true]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $inOpening = $this->confirm($id, body: ['in_opening_balances' => true])->assertCreated()->json('data.id');

        $id = $this->draft(['external_loan_no' => 'OLD-0003', 'confirm_duplicate' => true]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $posted = $this->confirm($id, body: ['in_opening_balances' => false])->assertCreated()->json('data.id');

        $imported = $this->saveEntry()->assertCreated()->json('data.id');

        $rows = collect($this->getJson('/api/accounting/ledger-gaps')->assertOk()->json('data'))
            ->where('kind', 'release')
            ->keyBy('record_id');

        $this->assertSame('not_posted', $rows[$early->id]['opening_position']);
        $this->assertSame('Not posted: registered before the opening balances were finalised', $rows[$early->id]['opening_position_label']);
        $this->assertStringStartsWith('Registered existing loan, registered before the opening balances were finalised: nothing posted.', $rows[$early->id]['reason']);
        $this->assertSame('EXST-00001', $rows[$early->id]['reference']);
        $this->assertSame('2026-01-15', $rows[$early->id]['date']);

        $this->assertSame('in_opening_balances', $rows[$inOpening]['opening_position']);
        $this->assertStringContainsString('already in the opening balances', $rows[$inOpening]['reason']);

        $this->assertSame('posted', $rows[$posted]['opening_position']);
        $this->assertStringContainsString('its opening position posted', $rows[$posted]['reason']);

        foreach ([$early->id, $inOpening, $posted] as $loanId) {
            $this->assertTrue($rows[$loanId]['registered']);
            $this->assertFalse($rows[$loanId]['imported']);
        }

        $this->assertTrue($rows[$imported]['imported']);
        $this->assertFalse($rows[$imported]['registered']);
        $this->assertNull($rows[$imported]['opening_position']);
        $this->assertStringStartsWith('Imported loan', $rows[$imported]['reason']);

        // "Imported only" leaves registered loans out.
        $only = collect($this->getJson('/api/accounting/ledger-gaps?imported=only')->assertOk()->json('data'))->where('kind', 'release');
        $this->assertSame([$imported], $only->pluck('record_id')->values()->all());
    }
}
