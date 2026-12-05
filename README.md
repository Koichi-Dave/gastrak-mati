# GasTrak Mati

**City Government of Mati — Business Permits and Licensing Office (BPLO)**  
Fuel Price Transparency, Station Compliance & Discrepancy Monitoring System.

---

## Tech Stack
- **Backend:** PHP 8.x (PDO / MySQL, strict prepared statements, session-based auth)
- **Database:** MySQL 8.0+ / MariaDB 10.4+ (`utf8mb4`)
- **Frontend:** Vanilla HTML/CSS/JS (Deep Navy `#1B365D` civic palette)

---

## Local Setup (XAMPP / WampServer / MySQL Workbench)

### 1. Place Project in Web Root
Copy or clone this repository into your local web server document root:
- **XAMPP (Windows):** `C:\xampp\htdocs\gastrak-mati`
- **WampServer (Windows):** `C:\wamp64\www\gastrak-mati`

Access the app at: `http://localhost/gastrak-mati/public`

### 2. Configure `.env`
Copy `.env.example` to `.env` in the project root:
```bash
cp .env.example .env
```
Update `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, and `APP_URL` if your local setup uses non-default ports or passwords.

### 3. Create & Seed the Database
Using **MySQL CLI**:
```bash
mysql -u root -p < database/schema.sql
mysql -u root -p gastrak_mati < database/seed.sql
```
Or using **MySQL Workbench / phpMyAdmin**:
1. Open and execute `database/schema.sql` (creates the `gastrak_mati` database and all tables).
2. Open and execute `database/seed.sql` (inserts sample Mati City stations, fuel prices, reports, and test accounts).

### 4. Verify Storage Permissions
Ensure the web server can write to `storage/uploads/boards/`, `storage/uploads/evidence/`, `storage/dossiers/`, and `storage/saved_reports/`.

---

## Test Accounts (Password: `Test@1234`)

| Portal | Email | Role / State | Login URL |
| --- | --- | --- | --- |
| **BPLO Portal** | `bplo.admin@mati.gov.ph` | Super Admin (`must_change_password = 0`) | `/public/bplo/login.php` |
| **BPLO Portal** | `bplo.inspector@mati.gov.ph` | Inspector (`must_change_password = 1` — tests password gate) | `/public/bplo/login.php` |
| **Station Portal** | `station.petron@gastrak.mati` | Petron Mati Central (onboarded) | `/public/station/login.php` |
| **Station Portal** | `station.shell@gastrak.mati` | Shell Matiao Highway (onboarded) | `/public/station/login.php` |
| **Station Portal** | `station.seaoil@gastrak.mati` | Seaoil Badas (`onboarding_completed = 0` — tests onboarding gate) | `/public/station/login.php` |
| **Motorist Portal** | `motorist@example.com` | Registered Motorist | `/public/motorist/auth.php` |

---

## Team Branch & Folder Ownership (3-Developer Workflow)

To avoid merge conflicts, each developer works in their own feature branch (`feat/dev1-motorist`, `feat/dev2-station`, `feat/dev3-bplo`) and owns their designated portal directory:

- **Developer 1 — Motorist Public & Reporting Portal**
  - `public/index.php`
  - `public/motorist/*` (screens & `public/motorist/api/*`)
  - `assets/css/public.css`
- **Developer 2 — Gasoline Station Portal**
  - `public/station/*` (screens & `public/station/api/*`)
  - `assets/css/station.css`
- **Developer 3 — BPLO Admin & Regulatory Portal**
  - `public/bplo/*` (screens & `public/bplo/api/*`)
  - `assets/css/bplo.css`
  - `assets/js/charts.js`
- **Shared Core (Leader-reviewed PRs only)**
  - `config/*`, `includes/*`, `src/Patterns/*`, `database/*`, `assets/css/main.css`, `assets/js/app.js`

---

## Architecture & Software Design Patterns (`src/Patterns/` & `config/database.php`)

A lightweight PSR-4 autoloader is registered in `config/constants.php` (mapping `GasTrak\*` to `src/`), so every portal and API endpoint can directly import pattern classes via `use GasTrak\Patterns\...;`.

### 1. Creational Patterns
- **Singleton (`config/database.php` — `DatabaseConnection`)**:
  - `DatabaseConnection::getInstance()` (also wrapped by `getDB()`) maintains a single shared `PDO` MySQL connection across the request lifecycle with `ATTR_ERRMODE => ERRMODE_EXCEPTION` and `ATTR_EMULATE_PREPARES => false`.
- **Factory Method (`src/Patterns/Creational/ReportExporterFactory.php`)**:
  - `ReportExporterFactory::create(string $format): ReportExporterInterface` instantiates:
    - `CsvReportExporter` (`'csv'`): streams UTF-8 CSV exports with `csvSafe()` formula-injection protection on every cell.
    - `HtmlPrintReportExporter` (`'html'` / `'print'`): renders a print-ready BPLO report layout (`window.print()`).
  ```php
  use GasTrak\Patterns\Creational\ReportExporterFactory;

  $exporter = ReportExporterFactory::create($_GET['format'] ?? 'csv');
  $exporter->export('Mati City Current Fuel Prices', ['Station', 'Fuel', 'Price'], $rows);
  ```

### 2. Structural Pattern
- **Facade (`src/Patterns/Structural/PriceSubmissionFacade.php`)**:
  - `publishPrice(int $stationId, int $accountId, int $fuelTypeId, float $newPrice, ?string $effectiveDate = null, ?string $photoPath = null, ?string $notes = null): array` wraps the entire atomic fuel price update inside a PDO transaction:
    1. Locks and reads the active `fuel_prices` row (`is_current = 1`) to compute `previous_price` and `price_change`.
    2. Marks prior active rows as `is_current = 0`.
    3. Inserts the new `fuel_prices` row (`is_current = 1`).
    4. Updates `gasoline_stations.board_photo_path` when a price-board photo is uploaded.
    5. Records the audit entry via `logActivity()`.
  ```php
  use GasTrak\Patterns\Structural\PriceSubmissionFacade;

  $facade = new PriceSubmissionFacade($pdo);
  $result = $facade->publishPrice($stationId, $accountId, $fuelTypeId, 62.50, $effectiveAt, $photoPath);
  ```

### 3. Behavioral Pattern
- **Observer (`src/Patterns/Behavioral/DiscrepancyObserver.php`)**:
  - `DiscrepancySubject` (`attach()`, `detach()`, `notify()`) dispatches discrepancy lifecycle events to `DiscrepancyObserverInterface` observers:
    - `StationAlertObserver`: notifies the target station via `notifyStationDiscrepancy()` on new discrepancy submissions **without ever exposing motorist identity**.
    - `DiscrepancyAuditObserver`: logs discrepancy submissions and BPLO investigation status updates (`Under Review`, `Contacted Station`, `Resolved`, `Referred to DOE`, `Closed`) into `activity_logs`.
  ```php
  use GasTrak\Patterns\Behavioral\DiscrepancySubject;
  use GasTrak\Patterns\Behavioral\StationAlertObserver;
  use GasTrak\Patterns\Behavioral\DiscrepancyAuditObserver;

  $subject = new DiscrepancySubject();
  $subject->attach(new StationAlertObserver($pdo));
  $subject->attach(new DiscrepancyAuditObserver($pdo));
  $subject->notify('discrepancy_submitted', $reportData);
  ```

---

## REST API Authentication & JSON CRUD Middleware (`includes/api_guard.php`)

All JSON API endpoints under `public/bplo/api/`, `public/station/api/`, and `public/motorist/api/` use `includes/api_guard.php`:
- **Method & Content-Type Enforcement:** `requireHttpMethod(['GET', 'POST', 'PUT', 'DELETE'])` validates HTTP verbs (`405` on mismatch) and requires `Content-Type: application/json` (`415` on invalid media type for JSON payloads).
- **JSON Body Parsing:** `getJsonInput()` decodes `php://input` and returns `400` on malformed JSON.
- **Dual Authentication (`requireApiAuth(?string $requiredPortal = null)`):**
  1. **API Key (`X-API-Key`):** Validates the `X-API-Key` request header against `API_SECRET_KEY` in `.env` (`gastrak_mati_dev_key_2026` in `.env.example`) via `hash_equals()`.
  2. **Browser AJAX Session + CSRF:** Validates an active authenticated portal session (`bplo_user`, `station_user`, or `motorist_user`) together with the `X-CSRF-Token` request header (`verifyCsrfToken()`).
- **Standardized JSON Responses:** `apiSuccess($data, int $code = 200)` and `apiError(string $message, int $code = 400)`.

### Reference Endpoint: `GET /public/motorist/api/prices.php`
Returns active live fuel prices with optional `?fuel_type_id=` and `?barangay=` query filters.
```bash
# Test with API Key (curl)
curl -H "X-API-Key: gastrak_mati_dev_key_2026" \
  "http://localhost/gastrak-mati/public/motorist/api/prices.php?fuel_type_id=1&barangay=Central"
```
```javascript
// Browser AJAX call using active session + X-CSRF-Token
const res = await fetch('/gastrak-mati/public/motorist/api/prices.php?fuel_type_id=1', {
  headers: {
    'Accept': 'application/json',
    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
  }
});
```

---

## PHP Cookie Management (`includes/cookies.php`)

`includes/cookies.php` manages 30-day persistent user preference cookies configured with `HttpOnly`, `SameSite=Lax`, and automatic `Secure` on HTTPS:
- `setMotoristPreferences(?int $fuelTypeId, ?string $barangay)` / `getMotoristPreferences(): array` — persists `gastrak_pref_fuel` and `gastrak_pref_barangay` for the Public Motorist price board.
- `setLastPortalHint(string $portal)` / `getLastPortalHint(): ?string` — persists `gastrak_last_portal` (`motorist`, `station`, or `bplo`) to remember the user's last visited portal.

---

## Leaflet / OpenStreetMap Integration

The `gasoline_stations` table (`database/schema.sql`) stores `latitude` and `longitude` (`DECIMAL(10,7)`) for every Mati City station (pre-seeded in `database/seed.sql` around Mati City center `6.9551200, 126.2165800`).
- **Motorist Public Map & Station Details (`public/index.php`, `public/motorist/station-details.php`):** Render interactive maps using Leaflet.js + OpenStreetMap tiles (`https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png`), populating station markers and live pump prices directly from `GET /public/motorist/api/prices.php` (`latitude`, `longitude`, `price`, `is_outdated`, `stock_status`).
- **Station Onboarding & BPLO Station Profile (`public/station/onboarding.php`, `public/bplo/station-profile.php`):** Use a Leaflet click-to-pin map picker to capture and verify station coordinates in Mati City barangays.
