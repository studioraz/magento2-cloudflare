<?php

declare(strict_types=1);

namespace SR\Cloudflare\Observer;

use Magento\Framework\App\Cache\Tag\Resolver;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\PurgeQueue\Publisher;

class PurgeByTags implements ObserverInterface
{
    public function __construct(
        private readonly Resolver $tagResolver,
        private readonly CacheConfig $config,
        private readonly Publisher $publisher
    ) {
    }

    public function execute(Observer $observer): void
    {
        if (!$this->config->isConfigured()) {
            return;
        }

        $object = $observer->getEvent()->getObject();

        if (!is_object($object)) {
            return;
        }

        $tags = $this->tagResolver->getTags($object);

        if (empty($tags)) {
            return;
        }

        $tags = array_unique($tags);

        $this->publisher->enqueueTags($tags);
    }
}
