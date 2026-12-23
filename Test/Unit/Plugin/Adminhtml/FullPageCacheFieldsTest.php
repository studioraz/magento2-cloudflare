<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Plugin\Adminhtml;

use Magento\Config\Controller\Adminhtml\System\Config\Save;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\Structure\ElementVisibilityInterface;
use Magento\Framework\App\Cache\StateInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Magento\Store\Model\StoreManagerInterface;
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
        $field = $this->createMock(Field::class);
        $field->method('getPath')->willReturn($path);
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->with(PageCacheConfig::XML_PAGECACHE_TYPE)->willReturn((string) $engine);
        $config = new CacheConfig(
            $scope,
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(StateInterface::class)
        );
        $plugin = new FullPageCacheFields(
            $this->createMock(AuthorizationInterface::class),
            $this->createMock(SettingChecker::class),
            $config
        );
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
            'alias already has a tooltip' => ['srcloudflare/cache/magento_cache/ttl', CacheConfig::CLOUDFLARE, false],
            'unrelated field' => [PageCacheConfig::XML_PAGECACHE_TYPE, CacheConfig::CLOUDFLARE, false],
        ];
    }

    #[DataProvider('ttlValues')]
    public function testPreservesTheSubmittedTtlForNativeValidation(array $submitted): void
    {
        $config = $this->makeConfig();
        $config['groups']['cache']['groups']['magento_cache']['fields']['ttl'] = $submitted;

        $result = $this->createPlugin()->afterGetConfigData($this->createMock(Save::class), $config);

        self::assertSame($submitted, $result['groups']['cache']['groups']['magento_cache']['fields']['ttl']);
    }

    public static function ttlValues(): array
    {
        return [
            'empty' => [['value' => '']],
            'zero' => [['value' => '0']],
            'restore' => [['inherit' => '1']],
        ];
    }

    public function testDisablesAliasesForRolesWithoutSystemAccessAndIgnoresTheirSubmittedValues(): void
    {
        $plugin = $this->createPlugin(allowed: false);
        $visibility = $this->createMock(ElementVisibilityInterface::class);
        self::assertTrue(
            $plugin->afterIsDisabled($visibility, false, 'srcloudflare/cache/magento_cache/caching_application')
        );
        self::assertTrue($plugin->afterIsDisabled($visibility, false, 'srcloudflare/cache/magento_cache/ttl'));
        self::assertFalse($plugin->afterIsDisabled($visibility, false, 'srcloudflare/cache/active'));

        $result = $plugin->afterGetConfigData($this->createMock(Save::class), $this->makeConfig());
        self::assertSame(['active' => ['value' => '1']], $result['groups']['cache']['fields']);
        self::assertSame([], $result['groups']['cache']['groups']['magento_cache']['fields']);
    }

    public function testIgnoresWebsiteOverridesAndDeploymentLockedSettings(): void
    {
        $plugin = $this->createPlugin(lockedPath: PageCacheConfig::XML_PAGECACHE_TTL);
        $save = $this->createMock(Save::class);
        $config = $this->makeConfig();

        $result = $plugin->afterGetConfigData($save, $config);
        self::assertSame(
            ['caching_application' => ['value' => '2']],
            $result['groups']['cache']['groups']['magento_cache']['fields']
        );

        $config['website'] = 'base';
        $result = $plugin->afterGetConfigData($save, $config);
        self::assertSame([], $result['groups']['cache']['groups']['magento_cache']['fields']);
    }

    public function testLeavesTheNativeConfigurationPageAlone(): void
    {
        $config = ['section' => 'system', 'groups' => ['full_page_cache' => ['fields' => ['ttl' => ['value' => '600']]]]];

        self::assertSame($config, $this->createPlugin()->afterGetConfigData($this->createMock(Save::class), $config));
    }

    #[DataProvider('applicationSections')]
    public function testRejectsManualCloudflareActivation(string $section): void
    {
        $config = $section === 'system'
            ? ['section' => $section, 'groups' => ['full_page_cache' => ['fields' => []]]]
            : $this->makeConfig();
        if ($section === 'system') {
            $config['groups']['full_page_cache']['fields']['caching_application'] = ['value' => '3'];
        } else {
            $config['groups']['cache']['groups']['magento_cache']['fields']['caching_application'] = ['value' => '3'];
        }

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Use Start Deploy or Delete Worker');
        $this->createPlugin()->afterGetConfigData($this->createMock(Save::class), $config);
    }

    public static function applicationSections(): array
    {
        return [['system'], ['srcloudflare']];
    }

    private function makeConfig(): array
    {
        return [
            'section' => 'srcloudflare',
            'groups' => ['cache' => [
                'fields' => ['active' => ['value' => '1']],
                'groups' => ['magento_cache' => ['fields' => [
                    'caching_application' => ['value' => '2'],
                    'ttl' => ['value' => '900'],
                ]]],
            ]],
        ];
    }

    private function createPlugin(bool $allowed = true, ?string $lockedPath = null): FullPageCacheFields
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->with('Magento_Config::config_system')->willReturn($allowed);
        $checker = $this->createMock(SettingChecker::class);
        $checker->method('isReadOnly')->willReturnCallback(static fn(string $path): bool => $path === $lockedPath);

        return new FullPageCacheFields($authorization, $checker, $this->createMock(CacheConfig::class));
    }
}
