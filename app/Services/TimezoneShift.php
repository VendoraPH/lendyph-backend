<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * One-shot correction of historical timestamps for the UTC → Asia/Manila cutover.
 *
 * Until this branch the application ran in UTC, so every timezone-derived
 * instant in the database holds a UTC wall clock. The application now runs in
 * Asia/Manila and renders those same stored wall clocks as local time, which
 * makes every pre-cutover record read eight hours earlier than it happened.
 * This moves the historical rows forward so they read as the local time they
 * actually occurred at.
 *
 * ## What moves
 *
 * Only DATETIME/TIMESTAMP columns — instants the application derived from its
 * own clock. See {@see self::COLUMNS}.
 *
 * ## What deliberately does NOT move
 *
 * - **Every DATE column.** `payment_date`, `due_date`, `start_date`,
 *   `maturity_date`, `birthdate`, `date_hired`, `entry_date` and
 *   `share_capital_ledger.date` are user-supplied calendar dates, not instants.
 *   They were never timezone-derived. Shifting them would move a payment to the
 *   wrong day and reschedule live amortisation schedules — real data corruption.
 * - **Credential and token expiry** (`personal_access_tokens`,
 *   `password_reset_tokens`, `borrower_submission_tokens`). Moving an
 *   `expires_at` forward extends the life of live credentials by eight hours.
 *   Leaving them alone makes them expire up to eight hours early instead, so the
 *   failure mode is a re-login or a re-issued link rather than a widened
 *   security window. These fail closed on purpose.
 * - **`failed_jobs.failed_at`** — an operational log, not business data.
 * - **`sessions`, `jobs`, `job_batches`, `cache`, `cache_locks`.** These store
 *   epoch integers, not wall clocks, so they are timezone-independent and need
 *   no correction at all. In particular nobody gets logged out by this change.
 *
 * ## Why a fixed offset
 *
 * `CONVERT_TZ()` silently returns NULL when the MySQL timezone tables are not
 * loaded, which is the default on a stock install — that would blank the audit
 * trail. Philippine Standard Time is UTC+8 year-round with no DST, so a literal
 * interval is both safer and exactly equivalent.
 *
 * The arithmetic is also independent of the database session timezone: MySQL
 * stores TIMESTAMP as an epoch and converts on read and write, so adding eight
 * hours moves the instant by eight hours either way, and DATETIME is stored
 * literally and moves by the same eight hours.
 */
class TimezoneShift
{
    /**
     * Asia/Manila is UTC+8 with no daylight saving, so this is constant.
     */
    public const OFFSET_MINUTES = 480;

    /**
     * Rows touched per statement, so a large table never locks for long.
     */
    public const CHUNK_SIZE = 2000;

    /**
     * Every timezone-derived column in the schema, enumerated from
     * `information_schema` rather than guessed.
     *
     * `TimezoneShiftTest::test_the_column_map_matches_the_live_schema` fails if
     * this ever drifts from the real tables.
     *
     * @var array<string, list<string>>
     */
    public const COLUMNS = [
        'amortization_schedules' => ['created_at', 'updated_at'],
        'approval_workflow_settings' => ['created_at', 'updated_at'],
        'audit_logs' => ['created_at'],
        'auto_credit_runs' => ['created_at', 'processed_at', 'updated_at'],
        'borrowers' => ['approved_at', 'created_at', 'rejected_at', 'updated_at'],
        'branches' => ['created_at', 'updated_at'],
        'branding_settings' => ['created_at', 'updated_at'],
        'co_maker_loan' => ['created_at', 'updated_at'],
        'co_makers' => ['created_at', 'updated_at'],
        'collateral_types' => ['created_at', 'updated_at'],
        'collaterals' => ['created_at', 'updated_at'],
        'documents' => ['created_at', 'updated_at'],
        'fees' => ['created_at', 'updated_at'],
        'gcash_tiers' => ['created_at', 'updated_at'],
        // transaction_date is a DATETIME, but GCashService stamps it from now()
        // and never accepts it from the request, so it is a real instant.
        'gcash_transactions' => ['created_at', 'paid_at', 'transaction_date', 'updated_at'],
        'loan_adjustments' => ['applied_at', 'approved_at', 'created_at', 'updated_at'],
        'loan_collaterals' => ['attached_at', 'created_at', 'updated_at'],
        'loan_ledger_entries' => ['created_at', 'updated_at'],
        'loan_products' => ['created_at', 'updated_at'],
        'loans' => [
            'approved_at',
            'auto_pay_enabled_at',
            'created_at',
            'rejected_at',
            'released_at',
            'restructured_at',
            'updated_at',
        ],
        'permissions' => ['created_at', 'updated_at'],
        'repayments' => ['created_at', 'updated_at', 'voided_at'],
        'roles' => ['created_at', 'updated_at'],
        'share_capital_ledger' => ['created_at', 'updated_at'],
        'share_capital_pledges' => ['created_at', 'updated_at'],
        'users' => ['created_at', 'email_verified_at', 'last_login_at', 'updated_at'],
    ];

