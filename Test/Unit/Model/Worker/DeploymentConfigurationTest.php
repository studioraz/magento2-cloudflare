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
            'global FPC TTL' => [['ttl' => 100]],
            'hit for pass TTL' => [['hfp' => 0]],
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
            'HFP_TTL' => '120',
            'BYPASS_PATHS' => '/one,/two',
        ], $reordered['bindings']);
        self::assertSame(file_get_contents(dirname(__DIR__, 4) . '/CFWorker/FPC-worker.js'), $snapshot['script']);
    }

    private function build(
        bool $debug = false,
        int $ttl = 86400,
        int $hfp = 120,
        string $paths = '/one,/two',
        string $routes = '/api,/feed',
        array $zones = self::ZONES,
        string $admin = '/admin',
        string $name = 'magento-fpc'
    ): array {
        $config = $this->createMock(CacheConfig::class);
        $config->method('getWorkerName')->willReturn($name);
        $config->method('getWorkerDebug')->willReturn($debug);
        $config->method('getWorkerTtl')->willReturn($ttl);
        $config->method('getWorkerHfpTtl')->willReturn($hfp);
        $config->method('getWorkerBypassPaths')->willReturn($paths);
        $config->method('getWorkerRouteBypassPaths')->willReturn($routes);
        $config->expects(self::never())->method('getApiToken');
        $config->expects(self::never())->method('isDebugEnabled');
        $location = $this->createMock(AdminLocation::class);
        $location->method('resolve')->willReturn(['example.com', $admin, false]);

        return (new DeploymentConfiguration($config, $location, new RoutePlanner(), new Json()))->build($zones);
    }
}
