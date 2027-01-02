<?php

namespace App\Services\Modules;

use App\Models\ModuleSwitch;
use App\Models\PortalSetting;
use App\Models\User;
use App\Models\VendorUsageSetting;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\VendorUsage\VendorUsageSettings;
use Illuminate\Database\QueryException;
use LogicException;

/**
 * Runtime feature switches (Vendora Settings Link, contract §1 and §8,
 * feature.*).
 *
 * A feature is on when its ceiling AND its switch are on:
 * - the switch is its `module_switches` row; a key with no row takes its
 *   default, on unless the feature says otherwise, so shipping one changed
 *   nothing. The two billing features keep theirs on the
 *   site's usage feed setting (`vendor_usage_settings`), which the feed reads;
 * - the ceiling is the deploy setting: for the backend features the config
 *   value its env sets (LINDA_OPEN_QUESTIONS, RECEIPT_SHARE_LINKS_ENABLED,
 *   VENDOR_USAGE_ENABLED); for the frontend ones the build flag, which only
 *   the browser knows, so this service serves their switch alone and the
 *   browser ANDs it with its flag (GET /api/modules).
 *
 * The backend features' call sites read enabled() (LindaIntent,
 * ReceiptShareLinks) or the usage setting (VendorUsageSite), so switching one
 * off stops it at once, exactly as its env set off would. Vendora CRM can
 * switch an editable feature off, or back on within its ceiling; the locked
 * ones are only reported, with their deploy value and the reason they stay
 * locked.
 */
final class FeatureSwitches
{
    /**
     * The editable features, in the contract's order: label, the config key of
     * a backend ceiling (null for a frontend build flag, or a rule with no
     * deploy ceiling), where the switch is kept, and its value with no row
     * (`default`, on when left out).
     *
     * member_valid_id_optional (LLMP-5, Arvin 2026-12-15, "Yes, MCC only"):
     * a member may be registered with no valid ID. It ships off, so every site
     * keeps requiring one until Vendora CRM switches it on for that site.
     *
     * share_capital_import_journals (LLMP-7): imported share capital dated
     * after the opening balances posts a journal. It ships off, because a site
     * needs its chart and finalised opening balances first.
     *
     * void_payment_password: voiding a payment needs the signed-in person's
     * own password. It ships off until a site switches it on; a password that
     * is sent is checked either way.
     *
     * @var array<string, array{label: string, ceiling: string|null, store: 'switch'|'vendor_usage', default?: bool}>
     */
    public const EDITABLE = [
        'linda_open_questions' => ['label' => 'Linda: open questions', 'ceiling' => 'linda.open_questions', 'store' => 'switch'],
        'receipt_share_links' => ['label' => 'Receipt share links', 'ceiling' => 'receipt_share_links.enabled', 'store' => 'switch'],
        'fee_formulas' => ['label' => 'Fee formulas', 'ceiling' => null, 'store' => 'switch'],
        'penalty_configs' => ['label' => 'Penalty configurations', 'ceiling' => null, 'store' => 'switch'],
        'td_cash_reference' => ['label' => 'Time deposit cash reference', 'ceiling' => null, 'store' => 'switch'],
        'cash_pledge_reference' => ['label' => 'Cash pledge reference', 'ceiling' => null, 'store' => 'switch'],
        'multi_branch' => ['label' => 'Multi-branch', 'ceiling' => null, 'store' => 'switch'],
        'binhs_amortization' => ['label' => 'BINHS calculator', 'ceiling' => null, 'store' => 'switch'],
        'billing_feed' => ['label' => 'Vendora billing feed', 'ceiling' => 'vendor_usage.enabled', 'store' => 'vendor_usage'],
        'billing_amounts' => ['label' => 'Billing: share loan amounts', 'ceiling' => 'vendor_usage.enabled', 'store' => 'vendor_usage'],
        'member_valid_id_optional' => ['label' => 'Valid ID optional for new members', 'ceiling' => null, 'store' => 'switch', 'default' => false],
        'share_capital_import_journals' => ['label' => 'Imported share capital: post to the books', 'ceiling' => null, 'store' => 'switch', 'default' => false],
        'void_payment_password' => ['label' => 'Void a payment: ask for the password', 'ceiling' => null, 'store' => 'switch', 'default' => false],
    ];

    /** Each billing feature's column on the usage feed setting. */
    private const VENDOR_USAGE_COLUMNS = ['billing_feed' => 'enabled', 'billing_amounts' => 'amounts_shared'];

    /**
     * The locked features, in the contract's order: label and the reason
     * Vendora CRM can't change them, word for word (§8, §9).
     *
     * @var array<string, array{label: string, reason: string}>
     */
    public const LOCKED = [
        'amla_monitoring' => ['label' => 'AMLA monitoring', 'reason' => 'AMLA monitoring is decided by the deploy.'],
        'cic' => ['label' => 'CIC Reporting', 'reason' => "Needs the lender's CIC provider code, CIC's answers and Arvin's go-ahead."],
        'member_portal' => ['label' => 'Member Portal', 'reason' => "Needs the owner's terms text before any member is invited."],
        'loan_origination' => ['label' => 'Loan Origination', 'reason' => "Needs the owner's sign-off for real SMS."],
        'sms_live_sending' => ['label' => 'SMS live sending', 'reason' => "Needs the owner's sign-off for real SMS."],
        'test_codes' => ['label' => 'Test codes', 'reason' => 'Test codes and test captures are never on in production.'],
    ];