    /**
     * Timezone-derived columns that exist but are intentionally left alone.
     *
     * Kept explicit so the schema-drift test can tell "excluded on purpose" from
     * "forgotten", and so a reviewer can see the whole decision in one place.
     *
     * @var array<string, list<string>>
     */
    public const EXCLUDED_COLUMNS = [
        // Added 2026-09-16, well after the cutover completed (2026-08-06 on
        // every deployment), and the shift is one-shot — the `timezone_shifts`
        // marker stops it running twice. Neither table can hold a row written
        // by the old UTC application, and shifting them would move correct
        // Manila timestamps 8h into the past. Same reasoning as the
        // csv_import_* tables below.
        'accounting_account_mappings' => ['created_at', 'updated_at'],
        'accounting_accounts' => ['created_at', 'updated_at'],
        // Added 2026-11-11 with the monthly late penalty, well after the
        // cutover. `effective_on` is a DATE.
        'amortization_principal_changes' => ['created_at'],
        // Added 2026-11-09 with the allowance posting (Phase 2), well after the
        // cutover completed (2026-08-06 on every deployment). `as_of` is a DATE.
        'accounting_allowance_postings' => ['created_at', 'updated_at'],
        // The year-end close (Phase 2, round C), added 2026-11-09: the same
        // reasoning, well after the cutover.
        'accounting_year_close_entries' => ['created_at', 'updated_at'],
        'accounting_year_closes' => ['closed_at', 'created_at', 'reopened_at', 'updated_at'],
        // The accounting write modules, added 2026-09-18 — same reasoning as
        // the two above and as the csv_import_* tables below: created well
        // after the cutover completed (2026-08-06 on every deployment), and the
        // shift is one-shot, so none of them can hold a row written by the old
        // UTC application. Shifting them would move correct Manila timestamps
        // eight hours into the past.
        //
        // Note which columns are ABSENT from these lists, and why. Every
        // `date`, `due_date`, `start_date` and `end_date` on these tables is a
        // DATE — a user-supplied calendar date, never timezone-derived.
        // Shifting an accounting date would move an expense or an entry between
        // reporting periods, which is the accounting equivalent of moving a
        // payment to the wrong day.
        'accounting_expense_payments' => ['created_at', 'updated_at'],
        'accounting_expenses' => ['created_at', 'updated_at'],
        // Added 2026-11-09 with the opening balances screen (Phase 2), well
        // after the cutover completed (2026-08-06 on every deployment), so
        // neither table can hold a row written by the old UTC application.
        // `as_of` is a DATE, so it is not listed.
        'accounting_opening_balance_lines' => ['created_at', 'updated_at'],
        'accounting_opening_balances' => ['created_at', 'finalised_at', 'updated_at'],
        // `closed_at` and `reopened_at` ARE real instants — the moments someone
        // signed a month off and took that back — and WOULD be shift candidates
        // on a table old enough to need it. This one is not.
        'accounting_periods' => ['closed_at', 'created_at', 'reopened_at', 'updated_at'],
        'accounting_reconciliation_lines' => ['created_at', 'updated_at'],
        'accounting_reconciliations' => ['created_at', 'updated_at'],
        // Same reasoning, and one addition: `posted_at` is a real instant (the
        // moment an entry entered the books) and WOULD be a shift candidate on
        // any table old enough to need it — this one is not. Note that
        // `accounting_journals.date` is deliberately absent from both maps: it
        // is a DATE, the calendar day the transaction belongs to, chosen by the
        // person posting rather than derived from a clock. Shifting an
        // accounting date would move entries between reporting periods, which
        // is the accounting equivalent of moving a payment to the wrong day.
        'accounting_journal_lines' => ['created_at', 'updated_at'],
        'accounting_journals' => ['created_at', 'posted_at', 'updated_at'],
        'borrower_submission_tokens' => ['created_at', 'expires_at', 'updated_at'],
        // Added 2026-11-08 with credit scoring (Phase 2), well after the cutover
        // completed (2026-08-06 on every deployment), so none of these tables can
        // hold a row written by the old UTC application. Same reasoning as the
        // csv_import_* tables below. `business_start_date` is a DATE, so it is
        // not listed.
        'credit_application_profiles' => ['created_at', 'notice_acknowledged_at', 'updated_at'],
        'credit_decisions' => ['created_at', 'decided_at'],
        'credit_policy_flags' => ['cleared_at', 'created_at', 'first_triggered_at', 'last_seen_at', 'updated_at'],
        'credit_risk_alerts' => ['created_at', 'updated_at'],
        'credit_score_dirty_members' => ['created_at', 'flagged_at', 'updated_at'],
        'credit_score_factors' => ['created_at'],
        'credit_score_members' => ['calculated_at', 'checked_at', 'created_at', 'updated_at'],
        'credit_scorecard_revisions' => ['created_at', 'updated_at'],
        'credit_scores' => ['calculated_at', 'created_at'],
        'credit_scoring_cursors' => ['created_at', 'updated_at', 'watermark'],
        'credit_scoring_settings' => ['created_at', 'updated_at'],
        // The CSV migration importer's own bookkeeping. These tables were created
        // on 2026-08-29, three weeks after the cutover completed (2026-08-06 on
        // every deployment), and the shift is one-shot — the `timezone_shifts`
        // marker stops it running twice. So they cannot hold a row written by the
        // old UTC application, and shifting them would move correct Manila
        // timestamps 8h into the past. Same reasoning as `timezone_shifts` below.
        'csv_import_file_chunks' => ['created_at', 'updated_at'],
        'csv_import_files' => ['created_at', 'updated_at'],
        'csv_import_rows' => ['created_at', 'redacted_at', 'updated_at'],
        'csv_import_runs' => ['created_at', 'finished_at', 'rows_redacted_at', 'started_at', 'updated_at'],
        'failed_jobs' => ['failed_at'],
        // Added 2026-09-16, well after the cutover completed (2026-08-06 on every
        // deployment), so this table cannot hold a row written by the old UTC
        // application. Same reasoning as the csv_import_* tables above.
        'gcash_non_members' => ['created_at', 'deleted_at', 'updated_at'],
        // Added 2026-09-16 with the server-side loan approval chain, well after
        // the cutover completed (2026-08-06 on every deployment), so this table
        // cannot hold a row written by the old UTC application — the chain was
        // browser-local localStorage until now and never had a server row at
        // all. Same reasoning as the csv_import_* tables above.
        'loan_approval_steps' => ['acted_at', 'created_at', 'updated_at'],
        // Added 2026-11-03 with the staff in-app notifications, well after the
        // cutover completed (2026-08-06 on every deployment), so neither table
        // can hold a row written by the old UTC application. Same reasoning as
        // the csv_import_* tables above.
        'loan_past_due_notices' => ['notified_at'],
        'notifications' => ['created_at', 'read_at', 'updated_at'],
        'password_reset_tokens' => ['created_at'],
        'personal_access_tokens' => ['created_at', 'expires_at', 'last_used_at', 'updated_at'],
        // Added 2026-11-02 for the daily portfolio snapshot, well after the
        // cutover completed (2026-08-06 on every deployment), so this table
        // cannot hold a row written by the old UTC application. Same reasoning
        // as the csv_import_* tables above.
        'portfolio_daily_snapshots' => ['created_at'],
        // Added 2026-11-19 with the executive dashboard's snapshot lines and
        // run log (Phase 6 EB-B), well after the cutover, so neither table can
        // hold a row written by the old UTC application.
        'portfolio_snapshot_lines' => ['created_at'],
        'portfolio_snapshot_runs' => ['finished_at', 'started_at'],
        // Added 2026-11-08 with payment reminders (Phase 2), well after the
        // cutover completed (2026-08-06 on every deployment), so none of these
        // tables can hold a row written by the old UTC application. Same
        // reasoning as the csv_import_* tables above. `due_date` and
        // `fire_date` are DATEs and the send times are TIMEs, so neither is
        // listed.
        'borrower_notification_preferences' => ['created_at', 'email_invalid_at', 'email_verified_at', 'mobile_invalid_at', 'mobile_verified_at', 'updated_at'],
        'reminder_branch_settings' => ['created_at', 'updated_at'],
        'reminder_events' => ['created_at'],
        'reminder_messages' => ['created_at', 'delivered_at', 'redacted_at', 'scheduled_at', 'sent_at', 'updated_at'],
        'reminder_pauses' => ['created_at', 'paused_at', 'resumed_at', 'until', 'updated_at'],
        'reminder_queue_items' => ['claimed_at', 'created_at', 'next_attempt_at', 'scheduled_at', 'sending_started_at', 'updated_at'],
        'reminder_rules' => ['created_at', 'updated_at'],
        'reminder_settings' => ['created_at', 'updated_at'],
        'reminder_staff_notices' => ['created_at'],
        'reminder_templates' => ['created_at', 'updated_at'],
        // Added 2026-10-01, well after the cutover completed (2026-08-06 on
        // every deployment), so this table cannot hold a row written by the old
        // UTC application. Same reasoning as the csv_import_* tables above.
        'repayment_allocations' => ['created_at', 'updated_at'],
        // Added 2026-11-10 with Savings & Deposits (Phase 3), well after the
        // cutover completed, so none of these tables can hold a row written by
        // the old UTC application. Their business dates are DATEs.
        'savings_account_notes' => ['created_at'],
        'savings_accounts' => ['created_at', 'updated_at'],
        'savings_approvals' => ['created_at', 'decided_at', 'expires_at', 'requested_at', 'updated_at'],
        'savings_holds' => ['created_at', 'updated_at'],
        'savings_idempotency_keys' => ['created_at'],
        'savings_interest_runs' => ['checked_at', 'created_at', 'posted_at', 'reversed_at', 'updated_at'],
        'savings_notice_log' => ['created_at'],
        'savings_product_rates' => ['created_at'],
        'savings_products' => ['created_at', 'updated_at'],
        'savings_settings' => ['created_at', 'updated_at'],
        'savings_tax_rules' => ['created_at'],
        'savings_transactions' => ['created_at', 'requested_at'],
        // Auto-credit into savings (gap round S3), added 2026-11-13.
        'savings_auto_credit_instructions' => ['created_at', 'updated_at'],
        'savings_auto_credit_postings' => ['created_at'],
        'savings_auto_credit_runs' => ['created_at'],
        'savings_auto_credit_skips' => ['created_at'],
        // Share capital auto-credit's skipped list (finish run round 7), added
        // 2026-11-26, well after the cutover, for the same reason.
        'auto_credit_run_skips' => ['created_at'],
        // Added 2026-11-11 with CDA Reports (Phase 3), well after the
        // cutover, for the same reason. Their business dates are DATEs.
        'cda_document_versions' => ['created_at'],
        'cda_documents' => ['created_at', 'updated_at'],
        'cda_mediation_cases' => ['created_at', 'deleted_at', 'updated_at'],
        'cda_notices_sent' => ['sent_at'],
        'cda_officer_trainings' => ['created_at', 'updated_at'],
        'cda_officers' => ['created_at', 'deleted_at', 'updated_at'],
        'cda_regulatory_profiles' => ['created_at', 'updated_at'],
        'cda_report_snapshots' => ['created_at', 'finalized_at', 'superseded_at', 'updated_at'],
        'cda_report_templates' => ['activated_at', 'created_at', 'updated_at'],
        'cda_report_values' => ['created_at', 'refreshed_at', 'updated_at'],
        'cda_reporting_periods' => ['created_at', 'updated_at', 'year_end_captured_at'],
        'cda_reports' => ['approved_at', 'created_at', 'finalized_at', 'refreshed_at', 'stale_at', 'submitted_for_review_at', 'updated_at', 'validated_at'],
        'cda_settings' => ['created_at', 'updated_at'],
        // Gap round B6 (2026-11-13): the review chain's steps and custom
        // calendar items. Their due and filing dates are DATEs.
        'cda_compliance_requirements' => ['created_at', 'updated_at'],
        'cda_report_approval_steps' => ['acted_at', 'closed_at', 'created_at', 'updated_at'],
        'cda_social_programs' => ['created_at', 'updated_at'],
        'cda_submissions' => ['created_at', 'updated_at'],
        'time_deposits' => ['created_at', 'updated_at'],
        // Penalty configurations (Phase 4), added 2026-11-12, well after the
        // cutover. The products pivot has no timestamps.
        'penalty_config_conditions' => ['created_at', 'updated_at'],
        'penalty_configs' => ['created_at', 'updated_at'],
        // Added 2026-11-11 with the Member Portal (Phase 3), well after the
        // cutover, for the same reason. `portal_requests.expires_on` is a DATE.
        'portal_announcement_reads' => ['read_at'],
        'portal_announcements' => ['created_at', 'expires_at', 'publish_at', 'updated_at'],
        'portal_codes' => ['created_at', 'expires_at', 'step_expires_at', 'used_at'],
        'portal_idempotency_keys' => ['created_at'],
        'portal_login_events' => ['created_at', 'reported_at'],
        'portal_otp_challenges' => ['created_at', 'expires_at', 'verified_at'],
        'portal_request_events' => ['created_at'],
        'portal_requests' => ['created_at', 'decided_at', 'requested_at', 'updated_at'],
        'portal_settings' => ['created_at', 'updated_at'],
        'portal_terms_versions' => ['created_at', 'published_at', 'updated_at'],
        'portal_users' => [
            'activated_at', 'created_at', 'disabled_at', 'hard_locked_at', 'invited_at', 'last_login_at',
            'locked_until', 'lockouts_cleared_at', 'password_changed_at', 'terms_accepted_at', 'updated_at',
        ],
        // Added 2026-11-16 with Linda, well after the cutover, for the same
        // reason. `linda_questions.period_from` and `period_to` are DATEs.
        'linda_questions' => ['asked_at', 'created_at', 'updated_at'],
        'linda_settings' => ['created_at', 'updated_at'],
        // Loan origination (Phase 6, LO-B1), added 2026-11-19, well after the
        // cutover, for the same reason.
        'origination_applications' => [
            'created_at', 'decided_at', 'erased_at', 'last_saved_at', 'started_at', 'submitted_at', 'updated_at',
        ],
        'origination_assessments' => ['created_at'],
        'origination_consents' => ['accepted_at', 'created_at'],
        'origination_document_versions' => ['scanned_at', 'uploaded_at'],
        'origination_documents' => ['created_at', 'updated_at', 'verified_at'],
        'origination_links' => ['created_at', 'expires_at', 'updated_at'],
        'origination_notes' => ['created_at'],
        'origination_notices' => ['created_at', 'published_at'],
        'origination_product_settings' => ['created_at', 'updated_at'],
        'origination_rule_revisions' => ['created_at'],
        'origination_settings' => ['created_at', 'updated_at'],
        'origination_status_history' => ['created_at'],
        // Added 2026-11-19 with the public application (LO-B2), for the same reason.
        'origination_otp_challenges' => ['closed_at', 'created_at', 'expires_at', 'verified_at'],
        'origination_sessions' => ['created_at', 'ended_at', 'expires_at', 'last_used_at', 'submitted_at'],
        // Added 2026-11-19 with loan origination staff processing (LO-B3), for
        // the same reason.
        'origination_applicant_messages' => ['created_at'],
        // Added 2026-11-19 with the AMLA foundation (Phase 6), well after the
        // cutover, for the same reason. `amla_calendar_entries.date` is a DATE.
        'amla_calendar_entries' => ['created_at', 'removed_at'],
        'amla_calendar_years' => ['confirmed_at', 'created_at'],
        'amla_change_requests' => ['created_at', 'decided_at', 'updated_at'],
        'amla_log_entries' => ['created_at'],
        'amla_settings_versions' => ['created_at', 'effective_at'],
        // Added 2026-11-20 with AMLA CDD and risk (AMLA-B4), for the same
        // reason. Review and expiry dates are DATEs.
        'amla_id_verifications' => ['created_at'],
        'amla_profile_changes' => ['created_at'],
        'amla_profiles' => ['created_at', 'edd_required_since', 'updated_at'],
        'amla_reviews' => ['created_at'],
        'amla_risk_assessments' => ['created_at'],
        'amla_risk_rule_versions' => ['created_at', 'effective_at'],
        // Phase 6 AMLA-B2 (2026-11-20): transaction events, harvest cursors,
        // failures and coverage checks, well after the cutover.
        // `amla_events.occurred_on` and `amla_coverage_checks.day` are DATEs.
        'amla_coverage_checks' => ['created_at'],
        'amla_event_failures' => ['created_at', 'last_attempted_at', 'resolved_at'],
        'amla_events' => ['created_at', 'recorded_at', 'reversed_at'],
        'amla_harvest_cursors' => ['created_at', 'started_at', 'updated_at', 'watermark'],
        // Added 2026-11-21 with AMLA screening and orders (AMLA-B5), for the same
        // reason. `amla_orders.received_on` and `return_due_on` are DATEs.
        'amla_order_holds' => ['created_at'],
        'amla_order_release_requests' => ['created_at', 'decided_at', 'updated_at'],
        'amla_orders' => ['created_at', 'released_at', 'updated_at'],
        'amla_screening_cursors' => ['created_at', 'updated_at', 'watermark'],
        'amla_screening_matches' => ['created_at', 'decided_at', 'updated_at'],
        'amla_watchlist_entries' => ['created_at'],
        'amla_watchlist_versions' => ['created_at', 'rescreened_at', 'superseded_at'],
        // Phase 6 AMLA-B3 (2026-11-21): detection rules, CTR candidates, alerts
        // and the detection cursor, well after the cutover. `occurred_on`,
        // `window_start` and `window_end` are DATEs.
        'amla_alert_events' => ['created_at', 'reversal_rerun_at'],
        'amla_alerts' => ['cleared_at', 'closed_at', 'created_at'],
        'amla_ctr_candidates' => ['created_at', 'event_reversed_at'],
        'amla_detection_locks' => ['created_at'],
        'amla_event_screenings' => ['created_at'],
        'amla_rule_versions' => ['created_at', 'effective_at'],
        // Phase 6 AMLA-B6 (2026-11-22): cases, filings, the AMLA inbox and
        // High-risk downgrades, well after the cutover. Determination,
        // deadline, submission and occurred-on dates are DATEs. Alerts gain
        // `closed_at` here too.
        'amla_alert_actions' => ['created_at'],
        'amla_case_actions' => ['created_at'],
        'amla_case_alerts' => ['created_at'],
        'amla_case_evidence' => ['created_at'],
        'amla_case_notes' => ['created_at'],
        'amla_cases' => ['closed_at', 'created_at', 'decided_at', 'updated_at'],
        'amla_inbox_items' => ['created_at', 'read_at'],
        'amla_report_formats' => ['created_at'],
        'amla_report_submissions' => ['created_at'],
        'amla_reports' => ['approved_at', 'created_at', 'updated_at'],
        'amla_risk_downgrades' => ['created_at', 'decided_at', 'updated_at'],
        // Phase 6 AMLA-B7 (2026-11-23): report exports and set-aside asks, well
        // after the cutover.
        'amla_ctr_set_asides' => ['created_at', 'decided_at', 'updated_at'],
        'amla_exports' => ['created_at', 'file_deleted_at'],
        // Added 2026-11-19 with the executive dashboard's alert thresholds
        // (Phase 6 EB-C), well after the cutover, for the same reason.
        'dashboard_settings' => ['created_at', 'updated_at'],
        // A column added to a table the shift covers. Listed here, not in
        // COLUMNS, because it was added after the one-shot shift ran, and
        // because the shift reads COLUMNS on a fresh database before this
        // column exists. The rest of `documents` stays in COLUMNS.
        'documents' => ['portal_shared_at'],
        // The member's consent to electronic notices (2026-11-30), moved from
        // the portal account, well after the cutover; same reason.
        'borrowers' => ['ecomm_consent_at'],
        // Phase 6 MB-BE1 (2026-11-19): closure requests, well after the
        // cutover. `effective_on` is a DATE.
        'branch_closures' => ['created_at', 'decided_at', 'updated_at'],
        // Phase 6 MB-BE5 (2026-11-20): interbranch transfers, well after the
        // cutover.
        'interbranch_transfers' => ['approved_at', 'cancelled_at', 'created_at', 'received_at', 'rejected_at', 'reversed_at', 'updated_at'],
        // Receipt share links (finish run round 2, 2026-11-24), well after the
        // cutover.
        'receipt_share_links' => ['created_at', 'expires_at', 'revoked_at', 'updated_at'],
        // Prints of the disclosure statement and the promissory note (finish
        // run round 3, reprint after a change, 2026-11-25), well after the
        // cutover.
        'loan_document_prints' => ['printed_at'],
        // Menu Visibility's switches and administrator overrides (finish run
        // round 6, 2026-11-25), well after the cutover.
        'menu_visibility_overrides' => ['created_at', 'expires_at', 'updated_at'],
        'menu_visibility_switches' => ['created_at', 'updated_at'],
        // When an approved adjustment was cancelled (finish run round 6,
        // 2026-11-25), a column added well after the cutover to a table the
        // shift covers, as `documents.portal_shared_at` is.
        'loan_adjustments' => ['cancelled_at'],
        // CIC reporting (2026-11-28), well after the cutover. Every `DATE`
        // column (captures' and submissions' `reference_date`) is left out.
        'cic_capture_records' => ['created_at', 'updated_at'],
        'cic_captures' => ['created_at', 'finished_at', 'started_at', 'updated_at'],
        'cic_code_mappings' => ['created_at', 'updated_at'],
        'cic_loan_overrides' => ['created_at', 'updated_at'],
        'cic_product_mappings' => ['created_at', 'updated_at'],
        'cic_public_keys' => ['created_at', 'expires_at', 'key_created_at', 'retired_at', 'updated_at', 'verified_at'],
        'cic_settings' => ['created_at', 'updated_at'],
        'cic_subjects' => ['created_at', 'first_captured_at', 'updated_at'],
        'cic_submissions' => ['acknowledged_at', 'created_at', 'encrypted_at', 'generated_at', 'submitted_at', 'updated_at'],
        // Existing Loans Registration (2026-12-09), well after the cutover:
        // the wizard's tables, the usage ledger, and when a registered loan
        // was entered (`loans.registered_at`, a column added to a table the
        // shift covers, as `loan_adjustments.cancelled_at` is). Every `DATE`
        // column (`as_of_date`, `payment_date`, `charged_on`) is left out.
        'billable_events' => ['created_at', 'occurred_at'],
        'existing_loan_adjustments' => ['created_at', 'updated_at'],
        'existing_loan_registrations' => ['created_at', 'discarded_at', 'registered_at', 'updated_at'],
        'historical_payments' => ['created_at'],
        'historical_penalty_charges' => ['created_at'],
        'loans' => ['registered_at'],
        // Vendora Billing Link (CRM sales wave S4, 2026-12-10), well after the
        // cutover: the site's settings and the usage feed's tokens.
        'vendor_usage_settings' => ['created_at', 'first_enabled_at', 'updated_at'],
        'vendor_usage_tokens' => ['issued_at', 'last_used_at', 'revoked_at'],
        // Vendora Settings Link (2026-12-12), well after the cutover: the
        // site's link, its settings tokens and idempotency keys, and the
        // runtime feature switches.
        'module_switches' => ['created_at', 'updated_at'],
        'vendor_settings_idempotency_keys' => ['created_at'],
        'vendor_settings_links' => ['created_at', 'updated_at'],
        'vendor_settings_tokens' => ['created_at', 'last_used_at', 'revoked_at'],
        // The shift's own bookkeeping, written after the cutover by definition.
        'timezone_shifts' => ['completed_at', 'cutover_at', 'started_at'],
    ];

