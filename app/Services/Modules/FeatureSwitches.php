<?php

namespace App\Services\Modules;

use App\Models\ModuleSwitch;
use App\Models\PortalSetting;
use App\Models\User;
use App\Models\VendorUsageSetting;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\VendorUsage\VendorUsageSite;
use Illuminate\Database\QueryException;
use LogicException;

/**
 * Runtime feature switches (Vendora Settings Link, contract §1, feature.*).
 *
 * A feature is on when its ceiling AND its switch are on:
 * - the switch is its `module_switches` row; a key with no row is on, so
 *   shipping this changed nothing;
 * - the ceiling is the deploy setting: for the three backend features the
 *   config value its env sets (LINDA_OPEN_QUESTIONS, AMLA_MONITORING_ENABLED,
 *   RECEIPT_SHARE_LINKS_ENABLED); for the frontend ones the build flag, which
 *   only the browser knows, so this service serves their switch alone and the
 *   browser ANDs it with its flag (GET /api/modules).
 *
 * The backend features' call sites read enabled() (LindaIntent,
 * AmlaMonitoring, ReceiptShareLinks), so switching one off stops it at once,
 * exactly as its env set off would. Vendora CRM can switch an editable feature
 * off, or back on within its ceiling; the locked ones are only reported, with
 * their deploy value and the reason they stay locked.
 */
final class FeatureSwitches
{
    /**
     * The editable features, in the contract's order: label and the config key
     * of a backend ceiling (null for a frontend build flag).
     *
     * @var array<string, array{label: string, ceiling: string|null}>
     */
    public const EDITABLE = [
        'linda_open_questions' => ['label' => 'Linda: open questions', 'ceiling' => 'linda.open_questions'],
        'amla_monitoring' => ['label' => 'AMLA monitoring', 'ceiling' => 'amla.monitoring_enabled'],
        'receipt_share_links' => ['label' => 'Receipt share links', 'ceiling' => 'receipt_share_links.enabled'],
        'fee_formulas' => ['label' => 'Fee formulas', 'ceiling' => null],
        'penalty_configs' => ['label' => 'Penalty configurations', 'ceiling' => null],
        'td_cash_reference' => ['label' => 'Time deposit cash reference', 'ceiling' => null],
        'cash_pledge_reference' => ['label' => 'Cash pledge reference', 'ceiling' => null],
        'multi_branch' => ['label' => 'Multi-branch', 'ceiling' => null],
        'binhs_amortization' => ['label' => 'BINHS calculator', 'ceiling' => null],
    ];

    /**
     * The locked features, in the contract's order: label and the reason
     * Vendora CRM can't change them, word for word.
     *
     * @var array<string, array{label: string, reason: string}>
     */
    public const LOCKED = [
        'cic' => ['label' => 'CIC Reporting', 'reason' => "Needs the lender's CIC provider code, CIC's answers and Arvin's go-ahead."],
        'member_portal' => ['label' => 'Member Portal', 'reason' => "Needs the owner's terms text before any member is invited."],
        'loan_origination' => ['label' => 'Loan Origination', 'reason' => "Needs the owner's sign-off for real SMS."],
        'sms_live_sending' => ['label' => 'SMS live sending', 'reason' => "Needs the owner's sign-off for real SMS."],
        'test_codes' => ['label' => 'Test codes', 'reason' => 'Test codes and test captures are never on in production.'],
        'billing_feed' => ['label' => 'Vendora billing feed', 'reason' => "The site's own administrator turns the billing feed on or off."],
        'billing_amounts' => ['label' => 'Billing: share loan amounts', 'reason' => "The site's own administrator decides whether loan amounts are shared."],
    ];

    public const CEILING_OFF = "This site's deploy has it off; it can't be switched on from Vendora CRM.";

    /** The switch as stored: a key with no row (or no table yet, mid-deploy) is on. */
    public function switchOn(string $key): bool
    {
        self::ensureEditable($key);

        try {
            $stored = ModuleSwitch::query()->where('key', $key)->value('enabled');
        } catch (QueryException $exception) {
            if (MenuVisibility::isMissingTable($exception)) {
                return true;
            }

            throw $exception;
        }

        return $stored === null || (bool) $stored;
    }

    /** The deploy ceiling of a backend feature, or null for a frontend one (its build flag). */
    public function ceiling(string $key): ?bool
    {
        self::ensureEditable($key);
        $config = self::EDITABLE[$key]['ceiling'];

        return $config === null ? null : config($config) === true;
    }

    public function isBackend(string $key): bool
    {
        return self::ensureEditable($key)['ceiling'] !== null;
    }

    /** Ceiling AND switch; a frontend feature's ceiling is the browser's, so this is its switch. */
    public function enabled(string $key): bool
    {
        return ($this->ceiling($key) ?? true) && $this->switchOn($key);
    }

    /**
     * Every editable feature for the Lendy frontend (GET /api/modules): a
     * backend feature's ceiling AND switch, a frontend feature's switch.
     *
     * @return array<string, bool>
     */
    public function forFrontend(): array
    {
        $stored = $this->stored();
        $features = [];

        foreach (self::EDITABLE as $key => $feature) {
            $switch = $stored[$key] ?? true;
            $features[$key] = $feature['ceiling'] === null ? $switch : (config($feature['ceiling']) === true && $switch);
        }

        return $features;
    }

    /**
     * A locked feature's deploy value, as the site runs it today.
     */
    public function lockedValue(string $key): bool
    {
        return match ($key) {
            'cic' => config('cic.enabled') === true,
            'member_portal' => (bool) PortalSetting::query()->orderBy('id')->value('enabled'),
            'loan_origination' => config('loan_origination.enabled') === true,
            'sms_live_sending' => config('sms.live_sending_approved') === true,
            'test_codes' => config('loan_origination_intake.otp.test_codes') === true || config('cic.test_captures') === true,
            'billing_feed' => VendorUsageSite::feedOn(),
            'billing_amounts' => VendorUsageSite::codeSwitchOn() && VendorUsageSetting::peek()?->amounts_shared === true,
            default => throw new LogicException("\"{$key}\" isn't a locked feature."),
        };
    }

    /**
     * Store switches, only inside the caller's transaction. Only a value that
     * changes is written.
     *
     * @param  array<string, bool>  $values
     * @return array<string, array{0: bool, 1: bool}> the changed keys, old and new
     */
    public function set(array $values, User $by): array
    {
        $stored = ModuleSwitch::query()->whereIn('key', array_keys($values))->lockForUpdate()->get()->keyBy('key');
        $changed = [];

        foreach ($values as $key => $on) {
            self::ensureEditable($key);
            $before = $stored->has($key) ? (bool) $stored->get($key)->enabled : true;

            if ($before === $on) {
                continue;
            }

            ModuleSwitch::query()->updateOrCreate(['key' => $key], ['enabled' => $on, 'updated_by' => $by->id]);
            $changed[$key] = [$before, $on];
        }

        return $changed;
    }

    /** @return array<string, bool> every stored switch */
    private function stored(): array
    {
        try {
            return ModuleSwitch::query()->pluck('enabled', 'key')->map(fn ($on): bool => (bool) $on)->all();
        } catch (QueryException $exception) {
            if (MenuVisibility::isMissingTable($exception)) {
                return [];
            }

            throw $exception;
        }
    }

    /** @return array{label: string, ceiling: string|null} */
    private static function ensureEditable(string $key): array
    {
        return self::EDITABLE[$key] ?? throw new LogicException("\"{$key}\" isn't a feature switch.");
    }
}
