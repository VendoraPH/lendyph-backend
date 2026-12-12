<?php

namespace App\Http\Resources;

use App\Models\AmortizationSchedule;
use App\Models\CoMaker;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Services\BranchAccess;
use App\Services\CollateralSecurity;
use App\Services\ImportedPaymentsCutoff;
use App\Services\LoanLedgerService;
use App\Services\LoanService;
use App\Services\Penalties\PenaltyTerms;
use App\Services\PersistedScheduleFigures;
use App\Services\RepaymentService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Loan',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'application_number', type: 'string'),
        new OA\Property(property: 'loan_account_number', type: 'string', nullable: true),
        new OA\Property(property: 'display_number', type: 'string', nullable: true, description: "The number the loan is shown by (Loan::displayNumber()): its own number (`loan_account_number`: LN- for a released application, EXST- for an existing loan registered in the app), else an imported loan's Loan No. from the file (`external_loan_no`), else its application number. Never \"LN-<id>\"."),
        new OA\Property(property: 'external_loan_no', type: 'string', nullable: true, description: "The cooperative's own reference for an existing loan: the Data Import file's Loan No., or the optional previous loan no. typed when registering one. Kept separate from `loan_account_number`, which is generated (LN-, or EXST- for a registered existing loan)."),
        new OA\Property(property: 'payments_counted_until', type: 'string', format: 'date', nullable: true, description: "An imported loan's as-of date: its file already counts payments up to this day, so a payment dated on or before it is refused (422 on `payment_date`). Null on a loan that wasn't imported with one."),
        new OA\Property(property: 'is_imported', type: 'boolean', description: 'True when this loan was migrated in from an existing book rather than originated here, so its amortization schedule is reconstructed and its pre-import arrears are not penalised.'),
        new OA\Property(property: 'registration_source', type: 'string', enum: ['application', 'csv_import', 'existing_loan'], description: 'How the loan entered Lendy: the loan form, the Data Import loans file or the Add Existing Loan quick entry, or the Existing Loans Registration wizard.'),
        new OA\Property(property: 'registration_source_label', type: 'string', example: 'Registered existing loan', description: '"Loan application", "Imported" or "Registered existing loan".'),
        new OA\Property(property: 'registered_at', type: 'string', format: 'date-time', nullable: true, description: 'When a registered existing loan was entered into Lendy (not its release date); null on any other loan.'),
        new OA\Property(property: 'registration_id', type: 'integer', nullable: true, description: 'The registration a registered existing loan came from (GET /api/existing-loans/registrations/{id}); null on any other loan.'),
        new OA\Property(property: 'interest_rate', type: 'number'),
        new OA\Property(property: 'interest_rate_frequency', type: 'string', enum: ['daily', 'weekly', 'bi_weekly', 'semi_monthly', 'monthly', 'annual']),
        new OA\Property(property: 'interest_method', type: 'string'),
        new OA\Property(property: 'term', type: 'integer'),
        new OA\Property(property: 'term_unit', type: 'string', enum: ['months', 'days']),
        new OA\Property(property: 'is_one_month_term', type: 'boolean', description: 'Eligible for POST /loans/{id}/extend'),
        new OA\Property(property: 'extension_count', type: 'integer', description: 'Number of times this loan has been rolled forward via POST /loans/{id}/extend'),
        new OA\Property(property: 'frequency', type: 'string'),
        new OA\Property(property: 'principal_amount', type: 'number'),
        new OA\Property(property: 'purpose', type: 'string', nullable: true),
        new OA\Property(property: 'start_date', type: 'string', format: 'date'),
        new OA\Property(property: 'maturity_date', type: 'string', format: 'date'),
        new OA\Property(property: 'scb_amount', type: 'number', description: 'Share capital build-up amount per payment'),
        new OA\Property(property: 'penalty_rate', type: 'number', description: 'The late penalty rate, a percent of the period\'s unpaid principal per charge, copied from the product at creation. 0 on a loan created under a penalty configuration, which charges by `penalty_brackets` instead.'),
        new OA\Property(property: 'penalty_config_id', type: 'integer', nullable: true, description: 'The penalty configuration the loan was created under; null on a loan charged by `penalty_rate`.'),
        new OA\Property(property: 'penalty_config_name', type: 'string', nullable: true, description: 'That configuration\'s name on the day the loan was created.'),
        new OA\Property(property: 'penalty_brackets', type: 'array', nullable: true, description: 'The brackets the loan was created with, in day order: days past the due date (the day after it is day 1), `days_to` null for open-ended, and the rate in percent, never rounded. Each charge takes the bracket covering its day; a day none covers is no charge. Later edits to the configuration never change them. Null on a loan charged by `penalty_rate`.', items: new OA\Items(properties: [
            new OA\Property(property: 'days_from', type: 'integer', example: 1),
            new OA\Property(property: 'days_to', type: 'integer', nullable: true, example: 5),
            new OA\Property(property: 'rate', type: 'number', example: 20),
        ], type: 'object')),
        new OA\Property(property: 'policy_exception', type: 'boolean'),
        new OA\Property(property: 'policy_exception_details', type: 'string', nullable: true),
        new OA\Property(property: 'status', type: 'string'),
        new OA\Property(property: 'display_status', type: 'string', description: 'The status a screen shows: `past_due` for a released or ongoing loan holding an unpaid period past its due date and grace (the rule behind `status=past_due`), otherwise `status`. `status` itself never holds `past_due`.'),
        new OA\Property(property: 'current_approver', type: 'string', nullable: true, example: 'Manager', description: 'GET /loans and GET /loans/{id} only (requires `approvalSteps` eager-loaded). Name of the approval step a `for_review` loan is waiting on: the first `pending` step of `current_steps` in GET /loans/{id}/approval-steps. Null when the loan is not `for_review`, no step is pending, or the step name is blank. Never an empty string.'),
        new OA\Property(property: 'current_status_label', type: 'string', nullable: true, example: 'Credit Review', description: 'GET /loans and GET /loans/{id} only (requires `approvalSteps` eager-loaded). The configured status label, snapshotted when the loan was submitted: on a `for_review` loan, of the step `current_approver` names; on an `approved` loan, of its release step. Null for every other status, and when that step has no label or a blank one. Never an empty string.'),
        new OA\Property(property: 'outstanding_balance', type: 'number', nullable: true, deprecated: true, description: 'Deprecated: read `total_outstanding` (everything owed) or `outstanding_principal` (principal only) instead; removed once the frontend has moved. Unpaid principal plus `insurance_owed` (Loan::$outstanding_balance, the reports\' figure), never interest or penalty. Null on a voided loan, which owes nothing (Loan::owesNothing()).'),
        new OA\Property(property: 'total_outstanding', type: 'number', nullable: true, description: 'Everything still owed: the periods\' unpaid principal, interest and penalty plus `insurance_owed`, in whole centavos. Equals GET /loans/{id}/summary `total_outstanding`. 0 before release. Null where the periods were not loaded, and on a voided loan, which owes nothing (Loan::owesNothing()).'),
        new OA\Property(property: 'outstanding_principal', type: 'number', nullable: true, description: 'Unpaid principal only, in whole centavos; the premium owed is `insurance_owed`. Equals GET /loans/{id}/summary `outstanding_principal`. Null where the periods were not loaded, and on a voided loan.'),
        new OA\Property(property: 'next_due_date', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'current_due', type: 'number', nullable: true, description: 'Null on a voided loan.'),
        new OA\Property(property: 'overdue_amount', type: 'number', nullable: true, description: 'Null on a voided loan.'),
        new OA\Property(property: 'penalty_amount', type: 'number', nullable: true, description: 'Null on a voided loan.'),
        new OA\Property(property: 'total_payable', type: 'number', nullable: true, description: 'Principal, interest and penalty still owed on the periods, plus `insurance_owed`. Never includes the Share Capital Build-Up. Null before release, when nothing is owed yet (see `contract_total`), and on a voided loan.'),
        new OA\Property(property: 'contract_total', type: 'number', nullable: true, description: 'Principal plus interest over the whole schedule, in whole centavos, never the Share Capital Build-Up or penalty. After release: the stored schedule\'s (equals `amortization_schedule_totals.principal` + `.interest`), except on a restructured source loan, whose restructure deleted its unpaid periods: there it is the original contract, every period it was released with (the Ledger\'s release line), on GET /loans/{id} only and null on lists. Before release: the schedule GET /loans/{id}/amortization-preview builds, on GET /loans/{id} only; null on lists and wherever the periods (after release) or the collaterals (before release, the single-loan view) were not loaded.'),
        new OA\Property(property: 'contract_interest', type: 'number', nullable: true, description: 'The interest of the contract `contract_total` adds up, by the same rule and in the same places: `contract_total` less the contract\'s principal, which is `principal_amount` (after release, the stored schedule\'s principal, `amortization_schedule_totals.principal`). Pesos, added in whole centavos, never the Share Capital Build-Up or penalty. On a restructured source loan it is the original contract\'s interest (the Ledger\'s release line), on GET /loans/{id} only; elsewhere the interest of the schedule `contract_total` reads. Null wherever `contract_total` is.'),
        new OA\Property(property: 'unitemised_deductions', type: 'number', description: '`total_deductions` less the itemised `deductions`, in whole centavos, signed: positive when the total is more than the items, negative when the items add up to more, 0 when they agree. The release voucher prints it as its own line.'),
        new OA\Property(property: 'amortization_schedule_totals', type: 'object', description: 'Only with `amortization_schedules`. Each column of the schedule added up in whole centavos.', properties: [
            new OA\Property(property: 'principal', type: 'number'),
            new OA\Property(property: 'interest', type: 'number'),
            new OA\Property(property: 'penalty', type: 'number'),
            new OA\Property(property: 'total_due', type: 'number'),
            new OA\Property(property: 'amount_paid', type: 'number'),
            new OA\Property(property: 'share_capital_build_up', type: 'number', description: 'One `scb_amount` per period, none on a period an extension or adjustment closed'),
            new OA\Property(property: 'total_payment', type: 'number', description: '`total_due` plus `share_capital_build_up`; equals POST /loans/preview\'s `amortization.totals.total_payment` for the same loan'),
        ]),
        new OA\Property(property: 'collateral_summary', type: 'object', nullable: true, description: 'GET /loans/{id} only; null where the loan\'s collaterals are not loaded (lists). The values the server pledged each collateral at (`snapshot_value`: its `amount`, or for share capital its member\'s balance) added up against the principal, by the rule POST /loans/preview\'s `collateral` uses. When the loan holds a share capital pledge and the caller lacks `share_capital:view`, `total_value`, `security_status` and `short_by` are null and `value_unknown` is true, because they would reveal the balance ("secured" would say it covers the principal).', properties: [
            new OA\Property(property: 'total_value', type: 'number', nullable: true),
            new OA\Property(property: 'security_status', type: 'string', nullable: true, enum: ['secured', 'partially_secured', 'unsecured']),
            new OA\Property(property: 'short_by', type: 'number', nullable: true),
            new OA\Property(property: 'value_unknown', type: 'boolean', description: 'Present, and true, only when the totals are withheld'),
        ]),
        new OA\Property(property: 'submitted_at', type: 'string', format: 'date-time', nullable: true, description: 'When the loan was first submitted for approval: the submit step of its approval chain, requires `approvalSteps` eager-loaded (GET /loans and GET /loans/{id}). A loan from before the chain existed reads the audit row its submit wrote, on GET /loans/{id} only. Null when no record of a submission exists. A send-back and re-submit does not move it.'),
        new OA\Property(property: 'auto_pay_enabled', type: 'boolean'),
        new OA\Property(property: 'auto_pay_enabled_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'auto_pay_enabled_by', type: 'integer', nullable: true, description: 'The id of the user who enabled auto-pay'),
        new OA\Property(property: 'auto_pay_cbs_reference', type: 'string', nullable: true, description: 'The CBS reference auto-pay was enabled with. Null while auto-pay is off, and for a caller holding neither `auto_pay:view` nor `auto_pay:toggle`.'),
        new OA\Property(property: 'borrower', type: 'object', description: 'The whole member, or only `id`, `full_name` and `borrower_code` for a caller without `borrowers:view` or who cannot see the member\'s branch.'),
        new OA\Property(property: 'co_makers', type: 'array', items: new OA\Items(type: 'object'), description: 'The co-makers; by the same rule as `borrower`, without their address, contact number, occupation, employer and income.'),
        new OA\Property(property: 'borrower_name', type: 'string', nullable: true),
        new OA\Property(property: 'loan_product_name', type: 'string', nullable: true),
        new OA\Property(property: 'account_officer_id', type: 'integer', nullable: true),
        new OA\Property(property: 'release_date', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'release_method', type: 'string', nullable: true, enum: ['cash', 'gcash', 'maya', 'bank_transfer', 'online'], description: 'How the release went out (a restructure: how its deductions were collected). Null for a loan released before it was recorded, which screens read as "Not recorded".'),
        new OA\Property(property: 'release_reference', type: 'string', nullable: true, description: 'The release\'s reference number; null for a cash release without one and for loans released before it was recorded.'),
        new OA\Property(property: 'rejection_remarks', type: 'string', nullable: true),
        new OA\Property(property: 'insurance_premium_percentage', type: 'number', nullable: true),
        new OA\Property(property: 'insurance_premium_amount', type: 'number', nullable: true),
        new OA\Property(property: 'insurance_payment_type', type: 'string', nullable: true, enum: ['full', 'partial']),
        new OA\Property(property: 'insurance_partial_amount', type: 'number', nullable: true),
        new OA\Property(property: 'insurance_remaining_balance', type: 'number', nullable: true, description: 'The premium still owed, the same figure as `insurance_owed`; null on a voided loan'),
        new OA\Property(property: 'amount_due_now', type: 'object', nullable: true, description: 'What a payment must be today to clear the insurance premium owed and every open period due on or before today in full (the first open period when none is due yet), in the order the allocation takes money, plus the share capital build-up the payment credits. Null unless the loan is released, ongoing or defaulted. `period_number` and `schedule_id` are the first of those periods and `last_period_number` the last; all null when no period is open.', properties: [
            new OA\Property(property: 'amount', type: 'number'),
            new OA\Property(property: 'insurance', type: 'number'),
            new OA\Property(property: 'principal', type: 'number'),
            new OA\Property(property: 'interest', type: 'number'),
            new OA\Property(property: 'penalty', type: 'number'),
            new OA\Property(property: 'share_capital_build_up', type: 'number'),
            new OA\Property(property: 'period_number', type: 'integer', nullable: true),
            new OA\Property(property: 'last_period_number', type: 'integer', nullable: true),
            new OA\Property(property: 'schedule_id', type: 'integer', nullable: true),
        ]),
        new OA\Property(property: 'restructurable_balance', type: 'number', nullable: true, description: 'The most a restructure may take as the new loan\'s principal: the open periods\' unpaid principal, interest and penalty, never the insurance premium owed (that moves to the new loan as premium owed). Null where the periods were not loaded, and on a voided loan.'),
        new OA\Property(property: 'insurance_owed', type: 'number', nullable: true, description: 'Insurance premium the release left unpaid and still owed: interest-free, never principal, collected first from each payment (same figure as `insurance_remaining_balance`). Null on a voided loan.'),
        new OA\Property(property: 'source_loan_id', type: 'integer', nullable: true, description: 'The loan this one was restructured out of'),
        new OA\Property(property: 'is_restructure', type: 'boolean', description: 'True when source_loan_id is set'),
        new OA\Property(property: 'can_send_back_approved', type: 'boolean', description: 'True only for an approved restructure (not released yet) and a caller holding loans:release: the loan page may offer PATCH /api/loans/{id}/send-back-approved.'),
        new OA\Property(property: 'printed_documents', type: 'array', description: 'GET /loans/{id} only (and POST /loans/{id}/extend, which answers in its shape); absent elsewhere (lists never read it). While the loan is approved, the latest print of each document, the disclosure statement then the promissory note, for the Release dialog\'s reminders to print it again after release when an insurance premium or a co-maker is added there. Any print counts, whatever its terms version or terms: it only says when the paper was printed. Read with `printed_documents_outdated` in one query. Empty when the loan is not approved or nothing was printed.', items: new OA\Items(properties: [
            new OA\Property(property: 'document', type: 'string', enum: ['disclosure', 'promissory_note']),
            new OA\Property(property: 'label', type: 'string', example: 'Disclosure Statement', description: '"Disclosure Statement" or "Promissory Note"'),
            new OA\Property(property: 'printed_at', type: 'string', format: 'date-time', description: 'When the latest print of that document was made'),
        ], type: 'object')),
        new OA\Property(property: 'printed_documents_outdated', type: 'array', description: 'GET /loans/{id} only (and POST /loans/{id}/extend, which answers in its shape); absent elsewhere (lists never work it out). While the loan is approved, each printed disclosure statement or promissory note whose terms (amounts, rates, term and frequency, penalty terms, dates, deductions and charges, net proceeds and schedule) changed since its latest print, in that order. The release is refused (422 on `documents`) until it is printed again. Empty when nothing is out of date, when the loan is not approved, and for a document never printed or printed before the terms were recorded.', items: new OA\Items(properties: [
            new OA\Property(property: 'document', type: 'string', enum: ['disclosure', 'promissory_note']),
            new OA\Property(property: 'label', type: 'string', example: 'Disclosure Statement', description: '"Disclosure Statement" or "Promissory Note"'),
            new OA\Property(property: 'printed_at', type: 'string', format: 'date-time', description: 'When that latest print was made'),
        ], type: 'object')),
        new OA\Property(property: 'restructured_at', type: 'string', format: 'date-time', nullable: true, description: 'When this loan was closed because its balance moved to a restructure'),
        new OA\Property(property: 'restructured_balance', type: 'number', nullable: true, description: 'What was still owed on this loan when the restructure closed it'),
        new OA\Property(property: 'write_off_amount', type: 'number', nullable: true, description: 'On a source loan: the forgiveness approved, the approved balance (principal, interest and penalty) minus the new loan\'s principal, when the restructure took on less than the full balance. Not what the books wrote off: that is the new loan\'s `restructure_written_off_principal`.'),
        new OA\Property(property: 'restructure_written_off_principal', type: 'number', nullable: true, description: 'On a restructure released since Phase 2: the source\'s unpaid principal it did not carry, written off in the books (J2 on the source). Principal only, so it differs from the source\'s approved forgiveness `write_off_amount`. Null for other loans and for restructures released before it was recorded.'),
        new OA\Property(
            property: 'source_loan',
            type: 'object',
            nullable: true,
            description: 'Flat summary of the source loan (requires `sourceLoan` eager-loaded). Flat rather than a nested Loan to keep a chain of restructures from recursing.',
            properties: [
                new OA\Property(property: 'id', type: 'integer'),
                new OA\Property(property: 'application_number', type: 'string'),
                new OA\Property(property: 'loan_account_number', type: 'string', nullable: true),
                new OA\Property(property: 'status', type: 'string'),
                new OA\Property(property: 'principal_amount', type: 'number'),
                new OA\Property(property: 'restructured_at', type: 'string', format: 'date-time', nullable: true),
                new OA\Property(property: 'restructured_balance', type: 'number', nullable: true),
                new OA\Property(property: 'write_off_amount', type: 'number', nullable: true),
            ],
        ),
        new OA\Property(
            property: 'restructured_into',
            type: 'array',
            description: 'Flat summaries of restructure applications derived from this loan (requires `restructuredInto` eager-loaded).',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'id', type: 'integer'),
                    new OA\Property(property: 'application_number', type: 'string'),
                    new OA\Property(property: 'loan_account_number', type: 'string', nullable: true),
                    new OA\Property(property: 'status', type: 'string'),
                    new OA\Property(property: 'principal_amount', type: 'number'),
                    new OA\Property(property: 'start_date', type: 'string', format: 'date', nullable: true),
                    new OA\Property(property: 'restructure_written_off_principal', type: 'number', nullable: true, description: 'Principal written off in the books when that restructure released'),
                ],
            ),
        ),
    ],
)]
class LoanResource extends JsonResource
{
    /** `registration_source` in words, as the loan page and the Releases List show it. */
    public const REGISTRATION_SOURCE_WORDS = [
        Loan::REGISTRATION_SOURCE_APPLICATION => 'Loan application',
        Loan::REGISTRATION_SOURCE_CSV_IMPORT => 'Imported',
        Loan::REGISTRATION_SOURCE_EXISTING_LOAN => 'Registered existing loan',
    ];

