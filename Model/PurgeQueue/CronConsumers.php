<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Magento\Framework\MessageQueue\Consumer\ConfigInterface;
use Magento\Framework\MessageQueue\DefaultValueProvider;

/** Only decorate the cron runner. Its allowlist and per-process locks still apply. */
class CronConsumers implements ConfigInterface
{
    public function __construct(
        private readonly ConfigInterface $config,
        private readonly DefaultValueProvider $connection
    ) {
    }

    public function getConsumer($name)
    {
        return $this->config->getConsumer($name);
    }

    public function getConsumers()
    {
        yield Publisher::DB => $this->getConsumer(Publisher::DB);
        if ($this->connection->getConnection() === 'amqp') {
            yield Publisher::AMQP => $this->getConsumer(Publisher::AMQP);
        }
        foreach ($this->config->getConsumers() as $key => $consumer) {
            if (!in_array($consumer->getName(), [Publisher::DB, Publisher::AMQP], true)) {
                yield $key => $consumer;
            }
        }
    }
}
