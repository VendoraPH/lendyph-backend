<?php

namespace App\Services\Linda\Answers;

use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\Fee;
use App\Models\LoanProduct;
use App\Models\PenaltyConfig;
use App\Models\User;
use App\Services\AuditTrailQuery;
use App\Services\BranchAccess;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * "Show recent changes to loan interest settings": the Audit Trail's own
 * entries (AuditTrailQuery) for loan products, fees and penalties, newest
 * first: who changed what and when, and how many there are in all. With no
 * period named it covers every entry, as the screen opens.
 *
 * It mirrors the Audit Trail, so it needs `audit_logs:view` and every branch.
 * Each entry is read through AuditLogResource for the same user, so what the
 * screen hides or rewords is hidden or reworded here. These settings belong
 * to no branch.
 */
final class LoanSettingChangesAnswer extends Answer
{
    /** The only kinds of entry ever read. A kind not named here never appears. */
    private const KINDS = [LoanProduct::class, Fee::class, PenaltyConfig::class];

    /** The most changed fields listed for one entry. */
    private const MAX_FIELDS = 8;

    /** The words that ask about a change; %s is one of self::SETTINGS. */
    private const ASKS = [
        'changes to %s', 'changes in %s', 'changes to the %s', 'changes in the %s', 'changes to our %s', 'changes in our %s',
        'recent changes to %s', 'recent changes in %s', 'recent changes to the %s', 'recent changes in the %s', 'recent changes to our %s', 'recent changes in our %s',
        'latest changes to %s', 'latest changes in %s', 'latest changes to the %s', 'latest changes to our %s',
        'changes made to %s', 'changes made to the %s', 'changes made to our %s',
        '%s changes', 'recent %s changes', 'latest %s changes', '%s change history',
        'changed the %s', 'changed our %s', 'changed in the %s', 'updated the %s', 'updated our %s',
        'nagbago sa %s', 'nagbago sa mga %s', 'nagbago ng %s', 'nagpalit ng %s', 'binago sa %s', 'binago sa mga %s',
        'pagbabago sa %s', 'pagbabago sa mga %s', 'pagbabago ba sa %s', 'pagbabago ba sa mga %s',
        'giusab sa %s', 'giusab sa mga %s', 'nausab sa %s', 'nausab sa mga %s', 'kausaban sa %s', 'kausaban sa mga %s',
        // "nag-usab", "nagbag-o" and "bag-ong": a cleaned question has a space for the dash.
        'nag usab sa %s', 'kinsay nag usab sa %s', 'nagbag o sa %s', 'kinsay nagbag o sa %s', 'bag ong kausaban sa %s',
    ];

    private const SETTINGS = [
        'loan interest settings', 'interest settings', 'loan settings', 'loan product settings', 'loan products', 'loan product',
        'loan interest rates', 'loan interest rate', 'interest rates', 'interest rate', 'loan fees', 'fees', 'loan penalties', 'penalties',
        'penalty settings', 'fees and penalties', 'loan products fees and penalties',
    ];

