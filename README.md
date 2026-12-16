# NHL HR & Payroll Management System

A complete **HR-controlled Employee and Payroll Management System** for NHL, built in **procedural PHP + MySQL + PDO**.

## Critical Design Principle

**Only HR personnel have login accounts.** There is no employee portal, no employee self-service, no self-registration. Employees exist as records managed by HR but have no system accounts. HR controls every employee record, employment activity, and payroll operation from one central administrative interface.

## Tech Stack

- **PHP 8.4** (procedural — no framework, no OOP classes)
- **MySQL / MariaDB 11.4** (InnoDB, utf8mb4)
- **PDO** with prepared statements and bound parameters on every query (SQL-injection safe)
- **Bootstrap 5.3** + **Bootstrap Icons 1.11** (served locally from `/public/assets/vendor/` — no CDN dependency)
- **Reusable component functions** in `includes/components.php` (card_start, stat_card, table_start, form_group, badge, btn, empty_state, etc.) — every page calls these instead of writing raw HTML
- **Password hashing**: bcrypt via `password_hash()` / `password_verify()`
- **Session-based authentication** with CSRF tokens on every form
- Minimal custom CSS (`public/assets/css/app.css`) for the sidebar layout and NHL brand colors — everything else is stock Bootstrap

## Initial HR Administrator

The seed script creates an initial HR administrator only when
`NHL_INITIAL_ADMIN_PASSWORD` is set to a unique password of at least 16
characters. The password is never printed or stored in source. HR
Administrators can create additional HR Officer / HR Admin accounts from
**Settings → User Accounts**.

## Project Structure

```
nhl-hr/
├── config/
│   ├── config.php          # DB credentials, paths, constants
│   └── database.php        # PDO connection + helper functions (db_fetch_all, db_insert, ...)
├── includes/
│   ├── auth.php            # Login/logout, require_login(), require_admin()
│   ├── audit.php           # log_audit() — writes every action
│   ├── components.php      # Reusable Bootstrap 5 component functions (card, table, form, badge, btn, stat_card, etc.)
│   ├── functions.php       # money(), fmt_date(), csrf_token(), save_employee_photo(), initials(), ...
│   ├── payroll.php         # calculate_payroll_entry(), eligibility checks, advance repayments
│   └── layout.php          # Bootstrap 5 sidebar nav + topbar + page wrapper
├── database/
│   ├── schema.sql          # All 22 tables (InnoDB, FKs, utf8mb4)
│   └── seed.php            # Seeds HR user, company, departments, positions, demo employees, payroll
├── public/                 # Web root (PHP built-in server document root)
│   ├── index.php           # Dashboard (or inline login form if unauthenticated)
│   ├── login.php           # Login POST handler
│   ├── files.php           # Authenticated employee-photo and document delivery
│   ├── actions/            # POST/GET action handlers (create/update/delete/approve/pay)
│   │   ├── logout.php
│   │   ├── employee/       # create, update, change-status
│   │   └── payroll/        # approve, pay
│   ├── employees/          # index, create, edit, profile, bulk-import
│   ├── organization/       # departments, positions, job-grades
│   ├── employment/         # contracts, promotions, transfers, terminations
│   ├── salary/             # structures, adjustments (single + bulk)
│   ├── allowances/         # types, employee-allowances (single + bulk)
│   ├── deductions/         # types, employee-deductions (single + bulk)
│   ├── advances/           # new, history, repayments
│   ├── payroll/            # monthly, prepare, view, history
│   ├── payments/           # payments, history
│   ├── payslips/           # generate, view (printable)
│   ├── reports/            # employees, payroll, deductions, payments (CSV export)
│   ├── settings/           # company, payroll, users, audit-logs
│   ├── assets/
│   │   ├── css/app.css     # Minimal custom CSS (sidebar, brand colors, payslip print)
│   │   └── vendor/         # Bootstrap 5.3 CSS/JS + Bootstrap Icons 1.11 (local, no CDN)
│   └── uploads/            # Legacy directory, denied by Apache
├── storage/
│   └── uploads/            # Private employee photos and documents (outside web root)
└── README.md
```

