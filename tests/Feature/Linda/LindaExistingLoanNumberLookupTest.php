<?php

namespace Tests\Feature\Linda;

use App\Models\LindaQuestion;
use App\Models\Loan;
use App\Models\User;
use App\Services\Linda\Model\FakeModel;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Linda finds a registered existing loan by its EXST- number (CRM task
 * LLMP-1), as she finds LN- numbers: answered on the server with the loan
 * lookup's own permission and branch scope, never sent to the model, typed
 * with or without its padding, dash or case.
 */
class LindaExistingLoanNumberLookupTest extends LindaAnswersTestCase
{
    private const URL = '/api/linda/chat';

    private User $asker;

    private FakeModel $fake;

    private Loan $loan;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'fake');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);
        $this->asker = $this->headOffice(['reports:view', 'loans:view', 'borrowers:view', 'payments:view', 'linda:use']);

        $this->loan = $this->releaseTo($this->member($this->branch, 'Juan', 'Dela Cruz'), 60000);
        $this->loan->forceFill(['loan_account_number' => 'EXST-00012', 'external_loan_no' => 'OLD-2019-0042'])->save();
    }

    /** @return array<string, array{string}> */
    public static function questions(): array
    {
        return [
            'as stored' => ['What is the status of EXST-00012?'],
            'lower case, unpadded' => ['status of exst-12'],
            'six digits' => ['Status of EXST-000012'],
            'a space' => ['How about EXST 12?'],
            'nothing between' => ['Status of EXST00012'],
            'tl' => ['Kumusta ang utang EXST-00012?'],
        ];
    }

    #[DataProvider('questions')]
    public function test_an_exst_number_is_a_loan_lookup_answered_on_the_server(string $question): void
    {
        $response = $this->actingAs($this->asker)->postJson(self::URL, ['message' => $question])->assertOk();

        $this->assertSame([], $this->fake->requests, 'The model was asked: '.$question);
        $this->assertSame('loan_details', $response->json('data.intent'));
        $this->assertStringStartsWith('EXST-00012 (Loan No. OLD-2019-0042) for ', (string) $response->json('data.answer'));
        $this->assertSame([$this->loan->id], LindaQuestion::query()->latest('id')->firstOrFail()->loan_ids);
    }

    public function test_an_exst_number_on_no_loan_is_not_found_and_stays_on_the_server(): void
    {
        $response = $this->actingAs($this->asker)->postJson(self::URL, ['message' => 'Status of EXST-00099'])->assertOk();

        $this->assertSame([], $this->fake->requests);
        $this->assertSame('not_found', LindaQuestion::query()->latest('id')->firstOrFail()->outcome);
        $this->assertStringContainsString('EXST-00099', (string) $response->json('data.answer'));
    }
}
