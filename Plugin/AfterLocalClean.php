<?php

declare(strict_types=1);

namespace SR\Cloudflare\Plugin;

use SR\Cloudflare\Model\PurgeQueue\Publisher;

/** Capture Magento's early cache events, then publish only after local cache invalidation. */
class AfterLocalClean
{
    public function __construct(private readonly Publisher $publisher)
    {
    }

    public function aroundRun(object $subject, callable $proceed, ...$args): mixed
    {
        return $this->publisher->afterLocalClean(fn() => $proceed(...$args));
    }

    public function aroundExecute(object $subject, callable $proceed, ...$args): mixed
    {
        return $this->publisher->afterLocalClean(fn() => $proceed(...$args));
    }

    public function aroundExecuteFull(object $subject, callable $proceed, ...$args): mixed
    {
        return $this->publisher->afterLocalClean(fn() => $proceed(...$args));
    }

    public function aroundFlush(object $subject, callable $proceed, ...$args): mixed
    {
        return $this->publisher->afterLocalClean(fn() => $proceed(...$args));
    }
}