## Modules

| Module                      | What HR can do                                                                                                                                                                                                                                                                                                                                     |
| --------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Dashboard**         | KPIs: total/active/probation/inactive employees, contracts expiring, monthly payroll totals, gross/deductions/net/paid, outstanding advances, unpaid salaries, employees-by-department chart, employees-by-status donut, recent hires, contracts expiring                                                                                          |
| **Employees**         | List (searchable/filterable), Add (full multi-section form), Edit, Profile (tabs: personal, contact, employment, salary history, allowances, deductions, advances, payroll history, contracts, promotions, transfers, terminations), Status change (Active/Probation/On leave/Suspended/Resigned/Terminated/Retired), Photo upload                            |
| **Bulk Import**       | Download CSV/Excel template → Upload → Review validation preview → Edit and revalidate any row, then confirm → Summary. Auto-generates employee numbers and creates missing departments and department-specific positions from valid names. Records import history and prevents duplicate file imports.                                                                                                                           |
| **Organization**      | Departments, Positions (linked to departments + job grades), Job Grades (salary bands)                                                                                                                                                                                                                                                             |
| **Employment**        | Contract templates and generation (PDF/Word preview, print, immutable employee-linked PDF history, expiry tracking) plus manual contract records/documents; Promotions (changes position + salary), Transfers (changes department), Terminations (auto-updates employee status)                                                                                                                               |
| **Attendance**        | Record the same date, status, times, shift and remarks for active employees selected individually, by department, or across the organization; view one-time per-employee results and searchable attendance history                                                                                                                |
| **Salary Management** | Salary Structures (per-employee, aligned with grade bands), Salary Adjustments (single or bulk by department/all/selected, with history trail)                                                                                                                                                                                                     |
| **Allowances**        | Allowance Types (reusable), Employee Allowances (assign to single/all/department/selected employees)                                                                                                                                                                                                                                               |
| **Deductions**        | Deduction Types (Fixed or Percentage) and Employee Deductions; HR administrators also manage optional, effective-dated statutory tax rules and bands in the same page                                                                                                                                                                               |
| **Advances & Loans**  | New Advance (with auto-calculated monthly repayment), History (with outstanding balances), Repayments (manual or auto-deducted via payroll)                                                                                                                                                                                                        |
| **Payroll**           | Monthly Payroll list, Prepare (auto-retrieves eligible employees, calculates allowances/deductions/advance repayments/gross/net), Approve, Pay (creates salary payments + applies advance repayments), History. Eligibility considers employment status + dates.                                                                                   |
| **Payments**          | Salary Payments list, Payment History (searchable by employee/method)                                                                                                                                                                                                                                                                              |
| **Payslips**          | Print an individual employee's payslip in the original detailed layout, or print a payroll period as a Salary and Signature Sheet (Employee, Basic Pay, Paid/Unpaid, Sign) or Employee Position and Payment Acknowledgement Sheet (Employee, Position, Paid/Unpaid, Sign); the position sheet excludes salary figures; browser print / Save as PDF |
| **Reports**           | Employee Reports (filter by dept/status, CSV export), Payroll Reports (per-period, CSV export), Deduction Reports, Payment Reports (totals by method)                                                                                                                                                                                              |
| **Settings**          | Company Details, Payroll Settings (cycle day, fiscal year), User Accounts (HR-only, create/disable), Audit Logs (searchable by user/action/entity, paginated); tax-rule management is consolidated under Deductions                                                                                                                                 |

### Statutory Taxes and Bulk Attendance

