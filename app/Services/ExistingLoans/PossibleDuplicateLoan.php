<?php

namespace App\Services\ExistingLoans;

use App\Models\Loan;
use App\Services\Accounting\Money;
use App\Services\CsvImport\ImportedLoanWriter;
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

    /**
     * The member's existing or imported loan released on `$dateReleased`
     * (Y-m-d) for `$principalCentavos`, oldest first, or null.
     */
    public static function find(int $borrowerId, string $dateReleased, int $principalCentavos): ?Loan
    {
        return Loan::query()
            ->where('borrower_id', $borrowerId)
            ->whereDate('start_date', $dateReleased)
            ->where('principal_amount', ImportedLoanWriter::pesos($principalCentavos))
            ->where(fn ($query) => $query->whereNotNull('external_loan_no')->orWhereNotNull('imported_arrears_baseline'))
            ->where('status', '!=', 'void')
            ->orderBy('id')
            ->first(['id', ...Loan::DISPLAY_NUMBER_COLUMNS]);
    }

    /** "This member already has loan EXST-00003, released Jan 15, 2026 for ₱10,000.00. …" */
    public static function sentence(Loan $match, string $dateReleased, int $principalCentavos): string
    {
        return sprintf(
            'This member already has loan %s, released %s for %s. Check that this is a different loan, or save anyway.',
            $match->displayNumber(),
            Carbon::parse($dateReleased)->format('M j, Y'),
            Money::format($principalCentavos),
        );
    }

    /**
     * The 422 a save answers while the duplicate isn't confirmed:
     * `{message, code, errors: {possible_duplicate: [message]}, duplicate_of: {display_number}}`.
     */
    public static function refusal(Loan $match, string $dateReleased, int $principalCentavos): HttpResponseException
    {
        $sentence = self::sentence($match, $dateReleased, $principalCentavos);

        return new HttpResponseException(response()->json([
            'message' => $sentence,
            'code' => self::CODE,
            'errors' => [self::CODE => [$sentence]],
            'duplicate_of' => ['display_number' => $match->displayNumber()],
        ], 422));
    }
}
