<?php

declare(strict_types=1);

use App\Support\ShopifyStoreDomain;

it('normalizes the forms merchants paste into a myshopify domain', function (string $input): void {
    $domain = ShopifyStoreDomain::fromInput($input);

    expect($domain)->not->toBeNull()
        ->and($domain?->domain)->toBe('acme-oauth.myshopify.com')
        ->and($domain?->storeSlug)->toBe('acme-oauth');
})->with([
    'bare slug' => ['acme-oauth'],
    'uppercase slug with spaces' => ['  Acme-OAuth  '],
    'myshopify domain' => ['acme-oauth.myshopify.com'],
    'https url with trailing slash' => ['https://acme-oauth.myshopify.com/'],
    'url with admin path' => ['acme-oauth.myshopify.com/admin/apps'],
    'trailing dot' => ['acme-oauth.myshopify.com.'],
    'admin url' => ['https://admin.shopify.com/store/acme-oauth/apps/product-analytics-19/app'],
    'admin url without scheme' => ['admin.shopify.com/store/acme-oauth'],
]);

it('rejects input that is not a Shopify store identifier', function (string $input): void {
    expect(ShopifyStoreDomain::fromInput($input))->toBeNull();
})->with([
    'empty' => [''],
    'custom domain' => ['shop.example.com'],
    'look-alike domain' => ['acme.myshopify.com.evil.example'],
    'leading hyphen' => ['-acme.myshopify.com'],
    'space inside' => ['acme oauth'],
    'underscore' => ['acme_oauth'],
    'admin url without store' => ['https://admin.shopify.com/apps/x'],
    'too long' => [str_repeat('a', 64)],
    'credentials in url' => ['https://user:pass@acme.myshopify.com'],
]);
