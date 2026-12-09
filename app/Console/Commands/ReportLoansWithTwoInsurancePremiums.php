<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Loan;
use App\Services\Accounting\Money;
use App\Services\LoanReleaseFeeService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Released loans that took two insurance premiums or more, and approved loans
 * whose release would (task 14zfbg0fydy, D6a).
 *
 * Before the single-premium guard, a release added the release dialog's
 * premium on top of one the deductions already carried: a Settings fee named
 * "Insurance Premium", or one typed on the application. The member paid the
 * premium twice. Released loans are never recalculated: this lists them, so
 * the accountant can decide each refund through an approved data fix.
 *
 * An approved loan whose deductions, with the Settings fees its release adds,
 * carry two premiums is refused at release, and can no longer be edited.
 * The second section lists them (LoanReleaseFeeService::premiumsAtRelease()),
 * so an admin finds them before the cashier does: void each one and create it
 * again with one premium, or keep one premium fee in Settings → Fees when
 * every premium comes from there.
 *
 * ## It only ever reads
 *
 * Every statement is a SELECT: no transaction is opened and nothing is
 * written, so it is safe to run on production as it is. `--dry-run` is
 * accepted and changes nothing; the report has no mode that writes.
 *
 * ## What counts as a premium
 *
 * The books' name rule (PostingRules::isInsurancePremium(), the one the
 * release journal and the disclosure use), read from each loan's deductions:
 * - a Settings fee (the item carries its `fee_id`);
 * - the release dialog's premium (`insurance_premium_amount`): its deduction
 *   item is the last one without a `fee_id` that holds what the release
 *   collected; a partial payment that collected ₱0.00 left no item, only the
 *   premium owed;
 * - anything else: typed on the application.
 *
 * The dialog's premium is listed in full, the part owed included. A premium a
 * restructure carried over from its source (`insurance_carried_over`) is the
 * source's, not this release's, and is not listed.
 *
 * For each loan: its display number, release date (approval date, for an
 * approved one; Manila), each premium with its source, and their total; then
 * the count and the total overall, in centavos summed exactly. Loans are read
 * in chunks by id, one query per chunk.
 */
#[Signature('insurance:two-premiums-report {--dry-run : Accepted; the report only reads}')]
#[Description('List released loans that took two insurance premiums or more (Settings fee, application, release dialog), and approved loans whose release would. Read only')]
class ReportLoansWithTwoInsurancePremiums extends Command
{
    private const CHUNK = 500;

    private const SOURCE_FEE = 'Fees settings';

    private const SOURCE_APPLICATION = 'application';

    private const SOURCE_DIALOG = 'release dialog';

    /** @var list<list<string>> */
    private array $rows = [];

    private int $total = 0;

    /** @var list<list<string>> */
    private array $approvedRows = [];

    private int $approvedTotal = 0;

    public function handle(LoanReleaseFeeService $fees): int
    {
        $this->info('Read only. Nothing is written.');
        $this->newLine();

        Loan::query()
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->select(['id', 'status', 'loan_account_number', 'application_number', 'external_loan_no', 'released_at', 'deductions', 'insurance_premium_amount', 'insurance_payment_type', 'insurance_partial_amount'])
            ->chunkById(self::CHUNK, function (EloquentCollection $loans): void {
                foreach ($loans as $loan) {
                    $this->count($loan);
                }
            });

        // Every column: the Settings fees a release adds read the loan's
        // product, principal, term, dates and rate.
        Loan::query()
            ->where('status', 'approved')
            ->chunkById(self::CHUNK, function (EloquentCollection $loans) use ($fees): void {
                foreach ($loans as $loan) {
                    $this->countApproved($loan, $fees);
                }
            });

        $this->report();

        return self::SUCCESS;
    }

    private function count(Loan $loan): void
    {
        $premiums = self::premiumsOf($loan);

        if (count($premiums) < 2) {
            return;
        }

        $total = array_sum(array_column($premiums, 'centavos'));
        $this->total += $total;
        $this->rows[] = self::row($loan, $loan->released_at?->toDateString(), $premiums, $total);
    }

