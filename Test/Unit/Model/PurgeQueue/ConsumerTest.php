<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\PurgeQueue;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\MessageQueue\ConsumerConfigurationInterface;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillReadInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\CloudflareApiException;
use SR\Cloudflare\Exception\QuotaUnavailable;
use SR\Cloudflare\Model\CloudflareApi;
use SR\Cloudflare\Model\PurgeQueue\Consumer;
use SR\Cloudflare\Model\PurgeQueue\Delivery;
use SR\Cloudflare\Model\PurgeQueue\Window;
use SR\Cloudflare\Model\ZoneDirectory;

class ConsumerTest extends TestCase
{
    private function runBatch(array $items, CloudflareApi $api, Delivery $delivery, LoggerInterface $logger): void
    {
        $configuration = $this->createStub(ConsumerConfigurationInterface::class);
        $configuration->method('getQueueName')->willReturn('sr.cloudflare.db');
        $config = $this->createStub(CacheConfig::class);
        $config->method('getPurgeBatchSize')->willReturn(100);
        $config->method('getPurgeMaxAttempts')->willReturn(10);
        $config->method('isConfigured')->willReturn(true);
        $config->method('getAccountId')->willReturn('account');
        $directory = $this->createStub(ZoneDirectory::class);
        $directory->method('getLocalPurgeZoneIds')->willReturn(['a', 'b']);
        $directory->method('getSavedZones')->willReturn(['a' => 'example.test']);
        $version = $this->createStub(PoisonPillReadInterface::class);
        $version->method('getLatestVersion')->willReturn('1');
        $delivery->method('open')->willReturn(true);
        $delivery->expects(self::once())->method('read')->willReturn($items);
        $delivery->expects(self::once())->method('close');
        $consumer = new Consumer(
            $configuration,
            $delivery,
            new Window(),
            $config,
            $this->createStub(ReinitableConfigInterface::class),
            $directory,
            $api,
            $version,
            $logger
        );
        $consumer->process(count($items));
    }

    private function message(string $zone, int $attempts): array
    {
        return [
            'attempts' => $attempts,
            'due' => 0,
            'job' => [
                'zone' => $zone, 'account' => 'account', 'type' => 'tags', 'id' => $zone,
                'values' => ['cat_p_1'], 'created' => microtime(true),
            ],
        ];
    }

    public function testOnlyTheZoneThatFailedItsTenthRequestIsMarkedFailed(): void
    {
        $api = $this->createMock(CloudflareApi::class);
        $api->expects(self::exactly(2))->method('request')->willReturnCallback(
            static function ($method, $url) {
                if ($url === '/zones/a/purge_cache') {
                    throw new CloudflareApiException(__('Service unavailable'), 503);
                }
                return ['success' => true];
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Cloudflare purge Failed.',
            self::callback(static fn($data) => $data['id'] === 'a' && $data['attempts'] === 10)
        );
        $delivery = $this->createMock(Delivery::class);
        $delivery->expects(self::once())->method('retry')->with(
            self::callback(static fn($items) => count($items) === 1 && $items[0]['failed'] === true)
        );
        $results = [];
        $delivery->method('finish')->willReturnCallback(static function ($items, $failed = false) use (&$results) {
            $results[reset($items)['job']['zone']] = $failed;
        });
        $this->runBatch([$this->message('a', 9), $this->message('b', 0)], $api, $delivery, $logger);
        self::assertSame(['a' => true, 'b' => false], $results);
    }

    public function testQuotaWaitPreservesBothZonesAndDoesNotSpendTheLastAttempt(): void
    {
        $api = $this->createMock(CloudflareApi::class);
        $calls = [];
        $api->expects(self::exactly(3))->method('request')->willReturnCallback(
            static function ($method, $path, $body) use (&$calls) {
                $calls[] = [$path, $body];
                if (count($calls) === 1) {
                    throw new QuotaUnavailable(0.001);
                }
                return ['success' => true];
            }
        );
        $delivery = $this->createMock(Delivery::class);
        $delivery->expects(self::never())->method('retry');
        $delivery->expects(self::exactly(2))->method('finish');
        $items = [$this->message('a', 9), $this->message('b', 9)];
        $this->runBatch($items, $api, $delivery, $this->createStub(LoggerInterface::class));
        $body = ['tags' => ['cat_p_1']];
        self::assertSame([
            ['/zones/a/purge_cache', $body],
            ['/zones/a/purge_cache', $body],
            ['/zones/b/purge_cache', $body],
        ], $calls);
    }

    public function testPreviouslyFailedAndDeletedTargetsCannotReachTheApi(): void
    {
        $api = $this->createMock(CloudflareApi::class);
        $api->expects(self::never())->method('request');
        $delivery = $this->createMock(Delivery::class);
        $delivery->expects(self::exactly(2))->method('finish');
        $this->runBatch(
            [$this->message('a', 10) + ['failed' => true], $this->message('forgotten', 1)],
            $api,
            $delivery,
            $this->createStub(LoggerInterface::class)
        );
    }
}
