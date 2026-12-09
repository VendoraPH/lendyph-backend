<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Journal source `existing_loan`: a registered existing loan's opening
 * position (plan §3.5, D4), Dr loans receivable / Cr 3050 Opening Balance
 * Equity for the principal owed at registration.
 *
 * `accounting_journals.source` is a MySQL ENUM, so the value takes a raw
 * MODIFY that lists every value. As 2026_11_10_500100 does, the list is read
 * from the live column, every value a deployment holds is kept in its order,
 * and only the missing one is appended. Running it again changes nothing. No
 * row changes.
 */
return new class extends Migration
{
    private const SOURCES = ['existing_loan'];

    public function up(): void
    {
        $column = DB::selectOne(
            'select COLUMN_TYPE from information_schema.COLUMNS
             where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?',
            ['accounting_journals', 'source'],
        );

        if ($column === null) {
            return;
        }

        preg_match_all("/'((?:[^']|'')*)'/", (string) $column->COLUMN_TYPE, $matches);
        $values = array_map(static fn (string $value): string => str_replace("''", "'", $value), $matches[1]);
        $missing = array_values(array_diff(self::SOURCES, $values));

        if ($values === [] || $missing === []) {
            return;
        }

        $list = implode(',', array_map(static fn (string $value): string => DB::getPdo()->quote($value), [...$values, ...$missing]));

        DB::statement("ALTER TABLE accounting_journals MODIFY source ENUM({$list}) NOT NULL");
    }

    /**
     * Nothing to undo: narrowing the enum would fail on any such journal, and
     * a posted journal is never rewritten.
     */
    public function down(): void {}
};
