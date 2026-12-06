<?php
/**
 * Behavioral Pattern — Concrete Strategy (MovingAverageForecastStrategy)
 *
 * Projects a flat forecast equal to the moving average of the last N observed
 * daily prices, with a residual-based confidence band around that mean.
 *
 * @pattern Behavioral — Strategy
 */

declare(strict_types=1);

namespace Bplo\Forecasting;

use DateTimeImmutable;

final class MovingAverageForecastStrategy implements ForecastingStrategyInterface
{
    private int $window;

    public function __construct(int $window = 7)
    {
        $this->window = max(1, (int) $window);
    }

    public function forecast(array $historical, int $horizonDays): array
    {
        $n = count($historical);
        if ($n === 0) {
            return $this->emptyResult();
        }

        $ys = [];
        foreach ($historical as $point) {
            $ys[] = (float) $point['price'];
        }

        // Moving average of the last $window days
        $window = min($this->window, $n);
        $maValues = array_slice($ys, -$window);
        $movingAvg = array_sum($maValues) / count($maValues);

        // Residuals vs the moving average -> std dev -> confidence band
        $residualSumSq = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $residual = $ys[$i] - $movingAvg;
            $residualSumSq += $residual * $residual;
        }
        $dof = max($n - 1, 1);
        $stdDev = sqrt($residualSumSq / $dof);

        // In-sample MAE vs the moving average
        $mae = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $mae += abs($ys[$i] - $movingAvg);
        }
        $mae = round($mae / $n, 2);

        $lastPoint = end($historical);
        $lastDate = new DateTimeImmutable((string) $lastPoint['date']);
        $lastPrice = (float) $lastPoint['price'];

        $forecast = [];
        for ($h = 1; $h <= $horizonDays; $h++) {
            $est = round(max($movingAvg, 0), 2);
            $margin = round(1.96 * $stdDev, 2);
            $forecastDate = $lastDate->modify('+' . $h . ' day')->format('Y-m-d');
            $forecast[] = [
                'date'  => $forecastDate,
                'price' => $est,
                'lower' => round(max($est - $margin, 0), 2),
                'upper' => round($est + $margin, 2),
            ];
        }

        // Flat projection: no change over the horizon
        $projChange = 0.0;

        return [
            'forecast' => $forecast,
            'metrics'  => [
                'slope'      => 0.0,
                'intercept'  => round($movingAvg, 4),
                'std_dev'    => round($stdDev, 2),
                'mae'        => $mae,
                'proj_change'=> $projChange,
                'last_price' => $lastPrice,
                'moving_avg' => round($movingAvg, 2),
            ],
            'name'     => 'Moving Average (' . $this->window . '-day)',
        ];
    }

    private function emptyResult(): array
    {
        return [
            'forecast' => [],
            'metrics'  => ['slope' => 0.0, 'intercept' => 0.0, 'std_dev' => 0.0, 'mae' => 0.0, 'proj_change' => 0.0, 'last_price' => 0.0, 'moving_avg' => 0.0],
            'name'     => 'Moving Average',
        ];
    }
}
