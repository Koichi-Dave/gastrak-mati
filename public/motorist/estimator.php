<?php
/**
 * Motorist Portal — Fuel Cost & Savings Estimator
 * Compares liters received, total payable, and savings vs. highest-priced station.
 * Scope: Developer 1
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once __DIR__ . '/_helpers.php';

initSession();
$pdo = getDB();

$fuelTypes = fetchActiveFuelTypes($pdo);
$defaultFuelId = !empty($fuelTypes) ? (int) $fuelTypes[0]['id'] : 0;

$fuelTypeRaw = $_GET['fuel_type_id'] ?? '';
$selectedFuelId = (ctype_digit((string) $fuelTypeRaw) && (int) $fuelTypeRaw > 0)
    ? (int) $fuelTypeRaw
    : $defaultFuelId;

$highlightStationRaw = $_GET['station_id'] ?? '';
$highlightStationId = (ctype_digit((string) $highlightStationRaw) && (int) $highlightStationRaw > 0)
    ? (int) $highlightStationRaw
    : 0;

$mode = strtolower(trim((string) ($_GET['mode'] ?? 'budget')));
if (!in_array($mode, ['budget', 'liters'], true)) {
    $mode = 'budget';
}

$rawAmount = $_GET['amount'] ?? null;
if ($rawAmount !== null && is_numeric($rawAmount) && (float) $rawAmount > 0) {
    $amount = min(1000000.0, max(1.0, (float) $rawAmount));
} else {
    $amount = $mode === 'budget' ? 500.0 : 15.0;
}

// Fetch selected fuel label
$selectedFuel = null;
foreach ($fuelTypes as $ft) {
    if ((int) $ft['id'] === $selectedFuelId) {
        $selectedFuel = $ft;
        break;
    }
}
if (!$selectedFuel && !empty($fuelTypes)) {
    $selectedFuel = $fuelTypes[0];
    $selectedFuelId = (int) $selectedFuel['id'];
}

// Query all active stations offering the selected fuel grade
$rows = [];
if ($selectedFuelId > 0) {
    $stmt = $pdo->prepare(
        'SELECT
            gs.id AS station_id,
            gs.station_name,
            gs.brand,
            gs.barangay,
            gs.operating_status,
            COALESCE(sft.stock_status, gs.stock_status) AS stock_status,
            fp.price,
            fp.price_change,
            fp.effective_at
         FROM fuel_prices fp
         INNER JOIN gasoline_stations gs
            ON gs.id = fp.station_id AND gs.is_active = 1
         LEFT JOIN station_fuel_types sft
            ON sft.station_id = gs.id AND sft.fuel_type_id = fp.fuel_type_id
         WHERE fp.fuel_type_id = :fuel_type_id
           AND fp.is_current = 1
           AND (sft.is_offered IS NULL OR sft.is_offered = 1)
         ORDER BY
            CASE WHEN COALESCE(sft.stock_status, gs.stock_status) = \'out_of_stock\' THEN 1 ELSE 0 END ASC,
            fp.price ASC,
            gs.station_name ASC'
    );
    $stmt->execute([':fuel_type_id' => $selectedFuelId]);
    $rows = $stmt->fetchAll();
}

// Determine min & max prices among listed stations for savings comparison
$minPrice = null;
$maxPrice = null;
$bestStation = null;

foreach ($rows as $row) {
    $p = (float) $row['price'];
    if ($maxPrice === null || $p > $maxPrice) {
        $maxPrice = $p;
    }
    if ((string) $row['stock_status'] !== 'out_of_stock') {
        if ($minPrice === null || $p < $minPrice) {
            $minPrice = $p;
            $bestStation = $row;
        }
    }
}

$comparisons = [];
$rank = 1;
foreach ($rows as $row) {
    $price = (float) $row['price'];
    $stockStatus = (string) $row['stock_status'];
    $effectiveAt = (string) $row['effective_at'];

    if ($mode === 'budget') {
        $liters = $price > 0 ? ($amount / $price) : 0.0;
        $payable = $amount;
        $worstLiters = ($maxPrice !== null && $maxPrice > 0) ? ($amount / $maxPrice) : $liters;
        $extraLiters = max(0.0, $liters - $worstLiters);
        $pesosSaved = $extraLiters * $price;
    } else {
        $liters = $amount;
        $payable = $amount * $price;
        $worstPayable = ($maxPrice !== null) ? ($amount * $maxPrice) : $payable;
        $pesosSaved = max(0.0, $worstPayable - $payable);
        $extraLiters = $price > 0 ? ($pesosSaved / $price) : 0.0;
    }

    $comparisons[] = [
        'rank'             => $stockStatus === 'out_of_stock' ? null : $rank++,
        'station_id'       => (int) $row['station_id'],
        'station_name'     => (string) $row['station_name'],
        'brand'            => (string) $row['brand'],
        'barangay'         => (string) $row['barangay'],
        'operating_status' => (string) $row['operating_status'],
        'stock_status'     => $stockStatus,
        'price'            => $price,
        'effective_at'     => $effectiveAt,
        'is_outdated'      => isPriceOutdated($effectiveAt),
        'liters'           => $liters,
        'payable'          => $payable,
        'extra_liters'     => $extraLiters,
        'pesos_saved'      => $pesosSaved,
        'is_best'          => ($minPrice !== null && $stockStatus !== 'out_of_stock' && abs($price - $minPrice) < 0.001),
    ];
}

renderMotoristHeader('Fuel Cost & Savings Estimator', 'estimator');
?>
  <main class="container">
    <?php renderMotoristFlash(); ?>

    <section class="public-hero hero-compact">
      <div class="hero-content">
        <div>
          <span class="hero-eyebrow">Trip &amp; Refuel Planner</span>
          <h1>Fuel Cost &amp; Savings Estimator</h1>
          <p>
            Calculate exact liters or peso cost across Mati City stations and see how much you save
            compared to the highest-priced station.
          </p>
        </div>
        <div class="hero-actions">
          <a href="<?= e(BASE_URL) ?>/index.php" class="btn btn-hero-light">View Full Price Board</a>
        </div>
      </div>
    </section>

    <!-- Estimator Input Controls -->
    <section class="card">
      <form method="GET" action="<?= e(BASE_URL) ?>/motorist/estimator.php" id="estimatorForm" class="estimator-form">
        <?php if ($highlightStationId > 0): ?>
          <input type="hidden" name="station_id" value="<?= e((string) $highlightStationId) ?>">
        <?php endif; ?>

        <div class="estimator-controls-grid">
          <div class="form-group">
            <label for="estFuelType" class="form-label">Select Fuel Grade</label>
            <select id="estFuelType" name="fuel_type_id" class="form-control">
              <?php foreach ($fuelTypes as $ft): ?>
                <option value="<?= e((string) $ft['id']) ?>" <?= $selectedFuelId === (int) $ft['id'] ? 'selected' : '' ?>>
                  <?= e($ft['code']) ?> — <?= e($ft['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <span class="form-label">Calculation Mode</span>
            <div class="mode-toggle" role="group" aria-label="Calculation Mode">
              <label class="mode-pill <?= $mode === 'budget' ? 'is-active' : '' ?>">
                <input type="radio" name="mode" value="budget" <?= $mode === 'budget' ? 'checked' : '' ?>>
                By Budget (₱)
              </label>
              <label class="mode-pill <?= $mode === 'liters' ? 'is-active' : '' ?>">
                <input type="radio" name="mode" value="liters" <?= $mode === 'liters' ? 'checked' : '' ?>>
                By Liters (L)
              </label>
            </div>
          </div>

          <div class="form-group">
            <label for="estAmount" class="form-label" id="estAmountLabel">
              <?= $mode === 'budget' ? 'Fuel Budget (PHP)' : 'Target Volume (Liters)' ?>
            </label>
            <div class="amount-input-wrap">
              <span class="amount-prefix" id="estAmountPrefix"><?= $mode === 'budget' ? '₱' : 'L' ?></span>
              <input
                type="number"
                id="estAmount"
                name="amount"
                class="form-control"
                step="0.01"
                min="1"
                max="1000000"
                value="<?= e(number_format($amount, 2, '.', '')) ?>"
                required
              >
            </div>
          </div>

          <div class="form-group estimator-submit-wrap">
            <button type="submit" class="btn btn-primary">Compare Stations</button>
          </div>
        </div>

        <div class="preset-bar">
          <span class="text-muted">Quick Presets:</span>
          <button type="button" class="preset-chip js-preset-btn" data-budget="200" data-liters="5">₱200 / 5L</button>
          <button type="button" class="preset-chip js-preset-btn" data-budget="500" data-liters="15">₱500 / 15L</button>
          <button type="button" class="preset-chip js-preset-btn" data-budget="1000" data-liters="30">₱1,000 / 30L</button>
          <button type="button" class="preset-chip js-preset-btn" data-budget="2000" data-liters="45">₱2,000 / 45L</button>
        </div>
      </form>
    </section>

    <!-- Best Value Summary Banner -->
    <?php if ($bestStation !== null && $maxPrice !== null && $minPrice !== null): ?>
      <?php
        $bestLiters = $mode === 'budget' ? ($amount / $minPrice) : $amount;
        $bestCost = $mode === 'budget' ? $amount : ($amount * $minPrice);
        $worstLiters = $mode === 'budget' ? ($amount / $maxPrice) : $amount;
        $worstCost = $mode === 'budget' ? $amount : ($amount * $maxPrice);
        $topExtraLiters = max(0.0, $bestLiters - $worstLiters);
        $topSavedPesos = $mode === 'budget' ? ($topExtraLiters * $minPrice) : max(0.0, $worstCost - $bestCost);
      ?>
      <section class="estimator-summary-grid" id="estimatorSummary">
        <div class="card summary-kpi">
          <span class="kpi-label">Cheapest Station (<?= e($selectedFuel['code'] ?? '') ?>)</span>
          <strong class="kpi-value">
            <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $bestStation['station_id']) ?>">
              <?= e($bestStation['station_name']) ?>
            </a>
          </strong>
          <span class="text-muted">Brgy. <?= e($bestStation['barangay']) ?> &bull; <?= e(formatPeso($minPrice)) ?>/L</span>
        </div>

        <div class="card summary-kpi">
          <span class="kpi-label">Estimated Output at Best Station</span>
          <strong class="kpi-value" id="kpiBestOutput">
            <?= e(number_format($bestLiters, 2)) ?> L for <?= e(formatPeso($bestCost)) ?>
          </strong>
          <span class="text-muted" id="kpiModeNote">
            <?= $mode === 'budget' ? 'Calculated from ₱' . number_format($amount, 2) . ' budget' : 'Calculated for ' . number_format($amount, 2) . ' L tank fill' ?>
          </span>
        </div>

        <div class="card summary-kpi summary-kpi-accent">
          <span class="kpi-label">Max Savings vs. Highest Station (<?= e(formatPeso($maxPrice)) ?>/L)</span>
          <strong class="kpi-value" id="kpiMaxSavings">
            <?php if ($mode === 'budget'): ?>
              +<?= e(number_format($topExtraLiters, 2)) ?> L extra (<?= e(formatPeso($topSavedPesos)) ?> value)
            <?php else: ?>
              Save <?= e(formatPeso($topSavedPesos)) ?>
            <?php endif; ?>
          </strong>
          <span class="text-muted">Spread: <?= e(formatPeso($maxPrice - $minPrice)) ?>/L across <?= e((string) count($comparisons)) ?> stations</span>
        </div>
      </section>
    <?php endif; ?>

    <!-- Ranked Comparison Table -->
    <section class="card">
      <div class="section-header-inline">
        <div>
          <h2 class="card-title">
            Ranked Station Comparison — <?= e($selectedFuel ? $selectedFuel['code'] . ' (' . $selectedFuel['name'] . ')' : 'Fuel') ?>
          </h2>
          <p class="text-muted">Sorted by lowest unit price. Out-of-stock listings appear at the bottom.</p>
        </div>
      </div>

      <?php if (empty($comparisons)): ?>
        <p class="text-muted">No stations currently offer this fuel grade.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table" id="estimatorTable" data-max-price="<?= e((string) ($maxPrice ?? 0)) ?>" data-min-price="<?= e((string) ($minPrice ?? 0)) ?>">
            <thead>
              <tr>
                <th>Rank</th>
                <th>Gasoline Station</th>
                <th>Unit Price</th>
                <th>Liters Received</th>
                <th>Total Payable</th>
                <th>Savings vs. Highest</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($comparisons as $row): ?>
                <?php
                  $stockMeta = stockStatusMeta($row['stock_status']);
                  $isHighlighted = ($highlightStationId > 0 && $row['station_id'] === $highlightStationId);
                ?>
                <tr
                  class="<?= $row['is_best'] ? 'row-best-value' : '' ?> <?= $isHighlighted ? 'row-highlighted' : '' ?> <?= $row['stock_status'] === 'out_of_stock' ? 'row-oos' : '' ?>"
                  data-price="<?= e((string) $row['price']) ?>"
                  data-oos="<?= $row['stock_status'] === 'out_of_stock' ? '1' : '0' ?>"
                >
                  <td>
                    <?php if ($row['rank'] !== null): ?>
                      <span class="rank-badge <?= $row['rank'] === 1 ? 'rank-one' : '' ?>">#<?= e((string) $row['rank']) ?></span>
                    <?php else: ?>
                      <span class="badge badge-danger">OOS</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <strong>
                      <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $row['station_id']) ?>">
                        <?= e($row['station_name']) ?>
                      </a>
                    </strong>
                    <?php if ($row['is_best']): ?>
                      <span class="lowest-tag">CHEAPEST</span>
                    <?php endif; ?>
                    <?php if ($isHighlighted): ?>
                      <span class="badge badge-info">Selected</span>
                    <?php endif; ?>
                    <div class="table-sub-meta">
                      <?= e($row['brand']) ?> &bull; Brgy. <?= e($row['barangay']) ?> &bull;
                      <span class="badge <?= e($stockMeta['class']) ?>"><?= e($stockMeta['label']) ?></span>
                      <?php if ($row['is_outdated']): ?>
                        <span class="badge badge-outdated">7+ days</span>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td class="table-price"><?= e(formatPeso($row['price'])) ?>/L</td>
                  <td class="js-col-liters"><strong><?= e(number_format($row['liters'], 2)) ?> L</strong></td>
                  <td class="js-col-payable"><?= e(formatPeso($row['payable'])) ?></td>
                  <td class="js-col-savings">
                    <?php if ($row['pesos_saved'] > 0.009 || $row['extra_liters'] > 0.009): ?>
                      <span class="savings-positive">
                        <?php if ($mode === 'budget'): ?>
                          +<?= e(number_format($row['extra_liters'], 2)) ?> L
                          <small>(<?= e(formatPeso($row['pesos_saved'])) ?>)</small>
                        <?php else: ?>
                          Save <?= e(formatPeso($row['pesos_saved'])) ?>
                        <?php endif; ?>
                      </span>
                    <?php else: ?>
                      <span class="text-muted">Highest rate</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <a href="<?= e(BASE_URL) ?>/motorist/station-details.php?id=<?= e((string) $row['station_id']) ?>" class="btn btn-secondary btn-sm">
                      Details
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </main>

  <script>
  (function () {
    const form = document.getElementById('estimatorForm');
    const fuelSelect = document.getElementById('estFuelType');
    const amountInput = document.getElementById('estAmount');
    const amountLabel = document.getElementById('estAmountLabel');
    const amountPrefix = document.getElementById('estAmountPrefix');
    const modeRadios = document.querySelectorAll('input[name="mode"]');
    const table = document.getElementById('estimatorTable');

    function getMode() {
      const checked = document.querySelector('input[name="mode"]:checked');
      return checked ? checked.value : 'budget';
    }

    function updateModeLabels() {
      const mode = getMode();
      document.querySelectorAll('.mode-pill').forEach((pill) => {
        const input = pill.querySelector('input');
        pill.classList.toggle('is-active', Boolean(input && input.checked));
      });
      if (amountLabel) {
        amountLabel.textContent = mode === 'budget' ? 'Fuel Budget (PHP)' : 'Target Volume (Liters)';
      }
      if (amountPrefix) {
        amountPrefix.textContent = mode === 'budget' ? '₱' : 'L';
      }
    }

    function formatPeso(val) {
      return '₱' + Number(val).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function recalculate() {
      if (!table || !amountInput) return;
      const mode = getMode();
      const amount = Math.max(0, parseFloat(amountInput.value || '0'));
      const maxPrice = parseFloat(table.getAttribute('data-max-price') || '0');
      const minPrice = parseFloat(table.getAttribute('data-min-price') || '0');

      table.querySelectorAll('tbody tr').forEach((tr) => {
        const price = parseFloat(tr.getAttribute('data-price') || '0');
        if (price <= 0) return;

        let liters = 0;
        let payable = 0;
        let extraLiters = 0;
        let pesosSaved = 0;

        if (mode === 'budget') {
          liters = amount / price;
          payable = amount;
          const worstLiters = maxPrice > 0 ? (amount / maxPrice) : liters;
          extraLiters = Math.max(0, liters - worstLiters);
          pesosSaved = extraLiters * price;
        } else {
          liters = amount;
          payable = amount * price;
          const worstPayable = maxPrice * amount;
          pesosSaved = Math.max(0, worstPayable - payable);
          extraLiters = pesosSaved / price;
        }

        const litersCell = tr.querySelector('.js-col-liters');
        const payableCell = tr.querySelector('.js-col-payable');
        const savingsCell = tr.querySelector('.js-col-savings');

        if (litersCell) litersCell.innerHTML = `<strong>${liters.toFixed(2)} L</strong>`;
        if (payableCell) payableCell.textContent = formatPeso(payable);
        if (savingsCell) {
          if (pesosSaved > 0.009 || extraLiters > 0.009) {
            savingsCell.innerHTML = mode === 'budget'
              ? `<span class="savings-positive">+${extraLiters.toFixed(2)} L <small>(${formatPeso(pesosSaved)})</small></span>`
              : `<span class="savings-positive">Save ${formatPeso(pesosSaved)}</span>`;
          } else {
            savingsCell.innerHTML = '<span class="text-muted">Highest rate</span>';
          }
        }
      });

      const kpiOutput = document.getElementById('kpiBestOutput');
      const kpiModeNote = document.getElementById('kpiModeNote');
      const kpiSavings = document.getElementById('kpiMaxSavings');
      if (minPrice > 0 && maxPrice > 0) {
        const bestLiters = mode === 'budget' ? (amount / minPrice) : amount;
        const bestCost = mode === 'budget' ? amount : (amount * minPrice);
        const worstLiters = mode === 'budget' ? (amount / maxPrice) : amount;
        const worstCost = mode === 'budget' ? amount : (amount * maxPrice);
        const topExtraLiters = Math.max(0, bestLiters - worstLiters);
        const topSavedPesos = mode === 'budget' ? (topExtraLiters * minPrice) : Math.max(0, worstCost - bestCost);

        if (kpiOutput) {
          kpiOutput.textContent = `${bestLiters.toFixed(2)} L for ${formatPeso(bestCost)}`;
        }
        if (kpiModeNote) {
          kpiModeNote.textContent = mode === 'budget'
            ? `Calculated from ${formatPeso(amount)} budget`
            : `Calculated for ${amount.toFixed(2)} L tank fill`;
        }
        if (kpiSavings) {
          kpiSavings.textContent = mode === 'budget'
            ? `+${topExtraLiters.toFixed(2)} L extra (${formatPeso(topSavedPesos)} value)`
            : `Save ${formatPeso(topSavedPesos)}`;
        }
      }
    }

    modeRadios.forEach((radio) => {
      radio.addEventListener('change', () => {
        updateModeLabels();
        recalculate();
      });
    });

    if (amountInput) {
      amountInput.addEventListener('input', recalculate);
    }

    if (fuelSelect && form) {
      fuelSelect.addEventListener('change', () => form.submit());
    }

    document.querySelectorAll('.js-preset-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        const mode = getMode();
        const targetVal = mode === 'budget'
          ? btn.getAttribute('data-budget')
          : btn.getAttribute('data-liters');
        if (amountInput && targetVal) {
          amountInput.value = Number(targetVal).toFixed(2);
          recalculate();
        }
      });
    });

    updateModeLabels();
  })();
  </script>

<?php renderMotoristFooter(); ?>
