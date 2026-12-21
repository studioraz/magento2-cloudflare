<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Psr\Log\LoggerInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\QuotaUnavailable;

/** Shared by every API caller, including Admin requests which bypass the purge queue. */
class Limiter
{
    public function __construct(
        private readonly State $state,
        private readonly CacheConfig $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /** @throws QuotaUnavailable if either allowance or a persisted pause prevents sending. */
    public function reserve(bool $purge): void
    {
        $rate = $this->config->getPurgeRequestsPerSecond();
        $size = $this->config->getPurgeBucketSize();
        $limit = $this->config->getApiRequestLimit();
        $resumed = false;
        $wait = $this->state->updateBudget(
            static function (array &$state, float $now) use ($purge, $rate, $size, $limit, &$resumed): float {
                $calls = $state['calls'] ?? [];
                $offset = 0;
                while (isset($calls[$offset]) && $calls[$offset] <= $now - 300) {
                    ++$offset;
                }
                $calls = array_slice($calls, $offset);
                $pause = $state['pause'] ?? 0;
                $since = max($pause, $state['time'] ?? $now);
                $tokens = min($size, ($state['tokens'] ?? $size) + max(0, $now - $since) * $rate);
                $wait = max(
                    0.0,
                    $pause - $now,
                    count($calls) >= $limit ? $calls[count($calls) - $limit] + 300 - $now : 0,
                    $purge && $tokens < 1 ? max(0, $pause - $now) + (1 - $tokens) / $rate : 0
                );
                if ($wait <= 0) {
                    $calls[] = $now;
                    if ($purge) {
                        --$tokens;
                    }
                }
                $resumed = $pause > 0 && $pause <= $now;
                $state = ['time' => $now, 'tokens' => $tokens, 'calls' => $calls, 'pause' => $resumed ? 0 : $pause];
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
            $state['pause'] = max($state['pause'] ?? 0, $now + $seconds);
            $state['tokens'] = 0;
            return 0.0;
        });
        $this->logger->warning('Cloudflare API rate limited.', ['retry_after' => $seconds]);
    }
}
