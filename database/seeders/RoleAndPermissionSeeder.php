<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Rules\UniqueRoleDisplayName;
use App\Services\AuditLogService;
use App\Services\BranchAccess;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RoleAndPermissionSeeder extends Seeder
{
    /**
     * A board role's key: `bod` followed by digits, or starting with `bod_`
     * (case-sensitive). Board roles hold `branches:view_all`. Same pattern as
     * 2026_11_02_210000_add_branches_view_all_permission.
     */
    public const BOARD_ROLE_PATTERN = '/^bod(\d+$|_)/';

    /**
     * The Accountant's display name, in order of preference: the second when
     * another role already reads as the first (UniqueRoleDisplayName), so
     * Users never lists two roles reading "Accountant". Mirrors the
     * 2026_11_09_120000 migration.
     *
     * @var list<string>
     */
    public const ACCOUNTANT_DISPLAY_NAMES = ['Accountant', 'Accountant (Books)'];

    /**
     * The Accountant keeps the books (Phase 2, accounting round C): every
     * accounting permission, allowance included, every branch, and read-only
     * lending and report views. Pointedly WITHOUT `borrowers:view` (members'
     * personal data, round fz), any lending write, users or settings, and
     * WITHOUT `audit_logs:view`: the audit trail quotes whole member rows
     * (contacts, birthdate, address, spouse, income) across every branch, so
     * reading it reads what `borrowers:view` guards. No user is given the role
     * here; the owner assigns it in Users.
     *
     * Mirrors 2026_11_09_120000_add_accountant_role_and_allowance_permission,
     * which creates the role with this list on already-migrated deployments.
     *
     * @var list<string>
     */
    public const ACCOUNTANT_PERMISSIONS = [
        'accounting:view', 'accounting:reconcile', 'accounting:close', 'accounting:settings', 'accounting:allowance',
        'chart_of_accounts:view', 'chart_of_accounts:create', 'chart_of_accounts:update', 'chart_of_accounts:delete',
        'journals:view', 'journals:create', 'journals:post', 'journals:reverse',
        'expenses:view', 'expenses:create', 'expenses:update', 'expenses:pay',
        'cash_accounts:view', 'cash_accounts:transfer',
        BranchAccess::VIEW_ALL,
        'dashboard:view', 'reports:view', 'reports:export',
        'loans:view', 'payments:view', 'loan_adjustments:view', 'share_capital:view',
        'gcash:view', 'fees:view',
    ];

    /**
     * Every Phase 6 permission (plan §2, decision 11): AMLA, the executive
     * dashboard, branch management, member transfer, inter-branch transfers and
     * loan origination. admin and super_admin only, through Permission::all()
     * below; the Compliance Officer holds the `amla:*` ones. Mirrors
     * 2026_11_19_100000_add_phase6_permissions_and_compliance_officer_role,
     * which grants them on the already-migrated deployments.
     *
     * @var list<string>
     */
    public const PHASE6_PERMISSIONS = [
        'amla:view', 'amla:alerts', 'amla:cases', 'amla:cdd', 'amla:screening', 'amla:sanctions', 'amla:ctr',
        'amla:str', 'amla:approve', 'amla:export', 'amla:submit', 'amla:settings', 'amla:audit',
        'dashboard:analytics', 'dashboard:export', 'dashboard:settings',
        'branches:manage', 'borrowers:transfer',
        'interbranch_transfers:view', 'interbranch_transfers:create', 'interbranch_transfers:approve', 'interbranch_transfers:receive',
        'loan_origination:view', 'loan_origination:update', 'loan_origination:assess', 'loan_origination:convert', 'loan_origination:settings',
    ];

    /**
     * The Compliance Officer's display name, in order of preference, picked as
     * the Accountant's is. Mirrors the 2026_11_19_100000 migration.
     *
     * @var list<string>
     */
    public const COMPLIANCE_OFFICER_DISPLAY_NAMES = ['Compliance Officer', 'Compliance Officer (AMLA)'];

    /**
     * The Compliance Officer (Phase 6 plan §2, decision 12; AMLA analysis §4,
     * decision 12): every `amla:*` permission, every branch, member details and
     * reports, and read-only lending, savings and GCash (the viewer's read-only
     * list plus `savings:view`). Pointedly WITHOUT `audit_logs:view` (AMLA
     * keeps its own append-only log, so case activity never reaches the shared
     * trail), `reports:export` (AMLA has `amla:export`), and any write outside
     * AMLA. No user is given the role here; the owner assigns it in Users.
     *
     * Mirrors 2026_11_19_100000_add_phase6_permissions_and_compliance_officer_role,
     * which creates the role with this list on already-migrated deployments.
     *
     * @var list<string>
     */
    public const COMPLIANCE_OFFICER_PERMISSIONS = [
        'amla:view', 'amla:alerts', 'amla:cases', 'amla:cdd', 'amla:screening', 'amla:sanctions', 'amla:ctr',
        'amla:str', 'amla:approve', 'amla:export', 'amla:submit', 'amla:settings', 'amla:audit',
        BranchAccess::VIEW_ALL, 'borrowers:view', 'reports:view',
        'dashboard:view', 'loans:view', 'loan_adjustments:view', 'payments:view', 'collaterals:view',
        'fees:view', 'share_capital:view', 'auto_pay:view',
        'savings:view', 'gcash:view',
    ];

    /**
     * The Chairman/Chairwoman's role: `bod1`, the board role the default
     * chain's "BOD Chairwoman" step names (ApprovalWorkflowSetting).
     */
    public const CHAIR_ROLE = 'bod1';

    /**
     * Held by self::CHAIR_ROLE alone (finish run round 2, decision 14): editing
     * a loan application while it waits at the Chair's approval step
     * (LoanApprovalEditService). Not admin, not super_admin, not any other
     * role, so neither Permission::all() sync below hands it out, and an admin
     * can't grant it on (RolePermissionGrants). Mirrors
     * 2026_11_24_300000_add_loans_edit_in_approval_permission, which grants it
     * on the already-migrated deployments.
     *
     * @var list<string>
     */
    public const CHAIR_ONLY_PERMISSIONS = ['loans:edit_in_approval'];

    /**
     * Held by super_admin alone: Settings → Vendora Billing Link, Vendora's
     * own billing feed (CRM sales wave S4, S4-L10), and Settings → Vendora
     * Link → Settings Link, the CRM's settings channel (contract §2). Not
     * admin, so the admin sync below leaves them out, and an admin can't grant
     * them on (RolePermissionGrants). Mirrors
     * 2026_12_10_100200_add_vendor_usage_manage_permission and
     * 2026_12_12_200400_add_vendor_settings_manage_permission.
     *
     * @var list<string>
     */
    public const SUPER_ADMIN_ONLY_PERMISSIONS = ['vendor_usage:manage', 'vendor_settings:manage'];

    /**
     * Seeding writes no audit rows: a fresh database's roles are the baseline,
     * not a change anyone made (Role is Auditable).
     */
    public function run(): void
    {
        AuditLogService::withoutModelAuditing(fn () => $this->seedRolesAndPermissions());
    }

    private function seedRolesAndPermissions(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            // Dashboard
            'dashboard:view',

            // User Management
            'users:view', 'users:create', 'users:update', 'users:delete', 'users:reset_password',

            // Borrowers (renamed from customers)
            'borrowers:view', 'borrowers:create', 'borrowers:update', 'borrowers:delete',
            'borrowers:approve',

            // Loans
            'loans:view', 'loans:create', 'loans:update', 'loans:delete',
            'loans:approve', 'loans:reject', 'loans:release', 'loans:void',
            'loans:extend', 'loans:restructure', 'loans:write_off',
            // The Chair's edit during approval: self::CHAIR_ROLE only.
            ...self::CHAIR_ONLY_PERMISSIONS,

            // Loan Products. Creating, editing and deleting a product sets the
            // terms of every later application, so it has its own permission
            // instead of riding on `loans:create` / `loans:update`. admin and
            // super_admin only, through Permission::all() below; see
            // 2026_10_03_110000_add_loan_products_manage_permission, which is
            // what grants it on the already-migrated deployments.
            'loan_products:manage',

            // Payments (renamed from repayments)
            'payments:view', 'payments:create', 'payments:update', 'payments:void',

            // Loan Adjustments
            'loan_adjustments:view', 'loan_adjustments:create', 'loan_adjustments:approve',

            // Reports
            'reports:view', 'reports:export',

            // Audit Logs
            'audit_logs:view', 'audit_logs:export',

            // Fees
            'fees:view', 'fees:create', 'fees:update', 'fees:delete',

            // Share Capital
            'share_capital:view', 'share_capital:create', 'share_capital:update',
            'auto_credit:process',

            // Auto-Pay (CBS bulk loan deductions)
            'auto_pay:view', 'auto_pay:process', 'auto_pay:toggle',

            // GCash Transactions
            'gcash:view', 'gcash:transact', 'gcash:settings',

            // Collections
            'collections:view', 'collections:mark_collected',

            // Settings
            'settings:view', 'settings:update', 'settings:delete',

            // CSV migration importer — bulk-creating borrowers and loans from a
            // legacy system's export. Held by admins only; see
            // 2026_08_29_100005_add_imports_process_permission.
            //
            // Listed HERE as well as in that migration on purpose. The migration
            // is what grants it on staging and production, which are already
            // migrated and will never re-run a seeder; this list is what a fresh
            // database and the whole test suite build from. Either one alone is
            // a half-measure — and the `collaterals:*` permissions below are
            // already living proof, granted by a migration and missing from this
            // list, so `Permission::all()` on a freshly seeded box depends on
            // that migration having run first.
            'imports:process',

            // Accounting. Listed here for the same reason `imports:process` is:
            // 2026_09_16_200002_add_accounting_permissions grants these on
            // staging and production, which are already migrated and will never
            // re-run a seeder, while this list is what a fresh database and the
            // whole test suite build from. Either one alone is a half-measure.
            'accounting:view', 'accounting:reconcile', 'accounting:close', 'accounting:settings',

            'chart_of_accounts:view', 'chart_of_accounts:create',
            'chart_of_accounts:update', 'chart_of_accounts:delete',
            'journals:view', 'journals:create', 'journals:post', 'journals:reverse',
            'expenses:view', 'expenses:create', 'expenses:update',
            // Settling a payable — taking money OUT of a cash account against a
            // liability. Its own permission rather than part of
            // `expenses:update` for the same reason `journals:post` is separate
            // from `journals:create`: recording what is owed and paying it are
            // not the same act, and nobody should do both to their own
            // paperwork. Granted to super_admin and admin only; see
            // 2026_09_18_210002_add_expense_payment_permission, which is what
            // grants it on the already-migrated deployments.
            'expenses:pay',
            'cash_accounts:view', 'cash_accounts:transfer',
            // Posting the allowance for credit losses. Its own permission, so a
            // bookkeeper can't post one: super_admin and admin (through
            // Permission::all() below) and accountant only. Mirrors
            // 2026_11_09_120000_add_accountant_role_and_allowance_permission,
            // which grants it on the already-migrated deployments.
            'accounting:allowance',

            // Credit Scoring. Seeded together with its placeholder routes, which
            // answer 501 until the module is built. admin and super_admin only,
            // through Permission::all() below; no other role lists them. See
            // 2026_10_02_160000_add_credit_scoring_permissions.
            'credit_scoring:view', 'credit_scoring:override', 'credit_scoring:settings',

            // Branch access (decision 5b). Without it a user sees only the
            // branches they are assigned to (App\Services\BranchAccess).
            // Held by the roles that oversee the whole cooperative: super_admin
            // and admin (Permission::all() below), manager, general_bookkeeper
            // and every board role (BOARD_ROLE_PATTERN). Mirrors
            // 2026_11_02_210000_add_branches_view_all_permission, which grants
            // it on the already-migrated deployments.
            BranchAccess::VIEW_ALL,

            // Payment reminders. admin and super_admin only, through
            // Permission::all() below; no other role lists them. Mirrors
            // 2026_11_09_100000_add_reminders_permissions, which grants them on
            // the already-migrated deployments.
            'reminders:view', 'reminders:send', 'reminders:pause', 'reminders:settings',

            // Savings & Deposits (Phase 3). admin and super_admin only, through
            // Permission::all() below; no other role lists them. Mirrors
            // 2026_11_10_500300_add_savings_permissions, which grants them on
            // the already-migrated deployments.
            'savings:view', 'savings:create', 'savings:transact', 'savings:close',
            'savings:approve', 'savings:post', 'savings:settings',

            // CDA Reports (Phase 3). admin and super_admin only, through
            // Permission::all() below; no other role lists them. Mirrors
            // 2026_11_11_100200_add_cda_permissions, which grants them on the
            // already-migrated deployments. The template manager is a
            // super_admin role check, not a permission.
            'cda:view', 'cda:prepare', 'cda:upload', 'cda:review', 'cda:approve',
            'cda:finalize', 'cda:reopen', 'cda:submit', 'cda:export', 'cda:settings',
            'cda:manage_officers', 'cda:manage_social', 'cda:manage_mediation',
            'cda:view_mediation', 'cda:view_audit', 'cda:view_tax',

            // Member Portal staff side (Phase 3). admin and super_admin only,
            // through Permission::all() below; no other role lists them.
            // Mirrors 2026_11_11_700200_add_member_portal_permissions, which
            // grants them on the already-migrated deployments. Members hold no
            // permissions: the portal takes the member from the token.
            'member_portal:view', 'member_portal:invite', 'member_portal:manage',
            'member_portal:requests', 'member_portal:announcements', 'member_portal:settings',

            // Penalty configurations (Phase 4, Settings → Penalties). admin and
            // super_admin only, through Permission::all() below; no other role
            // lists them. Mirrors 2026_11_12_400200_add_penalty_permissions,
            // which grants them on the already-migrated deployments.
            'penalties:view', 'penalties:create', 'penalties:update', 'penalties:delete',

            // Linda, the staff assistant: asking it, and Settings → Linda (which
            // also needs branches:view_all). admin and super_admin only, through
            // Permission::all() below; no other role lists them. Mirrors
            // 2026_11_16_100000_add_linda_permissions, which grants them on the
            // already-migrated deployments.
            'linda:use', 'linda:settings',

            // Settings → Menu Visibility, which also needs the administrator
            // override password (finish run round 6). admin and super_admin
            // only, through Permission::all() below; no other role lists it.
            // Mirrors 2026_11_25_700100_add_menu_visibility_manage_permission,
            // which grants it on the already-migrated deployments.
            'menu_visibility:manage',

            // CIC reporting (the CIC build plan, decision 8): screens, preparing
            // and submitting files, recording CIC's answer, and settings and
            // keys. Every CIC route also needs branches:view_all. admin and
            // super_admin only, through Permission::all() below; no other role
            // lists them. Mirrors 2026_11_28_900100_add_cic_permissions, which
            // grants them on the already-migrated deployments.
            'cic:view', 'cic:prepare', 'cic:submit', 'cic:review', 'cic:settings',

            // Existing Loans Registration (plan §2.7, D12): the list, drafts
            // and previews; drafting and registering (which also needs
            // loans:create and borrowers:view); documented reconciliation
            // adjustments; and the billing usage page. admin and super_admin
            // only, through Permission::all() below; no other role lists them.
            // Mirrors 2026_12_09_100500_add_existing_loans_permissions, which
            // grants them on the already-migrated deployments.
            'existing_loans:view', 'existing_loans:create', 'existing_loans:reconcile', 'usage:view',

            // Settings → Vendora Billing Link (CRM sales wave S4, S4-L10),
            // which also needs the administrator override password.
            // super_admin only (self::SUPER_ADMIN_ONLY_PERMISSIONS): admin's
            // sync below leaves it out. Mirrors
            // 2026_12_10_100200_add_vendor_usage_manage_permission, which
            // grants it on the already-migrated deployments.
            'vendor_usage:manage',

            // Settings → Vendora Link → Settings Link (Vendora Settings Link,
            // contract §2), which also needs the administrator override
            // password. super_admin only (self::SUPER_ADMIN_ONLY_PERMISSIONS).
            // Mirrors 2026_12_12_200400_add_vendor_settings_manage_permission,
            // which grants it on the already-migrated deployments.
            'vendor_settings:manage',

            // Phase 6: self::PHASE6_PERMISSIONS (AMLA, executive dashboard,
            // branches, member transfer, inter-branch transfers, loan
            // origination).
            ...self::PHASE6_PERMISSIONS,
        ];

        $guard = 'web';

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => $guard]);
        }

        // Default metadata for seeded system roles — flags them so the admin UI
        // knows they cannot be deleted or renamed.
        $systemRoleAttrs = [
            'super_admin' => ['description' => 'Platform super administrator — holds every permission. Reserved for the platform team, not client staff.'],
            'admin' => ['description' => 'Client-side administrator — every operational permission for the lending organization (members, loans, payments, staff, reports, settings).'],
            'loan_officer' => ['description' => 'Creates and processes loan applications; manages members and share capital.'],
            'cashier' => ['description' => 'Records payments, releases approved loans, and reconciles cash.'],
            'collector' => ['description' => 'Collects payments on the field and marks collection status.'],
            'viewer' => ['description' => 'Read-only access to operational data.'],
            'general_bookkeeper' => ['description' => 'Releases loans after BOD approval in the normal workflow.'],
            'accountant' => ['description' => 'Keeps the books: journals, expenses, reconciliation, period and year-end close, opening balances and the allowance. Assigned by the owner.'],
            'compliance_officer' => ['description' => 'Anti-money laundering compliance: alerts, cases, due diligence, screening, sanctions, covered and suspicious transaction reports and the AMLA log, with read-only lending, savings and GCash in every branch. Assigned by the owner.'],

            // Approval-chain roles. ApprovalWorkflowSetting's default chains
            // have always named these, but until 2026-09-16 none of them
            // existed as a role — nine of the ten policy-exception steps
            // resolved to a role no user could hold.
            //
            // Listed HERE as well as in 2026_09_16_110001_add_approval_chain_roles
            // on purpose, per the convention noted on `imports:process` above:
            // the migration grants them on staging and production, which are
            // already migrated and never re-run a seeder; this list is what a
            // fresh database and the whole test suite build from.
            'loan_processor' => ['description' => 'Prepares loan applications and submits them into the approval chain; receives loans sent back for revision.'],
            'manager' => ['description' => 'Reviews submitted loans before they reach the Board of Directors.'],
            'bod1' => ['description' => 'Board of Directors member 1 (BOD Chairwoman in the normal chain) — signs off on loans in the approval chain.'],
            'bod2' => ['description' => 'Board of Directors member 2 — signs off on loans in the policy-exception approval chain.'],
            'bod3' => ['description' => 'Board of Directors member 3 — signs off on loans in the policy-exception approval chain.'],
            'bod4' => ['description' => 'Board of Directors member 4 — signs off on loans in the policy-exception approval chain.'],
            'bod5' => ['description' => 'Board of Directors member 5 — signs off on loans in the policy-exception approval chain.'],
            'bod6' => ['description' => 'Board of Directors member 6 — signs off on loans in the policy-exception approval chain.'],
            'bod7' => ['description' => 'Board of Directors member 7 — signs off on loans in the policy-exception approval chain.'],
        ];

        /**
         * The approval-chain roles get `loans:view` and nothing else.
         *
         * A chain role's authority to sign a step comes from HOLDING the role
         * named on that step, not from a permission — LoanApprovalChainService
         * checks the role directly. Granting `loans:approve` here would hand
         * every BOD member the single-shot PATCH /loans/{id}/approve and let
         * them bypass the chain entirely.
         *
         * Derived from the descriptions above rather than listed a second time,
         * so adding `bod8` in one place cannot leave it uncreated in the other.
         */
        $approvalChainRoles = array_values(array_filter(
            array_keys($systemRoleAttrs),
            static fn (string $role) => $role === 'loan_processor'
                || $role === 'manager'
                || str_starts_with($role, 'bod'),
        ));

        // Every permission but the Chair's own (self::CHAIR_ONLY_PERMISSIONS).
        $everyPermission = Permission::query()->whereNotIn('name', self::CHAIR_ONLY_PERMISSIONS)->get();

        // Super admin — developer-side role with every permission assigned
        // directly (so frontend permission gating renders the full app) plus
        // the Gate::before bypass in AppServiceProvider as defence-in-depth.
        Role::updateOrCreate(
            ['name' => 'super_admin', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['super_admin']['description']],
        )->syncPermissions($everyPermission);

        // Admin — client-side full-access role for the lending organization's
        // admin staff. Same permission set as super_admin today, but kept as
        // a distinct role so platform-only future perms can be added to
        // super_admin without auto-granting them to client admins.
        Role::updateOrCreate(
            ['name' => 'admin', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['admin']['description']],
        )->syncPermissions($everyPermission->whereNotIn('name', self::SUPER_ADMIN_ONLY_PERMISSIONS)->values());

        Role::updateOrCreate(
            ['name' => 'loan_officer', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['loan_officer']['description']],
        )->syncPermissions([
            'dashboard:view',
            'borrowers:view', 'borrowers:create', 'borrowers:update', 'borrowers:approve',
            'loans:view', 'loans:create', 'loans:update',
            'loans:approve', 'loans:reject', 'loans:release',
            // `loans:restructure` but deliberately NOT `loans:write_off`:
            // initiating a restructure is this role's job, destroying debt is not.
            'loans:extend', 'loans:restructure',
            'loan_adjustments:view', 'loan_adjustments:create',
            'payments:view',
            'collections:view',
            'reports:view', 'reports:export',
            'share_capital:view', 'share_capital:create', 'share_capital:update',
            'auto_credit:process',
            'auto_pay:view', 'auto_pay:toggle',
            'gcash:view',
            // `fees:view` only. Fee rules set what every borrower is charged, so
            // creating/editing/deleting them is an admin decision, not a per-application
            // one. Revoked from already-migrated boxes by 2026_09_19_090000.
            'fees:view',
            'collaterals:view', 'collaterals:create', 'collaterals:update',
        ]);

        Role::updateOrCreate(
            ['name' => 'cashier', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['cashier']['description']],
        )->syncPermissions([
            'dashboard:view',
            'borrowers:view',
            'loans:view', 'loans:release',
            'payments:view', 'payments:create', 'payments:update', 'payments:void',
            'reports:view',
            'fees:view',
            'share_capital:view',
            'auto_pay:view', 'auto_pay:process',
            'gcash:view', 'gcash:transact',
            'collaterals:view',
        ]);

        Role::updateOrCreate(
            ['name' => 'collector', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['collector']['description']],
        )->syncPermissions([
            'dashboard:view',
            'borrowers:view',
            'loans:view',
            'collections:view', 'collections:mark_collected',
            'payments:view', 'payments:create',
            'reports:view',
            'fees:view',
            'share_capital:view',
            'collaterals:view',
        ]);

        Role::updateOrCreate(
            ['name' => 'viewer', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['viewer']['description']],
        )->syncPermissions([
            'dashboard:view',
            'borrowers:view',
            'loans:view',
            'loan_adjustments:view',
            'payments:view',
            'reports:view',
            'fees:view',
            'share_capital:view',
            // Pointedly WITHOUT `audit_logs:view`. The audit log quotes the
            // values that changed, so reading it reads the data it describes —
            // which is not what the lowest-privilege role is for. Audit access
            // stays with admin and the manager-level roles.
            // See 2026_09_18_200001_revoke_audit_logs_view_from_viewer, which
            // is what removes it on the deployments that are already migrated.
            'auto_pay:view',
            'gcash:view',
            'collaterals:view',
        ]);

        Role::updateOrCreate(
            ['name' => 'general_bookkeeper', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['general_bookkeeper']['description']],
        )->syncPermissions([
            'dashboard:view',
            'borrowers:view',
            'loans:view', 'loans:release',
            'payments:view',
            'reports:view',
            'fees:view',
            'share_capital:view',
            'auto_pay:view',
            'collaterals:view',

            // Accounting, at bookkeeper level: drafts entries, records expenses
            // and reconciles accounts. Pointedly WITHOUT `journals:post`,
            // `journals:reverse` or `accounting:close`. Drafting is reversible
            // and nothing reaches the ledger until someone else posts it;
            // posting makes an entry immutable, reversing writes a second entry
            // against it, and closing locks a period. Preparer and approver
            // being different people is what this split makes real, and
            // granting any of the three here would quietly undo it.
            'accounting:view',
            'accounting:reconcile',
            'chart_of_accounts:view',
            'journals:view',
            'journals:create',
            'expenses:view',
            'expenses:create',
            'cash_accounts:view',

            // Keeps the books for every branch.
            BranchAccess::VIEW_ALL,
        ]);

        // Accountant: self::ACCOUNTANT_PERMISSIONS. Unlike the older system
        // roles it comes with a display name, set only while it has none, so a
        // label edited in User Roles survives a re-seed: the first of
        // self::ACCOUNTANT_DISPLAY_NAMES no other role reads as. When both
        // are taken it stays blank, for an admin to name.
        $accountant = Role::updateOrCreate(
            ['name' => 'accountant', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['accountant']['description']],
        );

        if (blank($accountant->display_name)) {
            $others = Role::query()->get(['id', 'name', 'display_name']);
            $label = collect(self::ACCOUNTANT_DISPLAY_NAMES)
                ->first(fn (string $label) => ! UniqueRoleDisplayName::readsAsAnotherRole($others, $label, $accountant->id));

            if ($label !== null) {
                $accountant->update(['display_name' => $label]);
            }
        }

        $accountant->syncPermissions(self::ACCOUNTANT_PERMISSIONS);

        // Compliance Officer: self::COMPLIANCE_OFFICER_PERMISSIONS, its display
        // name set only while it has none, as the Accountant's is.
        $complianceOfficer = Role::updateOrCreate(
            ['name' => 'compliance_officer', 'guard_name' => $guard],
            ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs['compliance_officer']['description']],
        );

        if (blank($complianceOfficer->display_name)) {
            $others = Role::query()->get(['id', 'name', 'display_name']);
            $label = collect(self::COMPLIANCE_OFFICER_DISPLAY_NAMES)
                ->first(fn (string $label) => ! UniqueRoleDisplayName::readsAsAnotherRole($others, $label, $complianceOfficer->id));

            if ($label !== null) {
                $complianceOfficer->update(['display_name' => $label]);
            }
        }

        $complianceOfficer->syncPermissions(self::COMPLIANCE_OFFICER_PERMISSIONS);

        /**
         * The five READ-ONLY accounting permissions `manager` is granted by
         * 2026_09_16_200002 on the accounting branch. Mirrored here because
         * that migration existence-checks each role and `continue`s past a
         * missing one — the seeder is what a fresh database and the test suite
         * build from, so without this line a fresh box's `manager` would end up
         * with fewer permissions than a migrated one.
         *
         * `manager` ONLY. bod1-bod7 and loan_processor get no accounting access
         * at all, and the preparer/approver split verified on that branch —
         * `general_bookkeeper` deliberately holds no `journals:post`,
         * `journals:reverse` or `accounting:close` — must not be widened here.
         *
         * Filtered against the permissions that actually exist: these names are
         * added to the canonical list above by the accounting branch, and until
         * it merges they are absent, where syncPermissions() would throw
         * PermissionDoesNotExist and take the whole seeder down with it.
         */
        $managerAccountingPermissions = Permission::where('guard_name', $guard)
            ->whereIn('name', [
                'accounting:view',
                'chart_of_accounts:view',
                'journals:view',
                'expenses:view',
                'cash_accounts:view',
            ])
            ->pluck('name')
            ->all();

        foreach ($approvalChainRoles as $roleName) {
            Role::updateOrCreate(
                ['name' => $roleName, 'guard_name' => $guard],
                ['is_system' => true, 'is_active' => true, 'description' => $systemRoleAttrs[$roleName]['description']],
            )->syncPermissions(array_merge(
                ['loans:view'],
                // The first step of both default chains is `loan_processor`,
                // and LoanController@submit checks `loans:update` — so without
                // this the role named as the chain's starting point cannot
                // start one. Deliberately not `loans:approve`, and deliberately
                // not extended to the BOD roles: signing authority comes from
                // holding the role named on the step, not from a permission.
                $roleName === 'loan_processor' ? ['loans:update'] : [],
                // loan_processor also prepares the application itself: it
                // creates the loan, reads what the new-loan form shows and attaches
                // the member's collateral to it.
                // Mirrors 2026_10_03_100000_grant_loan_processor_loan_creation_permissions,
                // which grants the same six on already-migrated deployments.
                $roleName === 'loan_processor' ? [
                    'loans:create',
                    'borrowers:view',
                    'fees:view',
                    'collaterals:view',
                    'collaterals:update',
                    'share_capital:view',
                ] : [],
                $roleName === 'manager' ? $managerAccountingPermissions : [],
                // The Chair edits a loan while it waits at their step.
                $roleName === self::CHAIR_ROLE ? self::CHAIR_ONLY_PERMISSIONS : [],
                // Managers and the board oversee every branch.
                $roleName === 'manager' || preg_match(self::BOARD_ROLE_PATTERN, $roleName) === 1
                    ? [BranchAccess::VIEW_ALL]
                    : [],
            ));
        }

        // Custom board roles created through the role editor (staging has
        // `bod_chairwoman`) oversee every branch too, as the migration grants.
        // Additive only: their other permissions are the admins' to set.
        Role::where('guard_name', $guard)
            ->get()
            ->filter(fn (Role $role) => preg_match(self::BOARD_ROLE_PATTERN, $role->name) === 1)
            ->each(fn (Role $role) => $role->givePermissionTo(BranchAccess::VIEW_ALL));
    }
}
