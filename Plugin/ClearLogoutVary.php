<?php

declare(strict_types=1);

namespace SR\Cloudflare\Plugin;

use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use SR\Cloudflare\Config\CacheConfig;

class ClearLogoutVary
{
    public function __construct(
        private readonly Request $request,
        private readonly CacheConfig $config,
        private readonly CookieManagerInterface $cookies,
        private readonly CookieMetadataFactory $metadata
    ) {
    }

    /**
     * Expire the signed-in vary cookie after PageCache sends it, even when /customer/* skips the Worker.
     */
    public function beforeSendResponse(Http $subject): void
    {
        if (strtolower((string) $this->request->getFullActionName()) !== 'customer_account_logout'
            || !$this->config->isCloudflareApplication()
            || $subject->headersSent()
            || $subject->getStatusCode() < 200
            || $subject->getStatusCode() >= 400
        ) {
            return;
        }

        $this->cookies->deleteCookie(
            Http::COOKIE_VARY_STRING,
            $this->metadata->createSensitiveCookieMetadata()->setPath('/')
        );
    }
}
