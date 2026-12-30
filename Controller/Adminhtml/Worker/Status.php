<?php

declare(strict_types=1);

namespace SR\Cloudflare\Controller\Adminhtml\Worker;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\CloudflareApiException;
use SR\Cloudflare\Model\CloudflareApi;
use SR\Cloudflare\Model\Worker\CacheEngine;
use SR\Cloudflare\Model\Worker\ConfigurationStatus;
use SR\Cloudflare\Model\Worker\Delete as DeleteWorker;
use SR\Cloudflare\Model\Worker\Deploy as DeployWorker;
use SR\Cloudflare\Model\ZoneDirectory;

class Status extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'SR_Cloudflare::srcloudflare_settings';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly CacheConfig $config,
        private readonly CloudflareApi $api,
        private readonly ZoneDirectory $zones,
        private readonly DeleteWorker $deleteWorker,
        private readonly DeployWorker $deployWorker,
        private readonly CacheEngine $cacheEngine,
        private readonly ConfigurationStatus $configurationStatus
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        $data = $this->cacheEngine->getSummary();
        if ($this->config->getAccountId() === '' || !$this->config->getApiToken()) {
            return $result->setData($data + [
                'configurationStatus' => 'not_configured',
                'error' => (string) __('Save the Cloudflare Account ID and API token first.'),
            ]);
        }

        $zones = $this->zones->getSavedZones();
        // A newly saved account or token has no directory yet. Never reuse a browser preview.
        if (!$zones || $this->zones->getUnavailableZoneIds($zones)) {
            try {
                $zones = $this->zones->refresh();
            } catch (CloudflareApiException $exception) {
                $data['zoneError'] = $exception->getMessage();
            }
        }
        $data += [
            'zones' => $zones,
            'unavailableZoneIds' => $zones === null ? [] : $this->zones->getUnavailableZoneIds($zones),
            'canDelete' => $this->deleteWorker->canDelete(),
            'canDeploy' => $this->deployWorker->canDeploy(),
        ];
        try {
            $data['deployment'] = $this->api->getActiveDeployment();
            $data['configurationStatus'] = $this->configurationStatus->forDeployment($data['deployment']);
        } catch (CloudflareApiException $exception) {
            $data['configurationStatus'] = $this->configurationStatus->forDeployment(null, false);
            $data['error'] = $exception->getMessage();
        }
        return $result->setData($data);
    }
}
