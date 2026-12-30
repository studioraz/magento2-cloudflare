<?php

declare(strict_types=1);

namespace SR\Cloudflare\Controller\Adminhtml\Worker;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\CloudflareApiException;
use SR\Cloudflare\Model\Worker\Credentials;
use SR\Cloudflare\Model\ZoneDirectory;

class Verify extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'SR_Cloudflare::srcloudflare_settings';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly Credentials $credentials,
        private readonly ZoneDirectory $zones,
        private readonly CacheConfig $config
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        $account = $this->getRequest()->getPostValue('account_id');
        $token = $this->getRequest()->getPostValue('api_token');
        if (!is_string($account) || !is_string($token)) {
            return $result->setData(['error' => (string) __('Enter your Cloudflare Account ID and API token.')]);
        }
        try {
            $zones = $this->credentials->verify($account, $token);
            $saved = $token === Credentials::TOKEN_MASK && strtolower(trim($account)) === $this->config->getAccountId();
            return $result->setData([
                'zones' => $zones,
                'unavailableZoneIds' => $saved ? $this->zones->getUnavailableZoneIds($zones) : [],
            ]);
        } catch (CloudflareApiException $exception) {
            $message = match ($exception->getCode()) {
                401, 403 => __('Access denied. Check the Account ID, API token and Zone Read permission.'),
                429 => __('Cloudflare is limiting requests. Please try again later.'),
                default => $exception->getMessage(),
            };
            return $result->setData(['error' => (string) $message]);
        } catch (LocalizedException $exception) {
            return $result->setData(['error' => $exception->getMessage()]);
        }
    }
}
