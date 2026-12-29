<?php

declare(strict_types=1);

namespace SR\Cloudflare\Plugin\Adminhtml;

use Magento\Config\Controller\Adminhtml\System\Config\Save;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\Structure\ElementVisibilityInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\PageCache\Model\Config as PageCacheConfig;
use SR\Cloudflare\Config\CacheConfig;

class FullPageCacheFields
{
    public function __construct(private readonly CacheConfig $cacheConfig)
    {
    }

    public function afterGetTooltip(Field $subject, mixed $tooltip): mixed
    {
        if ($subject->getPath() !== PageCacheConfig::XML_PAGECACHE_TTL
            || !$this->cacheConfig->isCloudflareApplication()
        ) {
            return $tooltip;
        }

        $notice = __(
            'Changing this TTL requires a Worker redeployment. Save the configuration and click Start Deploy in Cloudflare Cache.'
        );
        return $tooltip ? $tooltip . '<br/>' . $notice : $notice;
    }

    public function afterIsDisabled(ElementVisibilityInterface $subject, bool $disabled, string $path): bool
    {
        return $disabled || ($path === PageCacheConfig::XML_PAGECACHE_TYPE && $this->cacheConfig->isCloudflareApplication());
    }

    public function afterGetConfigData(Save $subject, array $config): array
    {
        if ($config['section'] === 'system') {
            $this->validateCacheApplication($config['groups']['full_page_cache']['fields']['caching_application'] ?? []);
        } elseif ($config['section'] === CacheConfig::EXT_ALIAS) {
            // Discard duplicate Magento fields submitted from a form opened before the upgrade.
            unset($config['groups']['cache']['groups']['magento_cache']);
        }

        return $config;
    }

    private function validateCacheApplication(array $field): void
    {
        if ($field === []) {
            return;
        }

        $requestedCloudflare = empty($field['inherit']) && (int) ($field['value'] ?? 0) === CacheConfig::CLOUDFLARE;
        if ($requestedCloudflare !== $this->cacheConfig->isCloudflareApplication()) {
            throw new LocalizedException(
                __('Use Start Deploy or Delete Worker in Cloudflare Cache to switch the Cloudflare CDN cache application.')
            );
        }
    }
}
