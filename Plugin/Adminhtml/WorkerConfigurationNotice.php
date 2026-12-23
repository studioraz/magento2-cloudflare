<?php

declare(strict_types=1);

namespace SR\Cloudflare\Plugin\Adminhtml;

use Magento\Config\Model\Config;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Message\ManagerInterface;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\Worker\ConfigurationStatus;

class WorkerConfigurationNotice
{
    public function __construct(
        private readonly ConfigurationStatus $status,
        private readonly ManagerInterface $messages,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * Compare effective values across Magento's config reinitialization. Raw form values can
     * contain inherited defaults, generated row IDs and reordered paths.
     */
    public function aroundSave(Config $subject, callable $proceed): Config
    {
        if (!in_array($subject->getSection(), [CacheConfig::EXT_ALIAS, 'system'], true)
            || $subject->getWebsite() || $subject->getStore()
            || !$this->authorization->isAllowed('SR_Cloudflare::srcloudflare_settings')
        ) {
            return $proceed();
        }

        $before = $this->status->snapshot();
        $result = $proceed();
        if ($before['hash'] === null) {
            return $result;
        }

        $after = $this->status->snapshot();
        if ($after['hash'] !== null && $after['hash'] !== $before['hash']
            && in_array($after['status'], [ConfigurationStatus::REQUIRED, ConfigurationStatus::UNVERIFIED], true)
        ) {
            $this->messages->addComplexWarningMessage('srCloudflareRedeploy');
        }

        return $result;
    }
}
