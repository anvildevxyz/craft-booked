<?php

namespace anvildev\booked\helpers;

/**
 * Pure occupancy maths for a pool of identical resource units (#147).
 *
 * An interval is a time range in minutes since midnight with the number of
 * units it holds. Bookings are already widened by their own buffers before
 * they reach this class. Times outside 0–1440 are clamped.
 */
final class ResourceOccupancy
{
    public const DAY_END = 1440;

    /**
     * The most units held at any moment inside [start, end).
     *
     * @param array<array{start: int, end: int, units: int}> $intervals
     */
    public static function peakUsage(array $intervals, int $start, int $end): int
    {
        $peak = 0;
        foreach (self::segments($intervals) as [$segStart, $segEnd, $used]) {
            if ($segStart < $end && $segEnd > $start) {
                $peak = max($peak, $used);
            }
        }

        return $peak;
    }

    /** Units still free for the whole of [start, end). Never negative. */
    public static function freeUnits(array $intervals, int $quantity, int $start, int $end): int
    {
        return max(0, $quantity - self::peakUsage($intervals, $start, $end));
    }

    /**
     * Ranges in which fewer than $required units are free.
     * When the pool can never hold $required units, the whole day is blocked.
     *
     * @return array<array{0: int, 1: int}>
     */
    public static function blockedRanges(array $intervals, int $quantity, int $required): array
    {
        if ($required > $quantity) {
            return [[0, self::DAY_END]];
        }

        $blocked = [];
        foreach (self::segments($intervals) as [$segStart, $segEnd, $used]) {
            if ($quantity - $used >= $required) {
                continue;
            }
            $last = array_key_last($blocked);
            if ($last !== null && $blocked[$last][1] === $segStart) {
                $blocked[$last][1] = $segEnd;
                continue;
            }
            $blocked[] = [$segStart, $segEnd];
        }

        return $blocked;
    }

    /**
     * Split the day at every interval boundary. Usage is constant inside a segment.
     *
     * @return array<array{0: int, 1: int, 2: int}> [start, end, units used]
     */
    private static function segments(array $intervals): array
    {
        $clamped = [];
        $bounds = [];
        foreach ($intervals as $interval) {
            $start = max(0, min(self::DAY_END, (int)$interval['start']));
            $end = max(0, min(self::DAY_END, (int)$interval['end']));
            if ($end <= $start) {
                continue;
            }
            $clamped[] = [$start, $end, max(0, (int)$interval['units'])];
            $bounds[$start] = true;
            $bounds[$end] = true;
        }

        $bounds = array_keys($bounds);
        sort($bounds);

        $segments = [];
        for ($i = 0, $n = count($bounds) - 1; $i < $n; $i++) {
            [$segStart, $segEnd] = [$bounds[$i], $bounds[$i + 1]];
            $used = 0;
            foreach ($clamped as [$start, $end, $units]) {
                if ($start < $segEnd && $end > $segStart) {
                    $used += $units;
                }
            }
            if ($used > 0) {
                $segments[] = [$segStart, $segEnd, $used];
            }
        }

        return $segments;
    }
}
