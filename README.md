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
  - `config/*`, `includes/*`, `database/*`, `assets/css/main.css`, `assets/js/app.js`
