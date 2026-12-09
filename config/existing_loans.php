<?php

/*
|--------------------------------------------------------------------------
| Existing Loans Registration (notes/existing-loans/plan.md)
|--------------------------------------------------------------------------
|
| `EXISTING_LOANS_ENABLED`, off by default: while it is off every
| `/existing-loans/registrations` route answers 404, as an unknown address
| would. On for the staging APIs only, through a switch PR. The Add Existing
| Loan quick entry (`/existing-loans`, `/existing-loans/preview`) is not
| behind it.
|
| `EXISTING_LOAN_REGISTRATION_FEE` is the per-site LIST amount of the
| registration charge, in pesos, shown at step 7 and carried on each billable
| event (plan §4, D6). Vendora's CRM applies each subscriber's contract; Lendy
| never computes an invoice. `0.00` means no registration charge applies to
| this site.
*/

return [
    'enabled' => filter_var(env('EXISTING_LOANS_ENABLED', false), FILTER_VALIDATE_BOOL),
    'registration_fee' => (string) env('EXISTING_LOAN_REGISTRATION_FEE', '20.00'),
];
