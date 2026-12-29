<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\Worker;

use Magento\Framework\Exception\LocalizedException;

class RoutePlanner
{
    public const MAX_ROUTES_PER_ZONE = 1000;
    public const MAX_ZONES_PER_WORKER = 1000;
    private const DIRECT_PATHS = [
        '/static/*',
        '/media/*',
        '/pub/static/*',
        '/pub/media/*',
        '/cdn-cgi/*',
        '/health_check.php',
        '/pub/health_check.php',
        '/rest/*',
        '/soap/*',
        '/sitemap.xml',
    ];
    private const STOREFRONT_PATHS = [
        '/customer', '/customer/*',
        '/checkout', '/checkout/*',
        '/catalogsearch', '/catalogsearch/*',
        '/wishlist', '/wishlist/*',
        '/loginascustomer/*',
        '/page_cache/block/render/*',
    ];

    /**
     * @param list<string> $prefixes Storefront URL prefixes in the selected zone
     * @return list<string>
     */
    public static function defaultPatterns(array $prefixes): array
    {
        $patterns = self::DIRECT_PATHS;
        foreach ($prefixes as $prefix) {
            foreach (self::STOREFRONT_PATHS as $path) {
                $patterns[] = $prefix . $path;
            }
        }
        return $patterns;
    }

    public static function matchesZone(string $host, string $domain): bool
    {
        return $host === $domain || str_ends_with($host, '.' . $domain);
    }

    /** @return list<string> */
    public static function splitPaths(string $paths): array
    {
        $entries = array_map('trim', preg_split('/[,\r\n]+/', $paths));
        return array_values(array_unique(array_filter($entries, static fn(string $path): bool => $path !== '')));
    }

    /** Preserve old substring rules for the Worker and promote supported prefixes to edge routes. */
    public static function legacyPattern(string $path): string
    {
        return self::isValidBypassPath($path) && !str_ends_with($path, '*') ? $path . '*' : $path;
    }

    /** A wildcard may only terminate the path. Never allow the storefront catch-all. */
    public static function isValidBypassPath(string $path): bool
    {
        return preg_match('#^/(?:[a-zA-Z0-9._~/-]|%[a-fA-F0-9]{2})+\*?$#D', $path) === 1
            && !str_contains($path, '//')
            && !preg_match('#(?:^|/)\.{1,2}(?:/|\*?$)#', rawurldecode($path))
            && !preg_match('#%(?:2f|5c|0a|0d|00)#i', $path);
    }

    /**
     * @param list<string> $prefixes
     * @return array<string, string|null>
     */
    public function plan(
        string $domain,
        string $worker,
        string $adminHost,
        string $adminPath,
        bool $dedicatedAdminHost,
        string $bypassPaths,
        array $prefixes = ['']
    ): array {
        $main = [];
        $bypass = [];
        $patterns = self::defaultPatterns($prefixes);
        foreach (self::splitPaths($bypassPaths) as $path) {
            if (!self::isValidBypassPath($path)) {
                throw new LocalizedException(__('Enter a path starting with / and use * only at the end.'));
            }
            if (str_ends_with($path, '*')) {
                $patterns[] = $path;
            } else {
                // Match the entry and its descendants without excluding similarly named pages.
                $patterns[] = rtrim($path, '/');
                $patterns[] = rtrim($path, '/') . '/*';
            }
        }

        // The backend URL can use a private host outside every storefront zone.
        foreach ([$domain, '*.' . $domain] as $host) {
            $bypass[$host . $adminPath . '*'] = null;
            $main[$host . '/*'] = $worker;
            foreach ($patterns as $pattern) {
                $bypass[$host . $pattern] = null;
            }
        }
        if ($dedicatedAdminHost && self::matchesZone($adminHost, $domain)) {
            $bypass[$adminHost . '/*'] = null;
        }

        return $bypass + $main;
    }
}
