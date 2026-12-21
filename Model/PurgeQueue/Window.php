<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

/** Bounded, per-reader grouping. No deduplication survives a completed HTTP request. */
class Window
{
    private const MAX_MESSAGES = 5000;
    private const MAX_VALUES = 10000;
    private array $pending = [];
    private array $unique = [];
    private array $groups = [];

    public function available(): int
    {
        return min(200, self::MAX_MESSAGES - count($this->pending), intdiv(self::MAX_VALUES - count($this->unique), 100));
    }

    public function add(array $items): void
    {
        foreach ($items as $item) {
            $job = $item['job'];
            $item['group'] = $job['account'] . ':' . $job['zone'] . ':' . $job['type'];
            $this->groups[$item['group']] = ($this->groups[$item['group']] ?? 0) + 1;
            foreach ($job['values'] as $value) {
                $key = $item['group'] . ':' . $value;
                $this->unique[$key] = ($this->unique[$key] ?? 0) + 1;
            }
            $this->pending[] = $item;
        }
    }

    public function isEmpty(): bool
    {
        return !$this->pending;
    }

    /** Choose another ready zone first. Never split the acknowledgement of one delivery. */
    public function next(float $now, int $size): array
    {
        $ready = [];
        foreach ($this->pending as $item) {
            if ($item['due'] <= $now) {
                $ready[$item['group']] = true;
            }
        }
        $group = array_key_first(array_intersect_key($this->groups, $ready));
        $items = $values = [];
        if ($group !== null) {
            foreach ($this->pending as $key => $item) {
                if ($item['due'] > $now || $item['group'] !== $group) {
                    continue;
                }
                $combined = $values + array_fill_keys($item['job']['values'], true);
                if ($items && count($combined) > $size) {
                    continue;
                }
                $values = $combined;
                $items[$key] = $item;
            }
        }
        return [$items, array_map('strval', array_keys($values))];
    }

    public function complete(array $items): void
    {
        foreach ($items as $key => $item) {
            $this->rotate($item['group'], true);
            foreach ($item['job']['values'] as $value) {
                $unique = $item['group'] . ':' . $value;
                if (--$this->unique[$unique] === 0) {
                    unset($this->unique[$unique]);
                }
            }
            unset($this->pending[$key]);
        }
    }

    public function reschedule(array $items): void
    {
        foreach ($items as $key => $item) {
            $this->rotate($item['group'], false);
            $this->pending[$key] = $item;
        }
    }

    /** Move a served group to the back even when three or more zones remain busy. */
    private function rotate(string $group, bool $completed): void
    {
        $remaining = $this->groups[$group] - (int) $completed;
        unset($this->groups[$group]);
        if ($remaining) {
            $this->groups[$group] = $remaining;
        }
    }
}
