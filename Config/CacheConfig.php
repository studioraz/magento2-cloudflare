<?php

declare(strict_types=1);

namespace SR\Cloudflare\Config;

use Magento\Framework\App\Cache\StateInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\PageCache\Model\Cache\Type;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use SR\Cloudflare\Model\Worker\RoutePlanner;

class CacheConfig extends \SR\Gateway\Model\Config\Config
{
    public const EXT_ALIAS = 'srcloudflare';
    public const DEFAULT_PATH_GROUP = 'cache';
    public const WORKER_PATH_GROUP = 'worker';
    public const LEGACY_BYPASS_PATHS = 'srcloudflare/worker/bypass_paths';
    public const ZONE_SELECTION_PATH = 'srcloudflare/cache/zone_selection';

    /**
     * Cloudflare caching application type for system/full_page_cache/caching_application
     */
    public const CLOUDFLARE = 888;

    private const KEY_ZONE_ID = 'zone_id';
    private const KEY_ACCOUNT_ID = 'account_id';
    private const KEY_API_TOKEN = 'api_token';
    private const KEY_API_URL = 'api_url';
    private const KEY_ZONE_SELECTION = 'zone_selection';
    private const KEY_PURGE_BATCH_SIZE = 'purge_batch_size';
    private const KEY_PURGE_MAX_ATTEMPTS = 'purge_max_attempts';

    public const CLOUDFLARE_MAX_PURGE_OPERATIONS_PER_REQUEST = 100;
    public const DEFAULT_PURGE_MAX_ATTEMPTS = 10;

