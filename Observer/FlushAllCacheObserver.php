<?php

declare(strict_types=1);

namespace SR\Cloudflare\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\PurgeQueue\Publisher;

class FlushAllCacheObserver implements ObserverInterface
{
    public function __construct(
        private readonly CacheConfig $config,
        private readonly Publisher $publisher
    ) {
    }

    public function execute(Observer $observer): void
    {
        if (!$this->config->isConfigured()) {
            return;
        }

        $siteTags = $this->config->getAllSiteTags();

        $this->publisher->enqueueTags($siteTags);
    }
}
