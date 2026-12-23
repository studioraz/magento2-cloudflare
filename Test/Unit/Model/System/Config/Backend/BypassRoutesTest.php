<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\System\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Model\System\Config\Backend\BypassRoutes;

class BypassRoutesTest extends TestCase
{
    private BypassRoutes $backend;

    protected function setUp(): void
    {
        $this->backend = $this->createBackend('', $this->createStub(WriterInterface::class));
    }

    private function createBackend(string $legacy, WriterInterface $writer): BypassRoutes
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(
            static fn(?string $path): ?string => $path === CacheConfig::LEGACY_BYPASS_PATHS ? $legacy : null
        );
        return new BypassRoutes(
            $context,
            $this->createStub(Registry::class),
            $scope,
            $this->createStub(TypeListInterface::class),
            $writer
        );
    }

    public function testLoadsStoredPathsAsRows(): void
    {
        $this->backend->setValue(" /api, \r\n/rest\n /feeds/ ")->afterLoad();

        self::assertSame([
            '_route_0' => ['path' => '/api'],
            '_route_1' => ['path' => '/rest'],
            '_route_2' => ['path' => '/feeds/'],
        ], $this->backend->getValue());
    }

    public function testSavesEditedRowsInExistingStorageFormat(): void
    {
        $this->backend->setValue([
            '__empty' => '',
            '_route_0' => ['path' => ' /rest '],
            '_new_route' => ['path' => '/feeds/*'],
            '_duplicate' => ['path' => '/feeds/*'],
            '_prefix' => ['path' => '/export*'],
            '_customer' => ['path' => '/customer/account/logout'],
        ])->beforeSave();

        self::assertSame('/rest,/feeds/*,/export*,/customer/account/logout', $this->backend->getValue());
    }

    public function testMergesOldExclusionsAndRetainsOnlyUnchangedSubstringRules(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $this->backend = $this->createBackend("/legacy\n/feeds/,fragment", $writer);
        $this->backend->setValue('/api,/feeds/*')->afterLoad();
        $rows = $this->backend->getValue();
        self::assertSame(['/api', '/feeds/*', '/legacy*', 'fragment'], array_column($rows, 'path'));

        $writer->expects(self::once())->method('save')
            ->with(CacheConfig::LEGACY_BYPASS_PATHS, '/feeds/,fragment');
        $rows['_route_2']['path'] = '/replacement/*';
        $this->backend->setValue($rows)->beforeSave()->afterSave();
        self::assertSame('/api,/feeds/*,/replacement/*', $this->backend->getValue());
    }

    public function testRemovingLegacyRowDoesNotLeaveAHiddenBypass(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects(self::once())->method('delete')->with(CacheConfig::LEGACY_BYPASS_PATHS);
        $this->backend = $this->createBackend('/legacy', $writer);
        $this->backend->setValue(['__empty' => ''])->beforeSave()->afterSave();
        self::assertSame('', $this->backend->getValue());
    }

    public function testRestoringSystemValueAlsoRemovesLegacyExclusions(): void
    {
        $writer = $this->createMock(WriterInterface::class);
        $writer->expects(self::once())->method('delete')->with(CacheConfig::LEGACY_BYPASS_PATHS);
        $this->createBackend('/legacy', $writer)->afterDelete();
    }

    public function testDeletingAllRowsClearsAdditionalRoutes(): void
    {
        $this->backend->setValue(['__empty' => ''])->beforeSave()->afterLoad();

        self::assertSame([], $this->backend->getValue());
    }

    #[DataProvider('invalidPaths')]
    public function testRejectsInvalidRows(string $path): void
    {
        $this->expectException(LocalizedException::class);
        $this->backend->setValue(['_route_0' => ['path' => $path]])->beforeSave();
    }

    public static function invalidPaths(): array
    {
        return [
            'multiple paths' => ['/api,/rest'],
            'catch all' => ['/*'],
            'root' => ['/'],
            'infix wildcard' => ['/feeds/*.xml'],
            'double wildcard' => ['/feeds/**'],
            'double slash' => ['//example.com'],
            'query string' => ['/feeds?a=1'],
            'fragment' => ['/feeds#test'],
            'malformed escape' => ['/bad%'],
            'encoded slash' => ['/api%2ffeeds'],
            'traversal' => ['/feeds/%2e%2e/*'],
            'absolute URL' => ['https://example.com/api'],
        ];
    }
}
