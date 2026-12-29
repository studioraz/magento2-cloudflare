<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Plugin;

use Magento\Framework\App\Response\Http;
use Magento\Framework\Controller\ResultInterface;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Plugin\AddCacheTagHeader;

class AddCacheTagHeaderTest extends TestCase
{
    private Http $response;
    private AddCacheTagHeader $plugin;

    protected function setUp(): void
    {
        // Exercise the real header collection without bootstrapping a Magento session.
        $this->response = (new \ReflectionClass(Http::class))->newInstanceWithoutConstructor();

        $config = $this->createStub(CacheConfig::class);
        $config->method('isCloudflareApplication')->willReturn(true);
        $config->method('getSiteTag')->willReturn('example_test');
        $this->plugin = new AddCacheTagHeader($config);
    }

    public function testDirectResponseReceivesTagsWithoutChangingContentOrCachePolicy(): void
    {
        $this->response->setHeader('X-Magento-Tags', 'cat_p_42,cat_p');
        $this->response->setHeader('Cache-Control', 'public, s-maxage=60');
        $this->response->setHeader('Content-Type', 'application/json');
        $this->response->setBody('{"success":true}');

        $this->plugin->beforeSendResponse($this->response);

        self::assertSame('example_test,cat_p_42,cat_p', $this->response->getHeader('Cache-Tag')->getFieldValue());
        self::assertSame('public, s-maxage=60', $this->response->getHeader('Cache-Control')->getFieldValue());
        self::assertSame('application/json', $this->response->getHeader('Content-Type')->getFieldValue());
        self::assertSame('{"success":true}', $this->response->getBody());
    }

    public function testGraphQlExposesPublicResolverTagsAndLeavesTheCacheIdIntact(): void
    {
        $config = $this->createStub(CacheConfig::class);
        $config->method('isCloudflareApplication')->willReturn(true);
        $config->method('isPageCacheEnabled')->willReturn(true);
        $config->method('getSiteTag')->willReturn('example_test');
        $this->response->setHeader('X-Magento-Tags', 'cat_p,cat_p_42');
        $this->response->setHeader('Cache-Control', 'max-age=600, public, s-maxage=600');
        $this->response->setHeader('X-Magento-Cache-Id', 'customer-group');

        (new AddCacheTagHeader($config, requirePublicTags: true))->beforeSendResponse($this->response);

        self::assertSame('1', $this->response->getHeader('X-SR-Cloudflare-FPC')->getFieldValue());
        self::assertSame('example_test,cat_p,cat_p_42', $this->response->getHeader('Cache-Tag')->getFieldValue());
        self::assertSame('customer-group', $this->response->getHeader('X-Magento-Cache-Id')->getFieldValue());
    }

    public function testGraphQlRequiresBothPublicCacheControlAndResolverTags(): void
    {
        $config = $this->createStub(CacheConfig::class);
        $config->method('isCloudflareApplication')->willReturn(true);
        $config->method('isPageCacheEnabled')->willReturn(true);
        $plugin = new AddCacheTagHeader($config, requirePublicTags: true);

        foreach ([
            ['public, max-age=600', null],
            [null, 'cat_p_42'],
            ['private, max-age=600', 'cat_p_42'],
            ['no-store, no-cache, max-age=0', 'cat_p_42'],
        ] as [$control, $tags]) {
            $this->response->clearHeaders();
            if ($control !== null) {
                $this->response->setHeader('Cache-Control', $control);
            }
            if ($tags !== null) {
                $this->response->setHeader('X-Magento-Tags', $tags);
            }
            $plugin->beforeSendResponse($this->response);
            self::assertFalse($this->response->getHeader('X-SR-Cloudflare-FPC'));
            self::assertFalse($this->response->getHeader('Cache-Tag'));
        }
    }

    public function testFinalHookIncludesLateTagsWithoutDuplicatingTheHeader(): void
    {
        $result = $this->createStub(ResultInterface::class);
        $this->response->setHeader('X-Magento-Tags', 'cat_p_42');
        self::assertSame($result, $this->plugin->afterRenderResult($result, $result, $this->response));

        $this->response->setHeader('X-Magento-Tags', 'cat_p_42,cat_p_43', true);
        $this->plugin->beforeSendResponse($this->response);
        $this->plugin->beforeSendResponse($this->response);

        self::assertSame('example_test,cat_p_42,cat_p_43', $this->response->getHeader('Cache-Tag')->getFieldValue());
        $cacheTagHeaders = [];
        foreach ($this->response->getHeaders() as $header) {
            if (strcasecmp($header->getFieldName(), 'Cache-Tag') === 0) {
                $cacheTagHeaders[] = $header;
            }
        }
        self::assertCount(1, $cacheTagHeaders);
    }

    public function testFinalHookPreservesEarlierTagsWhenMagentoTagsWereRemoved(): void
    {
        $result = $this->createStub(ResultInterface::class);
        $this->response->setHeader('X-Magento-Tags', 'cat_p_42');
        $this->plugin->afterRenderResult($result, $result, $this->response);
        $this->response->clearHeader('X-Magento-Tags');

        $this->plugin->beforeSendResponse($this->response);

        self::assertSame('example_test,cat_p_42', $this->response->getHeader('Cache-Tag')->getFieldValue());
    }

    public function testFinalHookDoesNotAddTagsForOtherCachingApplications(): void
    {
        $config = $this->createMock(CacheConfig::class);
        $config->method('isCloudflareApplication')->willReturn(false);
        $config->expects(self::never())->method('getSiteTag');
        $this->response->setHeader('X-Magento-Tags', 'cat_p_42');

        (new AddCacheTagHeader($config))->beforeSendResponse($this->response);

        self::assertFalse($this->response->getHeader('Cache-Tag'));
    }
}
