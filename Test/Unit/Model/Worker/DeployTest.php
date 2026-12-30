<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\Worker;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\CloudflareApiException;
use SR\Cloudflare\Model\CloudflareApi;
use SR\Cloudflare\Model\Worker\AdminLocation;
use SR\Cloudflare\Model\Worker\Deploy;
use SR\Cloudflare\Model\Worker\DeploymentConfiguration;
use SR\Cloudflare\Model\Worker\CacheEngine;
use SR\Cloudflare\Model\Worker\Credentials;
use SR\Cloudflare\Model\Worker\RoutePlanner;
use SR\Cloudflare\Model\Worker\Routes;
use SR\Cloudflare\Model\ZoneDirectory;

class DeployTest extends TestCase
{
    #[DataProvider('zoneSelections')]
    public function testDeploysOneWorkerToSelectedZonesAndDoesNotDuplicateRoutes(
        ?array $selection,
        array $expectedZones
    ): void {
        $workerPath = '/accounts/test/workers/scripts/magento-fpc';
        $availableZones = ['zone-a' => 'example.com', 'zone-b' => 'example.org'];
        $routes = [];
        $uploads = [];
        $settingsReads = 0;
        $observability = null;
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn($workerPath);
        $api->method('getZones')->willReturn($availableZones);
        $requests = $api->expects($expectedZones === [] ? self::never() : self::atLeastOnce())->method('request');
        $requests->willReturnCallback(
            static function (string $method, string $path, ?array $body, bool $multipart) use (
                $workerPath,
                $expectedZones,
                &$settingsReads,
                &$observability,
                &$routes,
                &$uploads
            ): array {
                if ($path === $workerPath . '/settings') {
                    self::assertSame('GET', $method);
                    $settingsReads++;
                    if ($observability === null) {
                        throw new CloudflareApiException(__('Worker not found.'), 404);
                    }
                    return ['result' => ['observability' => $observability, 'bindings' => [], 'tags' => ['external']]];
                }
                if ($path === $workerPath) {
                    self::assertSame('PUT', $method);
                    self::assertTrue($multipart);
                    self::assertArrayHasKey('FPC-worker.js', $body);
                    $metadata = json_decode($body['metadata']->data, true, 512, JSON_THROW_ON_ERROR);
                    self::assertArrayNotHasKey('tags', $metadata);
                    $bindings = array_column($metadata['bindings'], 'text', 'name');
                    self::assertSame('/runtime-only', $bindings['BYPASS_PATHS']);
                    self::assertArrayNotHasKey('ADMIN_PATH', $bindings);
                    $bypassPaths = ['/shop/control-panel*', ...RoutePlanner::defaultPatterns([''])];
                    foreach ($expectedZones as $id => $domain) {
                        foreach ([$domain, '*.' . $domain] as $host) {
                            foreach ($bypassPaths as $path) {
                                $route = $routes['/zones/' . $id . '/workers/routes'][$host . $path] ?? null;
                                self::assertNotNull($route, 'Bypass routes must exist before Worker upload.');
                                self::assertArrayNotHasKey('script', $route);
                            }
                        }
                    }
                    $uploads[] = $metadata['observability'];
                    return [];
                }
                if ($path === $workerPath . '/subdomain') {
                    self::assertSame(['enabled' => false, 'previews_enabled' => false], $body);
                    return [];
                }
                if ($method === 'DELETE') {
                    $zonePath = dirname($path);
                    $pattern = array_search(basename($path), array_column($routes[$zonePath], 'id', 'pattern'), true);
                    self::assertIsString($pattern);
                    self::assertMatchesRegularExpression('#/route-only(?:/\*)?$#', $pattern);
                    unset($routes[$zonePath][$pattern]);
                    return [];
                }
                self::assertContains($path, array_map(
                    static fn(string $id): string => '/zones/' . $id . '/workers/routes',
                    array_keys($expectedZones)
                ));
                if ($method === 'GET') {
                    return ['result' => array_values($routes[$path] ?? [])];
                }

                self::assertSame('POST', $method);
                self::assertArrayNotHasKey($body['pattern'], $routes[$path] ?? []);
                $route = ['id' => (string) (count($routes[$path] ?? []) + 1)] + $body;
                $routes[$path][$body['pattern']] = $route;
                return ['result' => $route];
            }
        );

        $config = $this->createStub(CacheConfig::class);
        $config->method('getAccountId')->willReturn('test');
        $config->method('getApiToken')->willReturn('saved-token');
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $config->method('getSelectedZoneIds')->willReturn($selection);
        $config->method('getLegacyBypassPaths')->willReturn(['/runtime-only']);
        $config->method('getWorkerRouteBypassPaths')->willReturn('/route-only', '/route-only', '');
        $config->method('getStorefrontPrefixes')->willReturn(['']);
        $state = [];
        $checks = $expectedZones === [] ? 0 : 3;
        $api->expects(self::exactly($checks))->method('verifyToken')->with();
        $credentials = $this->createMock(Credentials::class);
        $credentials->expects(self::exactly($checks))->method('checkPurge')->with($expectedZones);
        $engine = $this->createStub(CacheEngine::class);
        $engine->method('isAllowed')->willReturn(true);
        $deploy = $this->createDeployment($api, $config, $state, $credentials, $engine);
        if ($expectedZones === []) {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage($selection === []
                ? 'Select and save at least one available Cloudflare zone'
                : 'The Cloudflare token cannot access the following Zone IDs: zone-c.');
            $deploy->execute();
            return;
        }

        self::assertTrue($deploy->canDeploy());
        $result = $deploy->execute();
        self::assertSame($availableZones, $result['zones']);
        self::assertSame(array_values($expectedZones), array_keys($result['results']));
        self::assertCount(1, $uploads);
        self::assertSame([
            'enabled' => true,
            'logs' => ['enabled' => true, 'head_sampling_rate' => 1, 'invocation_logs' => true, 'persist' => true],
            'traces' => ['enabled' => false, 'head_sampling_rate' => 1, 'persist' => true],
            'issues' => ['enabled' => true],
            'redact_query_string' => false,
        ], $uploads[0]);
        $firstRoutes = $routes;
        $hash = $state['configuration_hash'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $hash);
        self::assertSame(['version'], $state['deployed_versions']);
        self::assertArrayNotHasKey('deployment_incomplete', $state);
        // The dashboard can enable Logs and Issues while leaving the top-level flag off.
        $observability = [
            'enabled' => false,
            'head_sampling_rate' => 1,
            'redact_query_string' => false,
            'logs' => ['enabled' => true, 'head_sampling_rate' => 1, 'persist' => true, 'invocation_logs' => true],
            'traces' => ['enabled' => false, 'persist' => true, 'head_sampling_rate' => 1],
            'issues' => ['enabled' => true],
        ];
        $deploy->execute();
        self::assertSame($observability, $uploads[1]);
        self::assertArrayNotHasKey('observability', $state);
        self::assertSame($hash, $state['configuration_hash']);
        self::assertCount(2, $uploads);
        self::assertSame($firstRoutes, $routes);
        self::assertArrayNotHasKey('script', $routes['/zones/zone-a/workers/routes']['example.com/shop/control-panel*']);
        foreach ($expectedZones as $id => $domain) {
            $zoneRoutes = $routes['/zones/' . $id . '/workers/routes'];
            self::assertSame('magento-fpc', $zoneRoutes['*.' . $domain . '/*']['script']);
            foreach ([$domain, '*.' . $domain] as $host) {
                self::assertArrayHasKey($host . '/route-only/*', $zoneRoutes);
                self::assertArrayNotHasKey('script', $zoneRoutes[$host . '/route-only/*']);
                self::assertArrayNotHasKey($host . '/runtime-only/*', $zoneRoutes);
            }
        }

        $observability = [
            'enabled' => false,
            'redact_query_string' => true,
            'logs' => ['enabled' => false, 'invocation_logs' => false, 'head_sampling_rate' => 0],
            'issues' => ['enabled' => false],
            'traces' => [
                'enabled' => true,
                'head_sampling_rate' => 0.25,
                'persist' => false,
                'destinations' => ['otel'],
            ],
        ];
        $deploy->execute();
        self::assertSame($observability, $uploads[2]);
        self::assertSame(3, $settingsReads);
        self::assertNotSame($hash, $state['configuration_hash']);
        foreach ($expectedZones as $id => $domain) {
            $zoneRoutes = $routes['/zones/' . $id . '/workers/routes'];
            foreach ([$domain, '*.' . $domain] as $host) {
                self::assertArrayNotHasKey($host . '/route-only', $zoneRoutes);
                self::assertArrayNotHasKey($host . '/route-only/*', $zoneRoutes);
                self::assertArrayHasKey($host . '/customer/*', $zoneRoutes);
                self::assertSame('magento-fpc', $zoneRoutes[$host . '/*']['script']);
            }
        }
    }

