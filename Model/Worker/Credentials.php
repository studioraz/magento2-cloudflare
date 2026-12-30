<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\Worker;

use Magento\Framework\Exception\LocalizedException;
use SR\Cloudflare\Config\CacheConfig;
use SR\Cloudflare\Exception\CloudflareApiException;
use SR\Cloudflare\Model\CloudflareApi;

class Credentials
{
    /** Magento's obscure field submits this mask when the stored value is unchanged. */
    public const TOKEN_MASK = '******';

    public function __construct(
        private readonly CacheConfig $config,
        private readonly CloudflareApi $api
    ) {
    }

    /**
     * Preview only. Never publish draft zones to the purge directory.
     *
     * @return array<string, string>
     */
    public function verify(string $accountId, string $token): array
    {
        $accountId = strtolower(trim($accountId));
        if ($token === self::TOKEN_MASK) {
            $token = (string) $this->config->getApiToken();
        }
        $token = trim($token);
        if ($token === '' || preg_match('/^\*+$/D', $token)) {
            throw new LocalizedException(__('Enter a Cloudflare API token.'));
        }
        $this->api->verifyToken($accountId, $token);

        return $this->api->getZones($accountId, $token);
    }

    public function checkPurge(array $zones): void
    {
        $tag = 'sr-cloudflare-test-' . bin2hex(random_bytes(16));
        foreach ($zones as $id => $domain) {
            try {
                $this->api->request('POST', '/zones/' . $id . '/purge_cache', ['tags' => [$tag]]);
            } catch (CloudflareApiException $exception) {
                throw new LocalizedException(
                    __('Could not verify Cache Purge in %1. %2', $domain, $exception->getMessage()),
                    $exception
                );
            }
        }
    }
}
