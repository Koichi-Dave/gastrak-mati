<?php
/**
 * Motorist Portal Reference REST API — Live Fuel Prices
 * Owner: Developer 1 (Chan) — Reference template for Dev 2 (Gerald) & Dev 3 (Dave)
 *
 * Endpoint: GET /public/motorist/api/prices.php
 * Optional query parameters:
 *   - fuel_type_id (int)    Filter by fuel_types.id
 *   - barangay     (string) Filter by gasoline_stations.barangay
 *
 * Authentication:
 *   - Header `X-API-Key: <API_SECRET_KEY>`, OR
 *   - Active PHP session cookie + `X-CSRF-Token: <csrfToken()>` header
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/station_hours.php';

requireHttpMethod(['GET']);
$auth = requireApiAuth();

$fuelTypeIdRaw = $_GET['fuel_type_id'] ?? null;
$barangayRaw = $_GET['barangay'] ?? null;

$fuelTypeId = null;
if ($fuelTypeIdRaw !== null && $fuelTypeIdRaw !== '') {
    if (!ctype_digit((string) $fuelTypeIdRaw) || (int) $fuelTypeIdRaw <= 0) {
        apiError('Query parameter "fuel_type_id" must be a positive integer.', 422);
    }
    $fuelTypeId = (int) $fuelTypeIdRaw;
}

$barangay = null;
if ($barangayRaw !== null && trim((string) $barangayRaw) !== '') {
    $barangay = trim((string) $barangayRaw);
}

$pdo = DatabaseConnection::getInstance();
ensureStationHoursColumns($pdo);
$effectiveHoursSql = stationEffectiveOperatingHoursSql('gs');
$effectiveStatusSql = stationEffectiveOperatingStatusSql('gs');

$sql = '
    SELECT
        fp.id AS price_id,
        gs.id AS station_id,
        gs.station_name,
        gs.brand,
        gs.barangay,
        gs.address,
        gs.latitude,
        gs.longitude,
        ' . $effectiveHoursSql . ' AS operating_hours,
        ' . $effectiveStatusSql . ' AS operating_status,
        (gs.temporary_hours_starts_at <= NOW() AND gs.temporary_hours_ends_at > NOW()) AS is_temporary_hours_active,
        gs.temporary_hours_starts_at,
        gs.temporary_hours_ends_at,
        COALESCE(sft.stock_status, gs.stock_status) AS stock_status,
        ft.id AS fuel_type_id,
        ft.code AS fuel_code,
        ft.name AS fuel_name,
        fp.price,
        fp.previous_price,
        fp.price_change,
        fp.effective_at,
        TIMESTAMPDIFF(DAY, fp.effective_at, NOW()) AS days_since_update,
        (TIMESTAMPDIFF(DAY, fp.effective_at, NOW()) > :outdated_days) AS is_outdated
    FROM fuel_prices fp
    INNER JOIN gasoline_stations gs
        ON gs.id = fp.station_id AND gs.is_active = 1
    INNER JOIN fuel_types ft
        ON ft.id = fp.fuel_type_id AND ft.is_active = 1
    LEFT JOIN station_fuel_types sft
        ON sft.station_id = gs.id AND sft.fuel_type_id = ft.id
    WHERE fp.is_current = 1
      AND (sft.is_offered IS NULL OR sft.is_offered = 1)
';

$params = [
    ':outdated_days' => OUTDATED_DAYS_DEFAULT,
];

if ($fuelTypeId !== null) {
    $sql .= ' AND fp.fuel_type_id = :fuel_type_id';
    $params[':fuel_type_id'] = $fuelTypeId;
}

if ($barangay !== null) {
    $sql .= ' AND gs.barangay = :barangay';
    $params[':barangay'] = $barangay;
}

$sql .= ' ORDER BY fp.price ASC, gs.station_name ASC, ft.sort_order ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$prices = array_map(static function (array $row): array {
    return [
        'price_id'          => (int) $row['price_id'],
        'station_id'        => (int) $row['station_id'],
        'station_name'      => (string) $row['station_name'],
        'brand'             => (string) $row['brand'],
        'barangay'          => (string) $row['barangay'],
        'address'           => (string) $row['address'],
        'latitude'          => $row['latitude'] !== null ? (float) $row['latitude'] : null,
        'longitude'         => $row['longitude'] !== null ? (float) $row['longitude'] : null,
        'operating_hours'   => (string) $row['operating_hours'],
        'operating_status'  => (string) $row['operating_status'],
        'is_temporary_hours_active' => (bool) $row['is_temporary_hours_active'],
        'temporary_hours_starts_at' => $row['temporary_hours_starts_at'] !== null ? (string) $row['temporary_hours_starts_at'] : null,
        'temporary_hours_ends_at' => $row['temporary_hours_ends_at'] !== null ? (string) $row['temporary_hours_ends_at'] : null,
        'stock_status'      => (string) $row['stock_status'],
        'fuel_type_id'      => (int) $row['fuel_type_id'],
        'fuel_code'         => (string) $row['fuel_code'],
        'fuel_name'         => (string) $row['fuel_name'],
        'price'             => (float) $row['price'],
        'previous_price'    => $row['previous_price'] !== null ? (float) $row['previous_price'] : null,
        'price_change'      => $row['price_change'] !== null ? (float) $row['price_change'] : null,
        'effective_at'      => (string) $row['effective_at'],
        'days_since_update' => (int) $row['days_since_update'],
        'is_outdated'       => (bool) $row['is_outdated'],
    ];
}, $rows);

apiSuccess([
    'filters' => [
        'fuel_type_id' => $fuelTypeId,
        'barangay'     => $barangay,
    ],
    'count'   => count($prices),
    'prices'  => $prices,
], 200, [
    'auth_type' => $auth['auth_type'],
]);