    public static function zoneSelections(): array
    {
        return [
            'all' => [null, ['zone-a' => 'example.com', 'zone-b' => 'example.org']],
            'subset' => [['zone-a'], ['zone-a' => 'example.com']],
            'none' => [[], []],
            'missing' => [['zone-c'], []],
        ];
    }

    #[DataProvider('unavailableSettings')]
    public function testStopsBeforeChangingRoutesWhenWorkerSettingsAreUnsafe(
        bool $managed,
        ?array $response,
        string $expectedMessage
    ): void {
        $workerPath = '/accounts/test/workers/scripts/magento-fpc';
        $state = $managed ? ['worker' => 'magento-fpc', 'routes' => [], 'configuration_hash' => 'previous'] : [];
        $before = $state;
        $config = $this->createStub(CacheConfig::class);
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn($workerPath);
        $api->method('getZones')->willReturn(['zone-a' => 'example.com']);
        $request = $api->expects(self::once())->method('request')->with('GET', $workerPath . '/settings');
        if ($response === null) {
            $request->willThrowException(new CloudflareApiException(__('Settings access denied.'), 403));
        } else {
            $request->willReturn($response);
        }
        $credentials = $this->createMock(Credentials::class);
        $credentials->expects(self::never())->method('checkPurge');
        $engine = $this->createMock(CacheEngine::class);
        $engine->expects(self::never())->method('enableCloudflare');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($expectedMessage);
        try {
            $this->createDeployment($api, $config, $state, $credentials, $engine)->execute();
        } finally {
            self::assertSame($before, $state);
        }
    }