    /**
     * What this loan's periods still owe, set by self::summaryCollection():
     * present only on a GET /loans?view=summary row.
     *
     * @var array{principal: int, interest: int, penalty: int}|null
     */
    private ?array $summaryPeriods = null;

    /**
     * The prints, set by withPrints(): on GET /loans/{id} (and the extend
     * answer, in its shape) only. Null leaves both keys out.
     *
     * @var array{printed: list<array{document: string, label: string, printed_at: mixed}>, outdated: list<array{document: string, label: string, printed_at: mixed}>}|null
     */
    private ?array $prints = null;

    /**
     * GET /loans/{id}'s `printed_documents` and `printed_documents_outdated`:
     * LoanDocumentPrints::forLoanPage(), both from one read of the prints.
     *
     * @param  array{printed: list<array{document: string, label: string, printed_at: mixed}>, outdated: list<array{document: string, label: string, printed_at: mixed}>}  $prints
     */
    public function withPrints(array $prints): static
    {
        $this->prints = $prints;

        return $this;
    }

    /**
     * The rows of GET /loans?view=summary: what a list shows, with no schedule.
     * Each loan needs `openSchedules`, `borrower`, `loanProduct`, `branch` and
     * `approvalSteps` loaded. What the loans owe on all their periods, settled
     * ones included, comes from one grouped query for the page.
     *
     * @param  LengthAwarePaginator<int, Loan>  $loans
     */
    /**
     * A list's embedded `loan_product` reads its `penalty_source` from each
     * product's active penalty configuration: loaded here for every product
     * on the page in one query, never per row.
     *
     * @param  mixed  $resource
     */
    public static function collection($resource): AnonymousResourceCollection
    {
        $loans = match (true) {
            $resource instanceof EloquentCollection => $resource,
            $resource instanceof AbstractPaginator => $resource->getCollection(),
            default => null,
        };

        if ($loans instanceof EloquentCollection) {
            $products = $loans
                ->filter(fn (mixed $loan): bool => $loan instanceof Loan && $loan->relationLoaded('loanProduct') && $loan->loanProduct !== null)
                ->map(fn (Loan $loan): LoanProduct => $loan->loanProduct)
                ->unique(fn (LoanProduct $product): int => spl_object_id($product))
                ->values();

            if ($products->isNotEmpty()) {
                (new EloquentCollection($products->all()))->loadMissing('activePenaltyConfigs');
            }
        }

        return parent::collection($resource);
    }

