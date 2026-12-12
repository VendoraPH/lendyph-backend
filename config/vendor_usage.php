<?php

/*
|--------------------------------------------------------------------------
| Vendora Billing Link (CRM sales wave S4, notes/vendora-crm/s4-plan.md)
|--------------------------------------------------------------------------
|
| `VENDOR_USAGE_ENABLED`, off by default: the code switch. While it is off the
| usage feed (`/api/vendor-usage/v1/*`) answers 404, as an unknown address
| would. With it on, the feed still answers 404 until Vendora CRM turns the
| site's own feed on (`feature.billing_feed`, Vendora Settings Link §8).
|
| `VENDOR_USAGE_SITE_HOST` is this site's own address as Vendora's CRM knows
| it (mcc.lendyph.com): it names the site in the feed and in the signed CSV,
| and it is the host every signed settings request must name (Vendora
| Settings Link §8). Left empty, it is APP_URL's host without a leading `api.`.
|
| `VENDOR_USAGE_FEED_URL` is the feed's address, for a site whose API isn't
| `https://api.<site host>`. Left empty, it is
| `https://api.<site host>/api/vendor-usage/v1`.
|
| The site's HMAC secret and signing key are stored encrypted under APP_KEY.
| Rotating APP_KEY needs the old key in APP_PREVIOUS_KEYS, or they can't be
| read again: the feed's refs and the CSV's signatures would then change.
*/

return [
    'enabled' => filter_var(env('VENDOR_USAGE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'site_host' => env('VENDOR_USAGE_SITE_HOST'),
    'feed_url' => env('VENDOR_USAGE_FEED_URL'),
];
