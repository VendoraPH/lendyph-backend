<?php

namespace App\Services\VendorSettings;

use App\Services\MenuVisibility\MenuModules;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Modules\FeatureSwitches;
use App\Services\VendorSettings\Pages\ApprovalWorkflowPage;
use App\Services\VendorSettings\Pages\BrandingPage;
use App\Services\VendorSettings\Pages\CdaPage;
use App\Services\VendorSettings\Pages\CicPage;
use App\Services\VendorSettings\Pages\CreditScoringPage;
use App\Services\VendorSettings\Pages\DashboardPage;
use App\Services\VendorSettings\Pages\LatePenaltyPage;
use App\Services\VendorSettings\Pages\LindaPage;
use App\Services\VendorSettings\Pages\OriginationPage;
use App\Services\VendorSettings\Pages\OriginationProductsPage;
use App\Services\VendorSettings\Pages\PortalPage;
use App\Services\VendorSettings\Pages\ReminderBranchesPage;
use App\Services\VendorSettings\Pages\RemindersPage;
use App\Services\VendorSettings\Pages\SavingsPage;
use App\Services\VendorSettings\Pages\SettingsPage;
use App\Services\VendorSettings\Pages\VendorUsagePage;

/**
 * Every setting Vendora CRM sees on this site (contract §1 and §2), in a
 * stable order: menus in Menu Visibility's order, then features in the
 * contract's order, then the settings pages in the contract's order, each
 * page's fields in its own order. The version is the SHA-256 of the canonical
 * JSON of every listed key and value, so any change on the site, through the
 * CRM or the site's own pages, gives a new one.
 */
final class VendorSettingsCatalog
{
    /** @var list<class-string<SettingsPage>> */
    public const PAGES = [
        BrandingPage::class,
        LindaPage::class,
        DashboardPage::class,
        CdaPage::class,
        CicPage::class,
        CreditScoringPage::class,
        LatePenaltyPage::class,
        ApprovalWorkflowPage::class,
        OriginationPage::class,
        OriginationProductsPage::class,
        PortalPage::class,
        RemindersPage::class,
        ReminderBranchesPage::class,
        SavingsPage::class,
        VendorUsagePage::class,
    ];

    /**
     * Menus a build includes only with a module the backend also switches at
     * deploy time: while that switch is off, the build is taken not to have
     * the menu, and it isn't listed. Every other menu is listed.
     *
     * @var array<string, string>
     */
    public const MENU_DEPLOY_SWITCHES = [
        'linda' => 'linda.enabled',
        'loans.origination' => 'loan_origination.enabled',
        'loans.existing_loans' => 'existing_loans.enabled',
        'cic' => 'cic.enabled',
    ];

    /**
     * Menus that always stay visible (Arvin, 2026-12-12): Vendora CRM lists
     * them locked and can't hide them, so the site can always see what
     * changed and who has access.
     *
     * @var list<string>
     */
    public const ALWAYS_VISIBLE = ['audit_trail', 'users'];

    public const ALWAYS_VISIBLE_REASON = 'Always visible, so the site can always see what changed and who has access.';

    /** The fields every row carries, in this order. */
    public const ROW_FIELDS = ['key', 'group', 'label', 'parent', 'type', 'value', 'options', 'editable', 'locked_reason'];

    /** @var list<SettingsPage>|null */
    private ?array $pages = null;

    public function __construct(
        private readonly MenuVisibility $visibility,
        private readonly FeatureSwitches $features,
    ) {}

    /** @return list<SettingsPage> */
    public function pages(): array
    {
        return $this->pages ??= array_map(fn (string $class): SettingsPage => app($class), self::PAGES);
    }

