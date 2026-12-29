<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Plugin;

use Magento\Cms\Controller\Noroute\Index;
use Magento\Customer\Model\Context as CustomerContext;
use Magento\Framework\App\Http\Context;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Result\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Plugin\CacheNotFoundPage;

class CacheNotFoundPageTest extends TestCase
{
    #[DataProvider('requests')]
    public function testOnlyPublicCmsPagesReceiveTheGlobalTtl(array $options, bool $public): void
    {
        $config = $this->createStub(CacheConfig::class);
        $config->method('isCloudflareApplication')->willReturn($options['cloudflare'] ?? true);
        $config->method('isPageCacheEnabled')->willReturn($options['fpc'] ?? true);
        $config->method('is404CacheEnabled')->willReturn($options['enabled'] ?? true);
        $config->method('getWorkerTtl')->willReturn($options['ttl'] ?? 720);
        $context = $this->createStub(Context::class);
        $context->method('getValue')->willReturnMap([[CustomerContext::CONTEXT_AUTH, $options['customer'] ?? false]]);
        $maintenanceMode = $this->createStub(MaintenanceMode::class);
        $maintenanceMode->method('isOn')->willReturn($options['maintenance'] ?? false);
        $request = $this->createStub(Http::class);
        $request->method('isGet')->willReturn(($options['method'] ?? 'GET') === 'GET');
        $request->method('isHead')->willReturn(($options['method'] ?? 'GET') === 'HEAD');
        $request->method('isAjax')->willReturn($options['ajax'] ?? false);
        $request->method('getHeader')->willReturn($options['auth'] ?? false);
        $controller = $this->createStub(Index::class);
        $controller->method('getRequest')->willReturn($request);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('isCacheable')->willReturn($options['cacheable'] ?? true);
        $page = $this->createMock(Page::class);
        $page->method('getLayout')->willReturn($layout);
        $page->expects($public ? self::once() : self::never())->method('setHeader')
            ->with('Cache-Control', 'public, max-age=0, s-maxage=720', true);

        $plugin = new CacheNotFoundPage($config, $context, $maintenanceMode);
        self::assertSame($page, $plugin->afterExecute($controller, $page));
    }

    public static function requests(): array
    {
        return [
            'guest' => [[], true],
            'head' => [['method' => 'HEAD'], true],
            'another engine' => [['cloudflare' => false], false],
            'disabled FPC' => [['fpc' => false], false],
            'disabled 404 caching' => [['enabled' => false], false],
            'maintenance mode' => [['maintenance' => true], false],
            'zero TTL' => [['ttl' => 0], false],
            'non-cacheable layout' => [['cacheable' => false], false],
            'customer' => [['customer' => true], false],
            'authorization' => [['auth' => 'Bearer test'], false],
            'ajax' => [['ajax' => true], false],
            'post' => [['method' => 'POST'], false],
        ];
    }

    public function testMissingCmsPageLeavesTheFallbackForwardUntouched(): void
    {
        $forward = $this->createMock(Forward::class);
        $forward->expects(self::never())->method('setHeader');
        $plugin = new CacheNotFoundPage(
            $this->createStub(CacheConfig::class),
            $this->createStub(Context::class),
            $this->createStub(MaintenanceMode::class)
        );
        self::assertSame($forward, $plugin->afterExecute($this->createStub(Index::class), $forward));
    }
}
