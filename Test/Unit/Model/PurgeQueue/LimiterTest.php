<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\PurgeQueue;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\QuotaUnavailable;
use SR\Cloudflare\Model\PurgeQueue\Limiter;
use SR\Cloudflare\Model\PurgeQueue\State;

class LimiterTest extends TestCase
{
    private array $budget = [];
    private float $now = 1000;

    private function limiter(int $limit = 1080): Limiter
    {
        $state = $this->createStub(State::class);
        $state->method('updateBudget')->willReturnCallback(fn($update) => $update($this->budget, $this->now));
        $config = $this->createStub(CacheConfig::class);
        $config->method('getPurgeRequestsPerSecond')->willReturn(4.0);
        $config->method('getPurgeBucketSize')->willReturn(20);
        $config->method('getApiRequestLimit')->willReturn($limit);
        return new Limiter($state, $config, new NullLogger());
    }

    private function blocked(Limiter $limiter, float $wait, bool $purge = true): void
    {
        try {
            $limiter->reserve($purge);
            self::fail('Reservation was expected to be blocked.');
        } catch (QuotaUnavailable $pause) {
            self::assertEqualsWithDelta($wait, $pause->wait, 0.00001);
        }
    }

    public function testTwoReadersShareTheBurstAndSlidingWindowWithAdmin(): void
    {
        $reader = $this->limiter();
        $other = $this->limiter();
        for ($i = 0; $i < 20; ++$i) {
            ($i % 2 ? $reader : $other)->reserve(true);
        }
        $this->blocked($reader, 0.25);
        $other->reserve(false);
        $this->now += 0.25;
        $reader->reserve(true);
        self::assertCount(22, $this->budget['calls']);
        $this->budget['calls'] = array_fill(0, 1079, 702.25);
        $other->reserve(false);
        $this->blocked($reader, 2);
        $this->blocked($other, 2, false);
        $this->now += 2;
        $reader->reserve(true);
        self::assertCount(2, $this->budget['calls']);
    }

    public function testLowerLimitAndRestartCannotResetARetryAfter(): void
    {
        $this->budget['calls'] = [701, 702, 703, 704];
        $this->blocked($this->limiter(2), 3);
        $this->limiter()->pause(4);
        $this->limiter()->pause(1);
        $this->blocked($this->limiter(2), 4.25);
        $this->blocked($this->limiter(), 4, false);
        $this->now += 4;
        $this->blocked($this->limiter(), 0.25);
        $this->now += 0.25;
        $this->limiter()->reserve(true);
        self::assertCount(1, $this->budget['calls']);
    }
}
