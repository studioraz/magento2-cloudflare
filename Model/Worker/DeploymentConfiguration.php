<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\Worker;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use SR\Cloudflare\Config\CacheConfig;

class DeploymentConfiguration
{
    public const SCRIPT = 'FPC-worker.js';
    public const COMPATIBILITY_DATE = '2024-11-11';

    public function __construct(
        private readonly CacheConfig $config,
        private readonly AdminLocation $adminLocation,
        private readonly RoutePlanner $planner,
        private readonly Json $json
    ) {
    }

    /**
     * Capture the exact script, bindings and routes before mutating Cloudflare.
     * The activation namespace and credentials are not administrator-controlled Worker settings.
     *
     * @param array<string, string> $zones Selected zone IDs and domains
     * @return array{script: string, bindings: array, plans: array, adminRoutes: array, hash: string}
     */
    public function build(array $zones): array
    {
        $file = dirname(__DIR__, 2) . '/CFWorker/' . self::SCRIPT;
        $script = is_readable($file) ? file_get_contents($file) : false;
        if ($script === false || $script === '') {
            throw new LocalizedException(__('Could not read the Cloudflare Worker script.'));
        }

        $paths = array_filter(
            array_map('trim', explode(',', $this->config->getWorkerBypassPaths())),
            static fn(string $path): bool => $path !== ''
        );
        sort($paths, SORT_STRING);
        $bindings = [
            'DEBUG' => $this->config->getWorkerDebug() ? 'true' : 'false',
            'DEFAULT_TTL' => (string) $this->config->getWorkerTtl(),
            'HFP_TTL' => (string) $this->config->getWorkerHfpTtl(),
            'BYPASS_PATHS' => implode(',', array_unique($paths)),
        ];

        $worker = $this->config->getWorkerName();
        $plans = $adminRoutes = [];
        if ($zones !== []) {
            [$host, $path, $dedicated] = $this->adminLocation->resolve();
            $bypass = $this->config->getWorkerRouteBypassPaths();
            foreach ($zones as $id => $domain) {
                $plans[$id] = $this->planner->plan($domain, $worker, $host, $path, $dedicated, $bypass);
                $adminRoutes[$id] = $this->planner->getAdminBypassPattern($domain, $host, $path, $dedicated);
            }
        }

        // Preserve the deployment order (bypass routes first). Only the comparison is order-independent.
        $sortedPlans = $plans;
        ksort($sortedPlans, SORT_STRING);
        foreach (array_keys($sortedPlans) as $id) {
            ksort($sortedPlans[$id], SORT_STRING);
        }
        $hash = hash('sha256', $this->json->serialize([
            'worker' => $worker,
            'script' => hash('sha256', $script),
            'compatibility_date' => self::COMPATIBILITY_DATE,
            'bindings' => $bindings,
            'routes' => $sortedPlans,
        ]));

        return compact('script', 'bindings', 'plans', 'adminRoutes', 'hash');
    }
}
