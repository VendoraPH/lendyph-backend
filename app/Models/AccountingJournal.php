<?php

namespace App\Models;

use App\Exceptions\PostedJournalIsImmutableException;
use App\Http\Resources\JournalEntryResource;
use App\Services\Accounting\ExpenseJournalGuard;
use App\Services\BranchAccess;
use App\Services\Branches\InterbranchTransferJournalGuard;
use App\Services\Savings\SavingsJournalGuard;
use App\Support\StaffRouteBinding;
use App\Traits\Auditable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One double-entry transaction: a header plus at least two lines.
 *
 * WRITE THROUGH App\Services\Accounting\JournalPoster, ALWAYS. This model is
 * the shape of a journal and the guard on its immutability; the poster is the
 * only thing that knows how to produce a valid one — allocating the number,
 * recomputing the totals from the persisted lines, and checking every account
 * is still postable at the moment of posting rather than at the moment of
 * drafting.
 *
 * @property int $id
 * @property string|null $journal_no
 * @property string $date
 * @property string $source
 * @property string|null $reference
 * @property string $description
 * @property int|null $branch_id
 * @property string $status
 * @property int $total_debit
 * @property int $total_credit
 * @property int|null $reverses_journal_id
 * @property int|null $reversed_by_journal_id
 * @property string|null $postable_type
 * @property int|null $postable_id
 * @property int|null $created_by
 * @property int|null $posted_by
 */
class AccountingJournal extends Model
{
    /**
     * Who drafted, posted and reversed. The journal itself already records
     * `created_by`/`posted_by`, so this is for the third case the columns
     * cannot hold: the narrow status write a reversal makes on the ORIGINAL
     * entry, which changes a posted row without changing who posted it.
     */
    use Auditable, HasFactory;

    /** The `JE` in `JE-000154`. Allocated by JournalPoster on post. */
    public const CODE_PREFIX = 'JE';

