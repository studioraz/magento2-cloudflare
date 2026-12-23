<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\Worker;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Model\Worker\AdminLocation;
use SR\Cloudflare\Model\Worker\RoutePlanner;

class AdminLocationTest extends TestCase
{
    #[DataProvider('adminHosts')]
    public function testUsesTheConfiguredAdminPrefixOrDedicatedHostname(
        bool $customUrl,
        string $storeHost,
        bool $dedicated
    ): void {
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::once())->method('getUrl')
            ->with('srcloudflare/worker/deploy', ['_nosecret' => true])
            ->willReturn('https://ADMIN.example.com/shop/control-panel/srcloudflare/worker/deploy/?fixture=1');
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->willReturnCallback(
            static fn(string $path): bool => $path === Store::XML_PATH_USE_REWRITES || $customUrl
        );
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://' . $storeHost . '/');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$store]);

        $location = (new AdminLocation($url, $scope, $stores))->resolve();

        self::assertSame(['admin.example.com', '/shop/control-panel', $dedicated], $location);
        $plan = (new RoutePlanner())->plan('example.com', 'magento-fpc', ...$location, bypassPaths: '');
        self::assertArrayHasKey('example.com/shop/control-panel*', $plan);
        self::assertArrayHasKey('*.example.com/shop/control-panel*', $plan);
        self::assertSame($dedicated, array_key_exists('admin.example.com/*', $plan));
    }

    public static function adminHosts(): array
    {
        return [
            'default backend URL' => [false, 'shop.example.com', false],
            'custom URL on a storefront host' => [true, 'admin.example.com', false],
            'dedicated custom hostname' => [true, 'shop.example.com', true],
        ];
    }

    public function testDisabledRewritesUseTheSameSingleAdminPathInCliAndWeb(): void
    {
        foreach (['/shop/control', '/shop/index.php/control'] as $path) {
            $url = $this->createStub(UrlInterface::class);
            $url->method('getUrl')->willReturn('https://private.test' . $path . '/srcloudflare/worker/deploy/');
            $location = new AdminLocation(
                $url,
                $this->createStub(ScopeConfigInterface::class),
                $this->createStub(StoreManagerInterface::class)
            );
            self::assertSame(['private.test', '/shop/index.php/control', false], $location->resolve());
        }
    }

    public function testRejectsAnAdminUrlWithoutABackendPath(): void
    {
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturn('https://example.com/srcloudflare/worker/deploy');
        $location = new AdminLocation(
            $url,
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(StoreManagerInterface::class)
        );

        $this->expectException(LocalizedException::class);
        $location->resolve();
    }
}
