<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\MessageQueue\DefaultValueProvider;
use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\ZoneDirectory;

/** Publish snapshots after the outer transaction. No storefront operation waits for the purge API. */
class Publisher
{
    public const DB = 'sr.cloudflare.db';
    public const AMQP = 'sr.cloudflare.amqp';
    private float $retryBrokerAt = 0;
    private array $deferred = [];

    public function __construct(
        private readonly CacheConfig $config,
        private readonly ZoneDirectory $directory,
        private readonly State $state,
        private readonly DefaultValueProvider $connection,
        private readonly PublisherInterface $publisher,
        private readonly ConfirmedPublisher $rabbit,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Defer early Magento events until the enclosing cache operation succeeds. */
    public function afterLocalClean(callable $operation): mixed
    {
        $this->deferred[] = [];
        try {
            $result = $operation();
        } catch (\Throwable $error) {
            array_pop($this->deferred);
            throw $error;
        }
        $pending = array_pop($this->deferred);
        if (!is_int($result) || $result === 0) {
            foreach ($pending as $publish) {
                $this->afterClean($publish);
            }
        }
        return $result;
    }

    public function enqueueTags(array $tags): void
    {
        $this->enqueue('tags', $tags);
    }

    public function enqueue(string $type, array $values, ?string $zone = null): void
    {
        try {
            if (!$values || !$this->config->isConfigured()) {
                return;
            }
            $values = array_map(static function ($value) use ($type): string {
                $value = trim((string) $value);
                return $type === 'tags' ? strtolower($value) : $value;
            }, $values);
            $values = array_values(array_unique(array_filter($values, 'strlen')));
            if (!$values) {
                return;
            }
            $callback = function () use ($type, $values, $zone): void {
                $this->afterClean(fn() => $this->dispatch($type, $values, $zone));
            };
            if ($this->state->getConnection()->getTransactionLevel() > 0) {
                $this->state->addCommitCallback($callback);
            } else {
                $callback();
            }
        } catch (\Throwable $e) {
            $this->failed($e, ['stage' => 'schedule']);
        }
    }

    private function afterClean(callable $publish): void
    {
        if ($this->deferred) {
            $this->deferred[array_key_last($this->deferred)][] = $publish;
        } else {
            $publish();
        }
    }

    /** Interleave zones so a large event cannot starve the second Website. */
    private function dispatch(string $type, array $values, ?string $zone): void
    {
        $context = [];
        try {
            $context = ['event' => bin2hex(random_bytes(12))];
            $account = $this->config->getAccountId();
            $zones = $this->directory->getLocalPurgeZoneIds();
            if ($zone !== null) {
                $zones = array_intersect($zones, [$zone]);
            }
            foreach (array_chunk($values, $this->config->getPurgeBatchSize()) as $batch) {
                foreach ($zones as $id) {
                    $job = $context + [
                        'id' => bin2hex(random_bytes(16)),
                        'created' => microtime(true),
                        'account' => $account,
                        'zone' => (string) $id,
                        'type' => $type,
                        'values' => $batch,
                    ];
                    $this->send($job);
                }
            }
        } catch (\Throwable $e) {
            $this->failed($e, $context + ['stage' => 'resolve']);
        }
    }

    private function send(array $job): void
    {
        $context = array_intersect_key($job, array_flip(['event', 'id', 'zone']));
        try {
            $body = json_encode($job, JSON_THROW_ON_ERROR);
            $amqp = $this->connection->getConnection() === 'amqp';
            if ($amqp && microtime(true) >= $this->retryBrokerAt) {
                try {
                    $this->rabbit->publish($body, $job['id']);
                    if ($this->retryBrokerAt > 0) {
                        $this->logger->info('Cloudflare purge publisher resumed RabbitMQ.');
                        $this->retryBrokerAt = 0;
                    }
                    return;
                } catch (\Throwable $e) {
                    $this->retryBrokerAt = microtime(true) + 5;
                    $this->logger->warning('Cloudflare purge switching to MySQL.', $context + ['error' => $e::class]);
                }
            }
            // Magento inserts the message and its queue relation separately. Roll both back on failure.
            $this->state->atomic(function ($db) use ($body): void {
                $table = $this->state->getTable('queue');
                if (!$db->fetchOne($db->select()->from($table, 'id')->where('name = ?', self::DB))) {
                    throw new CouldNotSaveException(__('The Cloudflare database queue is not installed.'));
                }
                $this->publisher->publish(self::DB, $body);
            });
        } catch (\Throwable $e) {
            $this->failed($e, $context + ['transport' => !empty($amqp) ? 'amqp/db' : 'db']);
        }
    }

    /** Never propagate a publishing or logging failure into a successful Magento write. */
    private function failed(\Throwable $error, array $context): void
    {
        try {
            $this->logger->critical('Cloudflare purge publication failed.', $context + ['error' => $error::class]);
        } catch (\Throwable) {
            error_log('Cloudflare purge publication failed. Check Magento MQ and logging.');
        }
    }
}
