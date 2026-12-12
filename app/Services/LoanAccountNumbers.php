<?php

namespace App\Services;

use App\Models\Loan;
use Illuminate\Support\Facades\DB;

/**
 * The next LN- loan account number a release gives (LoanService::release()),
 * taken by numeric value so it stays right past LN-999999, where the highest
 * number by text ("LN-999999") is no longer the highest by value
 * ("LN-1000000").
 *
 * release() still locks the highest LN- row by text first, as it always did,
 * so releases queue on it. Then the LN- series row (`loan_number_sequences`,
 * prefix `LN`) is locked FOR UPDATE and moved on to one past the higher of its
 * own last number and that row's value. The first release after this change
 * starts the series from the highest LN- value on file, read as a locking read
 * once (it locks the LN- rows for that one release only).
 *
 * Inside the release's own transaction, so a rollback takes the number back.
 * Only LN- numbers count: an existing loan's EXST- number never moves it. A
 * number an imported loan's file Loan No. already shows (compared by value,
 * any case: `ln-500` is 500) is skipped, so two loans never show one number.
 */
final class LoanAccountNumbers
{
    public const PREFIX = 'LN';

    public const PAD_LENGTH = 6;

    /** The unique index two releases taking one number would collide on. */
    public const INDEX = 'loans_loan_account_number_unique';

    private const TABLE = 'loan_number_sequences';

    /**
     * @param  Loan|null  $highestByText  the highest LN- row by text, already locked by release()
     */
    public static function next(?Loan $highestByText): string
    {
        $locked = $highestByText === null ? 0 : (self::parse((string) $highestByText->loan_account_number) ?? 0);
        $row = DB::table(self::TABLE)->where('prefix', self::PREFIX)->lockForUpdate()->first(['id', 'last_number']);

        $number = self::firstFree(max($row === null ? self::highestOnFile() : (int) $row->last_number, $locked) + 1);

        if ($row === null) {
            DB::table(self::TABLE)->insert(['prefix' => self::PREFIX, 'last_number' => $number]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update(['last_number' => $number]);
        }

        return self::PREFIX.'-'.str_pad((string) $number, self::PAD_LENGTH, '0', STR_PAD_LEFT);
    }

    /** The number in an LN- loan account number; null when it isn't one. */
    public static function parse(string $value): ?int
    {
        return preg_match('/^'.self::PREFIX.'-(\d{1,15})$/i', trim($value), $parts) === 1 ? (int) $parts[1] : null;
    }

    /** `$number`, or the first one after it that no imported loan's file Loan No. shows. */
    private static function firstFree(int $number): int
    {
        $imported = [];

        foreach (Loan::query()->where('external_loan_no', 'like', self::PREFIX.'-%')->pluck('external_loan_no') as $value) {
            $value = self::parse((string) $value);

            if ($value !== null) {
                $imported[$value] = true;
            }
        }

        while (isset($imported[$number])) {
            $number++;
        }

        return $number;
    }

    /** The highest LN- value on file, as a locking read (the series' first use only). */
    private static function highestOnFile(): int
    {
        $highest = 0;

        foreach (Loan::query()->where('loan_account_number', 'like', self::PREFIX.'-%')->lockForUpdate()->pluck('loan_account_number') as $value) {
            $highest = max($highest, self::parse((string) $value) ?? 0);
        }

        return $highest;
    }
}
