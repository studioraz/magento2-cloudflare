<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Psr\Log\LoggerInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\QuotaUnavailable;

/** Shared by every API caller, including Admin requests which bypass the purge queue. */
class Limiter
{
    private const API_REQUESTS_PER_SECOND = 200;

    public function __construct(
        private readonly State $state,
        private readonly CacheConfig $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /** @throws QuotaUnavailable if a limit or a persisted pause prevents sending. */
    public function reserve(bool $purge): void
    {
        $rate = $this->config->getPurgeRequestsPerSecond();
        $size = $this->config->getPurgeBucketSize();
        $resumed = false;
        $wait = $this->state->updateBudget(
            static function (array &$state, float $now) use ($purge, $rate, $size, &$resumed): float {
                // Older rows used 'calls'. Keep only the last second across all endpoints.
                $recent = self::callsAfter($state['recent'] ?? $state['calls'] ?? [], $now - 1);
                $pause = $state['pause'] ?? 0;
                $timestamp = self::timestamp($now);
                $since = max($pause, $state['time'] ?? $now);
                // Match NOW(6) precision before multiplying so 200 ms restores a full Pro token.
                $elapsed = round(max(0, $now - $since), 6);
                $tokens = min($size, round(($state['tokens'] ?? $size) + $elapsed * $rate, 12));
                $wait = max(
                    0.0,
                    $pause - $now,
                    count($recent) >= self::API_REQUESTS_PER_SECOND ? $recent[0] + 1 - $now : 0,
                    $purge && $tokens < 1 ? max(0, $pause - $now) + (1 - $tokens) / $rate : 0
                );
                if ($wait <= 0) {
                    $recent[] = $timestamp;
                    if ($purge) {
                        --$tokens;
                    }
                }
                $resumed = $pause > 0 && $pause <= $now;
                $state = [
                    'time' => $timestamp,
                    'tokens' => $tokens,
                    'recent' => $recent,
                    'pause' => $resumed ? 0 : $pause,
                ];
                return $wait;
            }
        );
        if ($resumed) {
            $this->logger->info('Cloudflare API pause ended.');
        }
        if ($wait > 0) {
            throw new QuotaUnavailable($wait);
        }
    }

    /** Remember the latest deadline even when this particular delivery is out of attempts. */
    public function pause(?int $seconds): void
    {
        $seconds = max(1, $seconds ?? 1);
        $this->state->updateBudget(static function (array &$state, float $now) use ($seconds): float {
            $state['pause'] = max($state['pause'] ?? 0, self::timestamp($now + $seconds));
            $state['tokens'] = 0;
            return 0.0;
        });
        $this->logger->warning('Cloudflare API rate limited.', ['retry_after' => $seconds]);
    }

    private static function callsAfter(array $calls, float $cutoff): array
    {
        $offset = 0;
        while (isset($calls[$offset]) && $calls[$offset] <= $cutoff) {
            ++$offset;
        }
        return $offset ? array_slice($calls, $offset) : $calls;
    }

    /** Magento's JSON precision of 14 significant digits drops the last two digits of NOW(6). */
    private static function timestamp(float $time): string
    {
        return sprintf('%.6F', $time);
    }
}
