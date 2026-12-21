<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model;

use Magento\Framework\Exception\InputException;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\PurgeQueue\Publisher;

/** Keep the public purge entry points asynchronous, including explicit zone and URL requests. */
class CloudflareClient
{
    public function __construct(
        private readonly CacheConfig $config,
        private readonly Publisher $publisher
    ) {
    }

    public function purgeByTags(array $tags): void
    {
        $this->publisher->enqueueTags($tags);
    }

    public function purgeAll(): void
    {
        $this->purgeByTags($this->config->getAllSiteTags());
    }

    public function purgeByUrls(array $urls): void
    {
        $this->purgeByType('files', $urls);
    }

    public function purgeByType(string $type, array $values, ?string $zoneId = null): void
    {
        if (!in_array($type, ['tags', 'files'], true)) {
            throw new InputException(__('Unsupported Cloudflare purge type.'));
        }
        $this->publisher->enqueue($type, $values, $zoneId);
    }
}
