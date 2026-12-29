<?php

declare(strict_types=1);

namespace SR\Cloudflare\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Data\Form\Element\Renderer\RendererInterface;
use SR\Cloudflare\Model\Worker\CacheEngine;

class CacheSummary extends Template implements RendererInterface
{
    protected $_template = 'SR_Cloudflare::system/config/cache-summary.phtml';

    public function __construct(
        Context $context,
        private readonly CacheEngine $cacheEngine,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function render(AbstractElement $element): string
    {
        return $this->toHtml();
    }

    public function getSummary(): array
    {
        return $this->cacheEngine->getSummary();
    }

    public function isDefaultScope(): bool
    {
        return $this->getData('form')?->getScope() === Form::SCOPE_DEFAULT;
    }

    public function getSettingsUrl(): ?string
    {
        if (!$this->cacheEngine->isAllowed()) {
            return null;
        }

        return $this->getUrl('adminhtml/system_config/edit', [
            'section' => 'system',
            '_fragment' => 'system_full_page_cache-link',
        ]);
    }
}
