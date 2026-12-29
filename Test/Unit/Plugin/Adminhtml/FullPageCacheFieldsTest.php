<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Plugin\Adminhtml;

use Magento\Config\Controller\Adminhtml\System\Config\Save;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\Structure\ElementVisibilityInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\PageCache\Model\Config as PageCacheConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Plugin\Adminhtml\FullPageCacheFields;

class FullPageCacheFieldsTest extends TestCase
{
    #[DataProvider('tooltipCases')]
    public function testRedeployTooltipIsLimitedToNativeTtlWithCloudflare(
        string $path,
        int $engine,
        bool $expected
    ): void {
        $field = $this->createStub(Field::class);
        $field->method('getPath')->willReturn($path);
        $plugin = $this->createPlugin($engine === CacheConfig::CLOUDFLARE);
        $original = __('Existing tooltip');
        $result = $plugin->afterGetTooltip($field, $original);
        if ($expected) {
            self::assertStringContainsString('Start Deploy', (string) $plugin->afterGetTooltip($field, ''));
            self::assertStringStartsWith('Existing tooltip<br/>', (string) $result);
            self::assertStringContainsString('Start Deploy', (string) $result);
        } else {
            self::assertSame($original, $result);
            self::assertSame('', $plugin->afterGetTooltip($field, ''));
        }
    }

    public static function tooltipCases(): array
    {
        return [
            'Cloudflare' => [PageCacheConfig::XML_PAGECACHE_TTL, CacheConfig::CLOUDFLARE, true],
            'Built-in' => [PageCacheConfig::XML_PAGECACHE_TTL, PageCacheConfig::BUILT_IN, false],
            'Varnish' => [PageCacheConfig::XML_PAGECACHE_TTL, PageCacheConfig::VARNISH, false],
            'unrelated field' => [PageCacheConfig::XML_PAGECACHE_TYPE, CacheConfig::CLOUDFLARE, false],
        ];
    }

    public function testDiscardsFormerMagentoFieldsAndPreservesCloudflareSettings(): void
    {
        $config = [
            'section' => 'srcloudflare',
            'groups' => [
                'cache' => ['fields' => ['debug' => ['value' => '1']]],
                'worker' => ['fields' => ['name' => ['value' => 'example']]],
            ],
        ];
        $staleForm = $config;
        $staleForm['groups']['cache']['groups']['magento_cache']['fields'] = [
            'caching_application' => ['value' => '3'],
            'ttl' => ['value' => '900'],
        ];

        $result = $this->createPlugin()->afterGetConfigData($this->createStub(Save::class), $staleForm);

        self::assertArrayNotHasKey('magento_cache', $result['groups']['cache']['groups']);
        self::assertSame($config['groups']['cache']['fields'], $result['groups']['cache']['fields']);
        self::assertSame($config['groups']['worker'], $result['groups']['worker']);
    }

    public function testCloudflareOnlyLocksTheNativeApplicationSelector(): void
    {
        $visibility = $this->createStub(ElementVisibilityInterface::class);
        $plugin = $this->createPlugin(true);

        self::assertTrue($plugin->afterIsDisabled($visibility, false, PageCacheConfig::XML_PAGECACHE_TYPE));
        self::assertFalse($plugin->afterIsDisabled($visibility, false, PageCacheConfig::XML_PAGECACHE_TTL));
        self::assertTrue($plugin->afterIsDisabled($visibility, true, PageCacheConfig::XML_PAGECACHE_TTL));
        self::assertFalse($this->createPlugin()->afterIsDisabled($visibility, false, PageCacheConfig::XML_PAGECACHE_TYPE));
    }

    public function testPreservesNativeTtlChangesWhileCloudflareIsSelected(): void
    {
        $config = ['section' => 'system', 'groups' => ['full_page_cache' => ['fields' => ['ttl' => ['value' => '600']]]]];

        self::assertSame($config, $this->createPlugin(true)->afterGetConfigData($this->createStub(Save::class), $config));
    }

    public function testAllowsSelectingAnotherCacheApplicationWithId3(): void
    {
        $config = ['section' => 'system'];
        $config['groups']['full_page_cache']['fields']['caching_application'] = ['value' => '3'];

        self::assertSame($config, $this->createPlugin()->afterGetConfigData($this->createStub(Save::class), $config));
    }

    #[DataProvider('manualSwitches')]
    public function testRejectsManualCloudflareSwitches(bool $cloudflare, array $application): void
    {
        $config = ['section' => 'system'];
        $config['groups']['full_page_cache']['fields']['caching_application'] = $application;

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Use Start Deploy or Delete Worker');
        $this->createPlugin($cloudflare)->afterGetConfigData($this->createStub(Save::class), $config);
    }

    public static function manualSwitches(): array
    {
        return [
            'activate' => [false, ['value' => (string) CacheConfig::CLOUDFLARE]],
            'deactivate' => [true, ['value' => '2']],
            'restore default' => [true, ['inherit' => '1']],
        ];
    }

    private function createPlugin(bool $cloudflare = false): FullPageCacheFields
    {
        $config = $this->createStub(CacheConfig::class);
        $config->method('isCloudflareApplication')->willReturn($cloudflare);
        return new FullPageCacheFields($config);
    }
}