    public static function summaryCollection(LengthAwarePaginator $loans): AnonymousResourceCollection
    {
        $owedOnPeriods = Loan::owedOnPeriodsByLoan($loans->getCollection()->modelKeys());
        $rows = static::collection($loans);

        $rows->collection->each(function (self $row) use ($owedOnPeriods): void {
            $row->summaryPeriods = $owedOnPeriods[$row->resource->getKey()] ?? ['principal' => 0, 'interest' => 0, 'penalty' => 0];
        });

        return $rows;
    }

    public function toArray(Request $request): array
    {
        if ($this->summaryPeriods !== null) {
            return $this->summaryRow();
        }

        // Compute payment-related fields from loaded schedules to avoid N+1
        $nextDueDate = null;
        $currentDue = 0.0;
        $overdueAmount = 0.0;
        $totalPenalty = 0.0;
        $totalPayable = 0.0;
        $owed = null;
        $scheduleTotals = null;
        $isReleased = $this->released_at !== null;

        if ($this->relationLoaded('amortizationSchedules')) {
            $owed = $this->resource->owedCentavos($this->amortizationSchedules);
            $scheduleTotals = PersistedScheduleFigures::totals($this->resource, $this->amortizationSchedules);

            $today = now()->startOfDay();
            $unpaidSchedules = $this->amortizationSchedules
                ->whereIn('status', ['pending', 'partial', 'overdue']);

            ['next_due_date' => $nextDueDate, 'current_due' => $currentDue, 'overdue_amount' => $overdueAmount]
                = $this->openPeriodFigures($unpaidSchedules, $today);

            // Total penalty remaining
            $totalPenalty = round($this->amortizationSchedules->sum(function ($s) {
                return max(0, (float) ($s->penalty_amount ?? 0) - (float) ($s->penalty_paid ?? 0));
            }), 2);

            // Total payable = all remaining amounts (principal + interest +
            // penalty) plus the insurance premium still owed on the loan:
            // "Total Payable" is the amount still owed.
            $totalPayable = round($this->amortizationSchedules->sum(function ($s) {
                return max(0, (float) $s->principal_due - (float) $s->principal_paid)
                    + max(0, (float) $s->interest_due - (float) $s->interest_paid)
                    + max(0, (float) ($s->penalty_amount ?? 0) - (float) ($s->penalty_paid ?? 0));
            }) + (float) $this->insurance_remaining_balance, 2);
        }

        $contract = $this->contractParts($isReleased, $scheduleTotals);

        // A voided loan owes nothing (Loan::owesNothing()): its periods stay as
        // history, so every owed or due figure below reads null, as its
        // registration does (RegistrationPresenter). Its contract figures stay.
        $owesNothing = $this->resource->owesNothing();

        return [
            'id' => $this->id,
            'application_number' => $this->application_number,
            'loan_account_number' => $this->loan_account_number,
            'display_number' => $this->resource->displayNumber(),
            'external_loan_no' => $this->external_loan_no,
            // Lets the UI label a reconstructed schedule — see
            // Loan::isImported(). A label only: the penalty and default paths
            // read the baseline through
            // AmortizationSchedule::isPenalisable(), never this flag.
            'is_imported' => $this->isImported(),
            // How the loan entered Lendy (Existing Loans plan §2.1, D1):
            // `application`, `csv_import` (the Data Import loans file and the
            // Add Existing Loan quick entry) or `existing_loan` (the Existing
            // Loans Registration wizard), with its words. A registered loan
            // also says when it was entered and from which registration.
            'registration_source' => $this->registration_source ?? Loan::REGISTRATION_SOURCE_APPLICATION,
            'registration_source_label' => self::REGISTRATION_SOURCE_WORDS[$this->registration_source ?? Loan::REGISTRATION_SOURCE_APPLICATION] ?? null,
            'registered_at' => $this->isRegisteredExisting() ? $this->registered_at : null,
            'registration_id' => $this->isRegisteredExisting() ? $this->registration_id : null,
            'interest_rate' => $this->interest_rate,
            'interest_rate_frequency' => $this->interest_rate_frequency,
            'interest_method' => $this->interest_method,
            'term' => $this->term,
            'term_unit' => $this->term_unit,
            // Eligibility for the Extend Loan action, computed here so the
            // frontend doesn't need to duplicate the frequency + term rule
            // from Loan::isOneMonthTerm().
            'is_one_month_term' => $this->isOneMonthTerm(),
            // Distinct from `term`, which stays fixed at the agreed value —
            // see Loan::extensionCount().
            'extension_count' => $this->extension_count,
            'frequency' => $this->frequency,
            'principal_amount' => (float) $this->principal_amount,
            'purpose' => $this->purpose,
            'start_date' => $this->start_date?->toDateString(),
            'maturity_date' => $this->maturity_date?->toDateString(),
            'deductions' => $this->deductions,
            'total_deductions' => $this->total_deductions,
            // The total less the items, signed, for the release voucher's
            // "Other deductions" or "Adjustment" line. See
            // Loan::unitemisedDeductions().
            'unitemised_deductions' => $this->resource->unitemisedDeductions(),
            'net_proceeds' => $this->net_proceeds,
            'scb_amount' => (float) $this->scb_amount,
            'penalty_rate' => $this->penalty_rate,
            // The penalty configuration copied at creation (PenaltyTerms); all
            // null on a loan charged by `penalty_rate`.
            'penalty_config_id' => $this->penalty_config_id,
            'penalty_config_name' => $this->penalty_config_name,
            'penalty_brackets' => PenaltyTerms::bracketsOf($this->resource),
            'grace_period_days' => $this->grace_period_days,
            'policy_exception' => (bool) $this->policy_exception,
            'policy_exception_details' => $this->policy_exception_details,
            // URL of the policy exception letter Document, if uploaded (requires `documents` eager-loaded).
            'policy_exception_letter' => $this->whenLoaded('documents', function () {
                $doc = $this->documents->firstWhere('type', 'policy_exception_letter');

                return $doc?->url;
            }),
            'status' => $this->status,
            // Past due is a property of the schedule, not a status. See
            // Loan::displayStatus().
            'display_status' => $this->resource->displayStatus(),
            // Only GET /loans and GET /loans/{id} load the chain, so every
            // other endpoint leaves the key out rather than paying a query per
            // loan. See Loan::currentApprover().
            'current_approver' => $this->whenLoaded('approvalSteps', fn () => $this->currentApprover()),
            // The configured label for that step, or an approved loan's release
            // step. See Loan::currentStatusLabel().
            'current_status_label' => $this->whenLoaded('approvalSteps', fn () => $this->currentStatusLabel()),
            // Read from the model accessor rather than recomputed here: this is
            // the same figure the reports and exports use, it includes any
            // uncollected insurance premium, and it stays correct when the
            // caller did not eager-load `amortizationSchedules` (this used to
            // silently serialise 0 — which is why every Releases List row read
            // as fully paid).
            //
            // Deprecated alias, kept one release: `total_outstanding` and
            // `outstanding_principal` below say which figure they are.
            'outstanding_balance' => $owesNothing ? null : $this->outstanding_balance,
            // Loan::owedCentavos(), the rule GET /loans/{id}/summary states
            // them by, so the list and the loan page agree to the centavo.
            'total_outstanding' => $owed === null || $owesNothing ? null : $owed['total'] / 100,
            'outstanding_principal' => $owed === null || $owesNothing ? null : $owed['principal'] / 100,
            'next_due_date' => $owesNothing ? null : $nextDueDate,
            'current_due' => $owesNothing ? null : $currentDue,
            'overdue_amount' => $owesNothing ? null : $overdueAmount,
            'penalty_amount' => $owesNothing ? null : $totalPenalty,
            // Nothing is owed before release, so no figure rather than 0.
            'total_payable' => $isReleased && ! $owesNothing ? $totalPayable : null,
            'contract_total' => $contract === null ? null : ($contract['principal'] + $contract['interest']) / 100,
            // The interest half of `contract_total`, by the same rule, so
            // Principal + Interest Amount = Contract Total on the loan page.
            'contract_interest' => $contract === null ? null : $contract['interest'] / 100,
            // What a payment must be today to clear the insurance premium owed
            // and every open period due by today, from the server
            // (RepaymentService::amountDueNow()). Only for a loan that takes
            // payments (released, ongoing or defaulted), and only where the
            // periods were loaded.
            // The restructure cap (LoanService::restructurableCentavos()),
            // where the periods were loaded.
            'restructurable_balance' => $this->relationLoaded('amortizationSchedules') && ! $owesNothing
                ? LoanService::restructurableCentavos($this->amortizationSchedules) / 100
                : null,
            'amount_due_now' => $this->relationLoaded('amortizationSchedules') && in_array($this->status, Loan::COLLECTIBLE_STATUSES, true)
                ? app(RepaymentService::class)->amountDueNow($this->resource, $this->amortizationSchedules, now())
                : null,
            // What the loan page's Auto-Pay card shows, so it is right after a
            // reload. The bank reference only for those who work with auto-pay.
            'auto_pay_enabled' => (bool) $this->auto_pay,
            'auto_pay_enabled_at' => $this->auto_pay_enabled_at,
            'auto_pay_enabled_by' => $this->auto_pay_enabled_by,
            'auto_pay_cbs_reference' => $request->user()?->canAny(['auto_pay:view', 'auto_pay:toggle'])
                ? $this->cbs_reference
                : null,
            // Where the chain is loaded. See Loan::submittedAt(). The audit trail
            // is read only on the single-loan view (the `collaterals` proxy
            // contractTotal() uses), so a list never pays a query per row.
            'submitted_at' => $this->whenLoaded('approvalSteps', fn () => $this->resource->submittedAt(
                readAuditTrail: $this->relationLoaded('collaterals'),
            )),
            'approval_remarks' => $this->approval_remarks,
            'approved_at' => $this->approved_at,
            'rejection_remarks' => $this->rejection_remarks,
            'rejected_by' => $this->rejected_by,
            'rejected_by_user' => new UserResource($this->whenLoaded('rejectedByUser')),
            'rejected_at' => $this->rejected_at,
            'released_at' => $this->released_at,
            'release_date' => $this->released_at?->toDateString(),
            // An imported loan's as-of date: its file already counts payments
            // up to this day, so a payment on it or before is refused
            // (ImportedPaymentsCutoff). Null on every other loan.
            'payments_counted_until' => ImportedPaymentsCutoff::until($this->resource),
            'release_method' => $this->release_method,
            'release_reference' => $this->release_reference,
            'insurance_premium_percentage' => $this->insurance_premium_pct !== null
                ? (float) $this->insurance_premium_pct
                : null,
            'insurance_premium_amount' => $this->insurance_premium_amount !== null
                ? (float) $this->insurance_premium_amount
                : null,
            'insurance_payment_type' => $this->insurance_payment_type,
            'insurance_partial_amount' => $this->insurance_partial_amount !== null
                ? (float) $this->insurance_partial_amount
                : null,
            'insurance_remaining_balance' => $owesNothing ? null : (float) $this->insurance_remaining_balance,
            'insurance_owed' => $owesNothing ? null : (float) $this->insurance_remaining_balance,
            'is_editable' => $this->is_editable,
            'is_releasable' => $this->is_releasable,
            'borrower' => $this->memberOnRow($request),
            'borrower_name' => $this->whenLoaded('borrower', fn () => $this->borrower->full_name),
            'borrower_id' => $this->borrower_id,
            'loan_product' => new LoanProductResource($this->whenLoaded('loanProduct')),
            'loan_product_id' => $this->loan_product_id,
            'loan_product_name' => $this->whenLoaded('loanProduct', fn () => $this->loanProduct->name),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'co_makers' => $this->coMakersOnRow($request),
            'approved_by_user' => new UserResource($this->whenLoaded('approvedByUser')),
            'released_by_user' => new UserResource($this->whenLoaded('releasedByUser')),
            'created_by_user' => new UserResource($this->whenLoaded('createdByUser')),
            'account_officer_id' => $this->account_officer_id,
            'account_officer' => new UserResource($this->whenLoaded('accountOfficer')),
            'amortization_schedules' => $this->whenLoaded(
                'amortizationSchedules',
                fn () => AmortizationScheduleResource::forLoan($this->resource, $this->amortizationSchedules),
            ),
            // The schedule's column totals, in whole centavos, under the
            // column names AmortizationScheduleResource gives each row, so the
            // printed schedule never adds a column up itself. Only where the
            // schedule is loaded.
            'amortization_schedule_totals' => $this->whenLoaded('amortizationSchedules', fn () => $scheduleTotals),
            // The collaterals card's total, security status and shortfall
            // (CollateralSecurity, the rule the loan form's preview uses). Only
            // where `collaterals` is loaded (GET /loans/{id}); null elsewhere,
            // so a list pays nothing for it. For the user asking: a share
            // capital pledge's balance is withheld from one who cannot see it.
            'collateral_summary' => $this->relationLoaded('collaterals') ? CollateralSecurity::ofLoan($this->resource, $request->user()) : null,
            'source_loan_id' => $this->source_loan_id,
            'is_restructure' => $this->isRestructure(),
            'can_send_back_approved' => $this->isRestructure()
                && $this->status === 'approved'
                && (bool) $request->user()?->can('loans:release'),
            // The signed papers (LoanDocumentPrints), on the single loan only:
            // left out where the controller didn't read them, so a list never
            // pays for it. When each was last printed, and those whose terms
            // changed since they were printed.
            'printed_documents' => $this->when($this->prints !== null, fn () => $this->prints['printed']),
            'printed_documents_outdated' => $this->when($this->prints !== null, fn () => $this->prints['outdated']),
            'restructured_at' => $this->restructured_at,
            'restructured_balance' => $this->restructured_balance !== null
                ? (float) $this->restructured_balance
                : null,
            'write_off_amount' => $this->write_off_amount !== null
                ? (float) $this->write_off_amount
                : null,
            'restructure_written_off_principal' => $this->restructure_written_off_principal !== null
                ? (float) $this->restructure_written_off_principal
                : null,
            // Lineage is FLAT, not a nested LoanResource: a chain of
            // restructures would recurse, and LoanResource's totals need
            // `amortizationSchedules` loaded, which these summaries never are.
            'source_loan' => $this->whenLoaded('sourceLoan', fn () => $this->sourceLoan ? [
                'id' => $this->sourceLoan->id,
                'application_number' => $this->sourceLoan->application_number,
                'loan_account_number' => $this->sourceLoan->loan_account_number,
                'display_number' => $this->sourceLoan->displayNumber(),
                'status' => $this->sourceLoan->status,
                'principal_amount' => (float) $this->sourceLoan->principal_amount,
                'restructured_at' => $this->sourceLoan->restructured_at,
                'restructured_balance' => $this->sourceLoan->restructured_balance !== null
                    ? (float) $this->sourceLoan->restructured_balance
                    : null,
                'write_off_amount' => $this->sourceLoan->write_off_amount !== null
                    ? (float) $this->sourceLoan->write_off_amount
                    : null,
            ] : null),
            'restructured_into' => $this->whenLoaded('restructuredInto', fn () => $this->restructuredInto
                ->map(fn ($child) => [
                    'id' => $child->id,
                    'application_number' => $child->application_number,
                    'loan_account_number' => $child->loan_account_number,
                    'display_number' => $child->displayNumber(),
                    'status' => $child->status,
                    'principal_amount' => (float) $child->principal_amount,
                    'start_date' => $child->start_date?->toDateString(),
                    'restructure_written_off_principal' => $child->restructure_written_off_principal !== null
                        ? (float) $child->restructure_written_off_principal
                        : null,
                ])->values()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * The member on a loan row. A caller without `borrowers:view` (the `manager`
     * and board roles, and any custom role like them) sees who the loan belongs
     * to and nothing else of theirs: the screens and printables that read this
     * row (loan page, release voucher, amortization schedule) use only these
     * three. The disclosure, the promissory note and the demand letter have
     * endpoints of their own.
     */
    private function memberOnRow(Request $request): mixed
    {
        return $this->whenLoaded('borrower', function () use ($request) {
            if ($this->borrower === null) {
                return null;
            }

            return $this->canSeeMember($request) ? new BorrowerResource($this->borrower) : [
                'id' => $this->borrower->id,
                'full_name' => $this->borrower->full_name,
                'borrower_code' => $this->borrower->borrower_code,
            ];
        });
    }

    /**
     * The co-makers on a loan row, by the same rule as memberOnRow(): their
     * names and relationship (what the loan page and its release card show),
     * never their address, contact number, work or income.
     */
    private function coMakersOnRow(Request $request): mixed
    {
        return $this->whenLoaded('coMakers', fn () => $this->canSeeMember($request)
            ? CoMakerResource::collection($this->coMakers)
            : $this->coMakers->map(fn (CoMaker $coMaker): array => CoMakerResource::slim($coMaker))->values()->all());
    }

    /**
     * Whether the caller may read this loan's member in full: `borrowers:view`
     * and the member's own branch, which a moved member's loan row doesn't
     * prove. A loan row otherwise would show what GET /borrowers/{id} answers
     * 404 for.
     */
    private function canSeeMember(Request $request): bool
    {
        $user = $request->user();

        return $user !== null
            && $user->can('borrowers:view')
            && app(BranchAccess::class)->canSee($user, $this->resource->borrower?->branch_id);
    }

    /**
     * A GET /loans?view=summary row. Each figure carries the meaning and equals
     * the value of the key of the same name on the full row; `next_due_amount`
     * is the full row's `current_due`.
     *
     * @return array<string, mixed>
     */
    private function summaryRow(): array
    {
        $today = now()->startOfDay();
        $open = $this->openSchedules;
        $figures = $this->openPeriodFigures($open, $today);
        $owed = $this->resource->owedWithInsurance($this->summaryPeriods);
        $borrower = $this->borrower;
        // No owed or due figure on a voided loan, as on the full row.
        $owesNothing = $this->resource->owesNothing();

        return [
            'id' => $this->id,
            'application_number' => $this->application_number,
            'loan_account_number' => $this->loan_account_number,
            'display_number' => $this->resource->displayNumber(),
            'external_loan_no' => $this->external_loan_no,
            'borrower' => $borrower === null ? null : [
                'id' => $borrower->id,
                'full_name' => $borrower->full_name,
                'borrower_code' => $borrower->borrower_code,
            ],
            'borrower_id' => $this->borrower_id,
            'borrower_name' => $borrower?->full_name,
            'loan_product' => $this->loanProduct === null ? null : [
                'id' => $this->loanProduct->id,
                'name' => $this->loanProduct->name,
            ],
            'loan_product_id' => $this->loan_product_id,
            'loan_product_name' => $this->loanProduct?->name,
            'branch' => $this->branch === null ? null : [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ],
            'principal_amount' => (float) $this->principal_amount,
            'interest_rate' => $this->interest_rate,
            'interest_method' => $this->interest_method,
            'term' => $this->term,
            'term_unit' => $this->term_unit,
            'frequency' => $this->frequency,
            'maturity_date' => $this->maturity_date?->toDateString(),
            'status' => $this->status,
            'display_status' => $this->resource->displayStatus(),
            'current_approver' => $this->currentApprover(),
            'current_status_label' => $this->currentStatusLabel(),
            'is_restructure' => $this->isRestructure(),
            'released_at' => $this->released_at,
            'release_date' => $this->released_at?->toDateString(),
            // An imported loan's as-of date: its file already counts payments
            // up to this day, so a payment on it or before is refused
            // (ImportedPaymentsCutoff). Null on every other loan.
            'payments_counted_until' => ImportedPaymentsCutoff::until($this->resource),
            // How the loan entered Lendy, as the full row says it, so the
            // payment form words the as-of hint for a registered loan.
            'registration_source' => $this->registration_source ?? Loan::REGISTRATION_SOURCE_APPLICATION,
            'registration_source_label' => self::REGISTRATION_SOURCE_WORDS[$this->registration_source ?? Loan::REGISTRATION_SOURCE_APPLICATION] ?? null,
            'created_at' => $this->created_at,
            'next_due_date' => $owesNothing ? null : $figures['next_due_date'],
            'next_due_amount' => $owesNothing ? null : $figures['current_due'],
            'current_due' => $owesNothing ? null : $figures['current_due'],
            'amount_due_now' => in_array($this->status, Loan::COLLECTIBLE_STATUSES, true)
                ? app(RepaymentService::class)->amountDueNow($this->resource, $open, now())
                : null,
            'total_outstanding' => $owesNothing ? null : $owed['total'] / 100,
            'outstanding_principal' => $owesNothing ? null : $owed['principal'] / 100,
            'overdue_amount' => $owesNothing ? null : $figures['overdue_amount'],
            'penalty_amount' => $owesNothing ? null : $owed['penalty'] / 100,
            'total_payable' => $this->released_at !== null && ! $owesNothing ? $owed['total'] / 100 : null,
            'insurance_owed' => $owesNothing ? null : (float) $this->insurance_remaining_balance,
            // The Loans list's Auto-Pay column, as the full row carries it.
            'auto_pay_enabled' => (bool) $this->auto_pay,
        ];
    }

    /**
     * The figures that come from a loan's open periods alone, for the full row
     * and the summary row alike.
     *
     * @param  Collection<int, AmortizationSchedule>  $open  its pending, partial and overdue periods
     * @return array{next_due_date: string|null, current_due: float, overdue_amount: float}
     */
    private function openPeriodFigures(Collection $open, Carbon $today): array
    {
        $nextSchedule = $open->sortBy('due_date')->first();

        // Current due = next unpaid schedule's remaining amount (explicit per-field for consistency)
        $currentDue = 0.0;

        if ($nextSchedule) {
            $currentDue = round(
                max(0, (float) $nextSchedule->principal_due - (float) $nextSchedule->principal_paid)
                + max(0, (float) $nextSchedule->interest_due - (float) $nextSchedule->interest_paid)
                + max(0, (float) ($nextSchedule->penalty_amount ?? 0) - (float) ($nextSchedule->penalty_paid ?? 0)),
                2,
            );
        }

        // Overdue = sum of remaining amounts on schedules that are LATE:
        // past the due date AND past the grace period this loan grants.
        //
        // This used to be a bare `due_date < today`, which put a row on the
        // loans list reading "₱X overdue" for a loan the Past Due tab
        // correctly excluded, because that tab honours grace. Shares the
        // cutoff with RepaymentService::getLoanSummary(), which computes
        // the same figure for the loan detail screen.
        $overdueAmount = round(AmortizationSchedule::lateUnpaid($open, $this->grace_period_days, $today)->sum(function ($s) {
            return max(0, (float) $s->principal_due - (float) $s->principal_paid)
                + max(0, (float) $s->interest_due - (float) $s->interest_paid)
                + max(0, (float) ($s->penalty_amount ?? 0) - (float) ($s->penalty_paid ?? 0));
        }), 2);

        return [
            'next_due_date' => $nextSchedule?->due_date?->toDateString(),
            'current_due' => $currentDue,
            'overdue_amount' => $overdueAmount,
        ];
    }

    /**
     * The principal and the interest of the whole contract, in whole
     * centavos, never the Share Capital Build-Up (decision 7(a): SCB is not
     * debt). `contract_total` is their sum and `contract_interest` the
     * interest.
     *
     * After release, the stored schedule's (`$scheduleTotals`, null where the
     * periods were not loaded). A restructured source's rows no longer hold
     * its contract (its restructure deleted the unpaid periods and shrank a
     * part-paid one to what was collected), so its figure is the schedule it
     * was released with, as its Ledger's release line holds it
     * (LoanLedgerService::originalContractParts()). Before release, the
     * schedule the pre-release amortization preview builds
     * (LoanService::buildAmortizationPreview()).
     *
     * Both of those build a schedule, so only where `collaterals` is loaded:
     * GET /loans/{id}, the same proxy `collateral_summary` uses. A list would
     * otherwise build one for every such row on the page, so it gets null.
     *
     * @param  array<string, float|int>|null  $scheduleTotals  PersistedScheduleFigures::totals()
     * @return array{principal: int, interest: int}|null
     */
    private function contractParts(bool $isReleased, ?array $scheduleTotals): ?array
    {
        if ($isReleased && $this->restructured_at !== null) {
            return $this->relationLoaded('collaterals')
                ? app(LoanLedgerService::class)->originalContractParts($this->resource)
                : null;
        }

        if ($isReleased) {
            return $scheduleTotals === null ? null : [
                'principal' => LoanService::toCentavos((float) $scheduleTotals['principal']),
                'interest' => LoanService::toCentavos((float) $scheduleTotals['interest']),
            ];
        }

        if (! $this->relationLoaded('collaterals')) {
            return null;
        }

        $parts = ['principal' => 0, 'interest' => 0];

        foreach (app(LoanService::class)->buildAmortizationPreview($this->resource) as $row) {
            $parts['principal'] += LoanService::toCentavos((float) $row['principal_due']);
            $parts['interest'] += LoanService::toCentavos((float) $row['interest_due']);
        }

        return $parts;
    }
}
