<?php

declare(strict_types=1);

namespace SR\Cloudflare\Exception;

/** A local refusal before transport. No Cloudflare request was attempted. */
class QuotaUnavailable extends CloudflareApiException
{
    public function __construct(public readonly float $wait)
    {
        parent::__construct(
            $wait <= 1
                ? __('Cloudflare API quota is busy. Try again in 1 second.')
                : __('Cloudflare API quota is busy. Try again in %1 seconds.', (int) ceil($wait)),
            0,
            true,
            (int) ceil($wait)
        );
    }
}
