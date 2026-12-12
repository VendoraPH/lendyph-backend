<?php

namespace App\Services\VendorSettings;

use App\Models\User;
use App\Models\VendorSettingsIdempotencyKey;
use App\Models\VendorSettingsToken;
use App\Services\AuditLogService;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Modules\FeatureSwitches;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PATCH /api/vendor-settings/v1/settings (contract §2): Vendora CRM's changes,
 * all or nothing.
 *
 * Under Menu Visibility's save lock (so the menus take the same lock, cache
 * and audit row as the site's own page) and in one transaction:
 * 1. a key this token already used replays its first answer, or is refused
 *    when the body differs;
 * 2. a version other than the current one answers 409 with the current one;
 * 3. every change is checked: a known key, editable, the right type, within a
 *    feature's deploy ceiling, and a page's values by that page's own save
 *    rules; any refusal answers 422 for all of them, with nothing written;
 * 4. then each is applied through the site's own services, with their own
 *    audit rows filed as actor type `vendor` (AuditLogService::asVendor()),
 *    and one `vendor_settings_changed` row in words names the CRM person.
 *
 * Values equal to the current ones change nothing and aren't written.
 */
final class VendorSettingsChanges
{
    public const STALE = 'These settings changed on the site since you read them. Refresh and try again.';

    public const UNKNOWN = "This setting isn't on this site.";

    public const DUPLICATE = 'This setting is listed twice. Send each setting once.';

    public const SUMMARY = 'This is a summary of the site\'s own setup: edit it on the site.';

    public const KEY_REUSED = 'This Idempotency-Key was already used for a different request. Send a new key for a new request.';

    public const REPLAY_HEADER = 'Idempotent-Replayed';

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
     * @param  array{version: string, changes: list<array{key: mixed, value?: mixed}>, actor: array{name: string, crm_user_id?: int|null}, reason?: string|null}  $input
     *
     * @throws ValidationException
     */
    public function apply(Request $request, VendorSettingsToken $token, User $by, array $input, string $key): JsonResponse
    {
        $hash = self::hashOf($request);
        $replay = $this->replay($token, $key, $hash);

        if ($replay !== null) {
            return $replay;
        }

        return $this->visibility->underSaveLock(fn (): JsonResponse => AuditLogService::asVendor(
            VendorSettingsAudit::addressHash($request->ip()),
            fn (): JsonResponse => DB::transaction(fn (): JsonResponse => $this->applyHoldingTheLock($request, $token, $by, $input, $key, $hash)),
        ));
    }

    private function applyHoldingTheLock(Request $request, VendorSettingsToken $token, User $by, array $input, string $key, string $hash): JsonResponse
    {
        $replay = $this->replay($token, $key, $hash);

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

        [$wanted, $errors, $pageSaves] = $this->check($input['changes'], $rows);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        [$old, $new, $words] = $this->write($wanted, $pageSaves, $by);

        if ($words !== []) {
            $actor = ['name' => (string) $input['actor']['name'], 'crm_user_id' => isset($input['actor']['crm_user_id']) ? (int) $input['actor']['crm_user_id'] : null];
            VendorSettingsAudit::changed($request, $old, $new, $words, $actor, $input['reason'] ?? null);
        }

        $body = $this->catalog->body();

        VendorSettingsIdempotencyKey::query()->create([
            'token_id' => $token->id,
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
    private function check(array $changes, array $rows): array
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

            if ($row['kind'] === 'feature' ? $value !== $this->features->switchOn($row['name']) : ! self::same($row, $value)) {
                $wanted[] = ['index' => (int) $index, 'row' => $row, 'value' => $value];
            }
        }

        if ($errors !== []) {
            return [$wanted, $errors, []];
        }

        $pageSaves = [];

        foreach ($this->byPage($wanted) as $pageKey => $fields) {
            $check = $this->catalog->page($pageKey)?->check(array_map(fn (array $item) => $item['value'], $fields))
                ?? ['errors' => [], 'apply' => null];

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

        if ($menus !== []) {
            $hidden = [];

            foreach ($this->visibility->modules() as $module) {
                $shown = $menus[$module['key']] ?? ! $module['hidden'];

                if (! $shown) {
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

            $old[$row['key']] = self::inWords($row, $row['kind'] === 'feature' ? $changedFeatures[$row['name']][0] : $row['value']);
            $new[$row['key']] = self::inWords($row, $item['value']);
            $words[] = match ($row['kind']) {
                'menu' => VendorSettingsCatalog::menuWords($row['name']).' menu '.$new[$row['key']],
                'feature' => $row['label'].' '.$new[$row['key']],
                default => $row['type'] === 'boolean'
                    ? sprintf('%s: %s %s', $this->catalog->page($row['page'])?->label(), $row['label'], $new[$row['key']])
                    : sprintf('%s: %s set to %s', $this->catalog->page($row['page'])?->label(), $row['label'], $new[$row['key']]),
            };
        }

        return [$old, $new, $words];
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

    /** A replay of this token's earlier answer to the key, or null when the key is new. */
    private function replay(VendorSettingsToken $token, string $key, string $hash): ?JsonResponse
    {
        $stored = VendorSettingsIdempotencyKey::query()->where('token_id', $token->id)->where('key', $key)->first();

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
