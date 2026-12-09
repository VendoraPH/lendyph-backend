<?php

namespace App\Services\ExistingLoans\Registration;

use App\Services\GeneratedNumberWrite;
use App\Services\LoanWriteTransaction;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Confirm & Save's transaction (RegistrationRegistrar::register()), as
 * LoanWriteTransaction::run() with one answer per cause:
 *
 * - the same Loan No. registered at the same moment (the unique index on
 *   `loans.external_loan_no`): RegistrationRegistrar::CONFLICT;
 * - a deadlock or lock wait, such as two DIFFERENT drafts confirmed at once,
 *   whose idempotency-key lookups take gap locks on the same index range, or
 *   a generated number (a co-maker's code) taken at the same moment:
 *   RegistrationRegistrar::BUSY, since nothing about that loan is wrong and
 *   saving again succeeds. So does a first-time co-maker's record created by
 *   two Confirms at once (RegistrationSecurity::CO_MAKER_MEMBER_INDEX).
 *
 * Nothing is written either way.
 */
final class RegistrationTransaction
{
    use DetectsConcurrencyErrors;

    /** The unique index two registrations of the same Loan No. race on. */
    public const LOAN_NO_INDEX = 'loans_external_loan_no_unique';

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws HttpResponseException 409
     */
    public static function run(Closure $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException $e) {
            if ($e->index === self::LOAN_NO_INDEX) {
                throw LoanWriteTransaction::conflict(RegistrationRegistrar::CONFLICT);
            }

            if (GeneratedNumberWrite::isCollision($e) || $e->index === RegistrationSecurity::CO_MAKER_MEMBER_INDEX) {
                throw LoanWriteTransaction::conflict(RegistrationRegistrar::BUSY);
            }

            throw $e;
        } catch (PDOException $e) {
            if (! (new self)->causedByConcurrencyError($e)) {
                throw $e;
            }

            throw LoanWriteTransaction::conflict(RegistrationRegistrar::BUSY);
        }
    }
}
