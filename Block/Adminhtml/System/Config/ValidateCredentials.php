<?php

declare(strict_types=1);

namespace SR\Cloudflare\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class ValidateCredentials extends Field
{
    protected $_template = 'SR_Cloudflare::system/config/validate-credentials.phtml';

    protected function _getElementHtml(AbstractElement $element): string
    {
        $this->setData('button_id', $element->getHtmlId());
        return $this->toHtml();
    }
}