    private ?string $siteTag = null;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly StateInterface $cacheState,
        string $pathPattern = self::EXT_ALIAS . '/%s/%s'
    ) {
        parent::__construct($scopeConfig, $pathPattern);
    }

    /**
     * Check if Cloudflare is selected as the global caching application
     */
    public function isCloudflareApplication(): bool
    {
        return (int) $this->scopeConfig->getValue(PageCacheConfig::XML_PAGECACHE_TYPE) === self::CLOUDFLARE;
    }

    /**
     * Check if full_page_cache type is enabled in Cache Management
     */
    public function isPageCacheEnabled(): bool
    {
        return $this->cacheState->isEnabled(Type::TYPE_IDENTIFIER);
    }

    public function getZoneId(): ?string
    {
        return $this->getValue(self::KEY_ZONE_ID, self::DEFAULT_PATH_GROUP);
    }

    public function getApiToken(): ?string
    {
        if ($this->getAccountId() !== '') {
            return $this->getGlobalValue(self::KEY_API_TOKEN);
        }

        return $this->getValue(self::KEY_API_TOKEN, self::DEFAULT_PATH_GROUP);
    }

    public function getAccountId(): string
    {
        return strtolower(trim((string) $this->getGlobalValue(self::KEY_ACCOUNT_ID)));
    }

    public function getWorkerName(): string
    {
        return trim((string) $this->getGlobalValue('name', self::WORKER_PATH_GROUP));
    }

    /** @return list<string>|null Null selects every accessible zone. */
    public function getSelectedZoneIds(): ?array
    {
        $value = $this->getGlobalValue(self::KEY_ZONE_SELECTION);
        if ($value === null || $value === 'all') {
            return null;
        }
        if (!preg_match('/^[a-f0-9]{32}(?:,[a-f0-9]{32})*$/D', $value)) {
            return [];
        }

        return explode(',', $value);
    }

    public function isZoneSelectionEmpty(): bool
    {
        return $this->getGlobalValue(self::KEY_ZONE_SELECTION) === 'none';
    }

    private function getGlobalValue(string $field, string $group = self::DEFAULT_PATH_GROUP): ?string
    {
        return $this->scopeConfig->getValue(sprintf($this->pathPattern, $group, $field));
    }

    public function getApiUrl(): ?string
    {
        return $this->getValue(self::KEY_API_URL, self::DEFAULT_PATH_GROUP);
    }

    /** The Gateway logger and file handler read Debug through the generic config interface. */
    public function getValue(string $field, ?string $group = null, $storeId = null)
    {
        if ($field === self::KEY_CONFIG_DEBUG && ($group ?: self::DEFAULT_PATH_GROUP) === self::DEFAULT_PATH_GROUP) {
            return $this->getGlobalValue($field);
        }

        return parent::getValue($field, $group, $storeId);
    }

    public function isDebugEnabled(): bool
    {
        return (bool) $this->getValue(self::KEY_CONFIG_DEBUG, self::DEFAULT_PATH_GROUP);
    }

    public function isConfigured(): bool
    {
        return $this->isCloudflareApplication()
            && ($this->getAccountId() !== '' || !empty($this->getZoneId()))
            && !empty($this->getApiToken());
    }

    public function getResolvedApiUrl(): string
    {
        return sprintf((string) $this->getApiUrl(), (string) $this->getZoneId());
    }

    public function getPurgeBatchSize(): int
    {
        $value = (int) $this->getGlobalValue(self::KEY_PURGE_BATCH_SIZE);

        if ($value <= 0) {
            return self::CLOUDFLARE_MAX_PURGE_OPERATIONS_PER_REQUEST;
        }

        return min($value, self::CLOUDFLARE_MAX_PURGE_OPERATIONS_PER_REQUEST);
    }

    public function getPurgeRequestsPerSecond(): float
    {
        $rate = (float) $this->getGlobalValue('purge_requests_per_second');
        return $rate > 0 ? $rate : 5.0;
    }

    public function getPurgeBucketSize(): int
    {
        $size = (int) $this->getGlobalValue('purge_bucket_size');
        return $size > 0 ? $size : 25;
    }

    public function getPurgeMaxAttempts(): int
    {
        $value = (int) $this->getGlobalValue(self::KEY_PURGE_MAX_ATTEMPTS);

        if ($value <= 0) {
            return self::DEFAULT_PURGE_MAX_ATTEMPTS;
        }

        return $value;
    }

    // ─── Worker configuration getters (srcloudflare/worker/*) ───

    public function getWorkerDebug(): bool
    {
        return (bool) $this->getGlobalValue(self::KEY_CONFIG_DEBUG, self::WORKER_PATH_GROUP);
    }

    public function is404CacheEnabled(): bool
    {
        return (bool) $this->getGlobalValue('enable_404_cache', self::WORKER_PATH_GROUP);
    }

    public function getWorkerTtl(): int
    {
        $globalTtl = $this->scopeConfig->getValue(PageCacheConfig::XML_PAGECACHE_TTL);

        if ($globalTtl === null || $globalTtl === '') {
            return 86400;
        }

        return (int) $globalTtl;
    }

    /**
     * Use the storefront's URL settings even when deployment runs under a separate Admin hostname.
     *
     * @return list<string>
     */
    public function getStorefrontPrefixes(?string $domain = null): array
    {
        $prefixes = [];
        foreach ($this->storeManager->getStores() as $store) {
            foreach ([false, true] as $secure) {
                $url = $store->getBaseUrl('web', $secure);
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                if ($domain !== null && !RoutePlanner::matchesZone($host, $domain)) {
                    continue;
                }
                $prefix = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
                if (!$store->getConfig(Store::XML_PATH_USE_REWRITES) && !str_ends_with($prefix, '/index.php')) {
                    $prefix .= '/index.php';
                }
                if ($store->isUseStoreInUrl()) {
                    $prefix .= '/' . $store->getCode();
                }
                $prefixes[$prefix] = true;
            }
        }

        if (!$prefixes) {
            return [$this->scopeConfig->isSetFlag(Store::XML_PATH_USE_REWRITES) ? '' : '/index.php'];
        }
        return array_keys($prefixes);
    }

    /** @return list<string> */
    public function getLegacyBypassPaths(): array
    {
        return RoutePlanner::splitPaths((string) $this->scopeConfig->getValue(self::LEGACY_BYPASS_PATHS));
    }

    public function getWorkerRouteBypassPaths(): string
    {
        $paths = RoutePlanner::splitPaths((string) $this->getGlobalValue('bypass_paths', 'worker_routes'));
        foreach ($this->getLegacyBypassPaths() as $path) {
            if (RoutePlanner::isValidBypassPath($path)) {
                $paths[] = RoutePlanner::legacyPattern($path);
            }
        }
        return implode(',', array_unique($paths));
    }

    /**
     * Get hostname-based site-wide tag used for full cache flush
     * and to scope tags per site when multiple sites share the same Cloudflare zone.
     *
     * e.g. "all4pet.mystore.today" → "all4pet_mystore_today"
     */
    public function getSiteTag(): string
    {
        if ($this->siteTag === null) {
            try {
                $baseUrl = $this->storeManager->getStore()->getBaseUrl();
                $host = (string) parse_url($baseUrl, PHP_URL_HOST);
                $this->siteTag = str_replace(['.', '-'], '_', $host);
            } catch (\Exception) {
                $this->siteTag = 'default';
            }
        }

        return $this->siteTag;
    }

    /**
     * Get hostname-based site-wide tags for all stores.
     *
     * @return string[]
     */
    public function getAllSiteTags(): array
    {
        $tags = [];
        foreach ($this->storeManager->getStores() as $store) {
            $host = (string) parse_url($store->getBaseUrl(), PHP_URL_HOST);
            if ($host === '') {
                continue;
            }
            $tags[] = str_replace(['.', '-'], '_', $host);
        }

        $tags = array_values(array_unique($tags));

        return !empty($tags) ? $tags : [$this->getSiteTag()];
    }
}
