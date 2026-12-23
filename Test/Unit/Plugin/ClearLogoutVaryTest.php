<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Plugin;

use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\SensitiveCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Plugin\ClearLogoutVary;

class ClearLogoutVaryTest extends TestCase
{
    #[DataProvider('responses')]
    public function testOnlyClearsVaryForSuccessfulCloudflareLogout(
        string $action,
        int $status,
        bool $active,
        bool $clear
    ): void {
        $request = $this->createStub(Request::class);
        $request->method('getFullActionName')->willReturn($action);
        $response = $this->createStub(Http::class);
        $response->method('getStatusCode')->willReturn($status);
        $config = $this->createStub(CacheConfig::class);
        $config->method('isCloudflareApplication')->willReturn($active);
        $metadata = $this->createStub(CookieMetadataFactory::class);
        $cookie = $this->createMock(SensitiveCookieMetadata::class);
        $cookie->expects($clear ? self::once() : self::never())->method('setPath')->with('/')->willReturnSelf();
        $metadata->method('createSensitiveCookieMetadata')->willReturn($cookie);
        $cookies = $this->createMock(CookieManagerInterface::class);
        $cookies->expects($clear ? self::once() : self::never())->method('deleteCookie')
            ->with('X-Magento-Vary', $cookie);
        (new ClearLogoutVary($request, $config, $cookies, $metadata))->beforeSendResponse($response);
    }

    public static function responses(): array
    {
        return [
            'logout redirect' => ['customer_account_logout', 302, true, true],
            'failure' => ['customer_account_logout', 500, true, false],
            'other application' => ['customer_account_logout', 302, false, false],
            'next page' => ['customer_account_logoutSuccess', 200, true, false],
        ];
    }
}
