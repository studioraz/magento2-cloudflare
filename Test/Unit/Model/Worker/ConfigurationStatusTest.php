<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\Worker;

use Magento\Framework\FlagManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\CloudflareApi;
use SR\Cloudflare\Model\Worker\ConfigurationStatus;
use SR\Cloudflare\Model\Worker\DeploymentConfiguration;
use SR\Cloudflare\Model\ZoneDirectory;

class ConfigurationStatusTest extends TestCase
{
    private const ACTIVE = ['versions' => ['active']];
    private const MANAGED = ['worker' => 'magento-fpc', 'routes' => ['a' => ['route']]];
    private const SUCCESS = self::MANAGED + ['configuration_hash' => 'original', 'deployed_versions' => ['active']];

    #[DataProvider('cases')]
    public function testDeploymentStatus(
        string $expected,
        array $state,
        ?array $deployment,
        string $hash = 'original',
        ?array $selection = null,
        bool $lookupSucceeded = true
    ): void {
        $config = $this->createMock(CacheConfig::class);
        $config->method('getAccountId')->willReturn('account');
        $config->method('getWorkerName')->willReturn('magento-fpc');
        $config->method('getSelectedZoneIds')->willReturn($selection);
        $api = $this->createMock(CloudflareApi::class);
        $api->expects(self::never())->method('getZones');
        $flags = $this->createMock(FlagManager::class);
        $flags->expects(self::never())->method('saveFlag');
        $flags->method('getFlagData')->willReturnCallback(
            static fn(string $id) => str_starts_with($id, 'sr_cf_zones_') ? ['a' => 'example.org'] : $state
        );
        $configuration = $this->createMock(DeploymentConfiguration::class);
        $configuration->method('build')->willReturn(['hash' => $hash]);
        $directory = new ZoneDirectory($config, $api, $flags);

        $status = new ConfigurationStatus($config, $directory, $flags, $configuration);
        self::assertSame($expected, $status->forDeployment($deployment, $lookupSucceeded));
    }

    public static function cases(): array
    {
        return [
            'remote unavailable' => ['unverified', self::SUCCESS, null, 'original', null, false],
            'pending despite API failure' => ['required', self::SUCCESS, null, 'changed', null, false],
            'first install' => ['not_deployed', [], null],
            'missing remote deployment' => ['not_deployed', self::SUCCESS, null],
            'external Worker' => ['unverified', [], self::ACTIVE],
            'older installation' => ['unverified', self::MANAGED, self::ACTIVE],
            'matches' => ['current', self::SUCCESS, self::ACTIVE],
            'changed' => ['required', self::SUCCESS, self::ACTIVE, 'changed'],
            'external version' => ['unverified', self::SUCCESS, ['versions' => ['external']]],
            'inaccessible selection' => ['unverified', self::SUCCESS, self::ACTIVE, 'original', ['b']],
            'incomplete first deployment' => ['incomplete', self::MANAGED + ['deployment_incomplete' => true], null],
            'old hash still matches after failure' => [
                'incomplete', self::SUCCESS + ['deployment_incomplete' => true], self::ACTIVE,
            ],
            'delete cleanup pending' => ['incomplete', self::SUCCESS + ['worker_deleted' => true], null],
            'zones removed' => ['inactive', ['worker' => 'magento-fpc'], self::ACTIVE, 'original', []],
        ];
    }
}
