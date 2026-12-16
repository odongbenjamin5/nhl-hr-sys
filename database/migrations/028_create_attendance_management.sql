CREATE TABLE IF NOT EXISTS attendance_records (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    shift VARCHAR(30) NOT NULL DEFAULT 'DEFAULT',
    check_in TIME NULL,
    check_out TIME NULL,
    status ENUM('PRESENT','ABSENT','LATE','HALF_DAY','ON_LEAVE','HOLIDAY','OVERTIME')
        NOT NULL DEFAULT 'PRESENT',
    late_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    overtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    branch VARCHAR(120) NULL,
    remarks VARCHAR(255) NULL,
    source ENUM('MANUAL','EXCEL') NOT NULL DEFAULT 'MANUAL',
    is_locked TINYINT(1) NOT NULL DEFAULT 0,
    payroll_period_id INT UNSIGNED NULL,
    created_by_user_id INT UNSIGNED NOT NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attendance_employee_date_shift (employee_id, attendance_date, shift),
    KEY idx_attendance_date_status (attendance_date, status),
    KEY idx_attendance_employee_date (employee_id, attendance_date),
    KEY idx_attendance_payroll_period (payroll_period_id),
    CONSTRAINT fk_attendance_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_payroll_period FOREIGN KEY (payroll_period_id)
        REFERENCES payroll_periods (id) ON DELETE SET NULL,
    CONSTRAINT fk_attendance_created_by FOREIGN KEY (created_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_updated_by FOREIGN KEY (updated_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_imports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    original_file_name VARCHAR(255) NOT NULL,
    stored_file_name VARCHAR(255) NOT NULL,
    file_hash CHAR(64) NOT NULL,
    template_type ENUM('DAILY','WEEKLY','MONTHLY','DEPARTMENT') NOT NULL DEFAULT 'DAILY',
    department_id INT UNSIGNED NULL,
    period_start DATE NULL,
    period_end DATE NULL,
    total_rows INT UNSIGNED NOT NULL DEFAULT 0,
    valid_rows INT UNSIGNED NOT NULL DEFAULT 0,
    invalid_rows INT UNSIGNED NOT NULL DEFAULT 0,
    duplicate_rows INT UNSIGNED NOT NULL DEFAULT 0,
    imported_rows INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_rows INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('PREVIEW','IMPORTED','FAILED') NOT NULL DEFAULT 'PREVIEW',
    completed_at DATETIME NULL,
    uploaded_by_user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attendance_import_status (status, created_at),
    KEY idx_attendance_import_department (department_id),
    CONSTRAINT fk_attendance_import_department FOREIGN KEY (department_id)
        REFERENCES departments (id) ON DELETE SET NULL,
    CONSTRAINT fk_attendance_import_user FOREIGN KEY (uploaded_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_import_rows (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    import_id INT UNSIGNED NOT NULL,
    source_row_number INT UNSIGNED NOT NULL,
    original_data JSON NOT NULL,
    employee_id INT UNSIGNED NULL,
    employee_number VARCHAR(30) NULL,
    attendance_date DATE NULL,
    shift VARCHAR(30) NULL,
    check_in TIME NULL,
    check_out TIME NULL,
    status VARCHAR(30) NULL,
    remarks VARCHAR(255) NULL,
    department_name VARCHAR(120) NULL,
    branch VARCHAR(120) NULL,
    late_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    overtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    is_valid TINYINT(1) NOT NULL DEFAULT 0,
    is_duplicate TINYINT(1) NOT NULL DEFAULT 0,
    imported TINYINT(1) NOT NULL DEFAULT 0,
    errors JSON NULL,
    attendance_record_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attendance_import_row (import_id, source_row_number),
    KEY idx_attendance_import_row_employee (employee_id),
    KEY idx_attendance_import_row_record (attendance_record_id),
    CONSTRAINT fk_attendance_import_row_import FOREIGN KEY (import_id)
        REFERENCES attendance_imports (id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_import_row_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE SET NULL,
    CONSTRAINT fk_attendance_import_row_record FOREIGN KEY (attendance_record_id)
        REFERENCES attendance_records (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
