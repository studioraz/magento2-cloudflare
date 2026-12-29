<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\Worker;

use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\Worker\AdminLocation;
use SR\Cloudflare\Model\Worker\DeploymentConfiguration;
use SR\Cloudflare\Model\Worker\RoutePlanner;

class DeploymentConfigurationTest extends TestCase
{
    private const ZONES = ['a' => 'example.com', 'b' => 'example.org'];

    #[DataProvider('changes')]
    public function testEffectiveInputsChangeTheHash(array $changes): void
    {
        $baseline = $this->build();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $baseline['hash']);
        self::assertNotSame($baseline['hash'], $this->build(...$changes)['hash']);
    }

    public static function changes(): array
    {
        return [
            'debug' => [['debug' => true]],
            'cache 404' => [['cache404' => false]],
            'global FPC TTL' => [['ttl' => 100]],
            'runtime bypass' => [['paths' => '/one']],
            'route bypass' => [['routes' => '/three']],
            'selected zones' => [['zones' => ['a' => 'example.com']]],
            'zone identity' => [['zones' => ['a' => 'example.com', 'c' => 'example.org']]],
            'admin route' => [['admin' => '/changed']],
            'worker name' => [['name' => 'other']],
        ];
    }

    public function testEquivalentSettingsAndDifferentZoneOrderMatch(): void
    {
        $snapshot = $this->build();
        $reordered = $this->build(
            paths: ' /two, /one, /two, ,',
            routes: '/feed/,/api,/feed',
            zones: array_reverse(self::ZONES, true)
        );
        self::assertSame($snapshot['hash'], $reordered['hash']);
        self::assertSame([
            'DEBUG' => 'false',
            'DEFAULT_TTL' => '86400',
            'CACHE_404' => 'true',
            'BYPASS_PATHS' => '/one,/two',
        ], $reordered['bindings']);
        self::assertSame(file_get_contents(dirname(__DIR__, 4) . '/CFWorker/FPC-worker.js'), $snapshot['script']);
    }

    public function testOnlyEffectiveUrlChangesRequireRedeployment(): void
    {
        $baseline = $this->build(admin: '/shop/admin');
        $updated = $this->build(routes: '/api/,/feed,/customer,/checkout/*', admin: '/shop/admin');
        self::assertSame($baseline['hash'], $updated['hash']);
        self::assertSame($baseline['plans'], $updated['plans']);
        self::assertNotSame($baseline['hash'], $this->build(admin: '/shop/admin', prefixes: ['/index.php'])['hash']);
    }

    public function testRejectsTooManyZonesBeforeBuildingRoutes(): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $this->expectExceptionMessage('up to 1000 zones');
        $this->build(zones: array_fill(0, 1001, 'example.org'));
    }

    private function build(
        bool $debug = false,
        bool $cache404 = true,
        int $ttl = 86400,
        string $paths = '/one,/two',
        string $routes = '/api,/feed',
        array $zones = self::ZONES,
        string $admin = '/admin',
        string $name = 'magento-fpc',
        array $prefixes = ['']
    ): array {
        $config = $this->createMock(CacheConfig::class);
        $config->method('getWorkerName')->willReturn($name);
        $config->method('getWorkerDebug')->willReturn($debug);
        $config->method('is404CacheEnabled')->willReturn($cache404);
        $config->method('getWorkerTtl')->willReturn($ttl);
        $config->method('getLegacyBypassPaths')->willReturn(RoutePlanner::splitPaths($paths));
        $config->method('getWorkerRouteBypassPaths')->willReturn($routes);
        $config->method('getStorefrontPrefixes')->willReturn($prefixes);
        $config->expects(self::never())->method('getApiToken');
        $config->expects(self::never())->method('isDebugEnabled');
        $location = $this->createStub(AdminLocation::class);
        $location->method('resolve')->willReturn(['example.com', $admin, false]);

        return (new DeploymentConfiguration($config, $location, new RoutePlanner(), new Json()))->build($zones);
    }
}
