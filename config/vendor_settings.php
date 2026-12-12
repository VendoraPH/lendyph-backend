<?php

/*
|--------------------------------------------------------------------------
| Vendora Settings Link (notes/vendora-crm/settings-contracts.md §2)
|--------------------------------------------------------------------------
|
| `VENDOR_SETTINGS_ENABLED`, off by default: the code switch. While it is off
| the settings channel (`/api/vendor-settings/v1/*`) and Settings → Vendora
| Link → Settings Link (`/api/settings/vendor-settings*`) answer 404, as an
| unknown address would. With it on, the channel still answers 404 until the
| site's Super Admin turns the site's own switch on.
|
| The site's host in the channel's answers is the usage feed's
| (`VENDOR_USAGE_SITE_HOST`, else APP_URL's host without a leading `api.`).
*/

return [
    'enabled' => filter_var(env('VENDOR_SETTINGS_ENABLED', false), FILTER_VALIDATE_BOOL),
];
