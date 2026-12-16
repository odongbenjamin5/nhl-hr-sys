# NHL HRMS System-Wide Data Viewing Inventory

This inventory reflects the current public PHP pages and the database tables
they read. It is a read-only implementation inventory; no production records
were changed.

## Shared implementation

- [includes/reporting.php](includes/reporting.php) supplies prepared-query
  pagination state, database-level LIMIT/OFFSET, All-record mode, named
  pagination for employee profile history tables, print headers, print controls,
  filtered CSV export links, and print-all handling.
- Records-per-page options are 10, 25, 50, 100, and All.
- Filter forms submit through GET and preserve active query parameters.
- Print-all and CSV export paths intentionally omit pagination and reuse the
  active filters.

## Database-backed data-viewing pages

| Module / page | File | Tables / queries | Pagination | Filters | Report / print / export |
|---|---|---|---|---|---|
| Dashboard | public/index.php | employees, departments, positions, contracts, payroll_periods, payroll_entries, salary_advances | Summary lists; not a paginated record register | None | Dashboard summary only |
| Employee register | public/employees/index.php | employees, departments, positions, job_grades, payroll_entries | Yes, including All | Search, department, position, status, contract type, payroll period, payment status | Existing print and report controls |
| Employee profile history | public/employees/profile.php | salary_history, employee_allowances, employee_deductions, salary_advances, payroll_entries, promotions, transfers, terminations | Named pagination for each history table | Selected employee scope; page-size controls | Profile print remains available through layout |
| Salary structures | public/salary/structures.php | employees, departments, positions, job_grades | Yes, including All | Search, department, position, employment status | Print-all and filtered CSV |
| Salary adjustment history | public/salary/adjustments.php | salary_history, employees, users | Yes, including All | History search and effective-date range | Print-all and filtered CSV |
| Department register | public/organization/departments.php | departments, employees | Yes, including All | Search and status | Print-all and filtered CSV |
| Position register | public/organization/positions.php | positions, departments, job_grades, employees | Yes, including All | Search, department, status | Print-all and filtered CSV |
| Job-grade register | public/organization/job-grades.php | job_grades, positions, employees | Yes, including All | Search | Print-all and filtered CSV |
| Allowance type register | public/allowances/types.php | allowance_types, employee_allowances | Yes, including All | Search and status | Print-all and filtered CSV |
| Employee allowance assignments | public/allowances/employee-allowances.php | employee_allowances, employees, allowance_types | Yes, including All | Search, allowance type, active/ended status | Print-all and filtered CSV |
| Deduction type register | public/deductions/types.php | deduction_types, employee_deductions | Yes, including All | Search, category, status | Print-all and filtered CSV |
| Employee deduction assignments | public/deductions/employee-deductions.php | employee_deductions, employees, deduction_types | Yes, including All | Search, deduction type, active/ended status | Print-all and filtered CSV |
| Monthly payroll periods | public/payroll/monthly.php | payroll_periods, payroll_entries, users | Yes, including All | Month, year, status | Print-all and filtered CSV |
| Payroll history | public/payroll/history.php | payroll_periods, payroll_entries | Yes, including All | Month, year, status | Print-all and filtered CSV |
| Employee payroll view | public/payroll/view.php | payroll_entries, payroll_periods, employees, departments, positions | Yes, including All | Search, department, entry status, PAYE applicability, NSSF applicability | Print-all and filtered CSV |
| Payroll preparation preview | public/payroll/prepare.php | employees, salary_history, employee_status_history, allowances, deductions, tax rules | Preview is a calculation view; not a stored record register | Month/year preview | Existing preview and prepare workflow |
| Attendance dashboard | public/attendance/index.php | attendance_records, employees, departments | Summary plus recent records | Dashboard scope | Dashboard summary |
| Manual attendance | public/attendance/record.php | attendance_records, employees | Yes, including All | Search and date | Existing attendance record workflow |
| Attendance Excel workflow | public/attendance/excel.php | attendance_records, attendance_imports, attendance_import_rows, employees, departments | Import preview and export filters | Employee, department, date range, status, branch, late, absence, overtime | Excel template, validation preview, error report, filtered Excel export |
| Attendance reports | public/attendance/reports.php | attendance_records, employees, departments | Yes, including All | Search, department, date range, status, branch, late, absence, overtime | Print-all and filtered Excel export |
| Attendance import history | public/attendance/import-history.php | attendance_imports, attendance_import_rows, users | Yes, including All | Search, status, template type, date range | Print-all and validation error download |
| Attendance corrections | public/attendance/corrections.php | attendance_records, employees, audit_logs | Yes, including All | Search and date range | Admin-only correction and audit history |
| Payslip generation | public/payslips/generate.php | payroll_periods, payroll_entries, employees, departments, positions | Period and selected-period entry pagination | Period month/year/status; employee, department, payment status | Print-all; individual and batch payslip print |
| Salary payment register | public/payments/payments.php | salary_payments, employees, payroll_periods, users | Yes, including All | Search and payment method | Print-all and filtered CSV |
| Payment history | public/payments/history.php | salary_payments, employees, payroll_periods, users | Yes, including All | Search, method, date range | Existing print-all and CSV |
| Advance history | public/advances/history.php | salary_advances, employees, departments | Yes, including All | Search, status, department, issue date range | Existing print-all and CSV |
| Advance repayment selection/history | public/advances/repayments.php | salary_advances, advance_repayments, employees, users | Yes, including All | Active-advance search; selected-history page size | Print-all |
| Contract register | public/employment/contracts.php | contracts, employees | Yes, including All | Search, contract type, start-date range | Print-all and filtered CSV |
| Contract templates | public/employment/contract-templates.php | contract_templates | Yes, including All | Search and status | Print-all and filtered CSV |
| Promotions/demotions | public/employment/promotions.php | promotions, employees, positions, job_grades | Yes, including All | Search, movement type, effective-date range | Print-all and filtered CSV |
| Transfers | public/employment/transfers.php | transfers, employees, departments | Yes, including All | Search, department, effective-date range | Print-all and filtered CSV |
| Terminations | public/employment/terminations.php | terminations, employees | Yes, including All | Search, termination type, effective-date range | Print-all and filtered CSV |
| HR user register | public/settings/users.php | users | Yes, including All | Search, role, status | Print-all and filtered CSV |
| Tax-rule register | public/settings/tax-rules.php | salary_tax_rules | Yes, including All | Search, tax type, status | Print-all and filtered CSV |
| Administrative audit report | public/settings/audit-logs.php | audit_logs | Yes, including All | Search, action, entity, date range | Existing print-all and CSV |
| Employee reports | public/reports/employees.php | employees, departments, positions, job_grades, payroll_entries | Yes, including All | Search, department, position, status, contract type, period, payment status, hired date range | Print current/all and filtered CSV |
| Payroll reports | public/reports/payroll.php | payroll_entries, payroll_periods, employees, departments | Yes, including All | Payroll period, department, entry status, search | Print current/all and filtered CSV |
| Allowance/deduction reports | public/reports/deductions.php | employee_allowances/deductions, types, employees, departments | Yes, including All | Kind, search, department, type, status, effective date range | Print current/all and filtered CSV |
| Payment reports | public/reports/payments.php | salary_payments, payroll_periods, employees, users | Yes, including All | Search, method, period, payment date range | Print current/all and filtered CSV |

## Pages not treated as record registers

- Create/edit pages are data-entry screens and are not paginated.
- Action endpoints perform mutations and do not display record lists.
- `public/files.php` serves stored files.
- `public/login.php` is authentication.
- `public/employment/contract-generate.php` is a document-generation screen
  with print support, not a database record register.
- `public/employees/bulk-import.php` previews uploaded rows rather than
  database records.

## Modules not stored by this project

The actual schema contains no leave, recruitment, performance, disciplinary,
training, or employee-document tables. No report was invented for those
modules. Employee contract documents are stored through the existing contracts
module and are represented in the contract register.

Attendance is now implemented with `attendance_records`,
`attendance_imports`, and `attendance_import_rows`. It has its own dashboard,
manual entry, Excel workflow, report, import history, correction and audit
surfaces.
