<?php
/**
 * Behavioral Pattern — Concrete Strategy (LinearTrendForecastStrategy)
 *
 * Projects prices using least-squares linear regression on the observed
 * daily series, with a 95% residual-based confidence band.
 *
 * @pattern Behavioral — Strategy
 */

declare(strict_types=1);

namespace Bplo\Forecasting;

use DateTimeImmutable;

final class LinearTrendForecastStrategy implements ForecastingStrategyInterface
{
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

        // Least-squares linear regression over x = 0..n-1
        $sumX = 0.0;
        $sumY = 0.0;
        $sumXY = 0.0;
        $sumX2 = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $sumX += $i;
            $sumY += $ys[$i];
            $sumXY += $i * $ys[$i];
            $sumX2 += $i * $i;
        }

        $denom = $n * $sumX2 - $sumX * $sumX;
        if ($denom !== 0.0) {
            $slope = ($n * $sumXY - $sumX * $sumY) / $denom;
            $intercept = ($sumY - $slope * $sumX) / $n;
        } else {
            $slope = 0.0;
            $intercept = $n > 0 ? $ys[$n - 1] : 0.0;
        }

        // Residuals -> std dev -> confidence margin (1.96 sigma)
        $residualSumSq = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $fitted = $slope * $i + $intercept;
            $residual = $ys[$i] - $fitted;
            $residualSumSq += $residual * $residual;
        }
        $dof = max($n - 2, 1);
        $stdDev = sqrt($residualSumSq / $dof);

        // In-sample MAE
        $mae = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $fitted = $slope * $i + $intercept;
            $mae += abs($ys[$i] - $fitted);
        }
        $mae = round($mae / $n, 2);

        $lastPoint = end($historical);
        $lastDate = new DateTimeImmutable((string) $lastPoint['date']);
        $lastPrice = (float) $lastPoint['price'];
        $lastX = (float) ($n - 1);

        $forecast = [];
        for ($h = 1; $h <= $horizonDays; $h++) {
            $fx = $lastX + $h;
            $est = round(max($slope * $fx + $intercept, 0), 2);
            $margin = round(1.96 * $stdDev, 2);
            $forecastDate = $lastDate->modify('+' . $h . ' day')->format('Y-m-d');
            $forecast[] = [
                'date'  => $forecastDate,
                'price' => $est,
                'lower' => round(max($est - $margin, 0), 2),
                'upper' => round($est + $margin, 2),
            ];
        }

        $firstForecast = $forecast[0]['price'] ?? $lastPrice;
        $lastForecast = end($forecast)['price'] ?? $lastPrice;
        $projChange = round($lastForecast - $firstForecast, 2);

        return [
            'forecast' => $forecast,
            'metrics'  => [
                'slope'      => round($slope, 4),
                'intercept'  => round($intercept, 4),
                'std_dev'    => round($stdDev, 2),
                'mae'        => $mae,
                'proj_change'=> $projChange,
                'last_price' => $lastPrice,
            ],
            'name'     => 'Linear Trend',
        ];
    }

    private function emptyResult(): array
    {
        return [
            'forecast' => [],
            'metrics'  => ['slope' => 0.0, 'intercept' => 0.0, 'std_dev' => 0.0, 'mae' => 0.0, 'proj_change' => 0.0, 'last_price' => 0.0],
            'name'     => 'Linear Trend',
        ];
    }
}
