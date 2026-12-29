<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\Worker;

use Magento\Framework\App\Cache\StateInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\Worker\RoutePlanner;

class RoutePlannerTest extends TestCase
{
    #[DataProvider('storedBypassPaths')]
    public function testBuildsWorkerAndBypassRoutesForApexAndSubdomains(string $storedPaths): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['srcloudflare/worker_routes/bypass_paths', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, $storedPaths],
            ['srcloudflare/worker/bypass_paths', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, "/runtime\n/cache"],
        ]);
        $config = new CacheConfig(
            $scopeConfig,
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(StateInterface::class)
        );
        $routes = (new RoutePlanner())->plan(
            'example.com',
            'magento-fpc',
            'private.test',
            '/shop/control-panel',
            false,
            $config->getWorkerRouteBypassPaths()
        );

        self::assertSame(['/runtime', '/cache'], $config->getLegacyBypassPaths());
        self::assertSame('magento-fpc', $routes['example.com/*']);
        self::assertSame('magento-fpc', $routes['*.example.com/*']);
        self::assertArrayHasKey('example.com/shop/control-panel*', $routes);
        self::assertNull($routes['example.com/shop/control-panel*']);
        $expectedPatterns = [
            '/static/*', '/media/*', '/pub/static/*', '/pub/media/*', '/cdn-cgi/*', '/rest/*', '/api/*', '/feeds/*',
            '/shop/control-panel*', '/runtime*', '/cache*', '/api', '/feeds',
            '/health_check.php', '/pub/health_check.php', '/soap/*', '/sitemap.xml',
            '/customer', '/customer/*', '/checkout', '/checkout/*', '/catalogsearch', '/catalogsearch/*',
            '/wishlist', '/wishlist/*', '/loginascustomer/*', '/page_cache/block/render/*',
        ];
        self::assertCount(2 * (count($expectedPatterns) + 1), $routes);
        foreach (['example.com', '*.example.com'] as $host) {
            foreach ($expectedPatterns as $pattern) {
                self::assertArrayHasKey($host . $pattern, $routes);
                self::assertNull($routes[$host . $pattern]);
            }
        }
        self::assertArrayNotHasKey('*.example.com/customer*', $routes);
        self::assertArrayNotHasKey('example.com/index.php/customer/*', $routes);
        self::assertArrayNotHasKey('example.com/shop/index.php/control-panel*', $routes);
        self::assertArrayNotHasKey('example.com/graphql*', $routes);
    }

    public static function storedBypassPaths(): array
    {
        return [
            'existing comma-separated paths' => ['/api,/feeds'],
            'paths on separate lines' => ["/api\r\n/feeds"],
        ];
    }

    public function testPrefixesFollowStoreSettingsInEachZoneWithoutAddingBothForms(): void
    {
        $clean = $this->createStub(Store::class);
        $clean->method('getBaseUrl')->willReturn('https://www.example.org/shop/');
        $clean->method('getConfig')->willReturn('1');
        $clean->method('isUseStoreInUrl')->willReturn(true);
        $clean->method('getCode')->willReturn('en');
        $index = $this->createStub(Store::class);
        $index->method('getBaseUrl')->willReturn('https://example.com/');
        $index->method('getConfig')->willReturn('0');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$clean, $index]);
        $config = new CacheConfig(
            $this->createStub(ScopeConfigInterface::class),
            $stores,
            $this->createStub(StateInterface::class)
        );
        self::assertSame(['/shop/en'], $config->getStorefrontPrefixes('example.org'));
        self::assertSame(['/index.php'], $config->getStorefrontPrefixes('example.com'));
        $storefrontPaths = [
            '/customer/*', '/checkout/*', '/catalogsearch/*', '/wishlist', '/wishlist/*',
            '/loginascustomer/*', '/page_cache/block/render/*',
        ];
        foreach (['example.com' => '/index.php', 'example.org' => '/shop/en'] as $domain => $prefix) {
            $plan = (new RoutePlanner())->plan(
                $domain, 'magento-fpc', 'private.test', '/index.php/admin', false, '/feeds',
                $config->getStorefrontPrefixes($domain)
            );
            foreach ([$domain, '*.' . $domain] as $host) {
                self::assertArrayHasKey($host . '/index.php/admin*', $plan);
                self::assertArrayNotHasKey($host . '/admin*', $plan);
                foreach ($storefrontPaths as $path) {
                    self::assertArrayHasKey($host . $prefix . $path, $plan);
                    self::assertArrayNotHasKey($host . $path, $plan);
                }
                foreach (['/feeds/*', '/media/*', '/rest/*', '/soap/*', '/sitemap.xml'] as $path) {
                    self::assertArrayHasKey($host . $path, $plan);
                    self::assertArrayNotHasKey($host . $prefix . $path, $plan);
                }
            }
        }
    }

    public function testBypassesDedicatedAdminHostnameOnlyInItsZone(): void
    {
        $planner = new RoutePlanner();
        $routes = $planner->plan('example.com', 'magento-fpc', 'admin.example.com', '/control', true, '');
        self::assertArrayHasKey('admin.example.com/*', $routes);
        self::assertNull($routes['admin.example.com/*']);
        self::assertArrayNotHasKey(
            'admin.example.com/*',
            $planner->plan('example.org', 'magento-fpc', 'admin.example.com', '/control', true, '')
        );
    }

    public function testExplicitWildcardsAreNotExpandedOrAppendedTwice(): void
    {
        $plan = (new RoutePlanner())->plan(
            'example.com', 'magento-fpc', 'private.test', '/admin', false, '/feeds/*,/feed*,/checkout,/customer/'
        );
        foreach (['example.com', '*.example.com'] as $host) {
            self::assertArrayHasKey($host . '/feeds/*', $plan);
            self::assertArrayHasKey($host . '/feed*', $plan);
            self::assertArrayNotHasKey($host . '/feeds', $plan);
            self::assertArrayNotHasKey($host . '/feed*/*', $plan);
        }
        self::assertCount(2 * (count(RoutePlanner::defaultPatterns([''])) + 4), $plan);
    }

    public function testRejectsInvalidPersistedPathsBeforeDeployment(): void
    {
        $this->expectException(LocalizedException::class);
        (new RoutePlanner())->plan('example.com', 'magento-fpc', 'example.com', '/admin', false, '/feeds/*.xml');
    }
}
