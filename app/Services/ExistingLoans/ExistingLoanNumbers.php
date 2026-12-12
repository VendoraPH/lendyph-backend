<?php

namespace App\Services\ExistingLoans;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The loan number an existing loan gets when it is registered (CRM task
 * LLMP-1): `EXST-00001`, `EXST-00002` and so on, five digits padded and wider
 * past 99999. Stored in `loans.loan_account_number` (D1), so it comes first in
 * Loan::displayNumber() and every screen shows it. Given by both ways of
 * registering an existing loan in the app: the Existing Loans wizard and the
 * Add Existing Loan quick entry (D2). The CSV Data Import and New Application
 * (LA-/LN-) are unchanged.
 *
 * ## No number twice, none skipped
 *
 * assign() runs inside the registration's own transaction, at its commit
 * point, and locks the series row (`loan_number_sequences`, prefix `EXST`)
 * FOR UPDATE, so two registrations at the same moment queue on it and the
 * second reads what the first committed. A registration that is refused or
 * rolls back takes its number back with it; a draft, a preview or a cancel
 * never asks for one (D3).
 *
 * The first registration on a site inserts the row, seeded from the highest
 * EXST- number already on file. Two first registrations at once collide on
 * its unique index or deadlock on the gap; the loser's transaction answers
 * 409 with nothing saved (GeneratedNumberWrite::LOAN_NUMBER_SEQUENCE_INDEX).
 *
 * A number already on file, as another loan's number or as an imported
 * loan's Loan No. from the cooperative's records, is skipped, so the loan a
 * registration saves never shows the same number as another loan.
 *
 * next() is the form's preview (D4): the number the next registration would
 * get, read plainly, reserving nothing.
 *
 * Each site has its own database, so each subscriber has its own series.
 */
final class ExistingLoanNumbers
{
    public const PREFIX = 'EXST';

    public const PAD_LENGTH = 5;

    private const TABLE = 'loan_number_sequences';

    /** The most numbers already on file one registration steps past. */
    private const MAX_SKIPS = 1000;

    /** The number the next registration would get. Writes and locks nothing. */
    public function next(): string
    {
        $last = DB::table(self::TABLE)->where('prefix', self::PREFIX)->value('last_number');

        return self::format($this->firstFree(($last === null ? $this->highestOnFile() : (int) $last) + 1));
    }

    /**
     * The number for the registration being saved, inside its transaction,
     * under the series row's lock.
     *
     * @throws LogicException when no transaction is open
     */
    public function assign(): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An existing loan\'s number is given inside its registration\'s transaction, so a rollback takes it back.');
        }

        $row = DB::table(self::TABLE)->where('prefix', self::PREFIX)->lockForUpdate()->first(['id', 'last_number']);
        $number = $this->firstFree(($row === null ? $this->highestOnFile() : (int) $row->last_number) + 1);

        if ($row === null) {
            DB::table(self::TABLE)->insert(['prefix' => self::PREFIX, 'last_number' => $number]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update(['last_number' => $number]);
        }

        return self::format($number);
    }

    /** `EXST-00012`: at least five digits, wider past 99999. */
    public static function format(int $number): string
    {
        return self::PREFIX.'-'.str_pad((string) $number, self::PAD_LENGTH, '0', STR_PAD_LEFT);
    }

    /** The number in an EXST- loan number, in any case and with or without its padding; null when it isn't one. */
    public static function parse(?string $value): ?int
    {
        if ($value === null || preg_match('/^'.self::PREFIX.'-(\d{1,15})$/i', trim($value), $parts) !== 1) {
            return null;
        }

        return (int) $parts[1];
    }

    /** The highest EXST- number on file, as a loan's number or a file's Loan No.; 0 when none. */
    private function highestOnFile(): int
    {
        $highest = 0;

        foreach (['loan_account_number', 'external_loan_no'] as $column) {
            foreach (DB::table('loans')->where($column, 'like', self::PREFIX.'-%')->pluck($column) as $value) {
                $highest = max($highest, self::parse((string) $value) ?? 0);
            }
        }

        return $highest;
    }

    /** `$number`, or the first one after it that no loan on file is shown by. */
    private function firstFree(int $number): int
    {
        for ($skips = 0; $skips < self::MAX_SKIPS && $this->onFile(self::format($number)); $skips++) {
            $number++;
        }

        return $number;
    }

    private function onFile(string $formatted): bool
    {
        return DB::table('loans')
            ->where(fn ($query) => $query->where('loan_account_number', $formatted)->orWhere('external_loan_no', $formatted))
            ->exists();
    }
}
