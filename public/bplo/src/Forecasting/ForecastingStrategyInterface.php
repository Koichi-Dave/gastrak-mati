<?php
/**
 * Behavioral Pattern — Strategy Contract (ForecastingStrategyInterface)
 *
 * Encapsulates a fuel-price forecasting algorithm so the forecasting page can
 * switch algorithms at runtime (Linear Trend vs. Moving Average) without
 * touching the controller/view logic.
 *
 * @pattern Behavioral — Strategy
 */

declare(strict_types=1);

namespace Bplo\Forecasting;

/**
 * A forecasting strategy projects future daily prices from an observed
 * historical daily series (date => average price).
 */
interface ForecastingStrategyInterface
{
    /**
     * Project $horizonDays days beyond the last observed date.
     *
     * @param array<int, array{date: string, price: float}> $historical Daily series ordered ascending by date
     * @param int                                           $horizonDays Number of days to project
     * @return array{
     *     forecast: array<int, array{date: string, price: float, lower: float, upper: float}>,
     *     metrics:  array<string, float|int|string>,
     *     name:     string
     * }
     */
    public function forecast(array $historical, int $horizonDays): array;
}
