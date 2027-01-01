<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Support;

/**
 * Small statistics helpers used for aggregation and slope detection.
 */
final class Stats
{
    /**
     * @param list<float|int> $values
     */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        $sorted = array_map('floatval', array_values($values));
        sort($sorted, SORT_NUMERIC);

        $count = count($sorted);
        $mid   = intdiv($count, 2);

        if ($count % 2 === 1) {
            return $sorted[$mid];
        }

        return ($sorted[$mid - 1] + $sorted[$mid]) / 2.0;
    }

    /**
     * Median absolute deviation (MAD), a robust spread measure for shared-runner timing data.
     *
     * @param list<float|int> $values
     */
    public static function medianAbsoluteDeviation(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        $median    = self::median($values);
        $deviations = [];
        foreach ($values as $value) {
            $deviations[] = abs((float) $value - $median);
        }

        return self::median($deviations);
    }

    /**
     * Relative spread based on MAD/median, or null when the median is zero.
     *
     * @param list<float|int> $values
     */
    public static function relativeMad(array $values): ?float
    {
        $median = self::median($values);
        if ($median == 0.0) {
            return null;
        }

        return self::medianAbsoluteDeviation($values) / abs($median);
    }

    /**
     * Ordinary least squares slope of y over x (default x = 0..n-1).
     *
     * @param list<float|int> $ys
     * @param list<float|int>|null $xs
     */
    public static function linearSlope(array $ys, ?array $xs = null): float
    {
        $n = count($ys);
        if ($n < 2) {
            return 0.0;
        }

        if ($xs === null) {
            $xs = range(0, $n - 1);
        }

        $xs = array_map('floatval', array_values($xs));
        $ys = array_map('floatval', array_values($ys));

        $meanX = array_sum($xs) / $n;
        $meanY = array_sum($ys) / $n;
        $sumXY = 0.0;
        $sumXX = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $dx     = $xs[$i] - $meanX;
            $sumXY += $dx * ($ys[$i] - $meanY);
            $sumXX += $dx * $dx;
        }

        return $sumXX == 0.0 ? 0.0 : $sumXY / $sumXX;
    }
}
