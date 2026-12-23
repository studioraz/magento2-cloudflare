<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\MessageQueue\ConsumerConfigurationInterface;
use Magento\Framework\MessageQueue\ConsumerInterface;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillReadInterface;
use Psr\Log\LoggerInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\CloudflareApiException;
use SR\Cloudflare\Exception\QuotaUnavailable;
use SR\Cloudflare\Model\CloudflareApi;
use SR\Cloudflare\Model\ZoneDirectory;

/** Persistent Magento MQ consumer. Each instance reads exactly one delivery transport. */
class Consumer implements ConsumerInterface
{
    private float $nextRefresh = 0;
    private float $nextSend = 0;
    private int $batches = 0;
    private float $lastSummary = 0;

    public function __construct(
        private readonly ConsumerConfigurationInterface $configuration,
        private readonly Delivery $delivery,
        private readonly Window $window,
        private readonly CacheConfig $config,
        private readonly ReinitableConfigInterface $systemConfig,
        private readonly ZoneDirectory $directory,
        private readonly CloudflareApi $api,
        private readonly PoisonPillReadInterface $restart,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Respect the runner's message limit and queue:consumers:restart even when quota is exhausted. */
    public function process($maxNumberOfMessages = null)
    {
        $context = ['transport' => $this->configuration->getQueueName(), 'pid' => getmypid()];
        $version = $this->restart->getLatestVersion();
        if (!$this->delivery->open($this->configuration)) {
            return;
        }
        try {
            $this->logger->info('Cloudflare purge reader started.', $context);
            $remaining = (int) $maxNumberOfMessages ?: PHP_INT_MAX;
            $checkAt = 0;
            while ($remaining > 0 || !$this->window->isEmpty()) {
                $now = microtime(true);
                if ($now >= $checkAt) {
                    if ($version !== $this->restart->getLatestVersion()) {
                        break;
                    }
                    $checkAt = $now + 0.5;
                }
                if ($remaining && ($this->window->isEmpty() || $this->nextSend > $now)) {
                    $remaining -= $this->collect($remaining);
                }
                if ($this->window->isEmpty() || microtime(true) < $this->nextSend) {
                    $sleep = $this->window->isEmpty() ? 0.1 : $this->nextSend - microtime(true);
                    usleep((int) max(1000, min(100000, $sleep * 1000000)));
                    continue;
                }
                if (!$this->sendNext()) {
                    // Nothing due. Continue accepting new jobs without spending their attempts.
                    $this->nextSend = microtime(true) + 0.1;
                }
            }
        } catch (\Throwable $error) {
            $this->logger->critical('Cloudflare purge reader interrupted.', $context + ['error' => $error::class]);
            throw $error;
        } finally {
            $this->delivery->close();
            $this->logger->info('Cloudflare purge reader stopped.', $context + ['batches' => $this->batches]);
        }
    }

    /** Finish a busy window within 500 ms, or after a quiet interval of 50 ms. */
    private function collect(int $remaining): int
    {
        $count = 0;
        $deadline = microtime(true) + 0.5;
        $quiet = 0;
        while ($count < $remaining && ($limit = $this->window->available()) && microtime(true) < $deadline) {
            $items = $this->delivery->read(min($remaining - $count, $limit));
            if ($items) {
                $count += count($items);
                $terminal = array_filter($items, static fn(array $item) => !empty($item['failed']));
                if ($terminal) {
                    $this->delivery->finish($terminal, true);
                    $items = array_diff_key($items, $terminal);
                }
                $this->window->add($items);
                $quiet = microtime(true) + 0.05;
            } elseif (microtime(true) >= $quiet) {
                break;
            } else {
                usleep(10000);
            }
        }
        return $count;
    }

    /** Take a stable snapshot before HTTP. Later changes cannot be acknowledged by this request. */
    private function sendNext(): bool
    {
        $now = microtime(true);
        if ($now >= $this->nextRefresh) {
            $this->systemConfig->reinit();
            $this->nextRefresh = $now + 5;
        }
        [$items, $values] = $this->window->next($now, $this->config->getPurgeBatchSize());
        if (!$items) {
            return false;
        }
        $job = reset($items)['job'];
        $this->delivery->guard();
        if (!$this->config->isConfigured() || $job['account'] !== $this->config->getAccountId()
            || !in_array($job['zone'], $this->directory->getLocalPurgeZoneIds(), true)
        ) {
            $this->logger->info('Cloudflare skipped an inactive purge target.', ['zone' => $job['zone']]);
            $this->delivery->finish($items);
            $this->window->complete($items);
            return true;
        }
        try {
            $this->api->request('POST', '/zones/' . $job['zone'] . '/purge_cache', [$job['type'] => $values]);
        } catch (QuotaUnavailable $pause) {
            $this->nextSend = microtime(true) + min(1.0, $pause->wait);
            return true;
        } catch (CloudflareApiException $error) {
            $this->failed($items, $error);
            return true;
        }
        $this->delivery->finish($items);
        $this->window->complete($items);
        ++$this->batches;
        if ($this->config->isDebugEnabled() && $now - $this->lastSummary >= 30) {
            $this->lastSummary = $now;
            $this->logger->debug('Cloudflare purge succeeded.', [
                'transport' => $this->configuration->getQueueName(),
                'batches' => $this->batches,
                'queue_ms' => (int) (($now - $job['created']) * 1000),
                'last_success' => gmdate('c'),
            ]);
        }
        return true;
    }

    /** Count only the jobs actually sent. A rate-limit pause is independent of terminal failures. */
    private function failed(array $items, CloudflareApiException $error): void
    {
        $retry = $terminal = [];
        $limit = $this->config->getPurgeMaxAttempts();
        $now = microtime(true);
        foreach ($items as $key => $item) {
            $attempts = ++$item['attempts'];
            if ($attempts >= $limit) {
                $job = $item['job'];
                $this->logger->error('Cloudflare purge Failed.', [
                    'id' => $job['id'],
                    'zone' => $job['zone'],
                    'domain' => $this->directory->getSavedZones()[$job['zone']] ?? '',
                    'transport' => $this->configuration->getQueueName(),
                    'attempts' => $attempts,
                    'values' => count($job['values']),
                    'http_status' => $error->getCode(),
                    'reason' => $error->getMessage(),
                ]);
                $item['failed'] = true;
                $terminal[$key] = $item;
            } else {
                $delay = $error->getRetryAfter() ?? min(30, 2 ** min(5, $attempts - 1));
                $item['due'] = $now + max(1, $delay);
                $retry[$key] = $item;
            }
        }
        // Preserve the terminal decision if the reader dies between logging and acknowledgement.
        $this->delivery->retry($retry + $terminal);
        if ($retry) {
            $this->window->reschedule($retry);
        }
        $this->delivery->finish($terminal, true);
        $this->window->complete($terminal);
    }
}
