<?php

declare(strict_types=1);

namespace SR\Cloudflare\Test\Unit\Model\PurgeQueue;

use PHPUnit\Framework\TestCase;
use SR\Cloudflare\Model\PurgeQueue\Window;

class WindowTest extends TestCase
{
    private function job(string $zone, array $values, float $due = 0, string $type = 'tags'): array
    {
        return ['due' => $due, 'job' => ['account' => 'account'] + compact('zone', 'values', 'type')];
    }

    public function testSnapshotOnlyAcknowledgesTheOriginalDeliveries(): void
    {
        $window = new Window();
        $job = $this->job('one', ['sku', '12']);
        $window->add([$job, $job, $this->job('one', ['12', 'price'])]);
        [$items, $tags] = $window->next(1, 2);
        self::assertSame(['sku', '12'], $tags);
        self::assertCount(2, $items);
        $window->add([$job]);
        $window->complete($items);
        [$next, $tags] = $window->next(2, 3);
        self::assertCount(2, $next);
        self::assertSame(['12', 'price', 'sku'], $tags);
        $window->complete($next);
        self::assertTrue($window->isEmpty());
    }

    public function testPendingZonesTakeTurnsAndRespectTypesAndRetryDeadlines(): void
    {
        $window = new Window();
        foreach (['a', 'b', 'c'] as $zone) {
            $window->add([$this->job($zone, [$zone]), $this->job($zone, [$zone . '2'])]);
        }
        $window->add([$this->job('a', ['url'], 1, 'files'), $this->job('a', ['waiting'], 4)]);
        foreach (['a', 'b', 'c', 'url', 'a2', 'b2', 'c2'] as $expected) {
            [$items, $values] = $window->next(2, 1);
            self::assertSame([$expected], $values);
            $window->complete($items);
        }
        self::assertSame([[], []], $window->next(3, 100));
        self::assertSame(['waiting'], $window->next(4, 100)[1]);
    }

    public function testCollectionStopsAtBothBounds(): void
    {
        $window = new Window();
        $window->add(array_fill(0, 5000, $this->job('one', ['same'])));
        self::assertSame(0, $window->available());
        $window->complete($window->next(0, 100)[0]);
        for ($i = 0; $i < 100; ++$i) {
            $window->add([$this->job('one', range($i * 100, $i * 100 + 99))]);
        }
        self::assertSame(0, $window->available());
    }
}
