<?php

declare(strict_types=1);

namespace App\Support;

final readonly class ShopifyStoreDomain
{
    private const string SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,62}$/';

    private const string MYSHOPIFY_SUFFIX = '.myshopify.com';

    private function __construct(public string $storeSlug, public string $domain) {}

    /**
     * Accepts a store slug, a myshopify domain or URL, or a pasted admin.shopify.com/store/{slug} URL.
     */
    public static function fromInput(string $input): ?self
    {
        $value = strtolower(trim($input));

        if ($value === '') {
            return null;
        }

        $parts = parse_url(str_contains($value, '://') ? $value : 'https://'.$value);

        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || ! isset($parts['host'])) {
            return null;
        }

        $slug = self::slugFrom(rtrim($parts['host'], '.'), $parts['path'] ?? '');

        return $slug !== null && preg_match(self::SLUG_PATTERN, $slug) === 1
            ? new self($slug, $slug.self::MYSHOPIFY_SUFFIX)
            : null;
    }

    private static function slugFrom(string $host, string $path): ?string
    {
        if ($host === 'admin.shopify.com') {
            return preg_match('#^/store/([^/]+)#', $path, $matches) === 1 ? $matches[1] : null;
        }

        if (str_ends_with($host, self::MYSHOPIFY_SUFFIX)) {
            return substr($host, 0, -strlen(self::MYSHOPIFY_SUFFIX));
        }

        return str_contains($host, '.') ? null : $host;
    }
}
