<?php

namespace App\Services\VendorSettings;

use App\Models\User;
use App\Models\VendorSettingsIdempotencyKey;
use App\Services\AuditLogService;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Modules\FeatureSwitches;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * PATCH /api/vendor-settings/v1/settings (contract §2 and §8): Vendora CRM's
 * changes, all or nothing, made as the site's primary super admin.
 *
 * Under Menu Visibility's save lock (so the menus take the same lock, cache
 * and audit row as MenuVisibility::save()) and in one transaction:
 * 1. an Idempotency-Key this CRM key already used replays its first answer, or
 *    is refused when the body differs;
 * 2. a version other than the current one answers 409 with the current one;
 *    so does a save that can't get the lock in time;
 * 3. every change is checked: a known key, editable, the right type, within a
 *    feature's deploy ceiling, and a page's values by that page's own form,
 *    its authorize() run as the acting user first; any refusal answers 422 for
 *    all of them, with nothing written;
 * 4. then each is applied through the site's own services, with their own
 *    audit rows filed as actor type `vendor` (AuditLogService::asVendor()),
 *    and one `vendor_settings_changed` row in words names the CRM person.
 *
 * The Audit Trail and Users menus are always visible: hiding them is refused,
 * showing them is accepted, and any applied change shows them again if the
 * site had them hidden (Menu Visibility's own audit row records it).
 *
 * Values equal to the current ones change nothing and aren't written. Stored
 * answers are kept 30 days, long enough for any retry.
 */
final class VendorSettingsChanges
{
    public const STALE = 'These settings changed on the site since you read them. Refresh and try again.';

    public const UNKNOWN = "This setting isn't on this site.";

    public const DUPLICATE = 'This setting is listed twice. Send each setting once.';

    public const SUMMARY = 'This is a summary of the site\'s own setup: edit it on the site.';

    public const KEY_REUSED = 'This Idempotency-Key was already used for a different request. Send a new key for a new request.';

    public const REPLAY_HEADER = 'Idempotent-Replayed';

    public const NOT_ALLOWED = "The site's own page refuses this change for its super admin: edit it on the site.";

    /** How long a stored answer is kept for a retry. */
    public const KEEP_ANSWERS_DAYS = 30;

    /** @var array<string, string> */
    private const TYPE_REFUSALS = [
        'boolean' => 'Choose On or Off.',
        'integer' => 'Enter a whole number.',
        'decimal' => 'Enter a number as text, such as "12.50".',
        'text' => 'Enter text of up to 255 characters.',
        'choice' => 'Choose one of the listed options.',
        'date' => 'Enter a date as YYYY-MM-DD.',
    ];

    public function __construct(
        private readonly VendorSettingsCatalog $catalog,
        private readonly MenuVisibility $visibility,
        private readonly FeatureSwitches $features,
    ) {}

    /**
     * @param  string  $keyId  the CRM key that signed the request
     * @param  User  $by  who the change is made as (the primary super admin)
     * @param  array{version: string, changes: list<array{key: mixed, value?: mixed}>, actor: array{name: string, crm_user_id?: int|null}, reason?: string|null}  $input
     *
     * @throws ValidationException
     */
    public function apply(Request $request, string $keyId, User $by, array $input, string $key): JsonResponse
    {
        $hash = self::hashOf($request);
        $replay = $this->replay($keyId, $key, $hash);

        if ($replay !== null) {
            return $replay;
        }

        try {
            return $this->visibility->underSaveLock(fn (): JsonResponse => AuditLogService::asVendor(
                VendorSettingsAudit::addressHash($request->ip()),
                fn (): JsonResponse => DB::transaction(fn (): JsonResponse => $this->applyHoldingTheLock($request, $keyId, $by, $input, $key, $hash)),
            ));
        } catch (HttpException $busy) {
            if ($busy->getStatusCode() !== 409) {
                throw $busy;
            }

            return response()->json([
                'message' => $busy->getMessage(),
                'version' => VendorSettingsCatalog::version($this->catalog->read()['settings']),
            ], 409);
        }
    }

    private function applyHoldingTheLock(Request $request, string $keyId, User $by, array $input, string $key, string $hash): JsonResponse
    {
        $replay = $this->replay($keyId, $key, $hash);

        if ($replay !== null) {
            return $replay;
        }

        $read = $this->catalog->read();
        $current = VendorSettingsCatalog::version($read['settings']);

        if (! hash_equals($current, (string) $input['version'])) {
            return response()->json(['message' => self::STALE, 'version' => $current], 409);
        }

        $rows = [];

        foreach ($read['settings'] as $row) {
            $rows[$row['key']] = $row;
        }

        [$wanted, $errors, $pageSaves] = $this->check($input['changes'], $rows, $by);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        [$old, $new, $words] = $this->write($wanted, $pageSaves, $by);

        if ($words !== []) {
            VendorSettingsAudit::changed($request, $old, $new, $words, trim((string) $input['actor']['name']), $input['reason'] ?? null);
        }

        $body = $this->catalog->body();

        VendorSettingsIdempotencyKey::query()->where('created_at', '<', now()->subDays(self::KEEP_ANSWERS_DAYS))->delete();
        VendorSettingsIdempotencyKey::query()->create([
            'key_id' => $keyId,
            'key' => $key,
            'request_hash' => $hash,
            'response_status' => 200,
            'response_body' => $body,
        ]);

        return response()->json($body);
    }

    /**
     * Check every change. Changes to a value the site already has are dropped.
     * Each page with changes gives back the step that saves them through its
     * own service.
     *
     * @param  list<array<string, mixed>>  $changes
     * @param  array<string, array<string, mixed>>  $rows
     * @return array{0: list<array{index: int, row: array<string, mixed>, value: mixed}>, 1: array<string, string>, 2: list<Closure(User): void>}
     */
    private function check(array $changes, array $rows, User $as): array
    {
        $errors = [];
        $wanted = [];
        $seen = [];

        foreach ($changes as $index => $change) {
            $key = $change['key'] ?? null;
            $value = $change['value'] ?? null;
            $row = is_string($key) ? ($rows[$key] ?? null) : null;

            if ($row === null) {
                $errors["changes.{$index}.key"] = self::UNKNOWN;

                continue;
            }

            if (isset($seen[$key])) {
                $errors["changes.{$index}.key"] = self::DUPLICATE;

                continue;
            }

            $seen[$key] = true;

            $alwaysVisible = $row['kind'] === 'menu' && in_array($row['name'], VendorSettingsCatalog::ALWAYS_VISIBLE, true);

            if ($alwaysVisible && $value === true) {
                if ($row['value'] !== true) {
                    $wanted[] = ['index' => (int) $index, 'row' => $row, 'value' => true];
                }

                continue;
            }

            if (! $row['editable']) {
                $errors["changes.{$index}.key"] = $row['locked_reason'] ?? self::SUMMARY;

                continue;
            }

            $refusal = self::typeRefusal($row, $value);

            if ($refusal !== null) {
                $errors["changes.{$index}.value"] = $refusal;

                continue;
            }

            if ($row['kind'] === 'feature' && $value === true && $this->features->ceiling($row['name']) === false) {
                $errors["changes.{$index}.value"] = FeatureSwitches::CEILING_OFF;

                continue;
            }

            if (! self::same($row, $value)) {
                $wanted[] = ['index' => (int) $index, 'row' => $row, 'value' => $value];
            }
        }

        if ($errors !== []) {
            return [$wanted, $errors, []];
        }

        $pageSaves = [];

        foreach ($this->byPage($wanted) as $pageKey => $fields) {
            $check = $this->catalog->page($pageKey)?->check(array_map(fn (array $item) => $item['value'], $fields), $as)
                ?? ['denied' => false, 'errors' => [], 'apply' => null];

            if ($check['denied']) {
                foreach ($fields as $item) {
                    $errors["changes.{$item['index']}.key"] = self::NOT_ALLOWED;
                }

                continue;
            }

            foreach ($check['errors'] as $field => $message) {
                $errors["changes.{$fields[$field]['index']}.value"] = $message;
            }

            if ($check['apply'] !== null) {
                $pageSaves[] = $check['apply'];
            }
        }

        return [$wanted, $errors, $pageSaves];
    }

    /**
     * Apply the checked changes: menus through Menu Visibility, features
     * through their switches, each page through its own service.
     *
     * @param  list<array{index: int, row: array<string, mixed>, value: mixed}>  $wanted
     * @param  list<Closure(User): void>  $pageSaves
     * @return array{0: array<string, string>, 1: array<string, string>, 2: list<string>}
     */
    private function write(array $wanted, array $pageSaves, User $by): array
    {
        $old = [];
        $new = [];
        $words = [];
        $menus = [];
        $features = [];

        foreach ($wanted as $item) {
            if ($item['row']['kind'] === 'menu') {
                $menus[$item['row']['name']] = (bool) $item['value'];
            } elseif ($item['row']['kind'] === 'feature') {
                $features[$item['row']['name']] = (bool) $item['value'];
            }
        }

        $modules = $this->visibility->modules();
        $restore = array_filter($modules, fn (array $module): bool => $module['hidden'] && in_array($module['key'], VendorSettingsCatalog::ALWAYS_VISIBLE, true));

        if ($menus !== [] || $restore !== []) {
            $hidden = [];

            foreach ($modules as $module) {
                $shown = $menus[$module['key']] ?? ! $module['hidden'];

                if (! $shown && ! in_array($module['key'], VendorSettingsCatalog::ALWAYS_VISIBLE, true)) {
                    $hidden[] = $module['key'];
                }
            }

            $this->visibility->applyHoldingTheLock($hidden, $by);
        }

        $changedFeatures = $features === [] ? [] : $this->features->set($features, $by);

        foreach ($pageSaves as $save) {
            $save($by);
        }

        foreach ($wanted as $item) {
            $row = $item['row'];

            if ($row['kind'] === 'feature' && ! isset($changedFeatures[$row['name']])) {
                continue;
            }

            $label = $this->labelOf($row);
            $old[$label] = self::inWords($row, $row['value']);
            $new[$label] = self::inWords($row, $item['value']);
            $words[] = $row['type'] === 'boolean' ? $label.' '.$new[$label] : $label.' set to '.$new[$label];
        }

        return [$old, $new, $words];
    }

    /** A setting's label in words, as the audit row keys it: "Savings menu", "Fee formulas", "Linda: Model". */
    private function labelOf(array $row): string
    {
        return match ($row['kind']) {
            'menu' => VendorSettingsCatalog::menuWords($row['name']).' menu',
            'feature' => (string) $row['label'],
            default => sprintf('%s: %s', $this->catalog->page($row['page'])?->label(), $row['label']),
        };
    }

    /**
     * The page changes, by page, then by field name.
     *
     * @param  list<array{index: int, row: array<string, mixed>, value: mixed}>  $wanted
     * @return array<string, array<string, array{index: int, row: array<string, mixed>, value: mixed}>>
     */
    private function byPage(array $wanted): array
    {
        $pages = [];

        foreach ($wanted as $item) {
            if ($item['row']['kind'] === 'page') {
                $pages[$item['row']['page']][$item['row']['name']] = $item;
            }
        }

        return $pages;
    }

    /** A value of the wrong type, in words; null when it fits. */
    private static function typeRefusal(array $row, mixed $value): ?string
    {
        if ($value === null && ($row['nullable'] ?? false)) {
            return null;
        }

        $fits = match ($row['type']) {
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'decimal' => is_int($value) || (is_string($value) && preg_match('/^-?\d{1,15}(\.\d{1,6})?$/', $value) === 1),
            'text' => is_string($value) && mb_strlen($value) <= 255,
            'choice' => in_array($value, array_column((array) $row['options'], 'value'), true),
            'date' => is_string($value) && self::isDate($value),
            default => false,
        };

        return $fits ? null : (self::TYPE_REFUSALS[$row['type']] ?? self::SUMMARY);
    }

    private static function isDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        $date = Carbon::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /** Whether a sent value is the one the site has; decimals compare as numbers. */
    private static function same(array $row, mixed $value): bool
    {
        if ($row['type'] === 'decimal' && $row['value'] !== null && $value !== null) {
            return self::plainDecimal((string) $row['value']) === self::plainDecimal((string) $value);
        }

        return $row['value'] === $value;
    }

    private static function plainDecimal(string $value): string
    {
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');
        $whole = ltrim($whole, '0');
        $fraction = rtrim($fraction, '0');

        return ($negative ? '-' : '').($whole === '' ? '0' : $whole).($fraction === '' ? '' : '.'.$fraction);
    }

    /** A value in words, for the audit row. */
    private static function inWords(array $row, mixed $value): string
    {
        if ($value === null) {
            return 'empty';
        }

        if ($row['type'] === 'boolean') {
            return match ($row['kind']) {
                'menu' => $value ? 'shown' : 'hidden',
                default => $value ? 'on' : 'off',
            };
        }

        if ($row['type'] === 'choice') {
            foreach ((array) $row['options'] as $option) {
                if ($option['value'] === $value) {
                    return (string) $option['label'];
                }
            }
        }

        return (string) $value;
    }

    /** A replay of this CRM key's earlier answer to the key, or null when the key is new. */
    private function replay(string $keyId, string $key, string $hash): ?JsonResponse
    {
        $stored = VendorSettingsIdempotencyKey::query()->where('key_id', $keyId)->where('key', $key)->first();

        if ($stored === null) {
            return null;
        }

        if (! hash_equals($stored->request_hash, $hash)) {
            throw ValidationException::withMessages(['idempotency_key' => self::KEY_REUSED]);
        }

        return response()->json($stored->response_body, (int) $stored->response_status)->header(self::REPLAY_HEADER, 'true');
    }

    /** The request's method, path and body, canonical (keys sorted), hashed. */
    private static function hashOf(Request $request): string
    {
        return hash('sha256', $request->method().' '.$request->path().' '.json_encode(self::canonical($request->json()->all()), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
