<?php

namespace Tests\Feature;

use App\Models\Borrower;
use App\Models\Branch;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\SavingsIdempotencyKey;
use App\Models\User;
use App\Services\Branches\MemberLock;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * A double click on New Loan → Submit created two identical applications
 * (ClickUp 14zfbg0fydb). The form sends both clicks with one Idempotency-Key,
 * as the savings posts do, so the server creates one loan and answers the
 * second request with it (B1a: the header is optional and used when sent;
 * B3a: keys don't expire).
 *
 * The key keeps only the new loan's id (the money review of #444, replacing
 * B2a's stored loan): a resend gets the loan as it is now, shown as
 * GET /loans/{id} shows it to the caller now.
 */
class LoanCreateIdempotencyTest extends TestCase
{
    use SetupLendyPH;

    private Borrower $borrower;

    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);
        $this->product = LoanProduct::factory()->create();
    }

    public function test_the_same_create_sent_twice_with_one_idempotency_key_creates_one_loan(): void
    {
        $payload = $this->payload();
        $key = (string) Str::uuid();

        $first = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();
        $second = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        $this->assertSame(
            1,
            $this->loans(),
            'Two requests with one Idempotency-Key created applications '
                .$first->json('data.application_number').' and '.$second->json('data.application_number').'.',
        );
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        // The same loan, read again: nothing changed in between.
        $this->assertSame($first->json('data'), $second->json('data'));
        $first->assertHeaderMissing('Idempotent-Replayed');
        $second->assertHeader('Idempotent-Replayed', 'true');
        // The key keeps the loan's id, never the loan as it read then.
        $this->assertSame(['loan_id' => $first->json('data.id')], SavingsIdempotencyKey::query()->where('key', $key)->sole()->response_body);
    }

    public function test_a_resend_after_an_edit_answers_the_loan_as_it_is_now(): void
    {
        $payload = $this->payload();
        $key = (string) Str::uuid();
        $first = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        $edited = $this->putJson('/api/loans/'.$first->json('data.id'), ['principal_amount' => 12000])->assertOk();

        $resent = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($edited->json('data.principal_amount'), $resent->json('data.principal_amount'));
        $this->assertNotSame($first->json('data.principal_amount'), $resent->json('data.principal_amount'));
        $this->assertSame(1, $this->loans());
    }

    /** The round fz member rule, read now: without `borrowers:view` the member shows by name and code only. */
    public function test_a_resend_after_the_user_lost_borrowers_view_shows_only_the_members_name(): void
    {
        $officer = $this->officer();
        $payload = $this->payload();
        $key = (string) Str::uuid();

        $first = $this->actingAs($officer)->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();
        $this->assertArrayHasKey('contact_number', $first->json('data.borrower'));

        Role::where('name', 'loan_officer')->firstOrFail()->revokePermissionTo('borrowers:view');

        $resent = $this->actingAs($officer->fresh())->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $resent->json('data.id'));
        $this->assertSame(['id', 'full_name', 'borrower_code'], array_keys($resent->json('data.borrower')));
    }

    /** A loan outside the caller's branches answers the 404 of a missing one, as GET /loans/{id} does. */
    public function test_a_resend_whose_loan_left_the_users_branches_answers_404(): void
    {
        $officer = $this->officer();
        $payload = $this->payload();
        $key = (string) Str::uuid();
        $first = $this->actingAs($officer)->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        DB::table('loans')->where('id', $first->json('data.id'))->update(['branch_id' => Branch::factory()->create()->id]);

        $this->actingAs($officer->fresh())->getJson('/api/loans/'.$first->json('data.id'))->assertNotFound();
        $this->actingAs($officer->fresh())->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])
            ->assertNotFound()
            ->assertHeaderMissing('Idempotent-Replayed')
            ->assertJsonMissingPath('data');
        $this->assertSame(1, $this->loans());
    }

    /** When the member left the caller's branches too, the create's own member check answers first. */
    public function test_a_resend_after_the_members_branch_left_the_users_branches_shows_nothing_of_the_loan(): void
    {
        $officer = $this->officer();
        $payload = $this->payload();
        $key = (string) Str::uuid();
        $this->actingAs($officer)->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        $elsewhere = Branch::factory()->create();
        $officer->branches()->sync([$elsewhere->id]);
        $officer->update(['branch_id' => $elsewhere->id]);

        $this->actingAs($officer->fresh())->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('borrower_id')
            ->assertJsonMissingPath('data');
        $this->assertSame(1, $this->loans());
    }

    public function test_a_resend_after_the_draft_was_deleted_answers_404(): void
    {
        $payload = $this->payload();
        $key = (string) Str::uuid();
        $first = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();
        $this->deleteJson('/api/loans/'.$first->json('data.id'))->assertOk();

        $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertNotFound();
        $this->assertSame(0, $this->loans());
    }

    public function test_the_same_key_with_a_different_body_is_refused_and_creates_nothing(): void
    {
        $key = (string) Str::uuid();
        $this->postJson('/api/loans', $this->payload(), ['Idempotency-Key' => $key])->assertCreated();

        $this->postJson('/api/loans', $this->payload(['principal_amount' => 12000]), ['Idempotency-Key' => $key])
            ->assertUnprocessable()
            ->assertJsonPath('errors.idempotency_key.0', 'This Idempotency-Key was already used for a different request. Send a new key for a new request.');

        $this->assertSame(1, $this->loans());
    }

    public function test_a_refused_create_keeps_no_key_so_it_can_be_sent_again(): void
    {
        $product = LoanProduct::factory()->create(['min_amount' => 0, 'max_amount' => 20000]);
        $key = (string) Str::uuid();

        // Refused inside the create's own transaction, after the key row was written.
        $this->postJson('/api/loans', $this->payload(['loan_product_id' => $product->id, 'principal_amount' => 50000]), ['Idempotency-Key' => $key])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('principal_amount');
        $this->assertFalse(SavingsIdempotencyKey::query()->where('key', $key)->exists(), 'The refused create kept its key.');
        $this->assertSame(0, $this->loans());

        $this->postJson('/api/loans', $this->payload(['loan_product_id' => $product->id, 'principal_amount' => 15000]), ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(1, $this->loans());
    }

    public function test_without_the_header_every_create_is_a_new_loan_as_before(): void
    {
        $this->postJson('/api/loans', $this->payload())->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->postJson('/api/loans', $this->payload())->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(2, $this->loans());
        $this->assertSame(0, SavingsIdempotencyKey::query()->count());
    }

    public function test_a_key_that_is_not_a_uuid_is_refused_in_words(): void
    {
        $this->postJson('/api/loans', $this->payload(), ['Idempotency-Key' => 'double-click-1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.idempotency_key.0', 'The Idempotency-Key header must be a UUID.');

        $this->assertSame(0, $this->loans());
    }

    public function test_another_users_identical_key_creates_their_own_loan(): void
    {
        $payload = $this->payload();
        $key = (string) Str::uuid();
        $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        $colleague = User::factory()->create(['branch_id' => $this->branch->id]);
        $colleague->assignRole('admin');
        $this->actingAs($colleague);

        $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(2, $this->loans());
    }

    /**
     * A twin that read no stored reply, while the first create was still in
     * flight: its key insert hits the unique index once the first commits,
     * and it answers the first one's reply. Staged by taking the first
     * create's key row away and putting it back just after the twin's last
     * look, as a commit landing there would.
     */
    public function test_a_concurrent_twin_gets_the_first_creates_reply(): void
    {
        $payload = $this->payload();
        $key = (string) Str::uuid();
        $first = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        $row = (array) DB::table('savings_idempotency_keys')->where('user_id', $this->admin->id)->where('key', $key)->first();
        DB::table('savings_idempotency_keys')->where('id', $row['id'])->delete();

        $looks = 0;
        DB::listen(function (QueryExecuted $query) use (&$looks, $row): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, '`savings_idempotency_keys`') && ++$looks === 2) {
                DB::table('savings_idempotency_keys')->insert($row);
            }
        });

        $twin = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key]);

        $twin->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        // Before the member lock, under it, and after its insert hit the index.
        $this->assertSame(3, $looks, 'The twin did not reach the key insert, so the race was not staged.');
        $this->assertSame($first->json('data.id'), $twin->json('data.id'));
        $this->assertSame(1, $this->loans());
    }

    public function test_a_replay_is_answered_while_the_members_lock_is_held(): void
    {
        $payload = $this->payload();
        $key = (string) Str::uuid();
        $first = $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])->assertCreated();

        $lock = Cache::lock(MemberLock::key($this->borrower->id), 60);
        $this->assertTrue($lock->get());

        try {
            $this->postJson('/api/loans', $payload, ['Idempotency-Key' => $key])
                ->assertCreated()
                ->assertHeader('Idempotent-Replayed', 'true')
                ->assertJsonPath('data.id', $first->json('data.id'));

            // The lock was in force: a new create for the member waits on it.
            $this->postJson('/api/loans', $payload, ['Idempotency-Key' => (string) Str::uuid()])
                ->assertConflict()
                ->assertJsonPath('message', MemberLock::BUSY);
        } finally {
            $lock->release();
        }

        $this->assertSame(1, $this->loans());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'borrower_id' => $this->borrower->id,
            'loan_product_id' => $this->product->id,
            'principal_amount' => 10000,
            'start_date' => now()->toDateString(),
            ...$overrides,
        ];
    }

    private function loans(): int
    {
        return Loan::query()->where('borrower_id', $this->borrower->id)->count();
    }

    /** A loan officer in the member's branch: `loans:create` and `borrowers:view`, without `branches:view_all`. */
    private function officer(): User
    {
        $officer = User::factory()->inBranches($this->branch)->create();
        $officer->assignRole('loan_officer');

        return $officer;
    }
}