    public static function unavailableSettings(): array
    {
        return [
            'permission denied' => [true, null, 'Settings access denied.'],
            'missing observability' => [true, ['result' => ['bindings' => []]], 'observability settings'],
            'invalid flag' => [
                true,
                ['result' => ['observability' => ['enabled' => 'false']]],
                'observability settings',
            ],
            'name collision' => [false, ['result' => ['observability' => ['enabled' => true]]], 'already exists'],
        ];
    }

    public function testStopsBeforeWritingIfAZoneWouldExceedItsRouteLimit(): void
    {
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn('/accounts/test/workers/scripts/magento-fpc');
        $api->method('getZones')->willReturn(['zone-a' => 'example.com', 'zone-b' => 'example.org']);
        $api->expects(self::exactly(3))->method('request')->willReturnCallback(
            static function (string $method, string $path): array {
                self::assertSame('GET', $method);
                if (str_ends_with($path, '/settings')) {
                    return ['result' => ['observability' => ['enabled' => false]]];
                }
                if ($path === '/zones/zone-a/workers/routes') {
                    return ['result' => []];
                }
                return ['result' => array_map(
                    static fn(int $i): array => ['id' => (string) $i, 'pattern' => 'example.org/other/' . $i],
                    range(1, RoutePlanner::MAX_ROUTES_PER_ZONE)
                )];
            }
        );
        $config = $this->createStub(CacheConfig::class);
        $config->method('getAccountId')->willReturn('test');
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $credentials = $this->createMock(Credentials::class);
        $credentials->expects(self::never())->method('checkPurge');
        $state = ['worker' => 'magento-fpc', 'routes' => []];

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('example.org. Cloudflare allows 1000');
        $this->createDeployment($api, $config, $state, $credentials)->execute();
    }

