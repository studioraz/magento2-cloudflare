<?php

declare(strict_types=1);

namespace SR\Cloudflare\Plugin;

use Magento\Cms\Controller\Noroute\Index;
use Magento\Customer\Model\Context as CustomerContext;
use Magento\Framework\App\Http\Context;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\Page;
use SR\Cloudflare\Config\CacheConfig;

class CacheNotFoundPage
{
    public function __construct(
        private readonly CacheConfig $config,
        private readonly Context $context,
        private readonly MaintenanceMode $maintenanceMode
    ) {
    }

    /**
     * The CMS controller queues a no-store header on its result. Replace it only for a
     * cacheable guest page, before any subsequent response policies are applied.
     */
    public function afterExecute(Index $subject, ResultInterface $result): ResultInterface
    {
        if (!$result instanceof Page
            || !$this->config->isCloudflareApplication()
            || !$this->config->isPageCacheEnabled()
            || !$this->config->is404CacheEnabled()
            || $this->maintenanceMode->isOn()
        ) {
            return $result;
        }

        $request = $subject->getRequest();
        $ttl = $this->config->getWorkerTtl();
        if ($ttl > 0
            && $request instanceof Http
            && ($request->isGet() || $request->isHead())
            && !$request->isAjax()
            && !$request->getHeader('Authorization')
            && !$this->context->getValue(CustomerContext::CONTEXT_AUTH)
            && $result->getLayout()->isCacheable()
        ) {
            $result->setHeader('Cache-Control', 'public, max-age=0, s-maxage=' . $ttl, true);
        }

        return $result;
    }
}
