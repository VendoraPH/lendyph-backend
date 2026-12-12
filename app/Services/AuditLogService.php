<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\PortalUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use LogicException;

class AuditLogService
{
    /**
     * Whether the Auditable trait's automatic per-model rows are suppressed.
     *
     * Held here rather than on the trait itself because a static property
     * declared in a trait is a SEPARATE variable in every class that uses it —
     * `Borrower::$flag` and `Loan::$flag` would be two different booleans, so a
     * single scope could never cover both models at once. One flag on the class
     * the trait already calls into covers every auditable model there is.
     */
    private static bool $modelAuditingSuppressed = false;

    /**
     * `audit_logs` columns added after the schema production started from:
     * the portal actor (2026_11_11_700100) and the record's branch
     * (2026_11_23_100000).
     */
    private const LATER_COLUMNS = ['actor_type', 'portal_user_id', 'branch_id'];

    /**
     * Whether a migrate run is in progress (MigrationsStarted until
     * MigrationsEnded, wired in AppServiceProvider). Only then may a write
     * leave out one of LATER_COLUMNS; any other write names all three, so a
     * missing column still fails loudly and costs no lookup.
     */
    private static bool $migrating = false;

    /**
     * Which of LATER_COLUMNS the table has during a migrate run, read once
     * (null: not read yet) and again after each migration through
     * forgetColumns().
     *
     * @var list<string>|null
     */
    private static ?array $laterColumnsPresent = null;

    /** `audit_logs.actor_type` for a row a member's own action wrote. */
    public const ACTOR_MEMBER = 'member';

    /**
     * `audit_logs.actor_type` for a row an online loan applicant's own action
     * wrote (origination decision 10). An applicant has no account, so the
     * row names nobody: no `user_id`, no `portal_user_id`, and its values
     * hold ids only.
     */
    public const ACTOR_APPLICANT = 'applicant';

    /**
     * `audit_logs.actor_type` for a row Vendora's CRM wrote by reading this
     * site's usage feed with its usage token (CRM sales wave S4, S4-L9). The
     * CRM has no account here, so the row names nobody: no `user_id` and no
     * `portal_user_id`.
     */
    public const ACTOR_VENDOR = 'vendor';

    /**
     * Run a callback with the Auditable trait's automatic rows turned off,
     * leaving every other model event — and every DIRECT call to self::log() —
     * running exactly as normal.
     *
     * This exists for the CSV importer and the reasoning is worth keeping.
     *
     * The obvious ways to stop 12,000 borrower-created audit rows are
     * `Model::withoutEvents()` and `saveQuietly()`, and both are silently
     * catastrophic here: `Borrower::booted()`'s `created` hook is also what
     * creates the member's ShareCapitalPledge, so suppressing model events
     * suppresses the pledge too. Nothing errors. The members import, the import
     * reports success, and every "Pledge Amt" in the file is simply gone — and
     * it cannot be recovered afterwards, because `pledges:backfill` hardcodes
     * `amount = 0`. The damage would surface months later as members whose
     * share capital target reads zero.
     *
     * So the suppression is placed at the ONE thing that should not run rather
     * than at the event that carries it. Every other `created`, `updated` and
     * `deleted` hook still fires, including any added later, and a direct
     * self::log() — the importer's single summary row — is untouched.
     *
     * Re-entrant and exception-safe: the previous value is restored in a
     * `finally`, so a throw inside the callback cannot leave auditing off for
     * the rest of the process.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withoutModelAuditing(callable $callback): mixed
    {
        $previous = self::$modelAuditingSuppressed;
        self::$modelAuditingSuppressed = true;

        try {
            return $callback();
        } finally {
            self::$modelAuditingSuppressed = $previous;
        }
    }

    /**
     * Read by App\Traits\Auditable's three listeners, and by nothing else.
     */
    public static function modelAuditingIsSuppressed(): bool
    {
        return self::$modelAuditingSuppressed;
    }

    /**
     * The caller's address while a change made through Vendora CRM's settings
     * channel is applied (asVendor()), or null outside one.
     */
    private static ?string $vendorScopeAddress = null;

    /**
     * Run a change Vendora CRM's settings channel asked for (Vendora Settings
     * Link, contract §2 and §8): every audit row written inside, the site's own
     * services' rows and model events included, is filed as actor type
     * `vendor` and names no staff user, with `$ipAddress` (the caller's address
     * as the channel keeps it). The channel's own row names the CRM person.
     */
    public static function asVendor(string $ipAddress, callable $callback): mixed
    {
        $previous = self::$vendorScopeAddress;
        self::$vendorScopeAddress = $ipAddress;

        try {
            return $callback();
        } finally {
            self::$vendorScopeAddress = $previous;
        }
    }

    /**
     * Write one audit entry.
     *
     * `$userId` and `$ipAddress` are trailing and optional, and default to the
     * authenticated user and the current request exactly as this method always
     * has. They exist because neither default means anything outside an HTTP
     * request: a queued job or a scheduled command has no `auth()` user, and it
     * has no inbound request either — Laravel's SetRequestForConsole bootstrapper
     * synthesises one with `Request::create()`, whose defaults make
     * `request()->ip()` the literal `127.0.0.1` for every background write on
     * every deployment. So the summary row a background process writes would
     * name nobody and claim to come from the loopback address of whichever box
     * happened to run it. The CSV importer is the case in point — it
     * is started by an admin through the UI but does its work later, on the
     * queue, and the person accountable for a bulk import of borrowers and loans
     * has to survive that hop. The caller captures both at the point the human
     * asked for the work and hands them back here.
     *
     * They are trailing so no existing caller has to change: none of them passes
     * more than five arguments today, and the majority pass named arguments
     * anyway.
     *
     * `user_agent` takes no override, and what it records for a background write
     * is NOT the honest null an earlier version of this note promised. The
     * synthesised console request above carries Symfony's own default header, so
     * every audit row a queued job or a scheduled command writes reads
     * `user_agent: "Symfony"` — verified by running it, not inferred. Noise
     * rather than a lie, since no browser is named, but it must not be read as
     * evidence that one was involved. Making it genuinely null means adding a
     * `$userAgent` parameter beside the two above; until somebody needs that,
     * `user_id` and `ip_address` are what identify a background write, and both
     * are already overridable.
     */
    /**
     * The longest header value an audit row keeps.
     */
    public const HEADER_MAX_LENGTH = 512;

