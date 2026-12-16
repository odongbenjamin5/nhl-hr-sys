-- =====================================================================
-- NHL HR & Payroll Management System - Database Schema
-- Procedural PHP + MySQL + PDO
-- =====================================================================
-- All money columns use DECIMAL(14,2) to safely store UGX amounts.
-- All string columns use utf8mb4 for full Unicode support.
-- Every CREATE/UPDATE/DELETE action is mirrored in audit_logs.
-- Bootstrap schema only: it never drops or disables constraints on existing tables.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- HR user accounts (the ONLY login accounts in the system)
-- ---------------------------------------------------------------------
CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('HR_ADMIN','HR_OFFICER') NOT NULL DEFAULT 'HR_OFFICER',
  `profile_photo_path` VARCHAR(255) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Company details (single row)
-- ---------------------------------------------------------------------
CREATE TABLE `company` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(150) NOT NULL DEFAULT 'NHL',
  `legal_name` VARCHAR(200) NULL,
  `address` VARCHAR(255) NULL,
  `phone` VARCHAR(80) NULL,
  `email` VARCHAR(150) NULL,
  `website` VARCHAR(150) NULL,
  `logo_path` VARCHAR(255) NULL,
  `tin_number` VARCHAR(60) NULL,
  `nssf_registration_number` VARCHAR(60) NULL,
  `currency_code` VARCHAR(8) NOT NULL DEFAULT 'UGX',
  `currency_symbol` VARCHAR(8) NOT NULL DEFAULT 'UGX',
  `payroll_cycle_day` TINYINT UNSIGNED NOT NULL DEFAULT 25,
  `fiscal_year_start_month` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `working_days` VARCHAR(20) NOT NULL DEFAULT '1,2,3,4,5',
  `document_expiry_warning_days` INT UNSIGNED NOT NULL DEFAULT 30,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Job Grades (salary bands) - created BEFORE departments/positions/employees
-- ---------------------------------------------------------------------
CREATE TABLE `job_grades` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(60) NOT NULL,
  `level` INT NOT NULL,
  `min_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `max_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `description` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_job_grades_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Departments - head_employee_id link added later via ALTER (after employees)
-- ---------------------------------------------------------------------
CREATE TABLE `departments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `code` VARCHAR(20) NOT NULL,
  `description` TEXT NULL,
  `head_employee_id` INT UNSIGNED NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_departments_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Positions
-- ---------------------------------------------------------------------
CREATE TABLE `positions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(150) NOT NULL,
  `code` VARCHAR(20) NOT NULL,
  `department_id` INT UNSIGNED NOT NULL,
  `job_grade_id` INT UNSIGNED NULL,
  `description` TEXT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_positions_code` (`code`),
  KEY `idx_positions_dept` (`department_id`),
  CONSTRAINT `fk_positions_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_positions_grade` FOREIGN KEY (`job_grade_id`) REFERENCES `job_grades` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Server-side counters used for concurrency-safe business codes
-- ---------------------------------------------------------------------
-- Employees (no login - records only, managed by HR)
-- ---------------------------------------------------------------------
CREATE TABLE `employees` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_number` VARCHAR(30) NOT NULL,
  `first_name` VARCHAR(80) NOT NULL,
  `last_name` VARCHAR(80) NOT NULL,
  `other_names` VARCHAR(120) NULL,
  `gender` ENUM('MALE','FEMALE','OTHER') NOT NULL,
  `date_of_birth` DATE NULL,
  `nationality` VARCHAR(80) NULL DEFAULT 'Ugandan',
  `national_id` VARCHAR(60) NULL,
  `passport_number` VARCHAR(60) NULL,
  `phone` VARCHAR(40) NULL,
  `email` VARCHAR(150) NULL,
  `residential_address` VARCHAR(255) NULL,
  `photograph` VARCHAR(255) NULL,
  `emergency_contact_name` VARCHAR(120) NULL,
  `emergency_contact_phone` VARCHAR(40) NULL,
  `emergency_contact_relationship` VARCHAR(60) NULL,
  `department_id` INT UNSIGNED NULL,
  `position_id` INT UNSIGNED NULL,
  `job_grade_id` INT UNSIGNED NULL,
  `employment_date` DATE NULL,
  `contract_type` ENUM('PERMANENT','CONTRACT','PROBATION','INTERN','CONSULTANT') NOT NULL DEFAULT 'PERMANENT',
  `contract_start_date` DATE NULL,
  `contract_end_date` DATE NULL,
  `employment_status` ENUM('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED','RESIGNED','TERMINATED','RETIRED') NOT NULL DEFAULT 'ACTIVE',
  `status_effective_date` DATE NULL,
  `termination_date` DATE NULL,
  `termination_reason` VARCHAR(255) NULL,
  `bank_name` VARCHAR(120) NULL,
  `bank_account_name` VARCHAR(150) NULL,
  `bank_account_number` VARCHAR(60) NULL,
  `bank_branch` VARCHAR(120) NULL,
  `basic_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `notes` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_employees_number` (`employee_number`),
  UNIQUE KEY `uq_employees_national_id` (`national_id`),
  KEY `idx_employees_dept` (`department_id`),
  KEY `idx_employees_position` (`position_id`),
  KEY `idx_employees_status` (`employment_status`),
  CONSTRAINT `fk_employees_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_employees_position` FOREIGN KEY (`position_id`) REFERENCES `positions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_employees_grade` FOREIGN KEY (`job_grade_id`) REFERENCES `job_grades` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Now link departments.head_employee_id -> employees.id