    public function page(string $key): ?SettingsPage
    {
        foreach ($this->pages() as $page) {
            if ($page->key() === $key) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The groups and every setting. Each row also carries, for the change
     * checks, `kind` (menu, feature or page), `name` (the module, feature or
     * field) and for a page field `page` and `nullable`; public() leaves them
     * out.
     *
     * @return array{groups: list<array{key: string, label: string}>, settings: list<array<string, mixed>>}
     */
    public function read(): array
    {
        $groups = [['key' => 'menu', 'label' => 'Menus'], ['key' => 'feature', 'label' => 'Features']];
        $settings = [...$this->menus(), ...$this->featureRows()];

        foreach ($this->pages() as $page) {
            $group = 'page:'.$page->key();
            $groups[] = ['key' => $group, 'label' => $page->label()];

            foreach ($page->fields() as $field) {
                $settings[] = [
                    'key' => 'page.'.$page->key().'.'.$field['name'],
                    'group' => $group,
                    'label' => $field['label'],
                    'parent' => null,
                    'type' => $field['type'],
                    'value' => $field['value'],
                    'options' => $field['options'],
                    'editable' => $field['editable'],
                    'locked_reason' => $field['locked_reason'],
                    'kind' => 'page',
                    'page' => $page->key(),
                    'name' => $field['name'],
                    'nullable' => $field['nullable'] ?? false,
                ];
            }
        }

        return ['groups' => $groups, 'settings' => $settings];
    }

    /**
     * The GET body (contract §2).
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        $read = $this->read();

        return [
            'site' => VendorSettingsSite::describe(),
            'version' => self::version($read['settings']),
            'read_at' => now()->toIso8601String(),
            'groups' => $read['groups'],
            'settings' => array_map(self::publicRow(...), $read['settings']),
        ];
    }

    /** @param  list<array<string, mixed>>  $settings */
    public static function version(array $settings): string
    {
        $values = [];

        foreach ($settings as $row) {
            $values[$row['key']] = $row['value'];
        }

        return hash('sha256', (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function publicRow(array $row): array
    {
        $public = [];

        foreach (self::ROW_FIELDS as $field) {
            $public[$field] = $row[$field] ?? null;
        }

        return $public;
    }

    /** Whether the site's build is taken to have this menu (MENU_DEPLOY_SWITCHES; the Member Portal by its own switch). */
    public function menuInBuild(string $key): bool
    {
        if ($key === 'member_portal') {
            return $this->features->lockedValue('member_portal');
        }

        return ! isset(self::MENU_DEPLOY_SWITCHES[$key]) || config(self::MENU_DEPLOY_SWITCHES[$key]) === true;
    }

    /** @return list<array<string, mixed>> */
    private function menus(): array
    {
        $rows = [];

        foreach ($this->visibility->modules() as $module) {
            if (! $this->menuInBuild($module['key'])) {
                continue;
            }

            $rows[] = [
                'key' => 'menu.'.$module['key'],
                'group' => 'menu',
                'label' => $module['label'],
                'parent' => $module['parent'] === null ? null : 'menu.'.$module['parent'],
                'type' => 'boolean',
                'value' => ! $module['hidden'],
                'options' => null,
                'editable' => ! in_array($module['key'], self::ALWAYS_VISIBLE, true),
                'locked_reason' => in_array($module['key'], self::ALWAYS_VISIBLE, true) ? self::ALWAYS_VISIBLE_REASON : null,
                'kind' => 'menu',
                'name' => $module['key'],
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function featureRows(): array
    {
        $rows = [];

        foreach (FeatureSwitches::EDITABLE as $key => $feature) {
            $rows[] = [
                'key' => 'feature.'.$key,
                'group' => 'feature',
                'label' => $feature['label'],
                'parent' => null,
                'type' => 'boolean',
                'value' => $this->features->enabled($key),
                'options' => null,
                'editable' => true,
                'locked_reason' => null,
                'kind' => 'feature',
                'name' => $key,
            ];
        }

        foreach (FeatureSwitches::LOCKED as $key => $feature) {
            $rows[] = [
                'key' => 'feature.'.$key,
                'group' => 'feature',
                'label' => $feature['label'],
                'parent' => null,
                'type' => 'boolean',
                'value' => $this->features->lockedValue($key),
                'options' => null,
                'editable' => false,
                'locked_reason' => $feature['reason'],
                'kind' => 'feature',
                'name' => $key,
            ];
        }

        return $rows;
    }

    /** A module's menu in words, for the audit row: "Auto-Credit (Share Capital)". */
    public static function menuWords(string $key): string
    {
        return MenuModules::words($key);
    }
}