    /**
     * A request header as an audit row may store it: valid UTF-8 and capped.
     *
     * Headers are whatever the client sent. `User-Agent: x\xFF` stored raw made
     * MySQL refuse the audit insert, and callers that audit after an earlier
     * write had committed (user role and branch changes, the account-officer
     * change) were left with the change saved and its audit row missing.
     */
    public static function cleanHeader(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr(mb_scrub($value, 'UTF-8'), 0, self::HEADER_MAX_LENGTH, 'UTF-8');
    }

    public static function log(
        string $action,
        ?Model $auditable = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $description = null,
        ?int $userId = null,
        ?string $ipAddress = null,
        ?PortalUser $member = null,
        bool $asSystem = false,
        bool $asApplicant = false,
        bool $asVendor = false,
    ): AuditLog {
        if ($auditable !== null && app()->runningUnitTests() && ! AuditLogModules::isMapped($auditable->getMorphClass())) {
            throw new LogicException(sprintf(
                'Audit rows for %s have no Audit Trail module. Map the class in AuditLogModules::MODULE_MAP (to `system` if it belongs nowhere else).',
                $auditable->getMorphClass(),
            ));
        }

        if (self::$vendorScopeAddress !== null && ! $asApplicant) {
            $asVendor = true;
            $ipAddress ??= self::$vendorScopeAddress;
        }

        [$staffId, $member] = $asSystem || $asApplicant || $asVendor ? [null, null] : self::actor($userId, $member);

        $row = [
            'user_id' => $staffId,
            'action' => $action,
            'auditable_type' => $auditable ? $auditable->getMorphClass() : null,
            'auditable_id' => $auditable?->getKey(),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => $ipAddress ?? request()->ip(),
            'user_agent' => self::cleanHeader(request()->userAgent()),
            'description' => $description,
        ];

        // The promotion upgrades from main in one run, so a migration's audit
        // row can land before these columns exist. It leaves them out, and a
        // null keeps its meaning: staff, or System when user_id is null.
        if (self::hasLaterColumn('actor_type')) {
            $row['actor_type'] = match (true) {
                $asApplicant => self::ACTOR_APPLICANT,
                $asVendor => self::ACTOR_VENDOR,
                $member !== null => self::ACTOR_MEMBER,
                default => null,
            };
        }

        if (self::hasLaterColumn('portal_user_id')) {
            $row['portal_user_id'] = $member?->getKey();
        }

        if (self::hasLaterColumn('branch_id')) {
            // The audited record's branch (Phase 6 MB-BE6), never the actor's.
            $row['branch_id'] = AuditBranch::of($auditable);
        }

        return AuditLog::create($row);
    }

    /**
     * A migrate run has started: writes may leave out later columns the table
     * doesn't have yet.
     */
    public static function migrationsStarted(): void
    {
        self::$migrating = true;
        self::$laterColumnsPresent = null;
    }

    /**
     * The migrate run has ended: every write names all of LATER_COLUMNS again.
     */
    public static function migrationsEnded(): void
    {
        self::$migrating = false;
        self::$laterColumnsPresent = null;
    }

    /**
     * Read the table's columns again on the next write. Called after each
     * migration (AppServiceProvider), since a migration may add one.
     */
    public static function forgetColumns(): void
    {
        self::$laterColumnsPresent = null;
    }

    private static function hasLaterColumn(string $column): bool
    {
        if (! self::$migrating) {
            return true;
        }

        self::$laterColumnsPresent ??= array_values(array_intersect(
            self::LATER_COLUMNS,
            Schema::getColumnListing((new AuditLog)->getTable()),
        ));

        return in_array($column, self::$laterColumnsPresent, true);
    }

    /**
     * Who a row names (portal design §5): a staff user in `user_id`, or a
     * member as `actor_type` member with their `portal_user_id`, or neither
     * (System).
     *
     * The signed-in caller counts only when it is a staff User: under the
     * portal guard `auth()->id()` is a portal user's id, and writing it into
     * `user_id` (a key to `users`) would name an unrelated staff member (§0,
     * finding 5). A signed-in PortalUser is the member actor; a public portal
     * route (code redemption) names the member explicitly. An explicit
     * `$userId` keeps winning, as before. `$asSystem` writes neither, for a
     * consequence the system applies on its own (a lockout, access ended with
     * the membership), whoever's request set it off.
     *
     * @return array{0: ?int, 1: ?PortalUser}
     */
    private static function actor(?int $userId, ?PortalUser $member): array
    {
        if ($userId !== null) {
            return [$userId, null];
        }

        if ($member !== null) {
            return [null, $member];
        }

        $caller = auth()->user();

        return match (true) {
            $caller instanceof User => [(int) $caller->getKey(), null],
            $caller instanceof PortalUser => [null, $caller],
            default => [null, null],
        };
    }
}