- Open **Deductions → Deduction Types → Statutory Tax Rules** to add or edit tax bands. Use a stable uppercase tax code to group progressive bands, enter minimum/maximum taxable salary, an integer rate from 0–100, the calculation base, and effective dates. Existing PAYE and NSSF rules keep their current codes and employee settings.
- Tax rules are optional for employees. On the employee profile's **Payroll Settings**, keep PAYE/NSSF elections as before and explicitly enable any additional configured tax. Additional tax elections are effective-dated; unselected taxes are not charged.
- A tax minimum is the lower taxable-salary threshold for that band. Payroll uses configured effective rules and preserves monetary rounding; each prepared payroll entry snapshots its amounts and applied statutory tax information.
- If an existing database has fractional/out-of-range tax rates or active statutory percentage deduction rates, migration `032_consolidate_salary_tax_rules` stops before changing data. Correct those values in Deductions, then rerun the migration; rates are never rounded silently.
- Migration `033_unique_salary_tax_rule_bands` adds a database constraint against duplicate tax type, band, minimum salary and effective-date combinations. It stops before creating the constraint if duplicate rules already exist; review and resolve those rules without deleting valid historical data, then rerun the migration.
- On **Attendance → Record Attendance**, search departments and employees, choose all active employees, one or more departments, or specific employees, then submit the shared attendance details once. Deselect individuals from a selected group as needed. The post-submit results list each recorded, skipped, or failed employee and the reason. Existing attendance for that employee and date is not overwritten.

## Training Participants, Reviews and Recognition

- **HR Management → Employee Training → Assign Employees** combines eligible-employee, active-department, employment-status and specific-employee selections. A participant is assigned once even if they match multiple selection criteria; HR can exclude individuals from a group. Assignments retain the employee's department, position and status as they were when assigned.
- Open a participant's **Review** page to record completion, outcome, assessment score, remarks, strengths, improvement areas and follow-up actions. HR Administrators approve, reject or return submitted outcomes; each change is added to the review history.
- Awards are optional requests tied to an approved outcome. HR Administrators approve, reject or return awards. Uploaded participant certificates remain available through the existing certificate workflow and employee profile.
- An approved monetary award is recorded as an authorization/history item only. It does not create an allowance, payroll entry or payment automatically.
- Training Reports support participant/programme search and filters for assignment department/status, outcome, review and award status, with paginated results and Excel export.

## HR Administrator Profile Photo

HR Administrators can open their profile from the top navigation bar to preview, replace or remove their own photo. JPEG, PNG and WebP files are validated by extension and image content, limited to 2 MB, and stored under private uploads using generated names. Photos are delivered through an authenticated endpoint; an administrator cannot upload or remove another user's photo.

## Contract Templates and Generation

1. Open **Employment → Contract Templates**, enter a unique **Template Name**, an optional **Applies To** description, and a plain-text **Contract Body** containing the placeholders below.
2. Select **Active** to make a template available in generation. **Default Template** marks the template preselected in the generator and also makes it active. **Applies To** is descriptive only; it does not restrict which employees or contract types can use the template.
3. Open **Generate Contract**, select an employee and active template, review the prefilled contract type and dates, and enter the authorized signatory if it differs from your account name. The start date is prefilled from the employee contract start date or employment date; the end date is prefilled from the current contract record.
4. Choose **Generate Preview**. Review the rendered text, then **Download as PDF**, **Download as Word (.doc)**, or **Print**. **Record Contract** saves a PDF snapshot in the employee's private document storage, adds it to Contract History, records the signatory and creator, and updates the employee's current contract fields.
5. View, print, or download saved PDFs in **Employment → Contracts** or the employee profile's **Contracts** tab. Contract expiry labels and filters use the warning-day setting from Company Details.

