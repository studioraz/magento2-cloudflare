<?php

declare(strict_types=1);

namespace SR\Cloudflare\Plugin;

use Magento\Framework\App\Response\Http;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use SR\Cloudflare\Config\CacheConfig;

class AddCacheTagHeader
{
    public function __construct(
        private readonly CacheConfig $config,
        private readonly bool $requirePublicTags = false
    ) {
    }

    /**
     * Copy X-Magento-Tags into Cache-Tag header with a site-wide tag prepended.
     *
     * Runs before Magento's BuiltinPlugin/VarnishPlugin (sortOrder=-10 vs their default 0)
     * so the header is captured before Kernel::process() clears X-Magento-Tags.
     *
     * The site-wide tag (hostname) enables full-cache flush by tag
     * without purge_everything (which would also wipe Image Transformations cache).
     */
    public function afterRenderResult(
        ResultInterface $subject,
        ResultInterface $result,
        ResponseInterface $response
    ): ResultInterface {
        if (!$response instanceof Http) {
            return $result;
        }

        $this->addCacheTagHeader($response);

        return $result;
    }

    /**
     * Include tags from direct HTTP responses and tags added after result rendering.
     */
    public function beforeSendResponse(Http $subject): void
    {
        $this->addCacheTagHeader($subject);
    }

    private function addCacheTagHeader(Http $response): void
    {
        if (!$this->config->isCloudflareApplication()) {
            return;
        }
        $magentoTags = $response->getHeader('X-Magento-Tags');
        $value = is_object($magentoTags) ? $magentoTags->getFieldValue() : (string) $magentoTags;
        // GraphQlCache opts in with public headers and resolver tags. Never rely on the Worker's default TTL here.
        if ($this->requirePublicTags) {
            $policy = $response->getHeader('Cache-Control');
            if (trim($value) === ''
                || !$policy
                || !preg_match('/(?:^|,)\s*public\s*(?:,|$)/i', $policy->getFieldValue())
            ) {
                return;
            }
        }

        if ($this->config->isPageCacheEnabled()) {
            $response->setHeader('X-SR-Cloudflare-FPC', '1', true);
        }

        if ($value === '') {
            return;
        }

        $tags = explode(',', $value);
        array_unshift($tags, $this->config->getSiteTag());
        $response->setHeader('Cache-Tag', implode(',', $tags), true);
    }
}
