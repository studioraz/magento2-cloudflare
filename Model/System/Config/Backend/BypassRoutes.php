<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\System\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\Worker\RoutePlanner;

class BypassRoutes extends Value
{
    /** @var list<string>|null */
    private ?array $remainingLegacy = null;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly WriterInterface $writer,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    protected function _afterLoad(): void
    {
        parent::_afterLoad();
        $value = $this->getValue();
        $paths = RoutePlanner::splitPaths(is_string($value) ? $value : '');
        $rows = [];
        foreach (array_unique(array_merge($paths, $this->legacyPatterns())) as $path) {
            $rows['_route_' . count($rows)] = ['path' => $path];
        }

        $this->setValue($rows);
    }

    public function beforeSave()
    {
        $rows = $this->getValue();
        if (!is_array($rows)) {
            throw new LocalizedException(__('Enter one Worker bypass path per row.'));
        }
        unset($rows['__empty']);

        $legacy = $this->legacyPatterns();
        $paths = [];
        foreach ($rows as $row) {
            $path = $row['path'] ?? null;
            $path = is_string($path) ? trim($path) : '';
            if (!RoutePlanner::isValidBypassPath($path) && !in_array($path, $legacy, true)) {
                throw new LocalizedException(__(
                    'Enter a path such as /feeds, /feeds/* or /feeds*. Use * only at the end and omit the domain and query.'
                ));
            }
            $paths[] = $path;
        }

        // Retain substring matching only for unchanged legacy rows. New rows are always routes.
        $this->remainingLegacy = array_map('strval', array_keys(array_intersect($legacy, $paths)));
        $this->setValue(implode(',', array_unique(array_filter($paths, [RoutePlanner::class, 'isValidBypassPath']))));
        return parent::beforeSave();
    }

    public function afterSave()
    {
        if ($this->remainingLegacy !== null && count($this->remainingLegacy) < count($this->legacyPatterns())) {
            if ($this->remainingLegacy) {
                $this->writer->save(CacheConfig::LEGACY_BYPASS_PATHS, implode(',', $this->remainingLegacy));
            } else {
                $this->writer->delete(CacheConfig::LEGACY_BYPASS_PATHS);
            }
        }
        return parent::afterSave();
    }

    public function afterDelete()
    {
        if ($this->legacyPatterns()) {
            $this->writer->delete(CacheConfig::LEGACY_BYPASS_PATHS);
        }
        return parent::afterDelete();
    }

    /** @return array<string|int, string> Original substring => displayed pattern */
    private function legacyPatterns(): array
    {
        $paths = RoutePlanner::splitPaths((string) $this->_config->getValue(CacheConfig::LEGACY_BYPASS_PATHS));
        return array_combine($paths, array_map([RoutePlanner::class, 'legacyPattern'], $paths));
    }
}
