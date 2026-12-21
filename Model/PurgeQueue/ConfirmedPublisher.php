<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Magento\Framework\Amqp\ConfigFactory;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\MessageQueue\MessageEncoder;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessageFactory;

/** Isolate publisher confirms from Magento's shared channel and other publishers. */
class ConfirmedPublisher
{
    private ?AMQPChannel $channel = null;
    private ?\Magento\Framework\Amqp\Config $connection = null;
    private bool $confirmed = false;
    private bool $returned = false;

    public function __construct(
        private readonly ConfigFactory $connectionFactory,
        private readonly AMQPMessageFactory $messageFactory,
        private readonly ConfigInterface $config,
        private readonly MessageEncoder $encoder
    ) {
    }

    /** @throws CouldNotSaveException on nack or missing binding. A timeout also requires fallback. */
    public function publish(string $body, string $id): void
    {
        $topic = Publisher::AMQP;
        $exchange = $this->config->getPublisher($topic)->getConnection()->getExchange();
        $message = $this->messageFactory->create([
            'body' => $this->encoder->encode($topic, $body),
            'properties' => ['delivery_mode' => 2, 'message_id' => $id],
        ]);
        $this->confirmed = $this->returned = false;
        try {
            $channel = $this->channel ??= $this->openChannel();
            $channel->basic_publish($message, $exchange, $topic, true);
            $channel->wait_for_pending_acks_returns(2.0);
            if (!$this->confirmed || $this->returned) {
                throw new CouldNotSaveException(__('RabbitMQ did not confirm delivery to the purge queue.'));
            }
        } catch (\Throwable $error) {
            $this->channel = null;
            $this->connection = null;
            throw $error;
        }
    }

    private function openChannel(): AMQPChannel
    {
        $this->connection = $this->connectionFactory->create();
        $channel = $this->connection->getChannel();
        $channel->confirm_select();
        $channel->set_ack_handler(function (): void {
            $this->confirmed = true;
        });
        $channel->set_nack_handler(function (): void {
            $this->confirmed = false;
        });
        $channel->set_return_listener(function (): void {
            $this->returned = true;
        });
        return $channel;
    }
}
