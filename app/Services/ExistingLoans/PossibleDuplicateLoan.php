<?php

namespace App\Services\ExistingLoans;

use App\Models\Loan;
use App\Services\Accounting\Money;
use App\Services\CsvImport\ImportedLoanWriter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * The likely-duplicate warning of both ways to register an existing loan (CRM
 * task LLMP-1 review, M1b): the same member already has an existing or
 * imported loan released on the same date for the same amount. Since the
 * previous loan no. is optional, nothing else would catch the same loan typed
 * in twice.
 *
 * Like the walk-in duplicate rule, it is never a block, only a confirmation:
 * the save answers 422 with `code` = possible_duplicate and the matching
 * loan's number in words, unless the request carries `confirm_duplicate:
 * true` ("Save anyway"). A loan saved anyway says so in its audit row. A
 * voided loan never counts.
 */
final class PossibleDuplicateLoan
{
    public const CODE = 'possible_duplicate';

    /** The request field that saves anyway. */
    public const CONFIRM_FIELD = 'confirm_duplicate';

    /** How many matching loans a sentence names before "and N more". */
    private const NAMED = 3;

    /**
     * The member's existing or imported loans released on `$dateReleased`
     * (Y-m-d) for `$principalCentavos`, oldest first; empty when none.
     *
     * @return Collection<int, Loan>
     */
    public static function find(int $borrowerId, string $dateReleased, int $principalCentavos): Collection
    {
        return Loan::query()
            ->where('borrower_id', $borrowerId)
            ->whereDate('start_date', $dateReleased)
            ->where('principal_amount', ImportedLoanWriter::pesos($principalCentavos))
            ->where(fn ($query) => $query->whereNotNull('external_loan_no')->orWhereNotNull('imported_arrears_baseline'))
            ->where('status', '!=', 'void')
            ->orderBy('id')
            ->get(['id', ...Loan::DISPLAY_NUMBER_COLUMNS]);
    }

    /**
     * The matching loans' numbers, each once, oldest first.
     *
     * @param  Collection<int, Loan>  $matches
     * @return list<string>
     */
    public static function numbers(Collection $matches): array
    {
        return array_values(array_unique($matches->map(fn (Loan $loan): string => (string) $loan->displayNumber())->all()));
    }

    /**
     * "This member already has loan EXST-00003, released Jan 15, 2026 for
     * ₱10,000.00. …", naming every match, or the first three "and N more".
     *
     * @param  Collection<int, Loan>  $matches
     */
    public static function sentence(Collection $matches, string $dateReleased, int $principalCentavos): string
    {
        return sprintf(
            'This member already has %s %s, released %s for %s. Check that this is a different loan, or save anyway.',
            $matches->count() === 1 ? 'loan' : 'loans',
            self::listed($matches),
            Carbon::parse($dateReleased)->format('M j, Y'),
            Money::format($principalCentavos),
        );
    }

    /**
     * The matching loans' numbers in words: every one, or the first three
     * "and N more".
     *
     * @param  Collection<int, Loan>  $matches
     */
    public static function listed(Collection $matches): string
    {
        $numbers = self::numbers($matches);
        $named = array_slice($numbers, 0, self::NAMED);
        $more = count($numbers) - count($named);

        return match (true) {
            $more > 0 => implode(', ', $named)." and {$more} more",
            count($named) === 1 => $named[0],
            default => implode(', ', array_slice($named, 0, -1)).' and '.end($named),
        };
    }

    /**
     * What a loan saved anyway records: `new_values` and the description's ending.
     *
     * @param  Collection<int, Loan>  $matches
     * @return array{values: array<string, string>, words: string}
     */
    public static function savedAnyway(Collection $matches): array
    {
        if ($matches->isEmpty()) {
            return ['values' => [], 'words' => ''];
        }

        return [
            'values' => ['saved_beside_possible_duplicate' => implode(', ', self::numbers($matches))],
            'words' => sprintf(
                '; saved anyway beside possible %s %s (same member, date released and amount)',
                $matches->count() === 1 ? 'duplicate' : 'duplicates',
                self::listed($matches),
            ),
        ];
    }

    /**
     * The 422 a save answers while the duplicate isn't confirmed:
     * `{message, code, errors: {possible_duplicate: [message]}, duplicate_of: {display_number, display_numbers}}`.
     *
     * @param  Collection<int, Loan>  $matches
     */
    public static function refusal(Collection $matches, string $dateReleased, int $principalCentavos): HttpResponseException
    {
        $sentence = self::sentence($matches, $dateReleased, $principalCentavos);
        $numbers = self::numbers($matches);

        return new HttpResponseException(response()->json([
            'message' => $sentence,
            'code' => self::CODE,
            'errors' => [self::CODE => [$sentence]],
            'duplicate_of' => ['display_number' => $numbers[0], 'display_numbers' => $numbers],
        ], 422));
    }
}
