<?php

declare(strict_types=1);

namespace SR\Cloudflare\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\Worker\AdminLocation;
use SR\Cloudflare\Model\Worker\RoutePlanner;
use SR\Cloudflare\Model\ZoneDirectory;

class DefaultWorkerRoutes extends Field
{
    protected $_template = 'SR_Cloudflare::system/config/default-worker-routes.phtml';

    public function __construct(
        Context $context,
        private readonly AdminLocation $adminLocation,
        private readonly CacheConfig $cacheConfig,
        private readonly ZoneDirectory $zoneDirectory,
        SecureHtmlRenderer $secureRenderer,
        array $data = []
    ) {
        parent::__construct($context, $data, $secureRenderer);
    }

    /** @return list<string> */
    public function getDefaultPatterns(): array
    {
        $prefixes = [];
        foreach ($this->getSelectedDomains() as $domain) {
            $prefixes = array_merge($prefixes, $this->cacheConfig->getStorefrontPrefixes($domain));
        }
        return RoutePlanner::defaultPatterns(
            array_values(array_unique($prefixes ?: $this->cacheConfig->getStorefrontPrefixes()))
        );
    }

    /** @return list<string> */
    public function getAdminPatterns(): array
    {
        try {
            [$host, $path, $dedicated] = $this->adminLocation->resolve();
        } catch (LocalizedException) {
            return [];
        }

        $patterns = [$path . '*'];
        foreach ($this->getSelectedDomains() as $domain) {
            if ($dedicated && RoutePlanner::matchesZone($host, $domain)) {
                $patterns[] = $host . '/*';
                break;
            }
        }
        return $patterns;
    }

    /** @return list<string> */
    private function getSelectedDomains(): array
    {
        return array_values($this->zoneDirectory->getSelectedZones($this->zoneDirectory->getSavedZones() ?? []));
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        return $this->toHtml();
    }
}
