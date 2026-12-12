<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\VendorSettings\SiteRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use LogicException;

/**
 * One site settings page as Vendora CRM sees it (Vendora Settings Link,
 * contract §1, wave 3): its fields, each classified by the contract's rule.
 *
 * - Secrets (keys, tokens, passwords, hashes) are never listed.
 * - Money, approvals and anything that messages members are shown locked,
 *   with the contract's reason word for word.
 * - Lists and per-branch values are a read-only `summary`.
 * - Other single values are editable. A change is checked by the page's own
 *   FormRequest (SiteRules) and saved through the same service the site's
 *   page uses, so nothing gets around the site's own checks or audit rows.
 *
 * A field is an array: name, label, type, value, options, editable,
 * locked_reason, and for an editable one `path` (where the site's request
 * carries it; the name by default) and `nullable`.
 */
abstract class SettingsPage
{
    public const MONEY = 'Changes money: edit it on the site.';

    public const APPROVALS = 'Changes who can approve: edit it on the site.';

    public const MESSAGING = 'Can message members: edit it on the site.';

    public const SIGN_IN_SECURITY = 'Changes sign-in security: edit it on the site.';

    public const DELETES_RECORDS = "Deletes applicants' records: edit it on the site.";

    /** The page key: `page.<key>.<field>`. */
    abstract public function key(): string;

    /** The page's name, as the site's Settings menu reads it. */
    abstract public function label(): string;

    /**
     * Every listed field, in the page's order.
     *
     * @return list<array<string, mixed>>
     */
    abstract public function fields(): array;

    /** The FormRequest the site's own save uses; null when nothing on the page is editable. */
    protected function form(): ?string
    {
        return null;
    }

    /** Save the checked changes through the site's own service. */
    protected function save(FormRequest $form, User $by): void
    {
        throw new LogicException(static::class.' has no editable field.');
    }

    /**
     * The body the site's own page would send for these changes.
     *
     * @param  array<string, mixed>  $changes  field name => value
     * @return array<string, mixed>
     */
    protected function requestData(array $changes): array
    {
        $data = [];

        foreach ($changes as $name => $value) {
            Arr::set($data, $this->pathOf($name), $value);
        }

        return $data;
    }

    /**
     * Check changes by the site's own page, as `$as`: its form's authorize()
     * first (`denied`), then its rules. Errors come back by field name, in the
     * site's words; with none, `apply` saves them.
     *
     * @param  array<string, mixed>  $changes  field name => value
     * @return array{denied: bool, errors: array<string, string>, apply: (Closure(User): void)|null}
     */
    final public function check(array $changes, User $as): array
    {
        $formClass = $this->form() ?? throw new LogicException(static::class.' has no editable field.');
        $form = SiteRules::run($formClass, $this->requestData($changes), $as);

        if ($form === null) {
            return ['denied' => true, 'errors' => [], 'apply' => null];
        }

        $errors = [];

        foreach (SiteRules::validator($form)->errors()->messages() as $attribute => $messages) {
            $field = $this->fieldFor((string) $attribute, array_keys($changes));
            $errors[$field] ??= (string) $messages[0];
        }

        if ($errors !== []) {
            return ['denied' => false, 'errors' => $errors, 'apply' => null];
        }

        return ['denied' => false, 'errors' => [], 'apply' => fn (User $by) => $this->save($form, $by)];
    }

    /** Where the site's request carries a field. */
    protected function pathOf(string $name): string
    {
        foreach ($this->fields() as $field) {
            if ($field['name'] === $name) {
                return $field['path'] ?? $name;
            }
        }

        return $name;
    }

    /**
     * The changed field a site error belongs to: the one whose path is the
     * error's attribute or contains it, else the first change.
     *
     * @param  list<string>  $changed
     */
    private function fieldFor(string $attribute, array $changed): string
    {
        foreach ($changed as $name) {
            $path = $this->pathOf($name);

            if ($attribute === $path || str_starts_with($attribute, $path.'.') || str_starts_with($path, $attribute.'.')) {
                return $name;
            }
        }

        return $changed[0];
    }

    /**
     * An editable field.
     *
     * @param  list<array{value: mixed, label: string}>|null  $options
     * @return array<string, mixed>
     */
    protected static function editable(string $name, string $label, string $type, mixed $value, ?string $path = null, bool $nullable = false, ?array $options = null): array
    {
        return [
            'name' => $name, 'label' => $label, 'type' => $type, 'value' => $value, 'options' => $options,
            'editable' => true, 'locked_reason' => null, 'path' => $path ?? $name, 'nullable' => $nullable,
        ];
    }

    /**
     * A field shown with its value, never editable from Vendora CRM.
     *
     * @param  list<array{value: mixed, label: string}>|null  $options
     * @return array<string, mixed>
     */
    protected static function locked(string $name, string $label, string $type, mixed $value, string $reason, ?array $options = null): array
    {
        return [
            'name' => $name, 'label' => $label, 'type' => $type, 'value' => $value, 'options' => $options,
            'editable' => false, 'locked_reason' => $reason,
        ];
    }

    /**
     * A read-only summary of a list or per-branch values; with a reason when
     * the list itself is money, approvals or member messaging.
     *
     * @return array<string, mixed>
     */
    protected static function summary(string $name, string $label, string $text, ?string $reason = null): array
    {
        return [
            'name' => $name, 'label' => $label, 'type' => 'summary', 'value' => $text, 'options' => null,
            'editable' => false, 'locked_reason' => $reason,
        ];
    }

    /**
     * A peso amount in words for a money summary: "₱10,000.00" (₱, two
     * decimals, thousands separators), read digit by digit, never through a
     * float.
     */
    protected static function pesos(mixed $amount): string
    {
        if ($amount === null || $amount === '') {
            return '—';
        }

        return Money::format((int) Money::toCentavos(is_int($amount) ? $amount : (string) $amount));
    }

    /** A rate in words, exactly as stored and never rounded: "1.5%", or "1.5% a month" with its period. */
    protected static function rate(mixed $value, ?string $period = null): string
    {
        $plain = self::plain($value);

        return $plain === null ? '—' : $plain.'%'.($period === null ? '' : ' a '.$period);
    }

    /** "1 step", "3 steps". */
    protected static function countOf(int $count, string $one, ?string $many = null): string
    {
        return $count.' '.($count === 1 ? $one : ($many ?? $one.'s'));
    }

    /** "30, 15, 7 and 3". */
    protected static function listInWords(array $items): string
    {
        $items = array_values(array_map('strval', $items));

        return match (count($items)) {
            0 => 'None',
            1 => $items[0],
            default => implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1],
        };
    }

    /** A stored decimal as a plain string, without trailing zeros: "32.5", "30". */
    protected static function plain(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $text = (string) $value;

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** "Set" or "Not set", for long text the CRM only reports. */
    protected static function setOrNot(?string $text): string
    {
        return $text === null || trim($text) === '' ? 'Not set' : 'Set';
    }
}
