<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Transforme une série de valeurs en tracé SVG lissé (courbe de Catmull-Rom
 * convertie en courbes de Bézier cubiques).
 *
 * Le calcul vit ici plutôt que dans le gabarit : Twig n'a pas à faire de
 * géométrie, et le résultat est testable sans navigateur.
 */
class SmoothChart
{
    /**
     * @param array<int,int|float> $values
     * @return array{
     *     line:string,
     *     area:string,
     *     points:array<int,array{x:float,y:float,value:int|float}>,
     *     width:float,
     *     height:float,
     *     max:float,
     *     min:float
     * }
     */
    public static function build(
        array $values,
        float $width = 600.0,
        float $height = 180.0,
        float $padding = 14.0
    ): array {
        $values = array_values($values);
        $count = count($values);

        $empty = [
            'line' => '',
            'area' => '',
            'points' => [],
            'width' => $width,
            'height' => $height,
            'max' => 0.0,
            'min' => 0.0,
        ];

        if ($count === 0) {
            return $empty;
        }

        $numbers = array_map('floatval', $values);
        $max = max($numbers);
        $min = min($numbers);

        // Base visuelle : on part de zéro sauf si la série est très resserrée,
        // auquel cas on garde une respiration autour des valeurs.
        $floor = $min > 0 && ($max - $min) < $max * 0.35 ? $min * 0.85 : 0.0;
        $span = $max - $floor;

        if ($span <= 0.0) {
            $span = 1.0;
        }

        $usableHeight = $height - 2 * $padding;
        $step = $count > 1 ? $width / ($count - 1) : 0.0;

        $points = [];

        foreach ($numbers as $index => $value) {
            $x = $count > 1 ? $index * $step : $width / 2;
            $y = $padding + $usableHeight * (1 - ($value - $floor) / $span);

            $points[] = [
                'x' => round($x, 2),
                'y' => round($y, 2),
                'value' => $values[$index],
            ];
        }

        $line = self::line($points, $height, $padding);

        $first = $points[0];
        $last = $points[$count - 1];
        $area = $line
            . ' L ' . $last['x'] . ' ' . $height
            . ' L ' . $first['x'] . ' ' . $height
            . ' Z';

        return [
            'line' => $line,
            'area' => $area,
            'points' => $points,
            'width' => $width,
            'height' => $height,
            'max' => $max,
            'min' => $min,
        ];
    }

    /**
     * @param array<int,array{x:float,y:float,value:int|float}> $points
     */
    private static function line(array $points, float $height, float $padding): string
    {
        $count = count($points);
        $path = 'M ' . $points[0]['x'] . ' ' . $points[0]['y'];

        if ($count === 1) {
            return $path;
        }

        for ($i = 0; $i < $count - 1; $i++) {
            $p0 = $points[$i > 0 ? $i - 1 : $i];
            $p1 = $points[$i];
            $p2 = $points[$i + 1];
            $p3 = $points[$i + 2 < $count ? $i + 2 : $i + 1];

            $c1x = $p1['x'] + ($p2['x'] - $p0['x']) / 6;
            $c1y = self::clamp($p1['y'] + ($p2['y'] - $p0['y']) / 6, $height, $padding);
            $c2x = $p2['x'] - ($p3['x'] - $p1['x']) / 6;
            $c2y = self::clamp($p2['y'] - ($p3['y'] - $p1['y']) / 6, $height, $padding);

            $path .= ' C ' . round($c1x, 2) . ' ' . round($c1y, 2)
                . ', ' . round($c2x, 2) . ' ' . round($c2y, 2)
                . ', ' . $p2['x'] . ' ' . $p2['y'];
        }

        return $path;
    }

    /** Empêche les points de contrôle de sortir du cadre sur une pente forte. */
    private static function clamp(float $value, float $height, float $padding): float
    {
        $low = $padding / 2;
        $high = $height - $padding / 2;

        return max($low, min($high, $value));
    }
}
