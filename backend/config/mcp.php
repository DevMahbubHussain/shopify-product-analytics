<?php

declare(strict_types=1);

$csv = static fn (string $value): array => array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== ''));

return [
    /*
    |--------------------------------------------------------------------------
    | MCP Server Enablement (Emergency Kill Switch)
    |--------------------------------------------------------------------------
    |
    | When disabled, all incoming MCP requests will be rejected immediately
    | with a 503 Service Unavailable response before processing.
    |
    */
    'enabled' => (bool) env('MCP_ENABLED', true),

    /*
    | Canonical MCP resource URI (RFC 8707 audience). Never derived from the request Host header.
    */
    'public_url' => rtrim((string) env('MCP_PUBLIC_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/mcp'), '/'),

    /*
    | RFC 8414 issuer. Null falls back to url('/') inside laravel/mcp.
    */
    'authorization_server' => env('MCP_AUTHORIZATION_SERVER') ?: null,

    /*
    | Redirect URI prefixes accepted by dynamic client registration. Empty denies all; "*" allows any host.
    */
    'redirect_domains' => $csv((string) env('MCP_OAUTH_REDIRECT_DOMAINS', '')),

    /*
    | Private-use URI schemes (RFC 8252) accepted for native client redirects.
    */
    'custom_schemes' => $csv((string) env('MCP_OAUTH_CUSTOM_SCHEMES', '')),

    /*
    | Shopify app handle used to build the embedded Admin approval URL.
    */
    'shopify_app_handle' => env('SHOPIFY_APP_HANDLE') ?: null,
];
