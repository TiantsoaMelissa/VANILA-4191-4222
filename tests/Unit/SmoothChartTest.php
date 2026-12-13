<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\SmoothChart;
use PHPUnit\Framework\TestCase;

class SmoothChartTest extends TestCase
{
    public function testEmptySeriesProducesNoPath(): void
    {
        $chart = SmoothChart::build([]);

        $this->assertSame('', $chart['line']);
        $this->assertSame('', $chart['area']);
        $this->assertSame([], $chart['points']);
    }

    public function testSinglePointIsCenteredAndHasNoCurve(): void
    {
        $chart = SmoothChart::build([5], 600.0, 180.0);

        $this->assertCount(1, $chart['points']);
        $this->assertSame(300.0, $chart['points'][0]['x']);
        $this->assertStringStartsWith('M ', $chart['line']);
        $this->assertStringNotContainsString('C ', $chart['line']);
    }

    public function testCurveIsSmoothedWithCubicSegments(): void
    {
        $chart = SmoothChart::build([4, 6, 5, 8, 7, 10, 9], 600.0, 180.0);

        $this->assertStringStartsWith('M 0 ', $chart['line']);
        // Une courbe cubique par intervalle
        $this->assertSame(6, substr_count($chart['line'], ' C '));
        $this->assertCount(7, $chart['points']);
    }

    public function testPointsSpanTheFullWidth(): void
    {
        $chart = SmoothChart::build([1, 2, 3, 4, 5], 400.0);
        $points = $chart['points'];

        $this->assertSame(0.0, $points[0]['x']);
        $this->assertSame(400.0, $points[4]['x']);
        $this->assertSame(100.0, $points[1]['x']);
    }

    public function testHighestValueSitsHighestOnScreen(): void
    {
        $chart = SmoothChart::build([2, 9, 5], 300.0, 200.0, 10.0);
        $points = $chart['points'];

        // En SVG l'axe y descend : la plus grande valeur a le plus petit y
        $this->assertLessThan($points[0]['y'], $points[1]['y']);
        $this->assertLessThan($points[2]['y'], $points[1]['y']);
        $this->assertSame(10.0, $points[1]['y'], 'le maximum touche le haut du cadre');
    }

    public function testValuesAreCarriedThroughForTheTooltips(): void
    {
        $chart = SmoothChart::build([4, 6, 5]);

        $this->assertSame([4, 6, 5], array_column($chart['points'], 'value'));
        $this->assertSame(6.0, $chart['max']);
        $this->assertSame(4.0, $chart['min']);
    }

    public function testAreaClosesBackToTheBaseline(): void
    {
        $chart = SmoothChart::build([3, 7, 4], 300.0, 180.0);

        $this->assertStringStartsWith($chart['line'], $chart['area']);
        $this->assertStringEndsWith(' L 300 180 L 0 180 Z', $chart['area']);
    }

    public function testFlatSeriesDoesNotDivideByZero(): void
    {
        $chart = SmoothChart::build([5, 5, 5], 300.0, 180.0, 10.0);

        foreach ($chart['points'] as $point) {
            $this->assertSame(10.0, $point['y']);
        }
    }

    public function testControlPointsStayInsideTheBox(): void
    {
        // Série en dents de scie : sans bridage, les tangentes sortiraient du cadre
        $chart = SmoothChart::build([0, 40, 0, 40, 0], 400.0, 160.0, 12.0);

        preg_match_all('/-?\d+(?:\.\d+)?/', $chart['line'], $matches);
        $numbers = array_map('floatval', $matches[0]);

        // Les ordonnées sont les valeurs d'indice impair du tracé
        foreach ($numbers as $index => $value) {
            if ($index % 2 === 1) {
                $this->assertGreaterThanOrEqual(0.0, $value);
                $this->assertLessThanOrEqual(160.0, $value);
            }
        }
    }
}
