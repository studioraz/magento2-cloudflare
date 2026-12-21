<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Magento\Framework\Exception\StateException;
use Magento\Framework\MessageQueue\ConsumerConfigurationInterface;
use Magento\Framework\MessageQueue\MessageEncoder;
use Magento\Framework\MessageQueue\QueueInterface;
use Magento\MysqlMq\Model\QueueManagement as Mq;
use Psr\Log\LoggerInterface;

/** A single Magento queue reader per transport. MySQL owns the lock until the session closes. */
class Delivery
{
    private string $name;
    private string $lock;
    private ?QueueInterface $queue = null;

    public function __construct(
        private readonly State $state,
        private readonly Mq $mysql,
        private readonly MessageEncoder $encoder,
        private readonly LoggerInterface $logger
    ) {
    }

    /** The MySQL session ID is the fencing token, including for the independent AMQP reader. */
    public function open(ConsumerConfigurationInterface $configuration): bool
    {
        $this->name = $configuration->getQueueName();
        $db = $this->state->getConnection();
        $this->lock = 'sr_cf_' . substr(hash('sha256', $db->fetchOne('SELECT DATABASE()')
            . $this->state->getMainTable() . $this->name), 0, 48);
        if (!(int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$this->lock])) {
            return false;
        }
        try {
            if ($this->name === Publisher::DB) {
                $this->queue = null;
                $this->recover();
            } else {
                $this->queue = $configuration->getQueue();
            }
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
        return true;
    }

    public function guard(): void
    {
        if (!(int) $this->state->getConnection()->fetchOne(
            'SELECT IS_USED_LOCK(?) = CONNECTION_ID()',
            [$this->lock]
        )) {
            throw new StateException(__('Cloudflare purge reader no longer owns its queue.'));
        }
    }

    public function close(): void
    {
        $this->state->getConnection()->fetchOne('SELECT RELEASE_LOCK(?)', [$this->lock]);
    }

    /** No reader can still commit acknowledgements under the previous session's lock. */
    private function recover(): void
    {
        $count = $this->state->atomic(function ($db): int {
            $this->guard();
            $status = $db->quoteIdentifier($this->state->getTable('queue_message_status'));
            $messages = $db->quoteIdentifier($this->state->getTable('queue_message'));
            $queues = $db->quoteIdentifier($this->state->getTable('queue'));
            return $db->query(
                "UPDATE $status s JOIN $messages m ON m.id = s.message_id JOIN $queues q ON q.id = s.queue_id "
                . 'SET s.status = ? WHERE s.status = ? AND q.name = ? AND m.topic_name = ?',
                [Mq::MESSAGE_STATUS_RETRY_REQUIRED, Mq::MESSAGE_STATUS_IN_PROGRESS, $this->name, $this->name]
            )->rowCount();
        });
        if ($count) {
            $this->logger->warning('Cloudflare recovered interrupted MySQL deliveries.', ['count' => $count]);
        }
    }

    /** Read in bounded chunks using Magento's bulk MySQL claim or AMQP manual delivery. */
    public function read(int $limit): array
    {
        $rows = [];
        if ($this->queue) {
            for ($i = 0; $i < $limit; ++$i) {
                $envelope = $this->queue->dequeue();
                if (!$envelope) {
                    break;
                }
                $rows[] = [$envelope->getBody(), $envelope];
            }
        } else {
            $messages = $this->state->atomic(function () use ($limit) {
                $this->guard();
                return $this->mysql->readMessages($this->name, $limit);
            });
            foreach ($messages as $row) {
                $rows[] = [$row[Mq::MESSAGE_BODY], (int) $row[Mq::MESSAGE_QUEUE_RELATION_ID]];
            }
        }
        $items = [];
        foreach ($rows as [$body, $receipt]) {
            try {
                $job = json_decode($this->encoder->decode($this->name, $body), true, 512, JSON_THROW_ON_ERROR);
                if (!$this->valid($job)) {
                    throw new StateException(__('Invalid Cloudflare purge job.'));
                }
            } catch (\Throwable $error) {
                $this->logger->error('Cloudflare purge Failed. Invalid message.', ['transport' => $this->name]);
                $this->finish([['receipt' => $receipt]], true);
                continue;
            }
            $key = $this->name . '.' . ($this->queue ? $job['id'] : $receipt);
            $items[] = ['job' => $job, 'key' => $key, 'receipt' => $receipt];
        }
        $retries = $this->state->retries(array_column($items, 'key'));
        foreach ($items as &$item) {
            $item += $retries[$item['key']] ?? ['attempts' => 0, 'due' => 0.0];
        }
        return $items;
    }

    private function valid(mixed $job): bool
    {
        return is_array($job) && is_string($job['account'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/D', $job['id'] ?? '')
            && preg_match('/^[a-f0-9]{32}$/D', $job['zone'] ?? '')
            && in_array($job['type'] ?? null, ['tags', 'files'], true)
            && is_numeric($job['created'] ?? null)
            && !empty($job['values']) && is_array($job['values']) && count($job['values']) <= 100
            && count(array_filter($job['values'], 'is_string')) === count($job['values']);
    }

    public function retry(array $items): void
    {
        $this->state->atomic(function () use ($items): void {
            $this->guard();
            $retries = [];
            foreach ($items as $item) {
                $retries[$item['key']] = [
                    'attempts' => $item['attempts'],
                    'due' => $item['due'],
                    'failed' => $item['failed'] ?? false,
                ];
            }
            $this->state->remember($retries);
        });
    }

    /** Finish only the receipts covered by this request. Never reject a whole MySQL window. */
    public function finish(array $items, bool $failed = false): void
    {
        if (!$items) {
            return;
        }
        $keys = array_column(array_filter($items, static fn($item) => !empty($item['attempts'])), 'key');
        if ($this->queue) {
            $this->guard();
            foreach ($items as $item) {
                $this->queue->acknowledge($item['receipt']);
            }
            $this->state->forget($keys);
            return;
        }
        $this->state->atomic(function ($db) use ($items, $failed, $keys): void {
            $this->guard();
            $count = $db->update(
                $this->state->getTable('queue_message_status'),
                ['status' => $failed ? Mq::MESSAGE_STATUS_ERROR : Mq::MESSAGE_STATUS_COMPLETE],
                ['id IN (?)' => array_column($items, 'receipt'), 'status = ?' => Mq::MESSAGE_STATUS_IN_PROGRESS]
            );
            if ($count !== count($items)) {
                throw new StateException(__('Cloudflare purge delivery status changed before acknowledgement.'));
            }
            $this->state->forget($keys);
        });
    }
}
