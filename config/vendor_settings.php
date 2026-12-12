<?php

/*
|--------------------------------------------------------------------------
| Vendora Settings Link (notes/vendora-crm/settings-contracts.md §8)
|--------------------------------------------------------------------------
|
| Vendora CRM reads and changes this site's settings through
| `/api/vendor-settings/v1/settings`, signing every request with its own
| Ed25519 key. Nothing is set up on the site itself.
|
| `VENDOR_SETTINGS_ENABLED`, off by default: the code switch.
|
| `VENDOR_CRM_PUBLIC_KEYS`: the CRM keys this deploy trusts, a comma list of
| `keyid:base64(32-byte public key)`, so a new key can be added before the
| old one goes. Public, not secret. A staging deploy lists only the CRM
| staging key and a production deploy only the production key.
|
| While the switch is off, no key is listed, or the site has no host, the
| channel answers 404, as an unknown address would. The host each request
| must name is the usage feed's (`VENDOR_USAGE_SITE_HOST`, else APP_URL's host
| without a leading `api.`).
*/

return [
    'enabled' => filter_var(env('VENDOR_SETTINGS_ENABLED', false), FILTER_VALIDATE_BOOL),
    'public_keys' => env('VENDOR_CRM_PUBLIC_KEYS'),
];