    /**
     * Every `JournalSource` in `src/types/accounting.ts`, plus `share_capital`
     * — which the TypeScript union does not have and needs; see the migration.
     *
     * Mirrors the column's enum exactly. A value absent here is a value no
     * posting rule can ask for.
     *
     * ## Eighteen of these have a writer. One does not, and that is a policy
     *
     * The list is the column's enum, not an inventory of live behaviour, and
     * reading it as one has already misled people. What writes each value
     * once accounting round C is in (the Phase 2 rules are called by their
     * lending services once those are wired):
     *
     * | source            | written by                                              |
     * |-------------------|---------------------------------------------------------|
     * | `loan_release`    | PostingRules::loanRelease(), via AutomaticPoster         |
     * | `loan_collection` | PostingRules::loanCollection(), via AutomaticPoster      |
     * | `loan_fee`        | PostingRules::loanFee()                                  |
     * | `gcash`           | PostingRules::walletCharge() — a wallet's own fee        |
     * | `expense`         | ExpenseRecorder, cash expense                            |
     * | `payable`         | ExpenseRecorder, accrual AND its later settlement        |
     * | `transfer`        | FundTransferRecorder, PostingRules::fundTransfer()       |
     * | `credit_loss`     | PostingRules::creditLossProvision(), restructureWriteOff() (J2), allowanceAdjustment() |
     * | `manual`          | StoreJournalRequest — forced, a client cannot choose     |
     * | `reversal`        | JournalPoster::reverse()                                 |
     * | `adjustment`      | PostingRules::balanceAdjustment(), via AutomaticPoster   |
     * | `share_capital`   | PostingRules::shareCapitalEntry(), via AutomaticPoster   |
     * | `cash_in`         | PostingRules::gcashTransaction(), via AutomaticPoster    |
     * | `cash_out`        | PostingRules::gcashTransaction(), via AutomaticPoster    |
     * | `opening_balance` | RecordOpeningBalances (the CLI) and the Opening Balances screen (C2) |
     * | `bank_transaction`| the reconciliation actions (C5): a suspense line from a bank account |
     * | `cash_transaction`| the reconciliation actions (C5): a suspense line from any other money account |
     * | `closing`         | YearEndCloser: one per branch at the year-end close (C3) |
     *
     * ### `penalty` is reserved and always will be — it is a decision
     *
     * Not an unfinished feature. This organisation keeps penalties on a CASH
     * basis: a penalty is credited to `penalty_income` as a LINE inside the
     * `loan_collection` journal, at the moment it is collected, and penalty
     * accrual writes no journal at all. {@see
     * \App\Services\Accounting\PostingRules::loanCollection()} carries the full
     * rationale — read it before adding anything that posts with this source,
     * because an accrual event here needs the reversing entry a cash-basis book
     * does not have, and half of that pair is worse than neither.
     *
     * The same decision is why {@see AccountingAccountMapping} maps
     * `penalty_receivable` and nothing ever posts to it.
     *
     * Note `AccountingJournalController::index()` accepts `?source=penalty` as
     * a valid filter, so the API advertises a source that cannot return rows.
     * That is deliberate — see the filter's note there.
     *
     * `cash_in` and `cash_out` are GCash counter transactions, not cash moved
     * between the organisation's own accounts, which still posts as
     * `transfer`.
     *
     * ### `closing` is left out of the income statement
     *
     * A closing journal, and the reversal of one (a reopened year), moves the
     * year's result from income and expense into the `net_surplus` account.
     * IncomeStatementBuilder leaves both out, so a closed year's income
     * statement reads as it did before the close. It was the last value of the
     * column's enum (migration 2026_11_09_203100).
     *
     * ### Savings & Deposits (Phase 3)
     *
     * `savings` (deposits, withdrawals and closing payouts), `savings_interest`
     * (interest runs and the interest credited at close), `time_deposit`
     * (placements) and `time_deposit_settlement` (maturity, rollover and early
     * termination), appended after `closing` by migration 2026_11_10_500100.
     *
     * ### Existing Loans Registration
     *
     * `existing_loan`: a registered existing loan's opening position, Dr loans
     * receivable / Cr 3050 Opening Balance Equity for its principal owed
     * (AutomaticPoster::existingLoanOpening(), plan D4), appended by migration
     * 2026_12_09_100450.
     */
    public const SOURCES = [
        'loan_release',
        'loan_collection',
        'penalty',
        'loan_fee',
        'gcash',
        'cash_transaction',
        'bank_transaction',
        'cash_in',
        'cash_out',
        'expense',
        'payable',
        'transfer',
        'manual',
        'adjustment',
        'reversal',
        'opening_balance',
        'credit_loss',
        'share_capital',
        'closing',
        'savings',
        'savings_interest',
        'time_deposit',
        'time_deposit_settlement',
        'existing_loan',
    ];

    /**
     * Which column names each kind of source document to a human. The first one
     * holding a value wins.
     *
     * Read by {@see JournalEntryResource} to emit
     * `postable_label`, and by {@see self::attachPostables()} to decide both
     * WHICH classes are resolved and which columns are selected — all from this
     * one list, so the query and the read cannot drift apart.
     *
     * Loan comes from AutomaticPoster::loanRelease() and
     * restructureRelease() (J1 on the new loan, J2 on the source), Repayment
     * from loanCollection(), and the two expense rows from ExpenseRecorder.
     * Phase 2 adds LoanAdjustment (balanceAdjustment()), ShareCapitalLedger
     * (shareCapitalEntry()) and GCashTransaction (gcashTransaction()).
     * AutomaticPoster::allowanceAdjustment() and the older loanFee(),
     * creditLossProvision(), fundTransfer() and walletCharge() take an
     * untyped `Model $postable`; a class they bring that is not here reads
     * with no label. Phase 3 adds SavingsTransaction (savingsTransaction() and
     * savingsInterestCredit()), SavingsInterestRun (savingsInterestRun(), which
     * the journal's own description names) and TimeDeposit
     * (timeDepositPlacement() and timeDepositSettlement()).
     *
     * AccountingExpensePayment is deliberately empty: nothing on the payment
     * row names it. The payee lives on its parent expense, and reaching through
     * for it would mean a nested eager-load across a morphTo for a string the
     * journal's own `description` already carries ("Payable settled — {payee}").
     *
     * @var array<class-string, list<string>>
     */
    public const POSTABLE_LABEL_COLUMNS = [
        Loan::class => ['loan_account_number', 'application_number'],
        Repayment::class => ['receipt_number'],
        AccountingExpense::class => ['payee'],
        AccountingExpensePayment::class => [],
        LoanAdjustment::class => ['adjustment_number'],
        ShareCapitalLedger::class => ['reference'],
        GCashTransaction::class => ['reference_no'],
        SavingsTransaction::class => ['reference'],
        SavingsInterestRun::class => [],
        TimeDeposit::class => ['certificate_number'],
    ];