    public function __construct(private ConnectionInterface $connection) {}

    /**
     * The boundary between "written under UTC" and "written under Asia/Manila".
     *
     * Everything already in the database when this runs was written by the old
     * UTC application, so its wall clock is at or before the current UTC instant.
     * Anything written by the new application after the config flip carries a
     * Manila wall clock, eight hours ahead of that instant. Filtering on this
     * boundary is what stops the migration touching post-cutover rows if a
     * request sneaks in between the deploy and the migration.
     *
     * Note this boundary is NOT an idempotency guard on its own: a row from
     * months ago that has already been shifted still sits far behind the current
     * instant and would match again. Not running twice is enforced by the
     * `timezone_shifts` marker the migration writes.
     */
    public function cutover(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /**
     * Row counts per table that a forward shift would touch. Read-only.
     *
     * Counts rows, not cells: a row is included when any of its shiftable
     * columns holds a pre-cutover value.
     *
     * @return array<string, int>
     */
    public function impact(CarbonImmutable $cutover): array
    {
        $counts = [];

        foreach ($this->presentTables() as $table => $columns) {
            $predicates = array_map(
                static fn (string $column) => "(`{$column}` is not null and `{$column}` <= ?)",
                $columns,
            );

            $bindings = array_fill(0, count($columns), $cutover->format('Y-m-d H:i:s'));

            $counts[$table] = (int) $this->connection->scalar(
                'select count(*) from `'.$table.'` where '.implode(' or ', $predicates),
                $bindings,
            );
        }

        return $counts;
    }

    /**
     * Move historical instants forward into the application timezone.
     *
     * @return array<string, int> cells updated per table
     */
    public function forward(CarbonImmutable $cutover): array
    {
        return $this->apply($cutover, self::OFFSET_MINUTES);
    }

    /**
     * Undo a forward shift, returning every instant to a UTC wall clock.
     *
     * This is deliberately unfiltered. Rolling this back means reverting the
     * application to UTC as well, at which point every stored instant — the ones
     * up() moved and the ones written in Manila time since — has to come back by
     * the same amount.
     *
     * The offset is a parameter rather than the class constant so the caller can
     * reverse by the value actually recorded when the shift ran, which is the
     * only figure guaranteed to match what was applied.
     *
     * @return array<string, int> cells updated per table
     */
    public function backward(int $appliedOffsetMinutes): array
    {
        return $this->apply(null, -abs($appliedOffsetMinutes));
    }

    /**
     * The subset of {@see self::COLUMNS} whose tables actually exist.
     *
     * A table created by a migration that sorts AFTER this one does not exist
     * yet during a from-scratch `migrate:fresh`, so querying it blindly would
     * break CI, staging rebuilds and disaster-recovery restores the first time
     * anyone adds a new timestamped table. Such a table has no pre-cutover
     * history to correct anyway.
     *
     * @return array<string, list<string>>
     */
    private function presentTables(): array
    {
        $schema = $this->connection->getSchemaBuilder();

        return array_filter(
            self::COLUMNS,
            static fn (array $columns, string $table) => $schema->hasTable($table),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Refuse to run unless the database session is keeping UTC wall clocks.
     *
     * This is a pre-flight check, not a proof: it confirms the session timezone
     * is UTC today, which is the premise the correction depends on. It cannot
     * confirm that the values already stored are UTC wall clocks — verify that
     * once by hand against an event whose local time you can corroborate.
     */
    public function assertDatabaseClockIsUtc(): void
    {
        $row = $this->connection->selectOne(
            'select now() as session_now, utc_timestamp() as utc_now'
        );

        $skewMinutes = abs(
            CarbonImmutable::parse($row->session_now)
                ->diffInMinutes(CarbonImmutable::parse($row->utc_now))
        );

        if ($skewMinutes > 1) {
            throw new RuntimeException(
                'Refusing to shift historical timestamps: the database session clock is '
                ."{$skewMinutes} minutes away from UTC ({$row->session_now} vs {$row->utc_now}). "
                .'This correction assumes stored values are UTC wall clocks.'
            );
        }
    }

    /**
     * Walk each table in primary-key windows, shifting one column at a time.
     *
     * Chunking by id keeps every statement's lock small and bounded on a large
     * table, and makes the loop terminate by construction rather than by relying
     * on rows falling out of their own WHERE clause.
     *
     * @param  CarbonImmutable|null  $cutover  when set, only rows at or before it move
     * @return array<string, int>
     */
    private function apply(?CarbonImmutable $cutover, int $minutes): array
    {
        if ($minutes === 0 || abs($minutes) > 1440) {
            throw new RuntimeException("Refusing to shift by an implausible offset of {$minutes} minutes.");
        }

        $boundary = $cutover?->format('Y-m-d H:i:s');
        $updated = [];

        foreach ($this->presentTables() as $table => $columns) {
            $updated[$table] = 0;
            self::assertSafeIdentifier($table);

            $bounds = $this->connection->selectOne(
                "select min(`id`) as `min_id`, max(`id`) as `max_id` from `{$table}`"
            );

            if ($bounds === null || $bounds->min_id === null) {
                continue;
            }

            foreach ($columns as $column) {
                self::assertSafeIdentifier($column);

                // $minutes is validated above and every identifier comes from a
                // class constant, so nothing interpolated here is caller-controlled.
                $statement = "update `{$table}` set `{$column}` = date_add(`{$column}`, interval "
                    .(int) $minutes.' minute) '
                    ."where `id` >= ? and `id` < ? and `{$column}` is not null"
                    .($boundary === null ? '' : " and `{$column}` <= ?");

                for ($start = (int) $bounds->min_id; $start <= (int) $bounds->max_id; $start += self::CHUNK_SIZE) {
                    $bindings = [$start, $start + self::CHUNK_SIZE];

                    if ($boundary !== null) {
                        $bindings[] = $boundary;
                    }

                    $updated[$table] += $this->connection->update($statement, $bindings);
                }
            }
        }

        return $updated;
    }

    /**
     * Identifiers are interpolated into SQL rather than bound, because MySQL
     * cannot parameterise them. They come from a class constant today, so this
     * is defence in depth against a later edit that sources them from config or
     * `information_schema`.
     */
    private static function assertSafeIdentifier(string $identifier): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $identifier) !== 1) {
            throw new RuntimeException("Refusing to interpolate unsafe SQL identifier: {$identifier}");
        }
    }
}
