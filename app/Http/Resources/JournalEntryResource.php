<?php

namespace App\Http\Resources;

use App\Models\AccountingExpense;
use App\Models\AccountingExpensePayment;
use App\Models\AccountingJournal;
use App\Models\GCashTransaction;
use App\Models\Loan;
use App\Models\LoanAdjustment;
use App\Models\Repayment;
use App\Models\ShareCapitalLedger;
use App\Services\Accounting\AutomaticPoster;
use App\Services\Accounting\ExpenseJournalGuard;
use App\Services\Accounting\ExpenseRecorder;
use App\Services\Branches\InterbranchTransferJournalGuard;
use App\Services\ExistingLoans\ExistingLoanJournalGuard;
use App\Services\GCashJournalGuard;
use App\Services\Savings\SavingsJournalGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * One journal entry, shaped as `JournalEntry` in `src/types/accounting.ts`.
 *
 * ## `created_by` / `posted_by` / `branch_name` are NAMES, not ids
 *
 * All three are typed `string | null` in the contract, and the register renders
 * them straight into a column. Emitting an integer id would satisfy neither the
 * type nor the screen. The ids are already on the row for anyone who needs to
 * follow them (`branch_id`), and a user id is not something a client can
 * resolve — there is no endpoint that would let it.
 *
 * ## `postable_type` is an ALIAS, not the stored class name
 *
 * Same idea, and for a stronger reason. The column stores a fully-qualified
 * class name — `App\Models\Loan` — because this application has no morph map:
 * `Relation::enforceMorphMap()` is called nowhere, so `getMorphClass()` returns
 * the class itself and that is what every posted row on every live database
 * already holds.
 *
 * Emitting it raw would publish the internal namespace on a read endpoint, and
 * a client that pattern-matched on `App\Models\Loan` would break the day a
 * class moved. Introducing a real morph map to fix that is worse: the map
 * rewrites what `getMorphClass()` RETURNS, so every historical row would keep
 * its FQCN while every new row got the short key, and `postable()` would
 * resolve nothing for either half until a backfill migration ran on all ten
 * deployments. Aliasing on the way out changes no data and no lookup — the
 * relation still resolves off the stored class name, exactly as it does today.
 *
 * So the alias lives HERE, in the read layer, deliberately. {@see
 * self::POSTABLE_ALIASES} is API vocabulary, not a storage decision.
 *
 * ## `postable_label` is `whenLoaded`, so a missing load is visible
 *
 * The label is the only one of the three that needs the related row. It is
 * guarded by `whenLoaded` for the same reason `account_code` is on
 * JournalLineResource: a forgotten load must show up as an absent field in a
 * test rather than as one query per row in production. All three callers
 * resolve it — {@see AccountingJournal::scopeWithRegisterRelations()},
 * `AccountingJournalController::respond()` and
 * `AccountingCashAccountController::transfer()`.
 *
 * That resolution is {@see AccountingJournal::attachPostables()},
 * and deliberately NOT `with('postable')`: a morphTo eager-load instantiates
 * every class name it finds in the column, which is a fatal error rather than a
 * null the day one of those classes is renamed. It costs one query per known
 * type present on the page, flat as the page grows, and nothing at all for the
 * rows that have no postable.
 *
 * Which column supplies the label is
 * {@see AccountingJournal::POSTABLE_LABEL_COLUMNS}, on the model
 * rather than here so the query selecting those columns and the resource
 * reading them cannot drift apart.
 *
 * ## `journal_no` is "" on a draft, not null
 *
 * The contract types it as a non-nullable `string` while documenting that it is
 * assigned on post; the frontend's own draft fixture uses `""`. Null would be
 * the more honest database value and it is what the column holds — but emitting
 * null against a `string` type puts `null` into a template that expects text.
 * Empty string is the shape the client already handles (`entry.journal_no ||
 * "this entry"` in `buildReversal`).
 */
class JournalEntryResource extends JsonResource
{
    /**
     * The stable public name for each class that reaches `postable_type`.
     *
     * The lending and expense documents a production path writes:
     * {@see AutomaticPoster::loanRelease()} posts a
     * Loan (`loan_release`), `loanCollection()` a Repayment
     * (`loan_collection`), and {@see ExpenseRecorder}
     * an AccountingExpense (`expense`/`payable`) and an AccountingExpensePayment
     * (`payable`).
     *
     * Phase 2 adds three documents: a balance adjustment
     * (`loan_adjustment`, {@see AutomaticPoster::balanceAdjustment()}), a
     * share capital entry (`share_capital_entry`,
     * {@see AutomaticPoster::shareCapitalEntry()}) and a GCash transaction
     * (`gcash_transaction`, {@see AutomaticPoster::gcashTransaction()}).
     *
     * AutomaticPoster also exposes `allowanceAdjustment()`, `loanFee()`,
     * `creditLossProvision()`, `fundTransfer()` and `walletCharge()`, which
     * each take an untyped `Model $postable` and so can put ANY class in this
     * column, so an unmapped class is a case that has to answer something
     * rather than throw. See {@see self::postableAlias()}.
     *
     * Adding an entry here is a contract change on both sides, which is why it
     * is a curated constant and not `class_basename()` for everything.
     */
    private const POSTABLE_ALIASES = [
        Loan::class => 'loan',
        Repayment::class => 'repayment',
        AccountingExpense::class => 'expense',
        AccountingExpensePayment::class => 'expense_payment',
        LoanAdjustment::class => 'loan_adjustment',
        ShareCapitalLedger::class => 'share_capital_entry',
        GCashTransaction::class => 'gcash_transaction',
    ];

