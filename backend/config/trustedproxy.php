<?php

declare(strict_types=1);

return [
    /*
    | Proxies whose X-Forwarded-* headers are trusted: "*" for any (local tunnels only), or a comma-separated list of addresses.
    | Unset or empty trusts none, so request scheme and host are taken as received.
    */
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