    public const STATUSES = ['draft', 'posted', 'reversed'];

    /**
     * Statuses that count as real history.
     *
     * A REVERSED entry is still a posted fact: it happened, it was believed,
     * and its reversal is a second entry that nets it to zero. Reporting must
     * include both or neither — including only the reversal would leave every
     * reversed account showing the mirror image of a transaction it no longer
     * has, and the trial balance would report an imbalance that does not exist.
     * This is the single easiest thing in the module to get wrong.
     */
    public const HISTORICAL_STATUSES = ['posted', 'reversed'];

    /**
     * The longest chain of reversals self::endsReversed() and its SQL twin
     * follow: far beyond any real one, so a damaged link can't loop.
     */
    public const MAX_REVERSALS = 100;

    protected $table = 'accounting_journals';

    /**
     * `journal_no`, `status`, `total_debit`, `total_credit`, `posted_by` and
     * `posted_at` are deliberately absent.
     *
     * All six are decided by JournalPoster and written on the model directly,
     * so a request body carrying any of them is dropped at mass assignment
     * rather than trusted. A client that could set `status` could put an
     * unbalanced entry into the books with a number of its choosing; a client
     * that could set `total_debit` could make the header disagree with its own
     * lines, which is the one thing no report would ever catch.
     */
    protected $fillable = [
        'date',
        'source',
        'reference',
        'description',
        'branch_id',
        'reverses_journal_id',
        'postable_type',
        'postable_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'posted_at' => 'datetime',
            'branch_id' => 'integer',
            'total_debit' => 'integer',
            'total_credit' => 'integer',
            'reverses_journal_id' => 'integer',
            'reversed_by_journal_id' => 'integer',
            'postable_id' => 'integer',
            'created_by' => 'integer',
            'posted_by' => 'integer',
        ];
    }

    /**
     * Immutability, enforced on the model rather than trusted to callers.
     *
     * Everything that reaches the database goes through an Eloquent save
     * somewhere, so this is the narrowest place that catches every writer —
     * a controller, a console command, a future importer, a tinker session
     * during an incident. The API refuses these attempts with a 422 well
     * before they get here; this exists for the paths that do not go through
     * the API at all.
     */
    protected static function booted(): void
    {
        static::updating(function (self $journal): void {
            $wasStatus = (string) $journal->getOriginal('status');

            // A draft is a work in progress and may change freely.
            if ($wasStatus === 'draft') {
                return;
            }

            $changing = array_keys($journal->getDirty());

            // The ONE write a posted entry may take: a reversal marking it
            // reversed and linking to its mirror. Both columns move together
            // and only in that direction — `updated_at` rides along because
            // Eloquent stamps it on every save.
            $narrow = ['status', 'reversed_by_journal_id', 'updated_at'];
            $isNarrowWrite = $wasStatus === 'posted'
                && array_diff($changing, $narrow) === []
                && (! $journal->isDirty('status') || $journal->status === 'reversed');

            if ($isNarrowWrite) {
                return;
            }

            throw PostedJournalIsImmutableException::update(
                (int) $journal->id,
                $wasStatus,
                array_values(array_diff($changing, ['updated_at'])),
            );
        });

        static::deleting(function (self $journal): void {
            if ($journal->status !== 'draft') {
                throw PostedJournalIsImmutableException::delete((int) $journal->id, (string) $journal->status);
            }
        });
    }

    /** @return HasMany<AccountingJournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(AccountingJournalLine::class, 'accounting_journal_id')->orderBy('line_no');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** The entry this one undoes. Set on a reversal. */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_journal_id');
    }

    /** The entry that undid this one. Set when this one is reversed. */
    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_journal_id');
    }

    /**
     * Whether the chain of reversals that starts at `$journal` ends on a
     * reversal, so the entry stands undone in the books.
     *
     * JournalPoster::reverse() marks the entry it reverses `reversed` and links
     * it to the reversal (`reversed_by_journal_id`); the reversal is posted,
     * and can be reversed the same way. So an entry reversed once,
     * three times, … stands undone, and one reversed twice, four times, …
     * stands again. `$reversalOf` reads the next entry: the relation, or the
     * row under a lock (ExpenseRecorder::pay()). self::reversedIdsSql() is the
     * SQL twin.
     *
     * @param  Closure(self): ?self  $reversalOf
     */
    public static function endsReversed(?self $journal, Closure $reversalOf): bool
    {
        $reversed = false;

        for ($reversals = 0; $reversals < self::MAX_REVERSALS && $journal !== null
            && $journal->status === 'reversed' && $journal->reversed_by_journal_id !== null; $reversals++) {
            $reversed = ! $reversed;
            $journal = $reversalOf($journal);
        }

        return $reversed;
    }

    /**
     * The ids of the journals that stand reversed: the SQL twin of
     * self::endsReversed(). It follows `reversed_by_journal_id` from each
     * reversed journal, counting the reversals, and keeps the journals whose
     * chain holds an odd number of them.
     *
     * With `$asOf` (Y-m-d), only reversals dated on or before it count, so the
     * chain stops at the first one dated after it: the journals that stood
     * reversed on that date. Reversals are never dated before the entry they
     * reverse (ReverseJournalRequest).
     *
     * @return array{0: string, 1: list<string>} the SELECT, and its bindings
     */
    public static function reversedIdsSql(?string $asOf = null): array
    {
        $max = self::MAX_REVERSALS;
        $onTime = $asOf === null ? '' : ' AND reversal.date <= ?';

        $sql = <<<SQL
            WITH RECURSIVE reversal_chain (reversed_journal_id, journal_id, reversals) AS (
                SELECT reversed.id, reversal.id, 1
                FROM accounting_journals AS reversed
                JOIN accounting_journals AS reversal ON reversal.id = reversed.reversed_by_journal_id
                WHERE reversed.status = 'reversed'{$onTime}
                UNION ALL
                SELECT chain.reversed_journal_id, reversal.id, chain.reversals + 1
                FROM reversal_chain AS chain
                JOIN accounting_journals AS reversed ON reversed.id = chain.journal_id
                JOIN accounting_journals AS reversal ON reversal.id = reversed.reversed_by_journal_id
                WHERE reversed.status = 'reversed' AND chain.reversals < {$max}{$onTime}
            )
            SELECT chain.reversed_journal_id
            FROM reversal_chain AS chain
            GROUP BY chain.reversed_journal_id
            HAVING MOD(MAX(chain.reversals), 2) = 1
            SQL;

        return [$sql, $asOf === null ? [] : [$asOf, $asOf]];
    }

    /** The lending event that caused this entry — a Loan, a Repayment. */
    public function postable(): MorphTo
    {
        return $this->morphTo();
    }

    /** Entries the trial balance and the general ledger count. */
    public function scopeHistorical(Builder $query): Builder
    {
        return $query->whereIn('status', self::HISTORICAL_STATUSES);
    }

    /**
     * Resolves `postable` for a set of entries, one query per KNOWN type.
     *
     * ## Why this is not `with('postable')`
     *
     * Because `with('postable')` takes the journal register down completely
     * the first time a model class is renamed.
     *
     * This application has no morph map, so the column holds a fully-qualified
     * class name. Eloquent's morphTo eager-load resolves each distinct type by
     * doing `new $class` ({@see MorphTo::createModelByType()}), which is a
     * fatal `Error` — not an exception a handler softens — when the class is
     * gone. One such row anywhere in a page answers 500 for the whole page,
     * for every user, on a screen that renders fine today because nothing
     * currently dereferences the relation. Ten deployments hold these strings.
     *
     * Eloquent gives no way to tell a morphTo "load only these types": the
     * dictionary is built in `addEagerConstraints()` before any `with()`
     * closure runs, and `getDictionary()` is a getter. So the load is done
     * here instead, from {@see self::POSTABLE_LABEL_COLUMNS} — a closed list
     * of classes that are referenced as `::class` and therefore cannot
     * silently stop existing.
     *
     * ## The cost
     *
     * One keyed query per known type PRESENT, so a handful on a mixed
     * register and zero on a page of transfers — and flat as the page grows
     * from 15 rows to 100, which is the property
     * `test_the_register_resolves_postables_without_going_n_plus_1()` pins.
     *
     * Each query selects the key plus the label column and nothing else:
     * `loans` is 54 columns wide, and the register wants one string from it.
     * A type with no label column is skipped entirely rather than queried for
     * nothing.
     *
     * ## Every entry ends up with the relation SET
     *
     * Including the ones with no postable, an unmapped class, or a row that
     * has since been deleted — all three get null. `postable_label` is
     * `whenLoaded`-guarded in JournalEntryResource, so setting it on every
     * entry is what keeps the field present-and-null instead of absent, and
     * absent is a different shape to a typed client.
     *
     * @param  EloquentCollection<int, self>  $journals
     */
    public static function attachPostables(EloquentCollection $journals): void
    {
        if ($journals->isEmpty()) {
            return;
        }

        $journals->each(static fn (self $journal) => $journal->setRelation('postable', null));

        foreach (self::POSTABLE_LABEL_COLUMNS as $class => $columns) {
            if ($columns === []) {
                continue;
            }

            $entries = $journals->where('postable_type', $class)->whereNotNull('postable_id');

            if ($entries->isEmpty()) {
                continue;
            }

            /** @var EloquentCollection<int, Model> $documents */
            $documents = $class::query()
                // `id` always: it is what the entries are matched back on.
                ->select(array_values(array_unique(['id', ...$columns])))
                ->whereIn('id', $entries->pluck('postable_id')->unique()->all())
                ->get()
                ->keyBy('id');

            foreach ($entries as $entry) {
                $entry->setRelation('postable', $documents->get($entry->postable_id));
            }
        }
    }

    /** {@see self::attachPostables()}, for one entry already in hand. */
    public function loadPostable(): static
    {
        self::attachPostables(new EloquentCollection([$this]));

        return $this;
    }

    /** Everything a journal screen needs, without going N+1 across a page. */
    public function scopeWithRegisterRelations(Builder $query): Builder
    {
        return $query
            ->with([
                'lines.account:id,code,name',
                'branch:id,name',
                'creator:id,first_name,last_name',
                'poster:id,first_name,last_name',
                // `source` and the postable tell SavingsJournalGuard and
                // ExpenseJournalGuard whether a reversal undid a savings or an
                // expense entry, with no query per row.
                'reverses:id,journal_no,source,postable_type,postable_id',
            ])
            // Runs on the page `paginate()` produces — `paginate()` goes
            // through `get()`, which applies these. Here rather than left to
            // callers so the register cannot forget it and quietly drop
            // `postable_label` from every row.
            ->afterQuery(static function (EloquentCollection $journals): EloquentCollection {
                self::attachPostables($journals);
                SavingsJournalGuard::preload($journals);
                InterbranchTransferJournalGuard::preload($journals);
                ExpenseJournalGuard::preload($journals);

                return $journals;
            });
    }

    /**
     * Every `{journal}` route parameter resolves only to a row in a branch the
     * signed-in user may see (BranchAccess); a row with no branch only for
     * `branches:view_all`. Another branch's row answers 404 before any
     * validation runs. Without a signed-in user the binding is unscoped.
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return StaffRouteBinding::scope(
            parent::resolveRouteBindingQuery($query, $value, $field),
            fn ($query, User $user) => app(BranchAccess::class)->constrain($query, $user, $this->qualifyColumn('branch_id')),
        );
    }
}