| Placeholder | Value source |
| --- | --- |
| `{{company_name}}` | Company Details → Name |
| `{{company_address}}` | Company Details → Address |
| `{{company_phone}}` | Company Details → Phone |
| `{{company_email}}` | Company Details → Email |
| `{{company_tin}}` | Company Details → TIN Number |
| `{{employee_name}}` | Selected employee's first, other, and last names |
| `{{employee_number}}` | Selected employee number |
| `{{position}}`, `{{position_code}}` | Position assigned to the employee |
| `{{department}}` | Department assigned to the employee |
| `{{grade}}`, `{{grade_min}}`, `{{grade_max}}` | Employee's configured job grade, falling back to the assigned position's grade |
| `{{contract_type}}` | Contract Type selected in the generator |
| `{{start_date}}`, `{{end_date}}` | Dates entered in the generator, prefilled from employee contract/employment dates; a permanent contract with no end date displays “No end date” |
| `{{salary_amount}}`, `{{salary_words}}` | Employee's current basic salary, as a formatted UGX amount and words |
| `{{today_date}}` | Current date in the configured Africa/Kampala timezone |
| `{{signed_by}}` | Authorized signatory entered in the generator; initially the signed-in user's name |

Generated PDFs are immutable snapshots: later employee or template changes do not alter an already recorded contract. Unavailable optional information displays as an em dash rather than leaving an unresolved placeholder.

## Bulk Operations (built into relevant modules, not a single import page)

- **Employee import** — in Employees → Bulk Import (CSV with full validation)
- **Salary adjustments** — in Salary Management → Adjustments → Bulk mode
- **Allowance assignment** — in Allowances → Employee Allowances (scope: single/all/department/selected)
- **Deduction assignment** — in Deductions → Employee Deductions (same scopes)
- **Payroll processing** — automatic bulk calculation for all eligible employees
- **Payslip generation** — bulk by period
- **Reports** — CSV export

### Bulk Import Validation

The system detects and prevents:

- Duplicate employee numbers (in file or against existing records)
- Duplicate National IDs (in file or against existing records)
- Invalid department codes or position values. Department names are trimmed and matched case-insensitively; missing valid departments and positions are created on confirmation. Position names are normalized and matched within their department.
- Missing required fields (first_name, last_name, gender, employment_date, basic_salary)
- Invalid dates / negative salaries
- Invalid enum values (gender, contract_type, employment_status)

Invalid rows are highlighted in the preview and skipped during import. The system creates each missing department and position only once in the same transaction as the employee import, and reports imported employees, new and reused departments and positions, and failed rows with their reasons. Basic salary remains subject to the selected job grade's configured band. Import history is maintained in `bulk_import_logs`.

## Internal Controls & Audit

Every state-changing action writes to `audit_logs`:

- **Who**: user_id + user_name (from session)
- **What**: action (CREATE/UPDATE/DELETE/APPROVE/PAY/PREPARE/ASSIGN/LOGIN/LOGOUT), entity, entity_id, description, structured details (JSON)
- **When**: timestamp
- **From where**: IP address + user agent

Audit logs are viewable in **Settings → Audit Logs** (HR Admin only), searchable and paginated.

## Setup & Deployment

### Requirements

- PHP 8.0+ with PDO_mysql, mbstring, gd, zip extensions
- MySQL 5.7+ or MariaDB 10.3+
- A web server (Apache/Nginx) OR PHP's built-in server for development

### Installation

#### Run locally with Laragon (Windows)

