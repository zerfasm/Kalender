<?php

declare(strict_types=1);

namespace KalenderPlus;

/**
 * Astronomische Berechnungen nach Jean Meeus, "Astronomical Algorithms".
 * Kapitel 27 (Tagundnachtgleichen/Sonnenwenden) und Kapitel 49 (Mondphasen).
 */
class Astro
{
    private const SEASON_TERMS = [
        [485, 324.96, 1934.136], [203, 337.23, 32964.467], [199, 342.08, 20.186], [182, 27.85, 445267.112],
        [156, 73.14, 45036.886], [136, 171.52, 22518.443], [77, 222.54, 65928.934], [74, 296.72, 3034.906],
        [70, 243.58, 9037.513], [58, 119.81, 33718.147], [52, 297.17, 150.678], [50, 21.02, 2281.226],
        [45, 247.54, 29929.562], [44, 325.15, 31555.956], [29, 60.93, 4443.417], [18, 155.12, 67555.328],
        [17, 288.79, 4562.452], [16, 198.04, 62894.029], [14, 199.76, 31436.921], [12, 95.39, 14577.848],
        [12, 287.11, 31931.756], [12, 320.81, 34777.259], [9, 227.73, 1222.114], [8, 15.45, 16859.074]
    ];

    /**
     * Unix-Zeitstempel des Beginns einer astronomischen Jahreszeit.
     * $index: 0 = Frühling, 1 = Sommer, 2 = Herbst, 3 = Winter
     */
    public static function seasonStart(int $year, int $index): int
    {
        $c = [
            [2451623.80984, 365242.37404, 0.05169, -0.00411, -0.00057],
            [2451716.56767, 365241.62603, 0.00325, 0.00888, -0.00030],
            [2451810.21715, 365242.01767, -0.11575, 0.00337, 0.00078],
            [2451900.05952, 365242.74049, -0.06223, -0.00823, 0.00032]
        ][$index];
        $y = ($year - 2000) / 1000;
        $jde0 = $c[0] + $c[1] * $y + $c[2] * $y ** 2 + $c[3] * $y ** 3 + $c[4] * $y ** 4;
        $t = ($jde0 - 2451545.0) / 36525;
        $w = deg2rad(35999.373 * $t - 2.47);
        $lambda = 1 + 0.0334 * cos($w) + 0.0007 * cos(2 * $w);
        $s = 0.0;
        foreach (self::SEASON_TERMS as [$a, $b, $cc]) {
            $s += $a * cos(deg2rad($b + $cc * $t));
        }
        return self::jdeToUnix($jde0 + 0.00001 * $s / $lambda);
    }

    /** Erster Vollmond ab dem angegebenen Zeitpunkt (Unix-Zeitstempel). */
    public static function nextFullMoon(int $timestamp): int
    {
        $k = floor(($timestamp / 86400 + 2440587.5 - 2451550.09766) / 29.530588861) - 1.5;
        do {
            $k += 1;
            $moon = self::fullMoon($k);
        } while ($moon < $timestamp);
        return $moon;
    }

    private static function fullMoon(float $k): int
    {
        $t = $k / 1236.85;
        $jde = 2451550.09766 + 29.530588861 * $k + 0.00015437 * $t ** 2;
        $e = 1 - 0.002516 * $t;
        $m = deg2rad(2.5534 + 29.10535670 * $k);
        $mp = deg2rad(201.5643 + 385.81693528 * $k + 0.0107582 * $t ** 2);
        $f = deg2rad(160.7108 + 390.67050284 * $k - 0.0016118 * $t ** 2);
        $o = deg2rad(124.7746 - 1.56375588 * $k);
        $jde += -0.40614 * sin($mp) + 0.17302 * $e * sin($m) + 0.01614 * sin(2 * $mp) + 0.01043 * sin(2 * $f)
            + 0.00734 * $e * sin($mp - $m) - 0.00515 * $e * sin($mp + $m) + 0.00209 * $e * $e * sin(2 * $m)
            - 0.00111 * sin($mp - 2 * $f) - 0.00057 * sin($mp + 2 * $f) + 0.00056 * $e * sin(2 * $mp + $m)
            - 0.00042 * sin(3 * $mp) + 0.00042 * $e * sin($m + 2 * $f) + 0.00038 * $e * sin($m - 2 * $f)
            - 0.00024 * $e * sin(2 * $mp - $m) - 0.00017 * sin($o);
        return self::jdeToUnix($jde);
    }

    private static function jdeToUnix(float $jde): int
    {
        // Delta T liegt im genutzten Zeitraum bei rund 70 Sekunden
        return (int) round(($jde - 2440587.5) * 86400 - 70);
    }
}
