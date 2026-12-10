<?php

namespace App\Services\ExistingLoans;

use App\Models\AccountingJournal;
use Illuminate\Validation\ValidationException;

/**
 * A registered existing loan's opening-position journal (source
 * `existing_loan`, Existing Loans plan §3.5) is reversed only by voiding the
 * loan (RegisteredLoanVoid), never by hand on the Journals screen, as Savings,
 * GCash, interbranch and expense entries aren't. Reversing it alone would take
 * the loan's receivable off the books while the loan is still being collected,
 * so a later payment's Cr loans receivable would run it below zero.
 *
 * The reversal the void posts is refused too: reversing it would put the
 * receivable of a voided loan back in the books. So `POST
 * /accounting/journals/{id}/reverse` answers 422 (`journal`), and the journal
 * resource reads `reversible: false` with the reason.
 *
 * A reversal's original is read from its loaded `reverses` relation, which
 * the register loads with `source` (AccountingJournal::scopeWithRegisterRelations()),
 * so a page of journals costs no query per row; a single entry without it
 * costs one.
 */
final class ExistingLoanJournalGuard
{
    public const SOURCE = 'existing_loan';

    public const VOID_THE_LOAN = 'This entry is a registered existing loan\'s opening position. It is reversed only by voiding the loan, so the loan and the books stay the same.';

    public const NO_REVERSAL = 'This entry reverses a voided existing loan\'s opening position and can\'t be reversed, so the loan and the books stay the same.';

    /** Why the journal screen can't reverse this entry, or null when it isn't an existing loan's. */
    public static function reasonNotReversible(AccountingJournal $journal): ?string
    {
        if ($journal->source === self::SOURCE) {
            return self::VOID_THE_LOAN;
        }

        if ($journal->source !== 'reversal' || $journal->reverses_journal_id === null) {
            return null;
        }

        $reversed = $journal->relationLoaded('reverses') ? $journal->getRelation('reverses') : null;
        $source = $reversed instanceof AccountingJournal && array_key_exists('source', $reversed->getAttributes())
            ? $reversed->source
            : AccountingJournal::query()->whereKey($journal->reverses_journal_id)->value('source');

        return $source === self::SOURCE ? self::NO_REVERSAL : null;
    }

    /** @throws ValidationException 422 for an opening position or the reversal of one */
    public static function assertReversibleFromJournals(AccountingJournal $journal): void
    {
        $reason = self::reasonNotReversible($journal);

        if ($reason !== null) {
            throw ValidationException::withMessages(['journal' => [$reason]]);
        }
    }
}