    public function testStopsUploadWhenMagentoAdminBypassCannotBeConfigured(): void
    {
        $workerPath = '/accounts/test/workers/scripts/magento-fpc';
        $routesPath = '/zones/zone-a/workers/routes';
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn($workerPath);
        $api->method('getZones')->willReturn(['zone-a' => 'example.com']);
        $requests = [];
        $api->expects(self::exactly(3))->method('request')->willReturnCallback(
            static function (string $method, string $path, ?array $body) use ($workerPath, &$requests): array {
                $requests[] = [$method, $path, $body];
                if ($path === $workerPath . '/settings') {
                    throw new CloudflareApiException(__('Worker not found.'), 404);
                }
                if ($method === 'GET') {
                    return ['result' => []];
                }
                throw new CloudflareApiException(__('Route creation failed.'), 403);
            }
        );
        $config = $this->createMock(CacheConfig::class);
        $config->method('getAccountId')->willReturn('test');
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $state = [];

        $result = $this->createDeployment($api, $config, $state)->execute();

        self::assertSame([
            ['GET', $workerPath . '/settings', null],
            ['GET', $routesPath, null],
            ['POST', $routesPath, ['pattern' => 'example.com/shop/control-panel*']],
        ], $requests);
        self::assertStringContainsString('Could not configure a bypass route in example.com.', $result['error']);
        self::assertSame([], $state['routes']);
        self::assertTrue($state['deployment_incomplete']);
        self::assertArrayNotHasKey('configuration_hash', $state);
    }

