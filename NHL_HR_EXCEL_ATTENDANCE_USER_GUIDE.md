# NHL-HR Excel Attendance User Guide

## Attendance dashboard

Open **Attendance → Attendance Dashboard** to see today's record count,
present, absent, late and overtime summaries, plus recent records.

## Record attendance manually

1. Open **Attendance → Record Attendance**.
2. Select the employee.
3. Enter date, check-in, check-out, shift and status.
4. Enter late/overtime minutes, branch and remarks where applicable.
5. Click **Save Attendance**.

Existing employee/date/shift records are rejected rather than overwritten.

## Download an Excel template

1. Open **Attendance → Excel Import**.
2. Choose Daily, Weekly, Monthly or Department template.
3. Enter the required date range.
4. Select a department for department-based templates.
5. Click **Download Excel Template**.

The template has:

- protected employee identity columns
- editable date/time/status/remarks columns
- status and shift dropdown lists
- an Instructions worksheet

## Upload and import Excel attendance

1. Complete the downloaded `.xlsx` template.
2. Open **Attendance → Excel Import**.
3. Select the template type and period.
4. Choose the completed `.xlsx` file.
5. Click **Upload & Validate**.
6. Review:
   - total rows
   - valid rows
   - invalid rows
   - duplicate rows
   - row-level errors
7. Download the error report if invalid or duplicate rows exist.
8. Click **Confirm Import** to save only valid rows.

Duplicate employee/date/shift records are skipped and never overwritten.

## Attendance reports

Open **Attendance → Attendance Reports**.

Available filters:

- employee name or number
- department
- date range
- status
- branch
- late arrivals
- absences
- overtime

Use **Apply Filters** and **Clear**. Reports support pagination, print and
Excel export.

## Excel export

Open **Attendance → Excel Export** and select filters. The export includes all
matching records, not only the current page.

## Import history

Open **Attendance → Import History** to review:

- file name and hash
- template type
- row counts
- valid, invalid and duplicate counts
- imported/skipped counts
- status and uploader

Use the Errors button to download validation details.

## Correct attendance

Only HR administrators can open **Attendance → Attendance Corrections**.

Locked or payroll-period-linked records cannot be corrected through this
workflow. Corrections are written to the audit log.

## Status values

- PRESENT
- ABSENT
- LATE
- HALF_DAY
- ON_LEAVE
- HOLIDAY
- OVERTIME

## Important limits

- The project has no existing attendance-to-payroll deduction policy, so
  absence and overtime are not automatically applied to payroll.
- The project has no existing approved-leave module, so approved leave records
  are not automatically linked.
