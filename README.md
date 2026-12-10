# JUDICIAL TRACK

**Standalone Judicial Case Bundle & Document Tracking System**  
*Salem District Judiciary*

## Phase 01 — Project Foundation and Homepage

This repository contains the Phase 01 foundation for **JUDICIAL TRACK**, establishing the modular PHP template architecture, institutional CSS design system, local vector assets, responsive navigation, and accessible homepage portal entry point.

> **Note:** Phase 01 strictly covers the project foundation and homepage interface. Authentication, PostgreSQL integration, dashboards, QR generation, and operational modules are scheduled for subsequent phases.

## Technology Stack

- **Frontend:** HTML5, CSS3, Vanilla JavaScript (no external frameworks or CDN dependencies)
- **Backend:** PHP (reusable template layout structure)
- **Database:** PostgreSQL *(planned for Phase 02+)*
- **Architecture:** Three-tier web application

## Project Structure

```text
SALEM-JUDICIAL-TRACKER/
├── index.php
├── assets/
│   ├── css/
│   │   ├── main.css
│   │   └── responsive.css
│   ├── js/
│   │   └── main.js
│   └── images/
│       ├── courthouse-mark.svg
│       └── hero-record-tracking.svg
├── includes/
│   ├── header.php
│   └── footer.php
└── README.md
```

## Local Setup & Running the Application

### Prerequisites

- PHP 8.1 or higher installed and available on `PATH` (tested on PHP 8.3.37).
- Any modern desktop or mobile web browser.

### Run Locally

Open a terminal in the project root directory (`SALEM-JUDICIAL-TRACKER`) and run the built-in PHP development server:

```bash
php -S localhost:8000
```

Then open your browser and visit:

```text
http://localhost:8000
```

*(The PHP built-in server is for local development and verification only, not production deployment.)*

## Phase 02 Integration Notes

- **Staff Authentication Hook:** `includes/header.php` checks for a configured `$staffLoginRoute` or an active `login.php` in the project root. In Phase 01, clicking **Staff Login** or **Access Staff Portal** opens an accessible informational notice dialog. Once Phase 02 introduces `login.php` (or sets `$staffLoginRoute`), both entry buttons automatically link directly to the staff login route.
- **Planned Access Hierarchy:**
  - Level 1: Super Admin (all 33 courts)
  - Level 2: Court Admin (assigned court)
  - Level 3: Section Staff (assigned section)
  - Level 4: Table Staff (assigned physical work table)
  - District-level access for the Common Filing Section
- **Confidential Configuration:** Future database credentials and environment secrets must remain outside web-accessible directories.