    #[DataProvider('routeCleanupCases')]
    public function testRemovesOnlyRoutesStillOwnedByMagento(
        bool $cleanupOnly,
        bool $failFirstAttempt,
        bool $hasUnmanagedBindings
    ): void {
        $workerPath = '/accounts/test/workers/scripts/magento-fpc';
        $excludedPath = '/zones/zone-b/workers/routes';
        $selectedPath = '/zones/zone-a/workers/routes';
        $owned = [
            'worker-route' => ['pattern' => 'example.org/*', 'script' => 'magento-fpc'],
            'bypass-route' => ['pattern' => 'example.org/admin*'],
            'edited-route' => ['pattern' => 'www.example.org/*', 'script' => 'magento-fpc'],
            'missing-route' => ['pattern' => 'old.example.org/*', 'script' => 'magento-fpc'],
        ];
        $routes = [
            'worker-route' => ['id' => 'worker-route'] + $owned['worker-route'],
            'bypass-route' => ['id' => 'bypass-route', 'script' => null] + $owned['bypass-route'],
            'edited-route' => ['id' => 'edited-route', 'script' => 'another-worker'] + $owned['edited-route'],
            'manual-route' => ['id' => 'manual-route', 'pattern' => 'shop.example.org/*', 'script' => 'magento-fpc'],
            'replacement-route' => ['id' => 'replacement-route'] + $owned['missing-route'],
        ];
        if (!$hasUnmanagedBindings) {
            unset($routes['manual-route'], $routes['replacement-route']);
        }
        $state = ['worker' => 'magento-fpc', 'routes' => ['zone-b' => $owned], 'configuration_hash' => 'previous'];
        $uploads = 0;
        $failDelete = $failFirstAttempt;

        $config = $this->createMock(CacheConfig::class);
        $config->method('getAccountId')->willReturn('test');
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $config->method('getSelectedZoneIds')->willReturn($cleanupOnly ? [] : ['zone-a']);
        $config->method('isZoneSelectionEmpty')->willReturn($cleanupOnly);
        $config->method('isCloudflareApplication')->willReturn(true);
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn($workerPath);
        $api->method('getZones')->willReturn(['zone-a' => 'example.com', 'zone-b' => 'example.org']);
        $api->method('request')->willReturnCallback(
            static function (string $method, string $path, ?array $body) use (
                $workerPath,
                $excludedPath,
                $selectedPath,
                &$routes,
                &$uploads,
                &$failDelete,
                $cleanupOnly
            ): array {
                if ($path === $workerPath . '/settings') {
                    self::assertFalse($cleanupOnly);
                    self::assertSame('GET', $method);
                    return ['result' => ['observability' => ['enabled' => false]]];
                }
                if ($method === 'GET') {
                    self::assertContains($path, [$selectedPath, $excludedPath]);
                    return ['result' => $path === $excludedPath ? array_values($routes) : []];
                }
                if ($method === 'DELETE') {
                    self::assertStringStartsWith($excludedPath . '/', $path);
                    $id = basename($path);
                    self::assertContains($id, ['worker-route', 'bypass-route']);
                    self::assertArrayHasKey($id, $routes);
                    if ($failDelete && $id === 'bypass-route') {
                        throw new CloudflareApiException(__('Route removal failed.'), 403);
                    }
                    unset($routes[$id]);
                    return [];
                }
                if ($path === $workerPath) {
                    self::assertSame('PUT', $method);
                    self::assertArrayNotHasKey('worker-route', $routes);
                    self::assertArrayNotHasKey('bypass-route', $routes);
                    $metadata = json_decode($body['metadata']->data, true, 512, JSON_THROW_ON_ERROR);
                    self::assertSame(['enabled' => false], $metadata['observability']);
                    $bindings = array_column($metadata['bindings'], 'text', 'name');
                    self::assertArrayNotHasKey('BYPASS_PATHS', $bindings);
                    $uploads++;
                    return [];
                }

                self::assertSame('POST', $method);
                self::assertContains($path, [$workerPath . '/subdomain', $selectedPath]);
                return ['result' => ['id' => md5($body['pattern'] ?? '')]];
            }
        );
        $engine = $this->createMock(CacheEngine::class);
        $engine->expects($cleanupOnly && !$hasUnmanagedBindings ? self::once() : self::never())->method('useVarnish');
        $deploy = $this->createDeployment($api, $config, $state, cacheEngine: $engine);

        if ($failFirstAttempt) {
            $result = $deploy->execute();
            self::assertArrayHasKey('error', $result);
            self::assertStringContainsString('Route removal failed.', $result['results']['example.org']);
            self::assertSame(0, $uploads);
            self::assertArrayNotHasKey('worker-route', $state['routes']['zone-b']);
            self::assertArrayHasKey('bypass-route', $state['routes']['zone-b']);
            self::assertTrue($state['deployment_incomplete']);
            self::assertSame('previous', $state['configuration_hash']);
            $failDelete = false;
        }

        $result = $deploy->execute();
        self::assertSame($cleanupOnly && $hasUnmanagedBindings, isset($result['error']));
        self::assertSame(
            $hasUnmanagedBindings ? ['edited-route', 'manual-route', 'replacement-route'] : ['edited-route'],
            array_keys($routes)
        );
        self::assertArrayNotHasKey('zone-b', $state['routes']);
        self::assertSame($hasUnmanagedBindings ? 'example.org' : null, $state['unmanaged_zones']['zone-b'] ?? null);
        self::assertSame($cleanupOnly ? 0 : 1, $uploads);
        self::assertSame(isset($result['error']), !empty($state['deployment_incomplete']));
        if ($cleanupOnly && !isset($result['error'])) {
            self::assertArrayNotHasKey('configuration_hash', $state);
        }
        self::assertSame(!$cleanupOnly, isset($result['results']['example.com']));
    }

    public static function routeCleanupCases(): array
    {
        return [
            'subset' => [false, false, true],
            'all deselected with manual bindings' => [true, false, true],
            'all deselected without manual bindings' => [true, false, false],
            'retry' => [false, true, true],
        ];
    }