    public const CEILING_OFF = "This site's deploy has it off; it can't be switched on from Vendora CRM.";

    public function __construct(private readonly VendorUsageSettings $vendorUsage) {}

    /** The switch as stored: a key with no row (or no table yet, mid-deploy) takes its default; a billing feature reads the usage setting. */
    public function switchOn(string $key): bool
    {
        $feature = self::ensureEditable($key);

        if ($feature['store'] === 'vendor_usage') {
            return VendorUsageSetting::peek()?->{self::VENDOR_USAGE_COLUMNS[$key]} === true;
        }

        try {
            $stored = ModuleSwitch::query()->where('key', $key)->value('enabled');
        } catch (QueryException $exception) {
            if (MenuVisibility::isMissingTable($exception)) {
                return self::defaultOf($key);
            }

            throw $exception;
        }

        return $stored === null ? self::defaultOf($key) : (bool) $stored;
    }

    /** The deploy ceiling of a backend feature, or null for a frontend one (its build flag). */
    public function ceiling(string $key): ?bool
    {
        $config = self::ensureEditable($key)['ceiling'];

        return $config === null ? null : config($config) === true;
    }

    /** Ceiling AND switch; a frontend feature's ceiling is the browser's, so this is its switch. */
    public function enabled(string $key): bool
    {
        return ($this->ceiling($key) ?? true) && $this->switchOn($key);
    }

    /**
     * The module-switch features for the Lendy frontend (GET /api/modules): a
     * backend feature's ceiling AND switch, a frontend feature's switch. The
     * billing features aren't the frontend's, so they aren't listed.
     *
     * @return array<string, bool>
     */
    public function forFrontend(): array
    {
        $stored = $this->stored();
        $features = [];

        foreach (self::EDITABLE as $key => $feature) {
            if ($feature['store'] !== 'switch') {
                continue;
            }

            $switch = $stored[$key] ?? self::defaultOf($key);
            $features[$key] = $feature['ceiling'] === null ? $switch : (config($feature['ceiling']) === true && $switch);
        }

        return $features;
    }

    /** A locked feature's deploy value, as the site runs it today. */
    public function lockedValue(string $key): bool
    {
        return match ($key) {
            'amla_monitoring' => config('amla.monitoring_enabled') === true,
            'cic' => config('cic.enabled') === true,
            'member_portal' => (bool) PortalSetting::query()->orderBy('id')->value('enabled'),
            'loan_origination' => config('loan_origination.enabled') === true,
            'sms_live_sending' => config('sms.live_sending_approved') === true,
            'test_codes' => config('loan_origination_intake.otp.test_codes') === true || config('cic.test_captures') === true,
            default => throw new LogicException("\"{$key}\" isn't a locked feature."),
        };
    }

    /**
     * Store switches, only inside the caller's transaction. Only a value that
     * changes is written: a module switch as its row, a billing feature through
     * the usage feed's own save (its lock, keys and audit row).
     *
     * @param  array<string, bool>  $values
     * @return array<string, array{0: bool, 1: bool}> the changed keys, old and new
     */
    public function set(array $values, User $by): array
    {
        $changed = [];
        $usage = [];

        foreach ($values as $key => $on) {
            if (self::ensureEditable($key)['store'] === 'vendor_usage') {
                $before = $this->switchOn($key);

                if ($before !== $on) {
                    $usage[self::VENDOR_USAGE_COLUMNS[$key]] = $on;
                    $changed[$key] = [$before, $on];
                }

                unset($values[$key]);
            }
        }

        $stored = ModuleSwitch::query()->whereIn('key', array_keys($values))->lockForUpdate()->get()->keyBy('key');

        foreach ($values as $key => $on) {
            $before = $stored->has($key) ? (bool) $stored->get($key)->enabled : self::defaultOf($key);

            if ($before === $on) {
                continue;
            }

            ModuleSwitch::query()->updateOrCreate(['key' => $key], ['enabled' => $on, 'updated_by' => $by->id]);
            $changed[$key] = [$before, $on];
        }

        if ($usage !== []) {
            $this->vendorUsage->update($usage, $by);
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

    /** A switch's value while it has no row. */
    private static function defaultOf(string $key): bool
    {
        return self::EDITABLE[$key]['default'] ?? true;
    }

    /** @return array{label: string, ceiling: string|null, store: string, default?: bool} */
    private static function ensureEditable(string $key): array
    {
        return self::EDITABLE[$key] ?? throw new LogicException("\"{$key}\" isn't a feature switch.");
    }
}
