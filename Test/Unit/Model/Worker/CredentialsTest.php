<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\Worker;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\CloudflareApiException;
use SR\Cloudflare\Model\CloudflareApi;
use SR\Cloudflare\Model\Worker\Credentials;
use SR\Cloudflare\Model\ZoneDirectory;

class CredentialsTest extends TestCase
{
    #[DataProvider('previewCredentials')]
    public function testPreviewsOnlyTheEnteredAccountAndToken(string $input, string $expected, array $zones): void
    {
        $account = str_repeat('b', 32);
        $config = $this->createMock(CacheConfig::class);
        $config->expects($input === '******' ? self::once() : self::never())->method('getApiToken')->willReturn('saved');
        $config->expects(self::never())->method('getSelectedZoneIds');
        $api = $this->createMock(CloudflareApi::class);
        $api->expects(self::once())->method('verifyToken')->with($account, $expected);
        $api->expects(self::once())->method('getZones')->with($account, $expected)->willReturn($zones);
        $api->expects(self::never())->method('request');

        self::assertSame($zones, (new Credentials($config, $api))->verify(strtoupper($account), $input));
    }

    public static function previewCredentials(): array
    {
        return [
            'draft' => ['new-token', 'new-token', ['zone-a' => 'example.com']],
            'unchanged mask' => ['******', 'saved', ['zone-b' => 'example.org']],
            'active but no zones' => ['new-token', 'new-token', []],
        ];
    }

    #[DataProvider('missingToken')]
    public function testDoesNotFallBackToStoredCredentialsForAnEmptyInput(string $input, ?string $stored): void
    {
        $config = $this->createStub(CacheConfig::class);
        $config->method('getApiToken')->willReturn($stored);
        $api = $this->createMock(CloudflareApi::class);
        $api->expects(self::never())->method('verifyToken');
        $api->expects(self::never())->method('getZones');
        $this->expectExceptionMessage('Enter a Cloudflare API token.');
        (new Credentials($config, $api))->verify(str_repeat('b', 32), $input);
    }

    public static function missingToken(): array
    {
        return [
            'cleared' => ['', 'saved'],
            'whitespace' => ['  ', 'saved'],
            'missing stored value' => ['******', null],
        ];
    }

    #[DataProvider('purgeOutcomes')]
    public function testChecksPurgePermissionDuringDeployment(bool $fails): void
    {
        $api = $this->createMock(CloudflareApi::class);
        $api->expects(self::once())->method('request')->willReturnCallback(
            static function (string $method, string $path, array $body) use ($fails): array {
                self::assertSame('POST', $method);
                self::assertSame('/zones/zone-a/purge_cache', $path);
                self::assertMatchesRegularExpression('/^sr-cloudflare-test-[a-f0-9]{32}$/', $body['tags'][0]);
                if ($fails) {
                    throw new CloudflareApiException(__('Forbidden.'), 403);
                }
                return [];
            }
        );
        if ($fails) {
            $this->expectException(LocalizedException::class);
            $this->expectExceptionMessage('Could not verify Cache Purge in example.com.');
        }
        (new Credentials($this->createStub(CacheConfig::class), $api))->checkPurge(['zone-a' => 'example.com']);
    }

    public static function purgeOutcomes(): array
    {
        return ['accepted' => [false], 'forbidden' => [true]];
    }

    #[DataProvider('inaccessibleZoneSelections')]
    public function testNamesInaccessibleZonesBeforeCheckingPurge(?array $selection, array $routes): void
    {
        $availableZones = ['zone-a' => 'example.com'];
        $config = $this->createStub(CacheConfig::class);
        $config->method('getSelectedZoneIds')->willReturn($selection);
        $api = $this->createMock(CloudflareApi::class);
        $api->expects(self::never())->method('request');
        $directoryFlags = $this->createStub(FlagManager::class);
        $directoryFlags->method('getFlagData')->willReturn(['routes' => $routes]);
        $directory = new ZoneDirectory($config, $api, $directoryFlags);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The Cloudflare token cannot access the following Zone IDs: zone-b.');
        $directory->assertSelectedZonesAvailable($availableZones);
    }

    public static function inaccessibleZoneSelections(): array
    {
        return [
            'explicit selection' => [['zone-a', 'zone-b'], []],
            'Select All with a previously deployed zone' => [
                null,
                ['zone-b' => ['route-b' => ['pattern' => 'example.org/*', 'script' => 'magento-fpc']]],
            ],
        ];
    }
}