ALTER TABLE `departments`
  ADD CONSTRAINT `fk_departments_head` FOREIGN KEY (`head_employee_id`) REFERENCES `employees` (`id`) ON DELETE SET NULL;

-- ---------------------------------------------------------------------
-- Salary history (audit trail of every salary change)
-- ---------------------------------------------------------------------
CREATE TABLE `salary_history` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `previous_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `new_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `effective_date` DATE NOT NULL,
  `reason` VARCHAR(255) NULL,
  `changed_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_salary_history_emp` (`employee_id`),
  CONSTRAINT `fk_salary_history_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_salary_history_user` FOREIGN KEY (`changed_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Allowance Types
-- ---------------------------------------------------------------------
CREATE TABLE `allowance_types` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `code` VARCHAR(30) NOT NULL,
  `description` TEXT NULL,
  `is_taxable` TINYINT(1) NOT NULL DEFAULT 0,
  `default_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_allowance_types_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Employee Allowances (assignments)
-- ---------------------------------------------------------------------
CREATE TABLE `employee_allowances` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `allowance_type_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `effective_date` DATE NOT NULL,
  `end_date` DATE NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `notes` VARCHAR(255) NULL,
  `created_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_emp_allowances_emp` (`employee_id`),
  CONSTRAINT `fk_emp_allowances_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_emp_allowances_type` FOREIGN KEY (`allowance_type_id`) REFERENCES `allowance_types` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_emp_allowances_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Deduction Types
-- ---------------------------------------------------------------------
CREATE TABLE `deduction_types` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `code` VARCHAR(30) NOT NULL,
  `description` TEXT NULL,
  `is_statutory` TINYINT(1) NOT NULL DEFAULT 0,
  `calculation_method` ENUM('FIXED','PERCENTAGE') NOT NULL DEFAULT 'FIXED',
  `default_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `default_percentage` DECIMAL(5,2) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_deduction_types_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Employee Deductions (assignments)
-- ---------------------------------------------------------------------
CREATE TABLE `employee_deductions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `deduction_type_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `percentage` DECIMAL(5,2) NOT NULL DEFAULT 0,
  `effective_date` DATE NOT NULL,
  `end_date` DATE NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `notes` VARCHAR(255) NULL,
  `created_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_emp_deductions_emp` (`employee_id`),
  CONSTRAINT `fk_emp_deductions_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_emp_deductions_type` FOREIGN KEY (`deduction_type_id`) REFERENCES `deduction_types` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_emp_deductions_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Salary Advances & Loans
-- ---------------------------------------------------------------------
CREATE TABLE `salary_advances` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `date_issued` DATE NOT NULL,
  `repayment_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `repayment_start_date` DATE NOT NULL,
  `repayment_periods` INT NOT NULL DEFAULT 1,
  `total_repaid` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `outstanding_balance` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `reason` VARCHAR(255) NULL,
  `status` ENUM('ACTIVE','FULLY_REPAID','WRITTEN_OFF') NOT NULL DEFAULT 'ACTIVE',
  `issued_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_advances_emp` (`employee_id`),
  CONSTRAINT `fk_advances_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_advances_user` FOREIGN KEY (`issued_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Payroll Periods (one per month) - created BEFORE repayments (which link to entries)
-- ---------------------------------------------------------------------
CREATE TABLE `payroll_periods` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `month` TINYINT UNSIGNED NOT NULL,
  `year` SMALLINT UNSIGNED NOT NULL,
  `status` ENUM('DRAFT','PREPARED','APPROVED','PAID','CLOSED') NOT NULL DEFAULT 'DRAFT',
  `prepared_by_user_id` INT UNSIGNED NULL,
  `approved_by_user_id` INT UNSIGNED NULL,
  `prepared_at` DATETIME NULL,
  `approved_at` DATETIME NULL,
  `closed_at` DATETIME NULL,
  `total_gross` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `total_deductions` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `total_net` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `total_paid` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `notes` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payroll_period` (`month`,`year`),
  CONSTRAINT `fk_payroll_prepared_by` FOREIGN KEY (`prepared_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_payroll_approved_by` FOREIGN KEY (`approved_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Payroll Entries (per employee per period)
-- ---------------------------------------------------------------------
CREATE TABLE `payroll_entries` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payroll_period_id` INT UNSIGNED NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `basic_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `total_allowances` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `total_deductions` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `advance_deduction` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `gross_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `net_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `allowance_breakdown` JSON NULL,
  `deduction_breakdown` JSON NULL,
  `status` ENUM('PENDING','APPROVED','PAID') NOT NULL DEFAULT 'PENDING',
  `paid_at` DATETIME NULL,
  `payment_reference` VARCHAR(120) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payroll_entry` (`payroll_period_id`,`employee_id`),
  KEY `idx_payroll_entries_emp` (`employee_id`),
  CONSTRAINT `fk_payroll_entries_period` FOREIGN KEY (`payroll_period_id`) REFERENCES `payroll_periods` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payroll_entries_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Advance Repayments (individual repayment records)
-- ---------------------------------------------------------------------
CREATE TABLE `advance_repayments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `salary_advance_id` INT UNSIGNED NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `repayment_date` DATE NOT NULL,
  `payroll_entry_id` INT UNSIGNED NULL,
  `recorded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_repayments_advance` (`salary_advance_id`),
  CONSTRAINT `fk_repayments_advance` FOREIGN KEY (`salary_advance_id`) REFERENCES `salary_advances` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_repayments_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_repayments_payroll` FOREIGN KEY (`payroll_entry_id`) REFERENCES `payroll_entries` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Salary Payments
-- ---------------------------------------------------------------------
CREATE TABLE `salary_payments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payroll_entry_id` INT UNSIGNED NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `payroll_period_id` INT UNSIGNED NULL,
  `amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `payment_date` DATE NOT NULL,
  `payment_method` ENUM('BANK_TRANSFER','CASH','CHEQUE','MOBILE_MONEY') NOT NULL DEFAULT 'BANK_TRANSFER',
  `reference` VARCHAR(120) NULL,
  `recorded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_payments_emp` (`employee_id`),
  KEY `idx_payments_period` (`payroll_period_id`),
  CONSTRAINT `fk_payments_entry` FOREIGN KEY (`payroll_entry_id`) REFERENCES `payroll_entries` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_payments_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payments_period` FOREIGN KEY (`payroll_period_id`) REFERENCES `payroll_periods` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_payments_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Contracts (separate from employee contract fields for history)
-- ---------------------------------------------------------------------
CREATE TABLE `contracts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `contract_type` ENUM('PERMANENT','CONTRACT','PROBATION','INTERN','CONSULTANT') NOT NULL,
  `start_date` DATE NOT NULL,
  `end_date` DATE NULL,
  `document_path` VARCHAR(255) NULL,
  `signed_by` VARCHAR(120) NULL,
  `notes` TEXT NULL,
  `created_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_contracts_emp` (`employee_id`),
  CONSTRAINT `fk_contracts_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_contracts_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Contract templates (reusable templates for generated contracts)
-- ---------------------------------------------------------------------
CREATE TABLE `contract_templates` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(150) NOT NULL,
  `description` VARCHAR(255) NULL,
  `body` LONGTEXT NOT NULL,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by_user_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contract_templates_name` (`name`),
  KEY `idx_contract_templates_active_default` (`is_active`, `is_default`),
  CONSTRAINT `fk_contract_templates_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Promotions
-- ---------------------------------------------------------------------
CREATE TABLE `promotions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `previous_position_id` INT UNSIGNED NULL,
  `new_position_id` INT UNSIGNED NULL,
  `previous_department_id` INT UNSIGNED NULL,
  `new_department_id` INT UNSIGNED NULL,
  `previous_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `new_salary` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `effective_date` DATE NOT NULL,
  `reason` VARCHAR(255) NULL,
  `recorded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_promotions_emp` (`employee_id`),
  CONSTRAINT `fk_promotions_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_promotions_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Transfers
-- ---------------------------------------------------------------------
CREATE TABLE `transfers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `previous_department_id` INT UNSIGNED NULL,
  `new_department_id` INT UNSIGNED NULL,
  `previous_position_id` INT UNSIGNED NULL,
  `new_position_id` INT UNSIGNED NULL,
  `effective_date` DATE NOT NULL,
  `reason` VARCHAR(255) NULL,
  `recorded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_transfers_emp` (`employee_id`),
  CONSTRAINT `fk_transfers_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_transfers_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Terminations
-- ---------------------------------------------------------------------
CREATE TABLE `terminations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `termination_type` ENUM('RESIGNATION','DISMISSAL','RETIREMENT','CONTRACT_EXPIRY','DEATH','OTHER') NOT NULL,
  `effective_date` DATE NOT NULL,
  `reason` VARCHAR(255) NULL,
  `notice_given` VARCHAR(60) NULL,
  `recorded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_terminations_emp` (`employee_id`),
  CONSTRAINT `fk_terminations_emp` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_terminations_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Attendance records
-- ---------------------------------------------------------------------
CREATE TABLE `attendance_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `attendance_date` DATE NOT NULL,
  `shift` VARCHAR(30) NOT NULL DEFAULT 'DEFAULT',
  `check_in` TIME NULL,
  `check_out` TIME NULL,
  `status` ENUM('PRESENT','ABSENT','LATE','HALF_DAY','ON_LEAVE','HOLIDAY','OVERTIME') NOT NULL DEFAULT 'PRESENT',
  `late_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
  `overtime_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
  `branch` VARCHAR(120) NULL,
  `remarks` VARCHAR(255) NULL,
  `source` ENUM('MANUAL','EXCEL') NOT NULL DEFAULT 'MANUAL',
  `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
  `payroll_period_id` INT UNSIGNED NULL,
  `created_by_user_id` INT UNSIGNED NOT NULL,
  `updated_by_user_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_employee_date_shift` (`employee_id`,`attendance_date`,`shift`),
  KEY `idx_attendance_date_status` (`attendance_date`,`status`),
  KEY `idx_attendance_employee_date` (`employee_id`,`attendance_date`),
  KEY `idx_attendance_payroll_period` (`payroll_period_id`),
  CONSTRAINT `fk_attendance_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_attendance_payroll_period` FOREIGN KEY (`payroll_period_id`) REFERENCES `payroll_periods` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_attendance_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_attendance_updated_by` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Attendance Excel import history
-- ---------------------------------------------------------------------
CREATE TABLE `attendance_imports` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `original_file_name` VARCHAR(255) NOT NULL,
  `stored_file_name` VARCHAR(255) NOT NULL,
  `file_hash` CHAR(64) NOT NULL,
  `template_type` ENUM('DAILY','WEEKLY','MONTHLY','DEPARTMENT') NOT NULL DEFAULT 'DAILY',
  `department_id` INT UNSIGNED NULL,
  `period_start` DATE NULL,
  `period_end` DATE NULL,
  `total_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `valid_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `invalid_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `duplicate_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `imported_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `skipped_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('PREVIEW','IMPORTED','FAILED') NOT NULL DEFAULT 'PREVIEW',
  `completed_at` DATETIME NULL,
  `uploaded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_attendance_import_status` (`status`,`created_at`),
  KEY `idx_attendance_import_department` (`department_id`),
  CONSTRAINT `fk_attendance_import_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_attendance_import_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `attendance_import_rows` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `import_id` INT UNSIGNED NOT NULL,
  `source_row_number` INT UNSIGNED NOT NULL,
  `original_data` JSON NOT NULL,
  `employee_id` INT UNSIGNED NULL,
  `employee_number` VARCHAR(30) NULL,
  `attendance_date` DATE NULL,
  `shift` VARCHAR(30) NULL,
  `check_in` TIME NULL,
  `check_out` TIME NULL,
  `status` VARCHAR(30) NULL,
  `remarks` VARCHAR(255) NULL,
  `department_name` VARCHAR(120) NULL,
  `branch` VARCHAR(120) NULL,
  `late_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
  `overtime_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_valid` TINYINT(1) NOT NULL DEFAULT 0,
  `is_duplicate` TINYINT(1) NOT NULL DEFAULT 0,
  `imported` TINYINT(1) NOT NULL DEFAULT 0,
  `errors` JSON NULL,
  `attendance_record_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_import_row` (`import_id`,`source_row_number`),
  KEY `idx_attendance_import_row_employee` (`employee_id`),
  KEY `idx_attendance_import_row_record` (`attendance_record_id`),
  CONSTRAINT `fk_attendance_import_row_import` FOREIGN KEY (`import_id`) REFERENCES `attendance_imports` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_attendance_import_row_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_attendance_import_row_record` FOREIGN KEY (`attendance_record_id`) REFERENCES `attendance_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Public holidays and leave management
-- ---------------------------------------------------------------------
CREATE TABLE `public_holidays` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `holiday_date` DATE NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by_user_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_public_holidays_date` (`holiday_date`),
  CONSTRAINT `fk_public_holidays_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_types` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `description` TEXT NULL,
  `annual_entitlement` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `is_paid` TINYINT(1) NOT NULL DEFAULT 1,
  `requires_document` TINYINT(1) NOT NULL DEFAULT 0,
  `accrual_method` ENUM('ANNUAL','MONTHLY','NONE') NOT NULL DEFAULT 'ANNUAL',
  `max_consecutive_days` INT UNSIGNED NULL,
  `carry_forward_days` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_leave_types_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_balances` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `leave_type_id` INT UNSIGNED NOT NULL,
  `balance_year` SMALLINT UNSIGNED NOT NULL,
  `entitled_days` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `accrued_days` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `previous_balance` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `carried_forward` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `days_taken` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `remaining_days` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `updated_by_user_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_leave_balance_employee_type_year` (`employee_id`,`leave_type_id`,`balance_year`),
  KEY `idx_leave_balances_year` (`balance_year`),
  CONSTRAINT `fk_leave_balances_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_leave_balances_type` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_leave_balances_user` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `leave_type_id` INT UNSIGNED NOT NULL,
  `start_date` DATE NOT NULL,
  `end_date` DATE NOT NULL,
  `days_requested` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `reason` TEXT NULL,
  `supporting_document_path` VARCHAR(255) NULL,
  `application_date` DATE NOT NULL,
  `status` ENUM('PENDING','APPROVED','REJECTED','CANCELLED','ARCHIVED') NOT NULL DEFAULT 'PENDING',
  `approved_by_user_id` INT UNSIGNED NULL,
  `approval_date` DATE NULL,
  `comments` TEXT NULL,
  `created_by_user_id` INT UNSIGNED NOT NULL,
  `updated_by_user_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_leave_records_employee_date` (`employee_id`,`start_date`,`end_date`),
  KEY `idx_leave_records_status` (`status`),
  CONSTRAINT `fk_leave_records_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_leave_records_type` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_leave_records_approved_by` FOREIGN KEY (`approved_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_leave_records_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_leave_records_updated_by` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_status_history` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `leave_record_id` INT UNSIGNED NOT NULL,
  `previous_status` VARCHAR(30) NULL,
  `new_status` VARCHAR(30) NOT NULL,
  `changed_by_user_id` INT UNSIGNED NULL,
  `comments` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_leave_status_history_record` (`leave_record_id`,`created_at`),
  CONSTRAINT `fk_leave_status_history_record` FOREIGN KEY (`leave_record_id`) REFERENCES `leave_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_leave_status_history_user` FOREIGN KEY (`changed_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Disciplinary management
-- ---------------------------------------------------------------------
CREATE TABLE `disciplinary_categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `description` TEXT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_disciplinary_categories_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `disciplinary_cases` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `case_reference` VARCHAR(40) NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `department_id` INT UNSIGNED NULL,
  `incident_date` DATE NOT NULL,
  `reported_date` DATE NOT NULL,
  `category_id` INT UNSIGNED NOT NULL,
  `incident_description` TEXT NOT NULL,
  `reported_by` VARCHAR(120) NULL,
  `investigation_details` TEXT NULL,
  `employee_response` TEXT NULL,
  `hearing_date` DATE NULL,
  `hearing_outcome` TEXT NULL,
  `disciplinary_action` TEXT NULL,
  `resolution` TEXT NULL,
  `status` VARCHAR(40) NOT NULL DEFAULT 'REPORTED',
  `created_by_user_id` INT UNSIGNED NOT NULL,
  `updated_by_user_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_disciplinary_cases_reference` (`case_reference`),
  KEY `idx_disciplinary_cases_employee` (`employee_id`),
  KEY `idx_disciplinary_cases_status` (`status`),
  CONSTRAINT `fk_disciplinary_cases_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_disciplinary_cases_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_disciplinary_cases_category` FOREIGN KEY (`category_id`) REFERENCES `disciplinary_categories` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_disciplinary_cases_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_disciplinary_cases_updated_by` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `disciplinary_case_status_history` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `case_id` INT UNSIGNED NOT NULL,
  `previous_status` VARCHAR(40) NULL,
  `new_status` VARCHAR(40) NOT NULL,
  `changed_by_user_id` INT UNSIGNED NULL,
  `comments` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_disciplinary_status_history_case` (`case_id`,`created_at`),
  CONSTRAINT `fk_disciplinary_status_history_case` FOREIGN KEY (`case_id`) REFERENCES `disciplinary_cases` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_disciplinary_status_history_user` FOREIGN KEY (`changed_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `disciplinary_case_statuses` (
  `status_code` VARCHAR(40) NOT NULL,
  `label` VARCHAR(80) NOT NULL,
  `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`status_code`),
  UNIQUE KEY `uq_disciplinary_case_status_label` (`label`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `disciplinary_case_attachments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `case_id` INT UNSIGNED NOT NULL,
  `original_file_name` VARCHAR(255) NOT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(120) NULL,
  `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
  `uploaded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_disciplinary_attachments_case` (`case_id`),
  CONSTRAINT `fk_disciplinary_attachments_case` FOREIGN KEY (`case_id`) REFERENCES `disciplinary_cases` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_disciplinary_attachments_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Training management
-- ---------------------------------------------------------------------
CREATE TABLE `training_programmes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(180) NOT NULL,
  `category` VARCHAR(120) NULL,
  `description` TEXT NULL,
  `provider` VARCHAR(180) NULL,
  `trainer` VARCHAR(180) NULL,
  `venue` VARCHAR(180) NULL,
  `start_date` DATE NULL,
  `end_date` DATE NULL,
  `duration_hours` DECIMAL(8,2) NOT NULL DEFAULT 0,
  `training_cost` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `objectives` TEXT NULL,
  `status` ENUM('PLANNED','ONGOING','COMPLETED','CANCELLED','ARCHIVED') NOT NULL DEFAULT 'PLANNED',
  `created_by_user_id` INT UNSIGNED NOT NULL,
  `updated_by_user_id` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_training_programmes_status_date` (`status`,`start_date`),
  CONSTRAINT `fk_training_programmes_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_training_programmes_updated_by` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `employee_training_assignments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `training_programme_id` INT UNSIGNED NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `participation_status` ENUM('REGISTERED','ATTENDED','COMPLETED','NOT_COMPLETED','ABSENT') NOT NULL DEFAULT 'REGISTERED',
  `assessment_result` VARCHAR(255) NULL,
  `feedback` TEXT NULL,
  `certificate_path` VARCHAR(255) NULL,
  `assigned_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_training_employee_programme` (`training_programme_id`,`employee_id`),
  KEY `idx_training_assignments_employee` (`employee_id`),
  CONSTRAINT `fk_training_assignments_programme` FOREIGN KEY (`training_programme_id`) REFERENCES `training_programmes` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_training_assignments_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_training_assignments_user` FOREIGN KEY (`assigned_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Employee document management
-- ---------------------------------------------------------------------
CREATE TABLE `employee_document_categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `description` TEXT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_employee_document_categories_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `employee_documents` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `category_id` INT UNSIGNED NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `description` TEXT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `original_file_name` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(120) NULL,
  `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
  `upload_date` DATE NOT NULL,
  `uploaded_by_user_id` INT UNSIGNED NOT NULL,
  `issue_date` DATE NULL,
  `expiry_date` DATE NULL,
  `status` ENUM('ACTIVE','ARCHIVED') NOT NULL DEFAULT 'ACTIVE',
  `remarks` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_employee_documents_employee` (`employee_id`),
  KEY `idx_employee_documents_expiry` (`expiry_date`),
  CONSTRAINT `fk_employee_documents_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_employee_documents_category` FOREIGN KEY (`category_id`) REFERENCES `employee_document_categories` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_employee_documents_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Bulk Import Logs
-- ---------------------------------------------------------------------
CREATE TABLE `bulk_import_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `import_type` ENUM('EMPLOYEE','SALARY','ALLOWANCE','DEDUCTION','PHOTO','ADVANCE') NOT NULL,
  `file_name` VARCHAR(255) NOT NULL,
  `total_rows` INT NOT NULL DEFAULT 0,
  `successful_rows` INT NOT NULL DEFAULT 0,
  `failed_rows` INT NOT NULL DEFAULT 0,
  `errors` LONGTEXT NULL,
  `uploaded_by_user_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_import_logs_user` (`uploaded_by_user_id`),
  CONSTRAINT `fk_import_logs_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Audit Logs (every action)
-- ---------------------------------------------------------------------
CREATE TABLE `audit_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NULL,
  `user_name` VARCHAR(120) NULL,
  `action` VARCHAR(60) NOT NULL,
  `entity` VARCHAR(60) NOT NULL,
  `entity_id` VARCHAR(60) NULL,
  `description` VARCHAR(255) NULL,
  `details` LONGTEXT NULL,
  `ip_address` VARCHAR(60) NULL,
  `user_agent` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_entity` (`entity`),
  KEY `idx_audit_action` (`action`),
  KEY `idx_audit_created` (`created_at`),
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- End of schema
-- =====================================================================