    /**
     * An approved loan whose release would withhold two premiums or more: its
     * deductions' and the Settings fees' its release adds, as the release
     * reads them. The release dialog's premium isn't typed yet.
     */
    private function countApproved(Loan $loan, LoanReleaseFeeService $fees): void
    {
        $premiums = array_map(
            fn (array $premium): array => [
                'source' => $premium['fee_id'] === null ? self::SOURCE_APPLICATION : self::SOURCE_FEE.', fee #'.$premium['fee_id'],
                'centavos' => $premium['centavos'],
            ],
            $fees->premiumsAtRelease($loan),
        );

        if (count($premiums) < 2) {
            return;
        }

        $total = array_sum(array_column($premiums, 'centavos'));
        $this->approvedTotal += $total;
        $this->approvedRows[] = self::row($loan, $loan->approved_at?->toDateString(), $premiums, $total);
    }

    /**
     * @param  list<array{source: string, centavos: int}>  $premiums
     * @return list<string>
     */
    private static function row(Loan $loan, ?string $date, array $premiums, int $total): array
    {
        return [
            (string) $loan->displayNumber(),
            $date ?? '—',
            implode('; ', array_map(
                fn (array $premium): string => Money::format($premium['centavos']).' ('.$premium['source'].')',
                $premiums,
            )),
            Money::format($total),
        ];
    }

    /**
     * Every insurance premium `$loan`'s release took, in deduction order,
     * with its source and amount in centavos.
     *
     * @return list<array{source: string, centavos: int}>
     */
    public static function premiumsOf(Loan $loan): array
    {
        $items = LoanReleaseFeeService::premiumItems($loan->deductions ?? []);
        $dialog = Money::toCentavos((string) ($loan->insurance_premium_amount ?? '0')) ?? 0;
        $collected = $loan->insurance_payment_type === 'partial'
            ? Money::toCentavos((string) ($loan->insurance_partial_amount ?? '0')) ?? 0
            : $dialog;

        // The dialog's own item: appended last, without a fee_id, holding what
        // the release collected.
        $dialogItem = null;

        if ($dialog > 0 && $collected > 0) {
            for ($i = count($items) - 1; $i >= 0; $i--) {
                if ($items[$i]['fee_id'] === null && $items[$i]['centavos'] === $collected) {
                    $dialogItem = $i;

                    break;
                }
            }
        }

        $premiums = [];

        foreach ($items as $i => $item) {
            if ($i === $dialogItem) {
                continue;
            }

            $premiums[] = [
                'source' => $item['fee_id'] === null ? self::SOURCE_APPLICATION : self::SOURCE_FEE.', fee #'.$item['fee_id'],
                'centavos' => $item['centavos'],
            ];
        }

        if ($dialog > 0) {
            $premiums[] = ['source' => self::SOURCE_DIALOG, 'centavos' => $dialog];
        }

        return $premiums;
    }

    private function report(): void
    {
        $this->listSection('Released loans that took two insurance premiums or more', 'Released', $this->rows);
        $this->line(self::footer('Loans with two premiums or more', count($this->rows), $this->total));

        $this->newLine();
        $this->listSection('Approved loans not yet released with two insurance premiums or more (refused at release)', 'Approved', $this->approvedRows);
        $this->line(self::footer('Approved loans with two premiums or more', count($this->approvedRows), $this->approvedTotal));
    }

    /** @param  list<list<string>>  $rows */
    private function listSection(string $title, string $dateHeading, array $rows): void
    {
        $this->line($title);

        if ($rows === []) {
            $this->line('  None.');
        } else {
            $this->table(['Loan', $dateHeading, 'Premiums (source)', 'Total'], $rows);
        }

        $this->newLine();
    }

    private static function footer(string $label, int $count, int $total): string
    {
        return sprintf('%s: %s %s, %s in premiums', $label, number_format($count), $count === 1 ? 'loan' : 'loans', Money::format($total));
    }
}
