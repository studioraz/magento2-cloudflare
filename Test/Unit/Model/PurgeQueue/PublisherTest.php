<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\PurgeQueue;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\MessageQueue\DefaultValueProvider;
use Magento\Framework\MessageQueue\PublisherInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\PurgeQueue\ConfirmedPublisher;
use SR\Cloudflare\Model\PurgeQueue\Publisher;
use SR\Cloudflare\Model\PurgeQueue\State;
use SR\Cloudflare\Model\ZoneDirectory;

class PublisherTest extends TestCase
{
    private function publisher(State $state, ConfirmedPublisher $rabbit, LoggerInterface $logger): Publisher
    {
        $config = $this->createStub(CacheConfig::class);
        $config->method('isConfigured')->willReturn(true);
        $config->method('getPurgeBatchSize')->willReturn(2);
        $config->method('getAccountId')->willReturn('account');
        $directory = $this->createStub(ZoneDirectory::class);
        $directory->method('getLocalPurgeZoneIds')->willReturn(['one', 'two']);
        $provider = $this->createStub(DefaultValueProvider::class);
        $provider->method('getConnection')->willReturn('amqp');
        return new Publisher(
            $config, $directory, $state, $provider,
            $this->createStub(PublisherInterface::class), $rabbit, $logger
        );
    }

    public function testNestedCleanupAndCommitBothHaveToFinishBeforePublication(): void
    {
        $state = $this->createMock(State::class);
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('getTransactionLevel')->willReturn(2);
        $state->method('getConnection')->willReturn($adapter);
        $commit = null;
        $state->expects(self::once())->method('addCommitCallback')->willReturnCallback(
            static function ($callback) use (&$commit) {
                $commit = $callback;
            }
        );
        $sent = [];
        $rabbit = $this->createMock(ConfirmedPublisher::class);
        $rabbit->expects(self::exactly(4))->method('publish')->willReturnCallback(
            static function (string $body) use (&$sent) {
                $sent[] = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            }
        );
        $publisher = $this->publisher($state, $rabbit, $this->createStub(LoggerInterface::class));
        $publisher->afterLocalClean(function () use ($publisher, &$commit, &$sent) {
            $publisher->afterLocalClean(function () use ($publisher, &$commit) {
                $publisher->enqueueTags([' SKU ', 'sku', '0', 'New']);
                $commit();
            });
            self::assertSame([], $sent);
        });
        self::assertSame(['one', 'two', 'one', 'two'], array_column($sent, 'zone'));
        self::assertSame([['sku', '0'], ['sku', '0'], ['new'], ['new']], array_column($sent, 'values'));
        self::assertCount(4, array_unique(array_column($sent, 'id')));
        self::assertCount(1, array_unique(array_column($sent, 'event')));
    }

    public function testFailedLocalOperationDiscardsBufferedJobs(): void
    {
        $state = $this->createStub(State::class);
        $state->method('getConnection')->willReturn($this->createStub(AdapterInterface::class));
        $rabbit = $this->createMock(ConfirmedPublisher::class);
        $rabbit->expects(self::never())->method('publish');
        $publisher = $this->publisher($state, $rabbit, $this->createStub(LoggerInterface::class));
        $result = $publisher->afterLocalClean(function () use ($publisher) {
            $publisher->enqueueTags(['first']);
            return 1;
        });
        self::assertSame(1, $result);
        $this->expectException(\RuntimeException::class);
        $publisher->afterLocalClean(function () use ($publisher) {
            $publisher->enqueueTags(['second']);
            throw new \RuntimeException('Failed local operation');
        });
    }

    public function testUnavailableBrokerAndDatabaseDoNotBlockTheMagentoWrite(): void
    {
        $state = $this->createMock(State::class);
        $state->method('getConnection')->willReturn($this->createStub(AdapterInterface::class));
        $state->expects(self::exactly(2))->method('atomic')->willThrowException(new \RuntimeException());
        $rabbit = $this->createMock(ConfirmedPublisher::class);
        $rabbit->expects(self::once())->method('publish')->willThrowException(new \RuntimeException());
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $logger->expects(self::exactly(2))->method('critical');
        $this->publisher($state, $rabbit, $logger)->enqueueTags(['sku']);
    }
}
