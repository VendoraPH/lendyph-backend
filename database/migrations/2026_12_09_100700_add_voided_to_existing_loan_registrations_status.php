<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registration status `voided` (Existing Loans plan §3.7): a registered
 * existing loan voided while it had no activity in Lendy. The registration
 * row stays, as the loan's history; only its status moves, registered to
 * voided (ExistingLoanRegistration's guard), and `updated_by` names who.
 *
 * `status` is a MySQL ENUM, so the value takes a raw MODIFY that lists every
 * value. As 2026_12_09_100450 does, the list is read from the live column,
 * every value it holds is kept in its order, and only the missing one is
 * appended. Running it again changes nothing. No row changes.
 */
return new class extends Migration
{
    private const STATUSES = ['voided'];

    public function up(): void
    {
        $column = DB::selectOne(
            'select COLUMN_TYPE from information_schema.COLUMNS
             where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?',
            ['existing_loan_registrations', 'status'],
        );

        if ($column === null) {
            return;
        }

        preg_match_all("/'((?:[^']|'')*)'/", (string) $column->COLUMN_TYPE, $matches);
        $values = array_map(static fn (string $value): string => str_replace("''", "'", $value), $matches[1]);
        $missing = array_values(array_diff(self::STATUSES, $values));

        if ($values === [] || $missing === []) {
            return;
        }

        $list = implode(',', array_map(static fn (string $value): string => DB::getPdo()->quote($value), [...$values, ...$missing]));

        DB::statement("ALTER TABLE existing_loan_registrations MODIFY status ENUM({$list}) NOT NULL DEFAULT 'draft'");
    }

    /**
     * Nothing to undo: narrowing the enum would fail on any voided
     * registration, and a registration is never rewritten.
     */
    public function down(): void {}
};
