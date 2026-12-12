# CampusOps — Facility Complaint and Service Request System

Web-based campus facility complaint and maintenance management system (**CampusOps** — Case 4), built with **PHP 8+** and **MySQL** following the **TO-BE Process** workflow for Reporters, Facilities Staff, and Field Technicians.

## Core Features & Role Workflows
- **Authentication & Profile Management:** User registration, login, password reset, change password, avatar upload (`JPG`, `PNG`, `WEBP`), and role-based access control with three roles: `reporter` (everyone who self-registers: students, lecturers, campus staff), `facilities_staff` and `field_technician`.
- **Reporter Workspace:**
  - Submit structured complaints (`title`, `location`, `category`, `description`) with **1–3 required photos** and **0–1 optional video**.
  - Automatic unique Ticket ID generation (`TCK-YYYYMMDD-XXXX`) with initial `Open` status.
  - Real-time status & resolution note tracking in **My Requests** (each card shows Ticket ID and submission date), plus an **in-app notification** when a request has been resolved (dismissed with *Got it*), plus **soft-delete** support while the ticket is still in review (status `Open` / `In Review`).
- **Facilities Console (`Facilities Staff`):**
  - Search by **Ticket ID or building/room**, and filter by building/location, status, **priority**, **category** and submission date; paginated list (15 per page).
  - **Export CSV** of every ticket matching the current filters (`export_csv.php`, Facilities Staff only).
  - Conditional **Valid Report?** gate (`Valid` vs `Invalid`, locked once saved), priority assignment (`Low`, `Medium`, `High`), **rejection notes required for Invalid reports**, technician (PIC) assignment, resolution/rejection notes, and closing resolved tickets.
- **Ticket timeline:** every ticket shows who submitted, reviewed, reassigned, resolved or closed it and when (`ticket_history` table).
- **Facilities Staff is also the administrator** (there is no separate `admin` role): besides the console, Facilities Staff get **Technician tasks** (view-only monitoring of every technician's work) and **Manage users** (create Facilities Staff / Field Technician accounts with a temporary password that must be changed at first login, and change roles). A forgotten Facilities Staff password is reset from the CLI with `database/create_admin.php`.
- **Field Technician Workspace (`Field Technician`):**
  - Dedicated task list showing validated tickets assigned to the technician, complete with uploaded photo/video evidence, progress notes, and `Resolved` status updates.
  - At least 1 (max 3) **repair photo** ("after" picture) is required before a task can be marked `Resolved`.

## Ticket Categories
`General`, `Electrical`, `HVAC / AC`, `Plumbing`, `Furniture`, `IT / Network`, `Civil / Building`, `Cleaning`, `Safety & Security` (defined once in `includes/auth.php` → `ticket_categories()`).

## Repository Structure
- `config/env.php` — tiny `.env` loader; `config/db.php` — PDO connection + application flags
- `database/schema.sql` — fresh-install schema; `database/migrate.php` — idempotent upgrade of an older database; `database/create_admin.php` — create a Facilities Staff account (or reset its password) from the CLI
- `includes/auth.php` — secure session, CSRF protection, login throttling, role helpers
- `includes/tickets.php` — ticket timeline, photo upload validation, console filters
- `includes/layout.php` — shared UI layout and navigation
- `public/` — web root (`index.php`, `ticket_create.php`, `ticket_detail.php`, `profile.php`, `admin_users.php`, `export_csv.php`, `health.php`, auth pages, `assets/`, `uploads/`)
- `.htaccess` (project root) / `public/.htaccess` / `public/.user.ini` — Apache hardening + upload limits
- `.github/workflows/ci.yml` — lint, schema import, migration and server smoke test (incl. `/health.php`)

## Running the Application Locally
1. **Prerequisites:** PHP 8.1+ with `pdo_mysql`, `fileinfo`, `mbstring`; MySQL 5.7+/MariaDB 10.4+.
2. **Database:** create an empty database (`database/create_database.sql`), then import `database/schema.sql` into it.
   Already have an older database? Run `php database/migrate.php` instead.
3. **Configure:** copy `.env.example` to `.env` and set `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`.
   For local development also set `APP_ENV=local` (enables the optional dev switches).
4. **Create a Facilities Staff account:** `php database/create_admin.php "Facilities Staff" staff@campus.ac.id "StrongPass123"`
5. **Run:**
   ```bash
   php -d upload_max_filesize=30M -d post_max_size=64M -S localhost:8000 -t public
   ```
6. Open `http://localhost:8000`.

## Health Check
`GET /health.php` returns `200 {"status":"ok","database":"ok",...}` when the app can reach the database and
`503 {"status":"error","database":"unreachable",...}` when it cannot. It needs no login and exposes no configuration,
so it can be used by uptime monitoring (e.g. UptimeRobot) and by the CI smoke test.

See **DEPLOY.md** for production deployment (Indonesian).