This project is configured for Laragon's Apache virtual host. Start Laragon and
click **Start All**, then open [http://nhl-hr.test](http://nhl-hr.test) or
[http://localhost/nhl-hr](http://localhost/nhl-hr). The `localhost` path is an
Apache alias to the `public/` directory. If you move the project or use a
different Laragon installation, update the alias and virtual host to point to
`<project-folder>/public`.

For local Laragon development, the default database connection uses MySQL on
`127.0.0.1:3306` with Laragon's default `root` user and blank password. This
development fallback is rejected when `APP_ENV=production`; production must
set `NHL_DB_USER` to a non-root account and `NHL_DB_PASS` to a non-empty
password. On Windows, do not set `NHL_DB_SOCKET`; that setting is only for
Unix-socket installations.

1. **Copy the project** to your server (e.g. `/var/www/nhl-hr`).
2. **Create the database and least-privilege runtime user**:

   ```sql
   CREATE DATABASE nhl_hr CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'nhl_hr_app'@'localhost' IDENTIFIED BY 'YOUR_STRONG_PASSWORD';
   GRANT SELECT, INSERT, UPDATE, DELETE ON nhl_hr.* TO 'nhl_hr_app'@'localhost';
   CREATE USER 'nhl_hr_migrator'@'localhost' IDENTIFIED BY 'A_DIFFERENT_STRONG_PASSWORD';
   GRANT SELECT, INSERT, CREATE, ALTER, INDEX, REFERENCES ON nhl_hr.* TO 'nhl_hr_migrator'@'localhost';
   FLUSH PRIVILEGES;
   ```

   Use `nhl_hr_migrator` for schema creation and `database/migrate.php`; do not
   grant DDL privileges to the account used by the web application.
3. **Load the schema for a new, empty database only**:

   ```bash
   mysql -u nhl_hr_migrator -p nhl_hr < database/schema.sql
   ```

   `schema.sql` creates tables and does not drop tables or disable foreign-key
   checks. It is not a migration tool; use the versioned migration runner for
   an existing installation.
4. **Configure database credentials** with environment variables
   `NHL_DB_HOST`, `NHL_DB_USER`, `NHL_DB_PASS`, and `NHL_DB_NAME`.
5. **Apply pending migrations** after the schema exists:

   ```bash
   php database/migrate.php
   ```

   For this CLI command, temporarily configure `NHL_DB_USER` and `NHL_DB_PASS`
   for the migration account; restore the restricted runtime credentials
   afterward.
   The runner records applied versions and stops with an error if a migration
   cannot be applied; migrations do not remove records or change historical
   payroll amounts, but may add and populate supplemental columns.
   Payroll employee identity and organization details are captured when each
   payroll is prepared. Existing payroll entries are backfilled from the
   employee records available when the migration runs; earlier historical
   names or transfers cannot be reconstructed if they were not previously
   recorded.
   Migrations `009` and `010` enforce one active allowance/deduction assignment
   per employee and type. Before applying them to an existing database, review
   duplicate active assignments and reconcile them with HR; the migrations do
   not choose or delete records. The remaining migrations protect employee
   history from hard deletion and add historical department and position
   references. Assignment pages also reject duplicates and provide an effective
   end date for replacing an assignment; ended assignments remain available to
   historical payroll calculations.
   New employees inserted by the seed script receive an initial salary-history
   row. Existing employees without a known salary baseline are not backfilled,
   because their historic salary and effective date cannot be inferred safely.

Migrations `024` and later add normalized phone/email uniqueness, concurrency-safe
code sequences, and bulk-import file hashing. Employee, position, department,
allowance and deduction codes are generated on the server. Employee bulk imports
accept friendly department and position names, CSV/XLSX/XLS files, DD/MM/YYYY
or YYYY-MM-DD dates, preview valid and invalid rows, export error reports, and
block successful file re-imports.

Migrations `034_add_hr_profile_photos` and `035_training_outcomes_and_awards`
add the administrator profile-photo path and extend the existing training
participant records with assignment-time organization snapshots, review fields,
award records and review history. They do not replace or delete existing
training data. Organization snapshots for assignments created before migration
are left blank when their historical values cannot be reconstructed.

6. **Provision the initial HR administrator and seed the database.** Supply the
   password out-of-band in the shell; do not put it in a command file or commit
   it. Example in PowerShell:

   ```powershell
   $env:NHL_INITIAL_ADMIN_PASSWORD = 'replace-with-a-unique-16-character-or-longer-secret'
   php database/seed.php
   ```

   The password is hashed by the application and is not echoed. If an HR admin
   already exists, the seed script does not reset that account's password.
   For an installation previously seeded with a documented default password,
   rotate the existing administrator password before exposing the app.
7. **Point your web server's document root** at the `public/` directory. For Apache, a minimal vhost:

   ```apache
   <VirtualHost *:80>
       ServerName hr.nhl.co.ug
       DocumentRoot /var/www/nhl-hr/public
       <Directory /var/www/nhl-hr/public>
           AllowOverride All
           Require all granted
       </Directory>
   </VirtualHost>
   ```
8. **Visit the site** and sign in with the configured initial administrator email
   and the password supplied in step 6. Set a unique secret for each deployment.
   For HTTPS deployments, set `NHL_COOKIE_SECURE=true`; when unset, the app
   enables Secure cookies when PHP detects HTTPS. Keep HTTPS enforced at the
   web server or trusted reverse proxy.

Employee photographs and documents are stored outside the `public/` web root
under `storage/uploads/` and are served through an authenticated endpoint.
Ensure the application can write to this directory and that web-server aliases
do not expose the project-level `storage/` directory. The legacy
`public/uploads/` directory is denied by the included Apache rule.

### Laragon Start

On Windows with Laragon, click **Start All** in Laragon and visit
`http://nhl-hr.test` or `http://localhost/nhl-hr`. No PHP built-in server
command is needed.

### Laragon production deployment preparation

Use [deploy/DEPLOYMENT-LARAGON.md](deploy/DEPLOYMENT-LARAGON.md) for the
pre-production checklist. The deployment scripts package application files and
create MySQL backups, but they do not apply migrations or modify the live
database.

## Automated Tests

The test suite uses PHPUnit for PHP unit, integration, authentication,
authorization, database, validation, financial calculation, and security
checks. Playwright runs browser-level end-to-end checks against a separate
PHP test server.

### Prepare the isolated test database

Run these commands from a Laragon Terminal or another shell with PHP, Composer,
Node.js, and npm available:

```powershell
$env:NHL_TEST_DB_NAME = 'nhl_hr_test'
php tests\database\rebuild.php
```

The setup script creates a database whose name must end in `_test`, loads the
schema, applies migrations, and creates test-only HR administrator and officer
accounts. It stops if the database already contains tables; pass `--reset` only
when you intend to erase and rebuild that test database:

```powershell
php tests\database\rebuild.php --reset
```

The app's live database is not used by PHPUnit or Playwright. PHPUnit's
bootstrap forces the configured database to the test name and refuses any
database name that does not end in `_test`. Playwright starts its own PHP
server on `127.0.0.1:8787` with that test database configured.

### Install and run

```powershell
composer install
composer test
npm ci
npx playwright install chromium
$env:PHP_BINARY = (Get-Command php).Source
npm run test:e2e
```

If PHP is not on `PATH`, set `PHP_BINARY` to the Laragon `php.exe` path before
running Playwright. If Composer reports that ZIP support is missing, enable the
ZIP extension for the CLI PHP or temporarily load it when installing:
`php -d extension=zip C:\laragon\bin\composer\composer.phar install`.
Test-only browser accounts are
`test-admin@example.test` / `TestOnlyAdmin!2026` and
`test-officer@example.test` / `TestOnlyOfficer!2026`. They are created only in
the isolated test database.

## Security Notes

- **All database queries use PDO prepared statements** with bound parameters. No SQL injection.
- **Passwords are hashed with bcrypt** (`password_hash` / `password_verify`). Plaintext passwords are never stored.
- **CSRF tokens** are required on every POST form (`csrf_field()` / `verify_csrf()`).
- **Sessions are hardened**: HttpOnly cookies, SameSite=Lax, session ID rotation every 30 minutes.
- **Input validation** on every form (email format, date format, numeric amounts, enum values).
- **File uploads** are validated by MIME type (not extension) via `finfo`.
- **Configuration files** (`config/`, `includes/`, `database/`) live **outside the web root** — not directly accessible via HTTP.
- **Audit trail** captures every state-changing action with user, timestamp, and IP.

## Currency

All amounts are in **UGX (Ugandan Shillings)**, formatted with thousands separators (e.g., `1,500,000 UGX`). The currency code is configurable in Settings → Company Details.

## License

Proprietary — NHL Internal use.