    public function toArray(Request $request): array
    {
        $notReversibleReason = SavingsJournalGuard::reasonNotReversible($this->resource)
            ?? InterbranchTransferJournalGuard::reasonNotReversible($this->resource)
            ?? GCashJournalGuard::reasonNotReversible($this->resource)
            ?? ExpenseJournalGuard::reasonNotReversible($this->resource)
            ?? ExistingLoanJournalGuard::reasonNotReversible($this->resource);

        return [
            'id' => $this->id,
            'journal_no' => (string) ($this->journal_no ?? ''),
            'date' => $this->date?->toDateString(),
            'source' => $this->source,
            'reference' => $this->reference,
            'description' => $this->description,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn () => $this->branch?->name),
            'status' => $this->status,
            'lines' => JournalLineResource::collection($this->whenLoaded('lines')),
            // Centavos. Stored from the persisted lines on post, equal on
            // anything that is not a draft; a draft stores none yet, so it reads
            // its lines (self::totalOf()).
            'total_debit' => $this->totalOf('debit'),
            'total_credit' => $this->totalOf('credit'),
            'reverses_journal_id' => $this->reverses_journal_id,
            'reverses_journal_no' => $this->reversesJournalNo(),
            'reversed_by_journal_id' => $this->reversed_by_journal_id,
            // False only for an entry Savings posted, which is reversed from
            // Savings (SavingsJournalGuard), one an interbranch transfer
            // posted, which is reversed from the transfer
            // (InterbranchTransferJournalGuard), a GCash Cash In or Cash
            // Out, which nothing reverses (GCashJournalGuard), or an expense's
            // or a payment's entry, which is reversed from Expenses & Payables,
            // and the reversal of one (ExpenseJournalGuard), or a registered
            // existing loan's opening position and its reversal, reversed only
            // by voiding the loan (ExistingLoanJournalGuard); the screen hides
            // Reverse and shows the reason. Status checks (draft, already
            // reversed) stay as they were.
            'reversible' => $notReversibleReason === null,
            'not_reversible_reason' => $notReversibleReason,
            // The document that caused this entry. All three are null together
            // and legitimately so: a fund transfer IS the document rather than
            // being raised by one (FundTransferRecorder), a reversal points at
            // the entry it undoes through `reverses_journal_id` and is refused
            // a postable on purpose (JournalPoster::reverse()), and a manual
            // entry never had one.
            'postable_type' => $this->postableAlias(),
            'postable_id' => $this->postable_id,
            'postable_label' => $this->whenLoaded('postable', fn () => $this->postableLabel()),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->full_name),
            'created_at' => $this->created_at,
            'posted_by' => $this->whenLoaded('poster', fn () => $this->poster?->full_name),
            'posted_at' => $this->posted_at,
        ];
    }

    /**
     * A journal's total on one side, in centavos: the stored figure, or a
     * draft's lines added up, so a draft never reads ₱0.00. Every caller loads
     * the lines; a draft without them answers the stored figure rather than one
     * query per row.
     */
    private function totalOf(string $side): int
    {
        if ($this->status === 'draft' && $this->relationLoaded('lines')) {
            return $this->lines->sum(fn ($line): int => (int) $line->{$side});
        }

        return (int) $this->{"total_{$side}"};
    }

    /**
     * The number of the entry this reversal undoes, so a reversal page needs
     * no second request for it. Null, with no query, on anything that isn't a
     * reversal. On a reversal it reads the eager-loaded `reverses` relation
     * (every journal route loads it), and is absent rather than one query per
     * row when a caller forgets to.
     */
    private function reversesJournalNo(): mixed
    {
        if ($this->reverses_journal_id === null) {
            return null;
        }

        return $this->whenLoaded('reverses', fn (): ?string => $this->reverses?->journal_no);
    }

    /**
     * The public name for the stored class, read off the COLUMN rather than the
     * relation — so it is still answered when the row it points at has since
     * been deleted, and it costs no query when nothing was eager-loaded.
     *
     * An unmapped class falls back to the snake-cased basename. That is a best
     * effort and explicitly not part of the contract: it keeps a future
     * posting readable instead of anonymous, it still never emits the
     * namespace, and the fix when one appears is to curate it into
     * {@see self::POSTABLE_ALIASES}.
     */
    private function postableAlias(): ?string
    {
        $type = $this->postable_type;

        if (! is_string($type) || $type === '') {
            return null;
        }

        return self::POSTABLE_ALIASES[$type] ?? Str::snake(class_basename($type));
    }

    /**
     * The source document's own identifier — a loan number, a receipt number, a
     * payee.
     *
     * Null on four different footings, all of them ordinary: no postable at
     * all, a class with no naming column, a class nobody has mapped, and a
     * postable whose row no longer exists. `postable_type` and `postable_id`
     * still answer in every one of those cases.
     */
    private function postableLabel(): ?string
    {
        $postable = $this->postable;

        if ($postable === null) {
            return null;
        }

        foreach (AccountingJournal::POSTABLE_LABEL_COLUMNS[$postable::class] ?? [] as $column) {
            $value = $postable->getAttribute($column);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