    /**
     * A loan product's fields as its form and the Audit Trail label them
     * (lendyph-frontend PRODUCT_FIELD_LABELS), where the name alone reads otherwise.
     */
    private const PRODUCT_LABELS = [
        'name' => 'Product Name', 'min_amount' => 'Minimum Amount', 'max_amount' => 'Maximum Amount', 'min_term' => 'Minimum Term',
        'max_term' => 'Maximum Term', 'term' => 'Default Term', 'frequencies' => 'Payment Frequency', 'frequency' => 'Default Payment Frequency',
        'min_processing_fee' => 'Minimum Processing Fee', 'max_processing_fee' => 'Maximum Processing Fee',
        'min_service_fee' => 'Minimum Service Fee', 'max_service_fee' => 'Maximum Service Fee', 'grace_period_days' => 'Grace Period',
        'scb_required' => 'Share Capital Build-Up Required', 'min_scb' => 'Minimum Share Capital Build-Up',
        'max_scb' => 'Maximum Share Capital Build-Up', 'custom_fees' => 'Additional Fees', 'is_active' => 'Active',
    ];

    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::LoanSettingChanges,
            module: 'audit_trail',
            permissions: ['audit_logs:view', BranchAccess::VIEW_ALL],
            subject: 'loan setting changes',
            promptLine: 'Changes staff made to the loan settings (loan products, interest rates, fees and penalties) and who made them, never how to change one. "Show recent changes to loan interest settings", "Sino ang nagbago ng interest rate?", "Unsa ang giusab sa loan products?"',
            period: LindaToolPeriod::Optional,
            takesBranch: false,
            phrases: self::phrases(),
            help: 'changes to loan settings',
        );
    }

    /** @return list<string> */
    private static function phrases(): array
    {
        return array_merge(...array_map(
            fn (string $ask): array => array_map(fn (string $setting): string => sprintf($ask, $setting), self::SETTINGS),
            self::ASKS,
        ));
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        $max = max(1, (int) config('linda.list_max', 10));
        $entries = AuditTrailQuery::for($period === null ? [] : ['date_from' => $period->from->toDateString(), 'date_to' => $period->to->toDateString()])
            ->whereIn('auditable_type', self::KINDS);
        $count = $entries->count();
        $latest = $entries->latest('created_at')->orderByDesc('id')->limit($max)->get();
        AuditLogResource::loadChangeNames($latest);

        $when = $period === null ? '' : ' '.W::during($period);
        $answer = $count === 0
            ? "No changes to loan products, fees or penalties were recorded{$when}."
            : 'The Audit Trail has '.W::count($count, 'change').' to loan products, fees and penalties'.($when === '' ? ' to date' : $when).'. '
                .($count > $max ? "The latest {$max} are listed below." : ($count === 1 ? 'It is listed below.' : 'They are listed below, newest first.'))
                // The screen opens on the user's working branch, and these entries carry none.
                .' To see them there, choose All branches and the Loans or Penalties module'.($period === null ? '.' : ', and pick the same dates.')
                ." The Loans module also lists each loan's own entries.";

        if ($scope->branchId !== null) {
            $answer .= ' These settings are for the whole cooperative, so these are for all branches.';
        }

        $asUser = (new Request)->setUserResolver(fn (): User => $user);

        return $this->reply(
            $answer,
            $count === 0 ? [] : [LindaReply::list('Latest changes', $latest->map(fn (AuditLog $log): array => self::item($log, $asUser))->all())],
            LindaLinks::for($user, 'audit_trail'),
        );
    }

    /**
     * One entry as the Audit Trail words it: the setting, what was done, by
     * whom and when, then its own description and its changed fields. All of it
     * is text; none is ever markup.
     *
     * @return array<string, mixed>
     */
    private static function item(AuditLog $log, Request $asUser): array
    {
        $entry = (new AuditLogResource($log))->toArray($asUser);
        $kind = AuditLogResource::typeInWords($entry['auditable_type']);
        // An entry that names no record has no target.
        $label = $entry['target']['label'] ?? $kind;
        $who = $entry['actor_label'] ?? $log->user?->full_name ?? 'System';

        return [
            // A setting with no name left reads "Fee #12" already.
            'title' => in_array($label, [$kind, "{$kind} #{$log->auditable_id}"], true) ? $label : "{$kind}: {$label}",
            'subtitle' => self::words($entry['action'])." by {$who}, ".$log->created_at->timezone(LindaPeriod::timezone())->format('F j, Y, g:i A'),
            'fields' => self::fields($entry),
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<array{label: string, value: string, format: string}>
     */
    private static function fields(array $entry): array
    {
        $description = trim((string) $entry['description']);
        $deleted = $entry['action'] === 'deleted';
        $fields = [];
        // Interest first, so a long entry never cuts it off; the rest keep their order.
        $changes = collect($entry['changes'])->sortBy(fn (array $change): bool => ! str_contains($change['field'], 'interest'));

        // A deletion lists what was removed, unless its description already says it.
        foreach ($deleted && $description !== '' ? [] : $changes as ['field' => $field, 'old' => $old, 'new' => $new]) {
            if ($deleted && ($field === 'id' || str_ends_with($field, '_at') || blank($old))) {
                continue;
            }

            [$old, $new] = array_map(fn (?string $value): string => $value === null ? '—' : ($field === 'status' ? self::words($value) : $value), [$old, $new]);
            $fields[] = LindaReply::text(self::fieldLabel($field, $entry['auditable_type']), $deleted ? $old : "{$old} → {$new}");
        }

        $more = count($fields) - self::MAX_FIELDS;

        return [
            ...($description === '' ? [] : [LindaReply::text('Details', $description)]),
            ...array_slice($fields, 0, self::MAX_FIELDS),
            ...($more > 0 ? [LindaReply::text('More', "{$more} more in the Audit Trail")] : []),
        ];
    }

    private static function fieldLabel(string $field, string $kind): string
    {
        return match (true) {
            $kind === class_basename(LoanProduct::class) => self::PRODUCT_LABELS[$field] ?? Str::headline($field),
            $field === 'applicable_product_ids' => 'Applicable products',
            default => self::words($field),
        };
    }

    /** "status_changed" → "Status changed". */
    private static function words(string $key): string
    {
        return Str::ucfirst(str_replace('_', ' ', $key));
    }
}
