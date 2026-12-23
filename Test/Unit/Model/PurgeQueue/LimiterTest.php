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

    private function limiter(): Limiter
    {
        $state = $this->createStub(State::class);
        $state->method('updateBudget')->willReturnCallback(function ($update) {
            $wait = $update($this->budget, $this->now);
            $this->budget = json_decode(json_encode($this->budget, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            return $wait;
        });
        $config = $this->createStub(CacheConfig::class);
        $config->method('getPurgeRequestsPerSecond')->willReturn(5.0);
        $config->method('getPurgeBucketSize')->willReturn(25);
        return new Limiter($state, $config, new NullLogger());
    }

    private function blocked(Limiter $limiter, float $wait, bool $purge = true): void
    {
        try {
            $limiter->reserve($purge);
            self::fail('Reservation was expected to be blocked.');
        } catch (QuotaUnavailable $pause) {
            self::assertEqualsWithDelta($wait, $pause->wait, 0.0000005);
        }
    }

    public function testTwoReadersShareTheBurstWhileAdminCanStillSend(): void
    {
        $reader = $this->limiter();
        $other = $this->limiter();
        for ($i = 0; $i < 25; ++$i) {
            ($i % 2 ? $reader : $other)->reserve(true);
        }
        $this->blocked($reader, 0.2);
        $other->reserve(false);
        $this->now = 1000.199999;
        $this->blocked($other, 0.000001);
        $this->now = 1000.2;
        $reader->reserve(true);
        $this->blocked($other, 0.2);
        self::assertCount(27, $this->budget['recent']);
    }

    public function testSustainedPurgesFollowTheRefillRateAcrossReaders(): void
    {
        $readers = [$this->limiter(), $this->limiter()];
        $start = 1_800_000_000.123456;
        // A full burst followed by one purge every 200 ms.
        for ($i = 0; $i < 1524; ++$i) {
            $this->now = $start + max(0, $i - 24) / 5;
            $readers[$i % 2]->reserve(true);
        }
        self::assertSame($start + 299.8, $this->now);
        $this->blocked($readers[0], 0.2);
        self::assertCount(5, $this->budget['recent']);
        $readers[1]->reserve(false);
        $this->now = $start + 300;
        $readers[0]->reserve(true);
        $this->blocked($readers[1], 0.2);
    }

    public function testSustainedAdminTrafficOnlyRetainsTheLastSecond(): void
    {
        $admin = $this->limiter();
        for ($second = 0; $second < 8; ++$second) {
            for ($i = 0; $i < 200; ++$i) {
                $admin->reserve(false);
            }
            $this->blocked($admin, 1, false);
            self::assertCount(200, $this->budget['recent']);
            $this->now += 1;
        }
        $admin->reserve(false);
        self::assertCount(1, $this->budget['recent']);
    }

    public function testApiBurstIncludesAdminCallsAndPurges(): void
    {
        $reader = $this->limiter();
        $admin = $this->limiter();
        for ($i = 0; $i < 199; ++$i) {
            $admin->reserve(false);
        }
        $reader->reserve(true);
        $this->blocked($admin, 1, false);
        $this->blocked($reader, 1);
        self::assertCount(200, $this->budget['recent']);
        $this->now += 1;
        $reader->reserve(true);
        self::assertCount(1, $this->budget['recent']);
    }

    public function testOnlyTheLastSecondOfLegacyHistorySurvivesUpgrade(): void
    {
        $this->budget['calls'] = array_merge(array_fill(0, 1500, 900), array_fill(0, 200, 999.5));
        $limiter = $this->limiter();
        $this->blocked($limiter, 0.5);
        self::assertArrayNotHasKey('calls', $this->budget);
        $this->now += 0.5;
        $limiter->reserve(true);
        $limiter->reserve(false);
        self::assertCount(2, $this->budget['recent']);
    }

    public function testShorterPauseAndRestartCannotResetRetryAfter(): void
    {
        $this->limiter()->pause(4);
        $this->limiter()->pause(1);
        $this->blocked($this->limiter(), 4.2);
        $this->blocked($this->limiter(), 4, false);
        $this->now += 4;
        $this->blocked($this->limiter(), 0.2);
        $this->now += 0.2;
        $this->limiter()->reserve(true);
        self::assertCount(1, $this->budget['recent']);
    }
}
