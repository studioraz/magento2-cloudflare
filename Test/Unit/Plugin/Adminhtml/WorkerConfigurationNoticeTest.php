<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Plugin\Adminhtml;

use Magento\Config\Model\Config;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Model\Worker\ConfigurationStatus;
use SR\Cloudflare\Plugin\Adminhtml\WorkerConfigurationNotice;

class WorkerConfigurationNoticeTest extends TestCase
{
    #[DataProvider('saves')]
    public function testWarnsOnlyForNewPendingChanges(
        string $section,
        ?string $before,
        ?string $after,
        string $status,
        bool $warn,
        string $website = '',
        bool $allowed = true
    ): void {
        $subject = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $subject->setData(['section' => $section, 'website' => $website]);
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn($allowed);
        $service = $this->createMock(ConfigurationStatus::class);
        $service->method('snapshot')->willReturn(
            ['hash' => $before],
            ['hash' => $after, 'status' => $status]
        );
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($warn ? self::once() : self::never())->method('addComplexWarningMessage')
            ->with('srCloudflareRedeploy');
        $plugin = new WorkerConfigurationNotice($service, $messages, $authorization);
        $subject->expects(self::once())->method('save')->willReturnSelf();

        self::assertSame($subject, $plugin->aroundSave($subject, [$subject, 'save']));
    }

    public static function saves(): array
    {
        return [
            'changed' => ['srcloudflare', 'old', 'new', 'required', true],
            'native TTL' => ['system', 'old', 'new', 'required', true],
            'legacy baseline missing' => ['srcloudflare', 'old', 'new', 'unverified', true],
            'unchanged while pending' => ['srcloudflare', 'pending', 'pending', 'required', false],
            'reverted' => ['srcloudflare', 'new', 'old', 'current', false],
            'before first deploy' => ['srcloudflare', null, 'new', 'not_deployed', false],
            'unrelated save' => ['srcloudflare_images', 'old', 'new', 'required', false],
            'website scope' => ['srcloudflare', 'old', 'new', 'required', false, 'base'],
            'no Cloudflare access' => ['system', 'old', 'new', 'required', false, '', false],
        ];
    }
}