    public function testKeepsTrackedRoutesWhenDeselectedZoneIsInaccessible(): void
    {
        $state = [
            'worker' => 'magento-fpc',
            'routes' => ['zone-b' => ['route-b' => ['pattern' => 'example.org/*', 'script' => 'magento-fpc']]],
        ];
        $originalState = $state;
        $config = $this->createMock(CacheConfig::class);
        $config->method('getAccountId')->willReturn('test');
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $config->method('getSelectedZoneIds')->willReturn(['zone-a']);
        $api = $this->createMock(CloudflareApi::class);
        $api->method('getZones')->willReturn(['zone-a' => 'example.com']);
        $api->expects(self::never())->method('request');

        $this->expectExceptionMessage('The Cloudflare token cannot access the following Zone IDs: zone-b.');
        try {
            $this->createDeployment($api, $config, $state)->execute();
        } finally {
            self::assertSame($originalState, $state);
        }
    }

    public function testRequiresRouteCleanupBeforeRedeployingADeletedWorker(): void
    {
        $state = ['worker' => 'magento-fpc', 'worker_deleted' => true];
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn('/accounts/test/workers/scripts/magento-fpc');
        $api->expects(self::never())->method('getZones');
        $api->expects(self::never())->method('request');
        $config = $this->createMock(CacheConfig::class);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Retry Delete Worker to finish removing routes');
        $this->createDeployment($api, $config, $state)->execute();
    }

    public function testDoesNotModifyCloudflareWhenSavedTokenFailsPreflight(): void
    {
        $state = [];
        $config = $this->createStub(CacheConfig::class);
        $api = $this->createMock(CloudflareApi::class);
        $api->method('getZones')->willReturn(['zone-a' => 'example.com']);
        $api->expects(self::never())->method('request');
        $api->expects(self::once())->method('verifyToken')
            ->willThrowException(new CloudflareApiException(__('Token expired.'), 401));
        $credentials = $this->createMock(Credentials::class);
        $credentials->expects(self::never())->method('checkPurge');
        $engine = $this->createMock(CacheEngine::class);
        $engine->expects(self::never())->method('enableCloudflare');

        $this->expectExceptionMessage('Token expired.');
        $this->createDeployment($api, $config, $state, $credentials, $engine)->execute();
    }

    public function testPurgeAccessFailurePreventsUploadingOrChangingRoutes(): void
    {
        $state = [];
        $config = $this->createStub(CacheConfig::class);
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $config->method('getStorefrontPrefixes')->willReturn(['']);
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn('/accounts/test/workers/scripts/magento-fpc');
        $api->method('getZones')->willReturn(['zone-a' => 'example.com']);
        $api->expects(self::once())->method('verifyToken');
        $api->method('request')->willReturnCallback(static function (string $method, string $path): array {
            if ($path === '/zones/zone-a/purge_cache') {
                self::assertSame('POST', $method);
                throw new CloudflareApiException(__('Forbidden.'), 403);
            }
            self::assertSame('GET', $method);
            if (str_ends_with($path, '/settings')) {
                throw new CloudflareApiException(__('Worker not found.'), 404);
            }
            return ['result' => []];
        });
        $engine = $this->createMock(CacheEngine::class);
        $engine->expects(self::never())->method('enableCloudflare');
        $this->expectExceptionMessage('Could not verify Cache Purge in example.com.');
        $this->createDeployment($api, $config, $state, new Credentials($config, $api), $engine)->execute();
    }

    public function testBlocksDeployWhenSelectAllLosesAccessToAnExistingZone(): void
    {
        $state = [
            'worker' => 'magento-fpc',
            'routes' => ['zone-b' => ['route-b' => ['pattern' => 'example.org/*', 'script' => 'magento-fpc']]],
        ];
        $config = $this->createMock(CacheConfig::class);
        $config->method('getSelectedZoneIds')->willReturn(null);
        $api = $this->createMock(CloudflareApi::class);
        $api->method('getZones')->willReturn(['zone-a' => 'example.com']);
        $api->expects(self::never())->method('request');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The Cloudflare token cannot access the following Zone IDs: zone-b.');
        $this->createDeployment($api, $config, $state)->execute();
    }

