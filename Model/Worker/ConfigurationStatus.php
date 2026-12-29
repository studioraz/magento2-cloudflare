<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\Worker;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\FlagManager;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\ZoneDirectory;

class ConfigurationStatus
{
    public const CURRENT = 'current';
    public const REQUIRED = 'required';
    public const INCOMPLETE = 'incomplete';
    public const UNVERIFIED = 'unverified';
    public const NOT_DEPLOYED = 'not_deployed';
    public const INACTIVE = 'inactive';

    public function __construct(
        private readonly CacheConfig $config,
        private readonly ZoneDirectory $directory,
        private readonly FlagManager $flags,
        private readonly DeploymentConfiguration $configuration
    ) {
    }

    /** Compare against the active version already fetched for the Full Page Cache summary. */
    public function forDeployment(?array $deployment, bool $lookupSucceeded = true): string
    {
        $snapshot = $this->snapshot();
        if ($snapshot['status'] === self::INCOMPLETE) {
            return self::INCOMPLETE;
        }
        if (!$lookupSucceeded) {
            return $snapshot['status'] === self::REQUIRED ? self::REQUIRED : self::UNVERIFIED;
        }
        if ($deployment === null) {
            return self::NOT_DEPLOYED;
        }
        if ($snapshot['status'] === self::NOT_DEPLOYED) {
            return self::UNVERIFIED;
        }
        if ($snapshot['status'] === self::CURRENT && $deployment['versions'] !== $snapshot['versions']) {
            return self::UNVERIFIED;
        }
        return $snapshot['status'];
    }

    /**
     * Local comparison only. Saving system configuration must never contact Cloudflare.
     *
     * @return array{status: string, hash: ?string, versions: string[]}
     */
    public function snapshot(): array
    {
        $result = ['status' => self::NOT_DEPLOYED, 'hash' => null, 'versions' => []];
        if ($this->config->getAccountId() === '') {
            return $result;
        }
        $state = $this->flags->getFlagData($this->directory->getDeploymentKey());
        if (($state['worker'] ?? null) !== $this->config->getWorkerName()) {
            return $result;
        }

        if (!empty($state['worker_deleted']) || !empty($state['deployment_incomplete'])) {
            $result['status'] = self::INCOMPLETE;
            return $result;
        }

        $result['status'] = self::UNVERIFIED;
        $available = $this->directory->getSavedZones();
        if ($available === null || $this->directory->getUnavailableZoneIds($available)) {
            return $result;
        }
        $selected = $this->directory->getSelectedZones($available);
        if (!$selected && !array_filter($state['routes'] ?? []) && empty($state['unmanaged_zones'])) {
            $result['status'] = self::INACTIVE;
            return $result;
        }

        try {
            $result['hash'] = $this->configuration->build($selected)['hash'];
        } catch (LocalizedException $exception) {
            return $result;
        }

        // Older managed installations have no baseline. Never assume that they match.
        if (isset($state['configuration_hash'])) {
            $result['versions'] = $state['deployed_versions'] ?? [];
            $result['status'] = hash_equals($state['configuration_hash'], $result['hash'])
                ? self::CURRENT
                : self::REQUIRED;
        } elseif (!$selected) {
            $result['status'] = self::REQUIRED;
        }

        return $result;
    }
}
