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
 * prefix `LN`, started by a migration from the highest LN- value on file) is
 * locked FOR UPDATE and moved on to one past the higher of its own last
 * number and that row's value, so a number written outside release() can't
 * hold it back. No release ever locks every LN- row.
 *
 * A number already on file is skipped, compared by value in any case: another
 * loan's LN- number, or an imported loan's file Loan No. (`ln-500` is 500), so
 * two loans never show one number. Only LN- numbers count: an existing loan's
 * EXST- number never moves it.
 *
 * Inside the release's own transaction, so a rollback takes the number back.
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
        $number = self::firstFree(max($row === null ? 0 : (int) $row->last_number, $locked) + 1);

        if ($row === null) {
            // Only if the migration's row is gone: the unique index makes a
            // second first release answer 409 (GeneratedNumberWrite).
            DB::table(self::TABLE)->insert(['prefix' => self::PREFIX, 'last_number' => $number]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update(['last_number' => $number]);
        }

        return self::PREFIX.'-'.str_pad((string) $number, self::PAD_LENGTH, '0', STR_PAD_LEFT);
    }

    /** The number in an LN- number, in any case and with or without its padding; null when it isn't one. */
    public static function parse(string $value): ?int
    {
        return preg_match('/^'.self::PREFIX.'-(\d{1,15})$/i', trim($value), $parts) === 1 ? (int) $parts[1] : null;
    }

    /**
     * Every LN- value on file, as a loan's number or an imported loan's file
     * Loan No.
     *
     * @return array<int, true>
     */
    public static function onFile(): array
    {
        $numbers = [];

        foreach (['loan_account_number', 'external_loan_no'] as $column) {
            foreach (DB::table('loans')->where($column, 'like', self::PREFIX.'-%')->pluck($column) as $value) {
                $number = self::parse((string) $value);

                if ($number !== null) {
                    $numbers[$number] = true;
                }
            }
        }

        return $numbers;
    }

    /** `$number`, or the first one after it that no loan on file shows. */
    private static function firstFree(int $number): int
    {
        $onFile = self::onFile();

        while (isset($onFile[$number])) {
            $number++;
        }

        return $number;
    }
}