    #[DataProvider('initialDeploymentOutcomes')]
    public function testSwitchesOnlyAfterAllRoutesAndRollsBackAnIncompleteFirstActivation(
        bool $fail,
        bool $switchFails = false
    ): void {
        $state = [];
        $routes = [];
        $uploaded = false;
        $workerPath = '/accounts/test/workers/scripts/magento-fpc';
        $config = $this->createMock(CacheConfig::class);
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $api = $this->createMock(CloudflareApi::class);
        $api->method('workerPath')->willReturn($workerPath);
        $api->method('getZones')->willReturn(['zone-a' => 'example.com', 'zone-b' => 'example.org']);
        $api->method('request')->willReturnCallback(
            static function (string $method, string $path, ?array $body) use ($workerPath, $fail, &$routes, &$uploaded): array {
                if ($path === $workerPath . '/settings') {
                    throw new CloudflareApiException(__('Worker not found.'), 404);
                }
                if ($path === $workerPath) {
                    $uploaded = true;
                    return [];
                }
                if ($path === $workerPath . '/subdomain') {
                    return [];
                }
                if ($method === 'GET') {
                    return ['result' => array_values($routes[$path] ?? [])];
                }
                if ($method === 'DELETE') {
                    unset($routes[dirname($path)][basename($path)]);
                    return [];
                }
                if (isset($body['script'])) {
                    self::assertTrue($uploaded);
                    if ($fail && $path === '/zones/zone-b/workers/routes') {
                        throw new CloudflareApiException(__('Could not create route.'), 403);
                    }
                }
                $id = md5($body['pattern']);
                return ['result' => $routes[$path][$id] = ['id' => $id] + $body];
            }
        );
        $engine = $this->createMock(CacheEngine::class);
        $engine->expects($fail ? self::never() : self::once())->method('enableCloudflare')->willReturnCallback(
            static function () use (&$routes, $switchFails): void {
                foreach ($routes as $zoneRoutes) {
                    self::assertCount(2, array_column($zoneRoutes, 'script'));
                }
                if ($switchFails) {
                    throw new LocalizedException(__('Cache switch failed.'));
                }
            }
        );

        $result = $this->createDeployment($api, $config, $state, cacheEngine: $engine)->execute();

        $incomplete = $fail || $switchFails;
        self::assertSame($incomplete, isset($result['error']));
        self::assertSame($incomplete, !empty($state['deployment_incomplete']));
        self::assertSame(!$incomplete, isset($state['configuration_hash']));
        foreach ($routes as $zoneRoutes) {
            self::assertCount($incomplete ? 0 : 2, array_column($zoneRoutes, 'script'));
        }
    }

    public static function initialDeploymentOutcomes(): array
    {
        return ['success' => [false], 'one zone fails' => [true], 'switch fails' => [false, true]];
    }

    private function createDeployment(
        CloudflareApi $api,
        CacheConfig $config,
        array &$state,
        ?Credentials $credentials = null,
        ?CacheEngine $cacheEngine = null
    ): Deploy {
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturn('https://example.com/shop/control-panel/srcloudflare/worker/deploy/');
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->willReturnCallback(static fn(string $path): bool => $path === 'web/seo/use_rewrites');
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $flags = $this->createStub(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(static function () use (&$state): array {
            return $state;
        });
        $flags->method('saveFlag')->willReturnCallback(static function (string $key, array $data) use (&$state): bool {
            if (!str_starts_with($key, 'sr_cf_zones_')) {
                $state = $data;
            }
            return true;
        });
        $credentials ??= $this->createStub(Credentials::class);
        $api->method('getActiveDeployment')->willReturn(['versions' => ['version'], 'deployedAt' => '2026-01-01']);

        return new Deploy(
            $api,
            new ZoneDirectory($config, $api, $flags),
            $config,
            new DeploymentConfiguration(
                $config,
                new AdminLocation(
                    $url,
                    $scope,
                    $this->createStub(StoreManagerInterface::class)
                ),
                new RoutePlanner(),
                new Json()
            ),
            new Routes($api, $flags),
            $lock,
            $flags,
            new Json(),
            $credentials,
            $cacheEngine ?? $this->createStub(CacheEngine::class)
        );
    }
}
