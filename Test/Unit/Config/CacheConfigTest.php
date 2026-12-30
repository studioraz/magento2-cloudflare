<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Config;

use Magento\Framework\App\Cache\StateInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;

class CacheConfigTest extends TestCase
{
    public function testCacheDebugUsesDefaultConfigForAllLoggersAndRemainsIndependentOfWorkerDebug(): void
    {
        $config = $this->createConfig(['srcloudflare/cache/debug' => '1', 'srcloudflare/worker/debug' => '0']);
        self::assertTrue($config->isDebugEnabled());
        self::assertSame('1', $config->getValue('debug'));
        self::assertSame('1', $config->getValue('debug', 'cache', 2));
        self::assertFalse($config->getWorkerDebug());
        self::assertFalse($this->createConfig(['srcloudflare/cache/debug' => '0'])->isDebugEnabled());
    }

    public function testNotFoundCachingDefaultsToYesAndCanBeDisabledGlobally(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $default = (string) $xml->default->srcloudflare->worker->enable_404_cache;
        $path = 'srcloudflare/worker/enable_404_cache';
        self::assertSame('1', $default);
        self::assertTrue($this->createConfig([$path => $default])->is404CacheEnabled());
        self::assertFalse($this->createConfig([$path => '0'])->is404CacheEnabled());
    }

    public function testCloudflareUsesApplicationId888AndLeavesId3Available(): void
    {
        $cloudflare = $this->createConfig([PageCacheConfig::XML_PAGECACHE_TYPE => '888']);
        $otherProvider = $this->createConfig([PageCacheConfig::XML_PAGECACHE_TYPE => '3']);

        self::assertTrue($cloudflare->isCloudflareApplication());
        self::assertFalse($otherProvider->isCloudflareApplication());
    }

    public function testPurgeDefaultsMatchTheGlobalConfigurationAndFallbacks(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $defaults = $xml->default->srcloudflare->cache;
        self::assertSame('5', (string) $defaults->purge_requests_per_second);
        self::assertSame('25', (string) $defaults->purge_bucket_size);
        self::assertSame('100', (string) $defaults->purge_batch_size);
        self::assertSame('10', (string) $defaults->purge_max_attempts);

        $config = $this->createConfig([]);
        self::assertSame(5.0, $config->getPurgeRequestsPerSecond());
        self::assertSame(25, $config->getPurgeBucketSize());
        self::assertSame(100, $config->getPurgeBatchSize());
        self::assertSame(10, $config->getPurgeMaxAttempts());
    }

    public function testSavedLimitsOverrideDefaultsAndBatchesStayWithinTheProviderLimit(): void
    {
        $config = $this->createConfig([
            'srcloudflare/cache/purge_requests_per_second' => '4',
            'srcloudflare/cache/purge_bucket_size' => '20',
            'srcloudflare/cache/purge_batch_size' => '101',
            'srcloudflare/cache/purge_max_attempts' => '7',
        ]);
        self::assertSame(4.0, $config->getPurgeRequestsPerSecond());
        self::assertSame(20, $config->getPurgeBucketSize());
        self::assertSame(100, $config->getPurgeBatchSize());
        self::assertSame(7, $config->getPurgeMaxAttempts());
    }

    private function createConfig(array $values): CacheConfig
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(
            static function ($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT) use ($values) {
                self::assertSame(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeType);
                return $values[$path] ?? null;
            }
        );
        return new CacheConfig(
            $scope,
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(StateInterface::class)
        );
    }

    #[DataProvider('fpcTtlValues')]
    public function testWorkerTtlReadsOnlyGlobalFpcConfiguration(?string $ttl, int $expected): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->expects(self::once())->method('getValue')
            ->with(PageCacheConfig::XML_PAGECACHE_TTL, ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null)
            ->willReturn($ttl);
        $config = new CacheConfig(
            $scopeConfig,
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(StateInterface::class)
        );

        self::assertSame($expected, $config->getWorkerTtl());
    }

    public static function fpcTtlValues(): array
    {
        return [
            'configured TTL' => ['86411', 86411],
            'zero TTL' => ['0', 0],
            'empty TTL' => ['', 86400],
            'missing TTL' => [null, 86400],
        ];
    }
}
