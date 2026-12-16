SET @hr_working_days_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'company'
      AND COLUMN_NAME = 'working_days'
);
SET @hr_working_days_sql = IF(
    @hr_working_days_exists = 0,
    'ALTER TABLE company ADD COLUMN working_days VARCHAR(20) NOT NULL DEFAULT ''1,2,3,4,5''',
    'SELECT 1'
);
PREPARE hr_working_days_stmt FROM @hr_working_days_sql;
EXECUTE hr_working_days_stmt;
DEALLOCATE PREPARE hr_working_days_stmt;

SET @hr_document_warning_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'company'
      AND COLUMN_NAME = 'document_expiry_warning_days'
);
SET @hr_document_warning_sql = IF(
    @hr_document_warning_exists = 0,
    'ALTER TABLE company ADD COLUMN document_expiry_warning_days INT UNSIGNED NOT NULL DEFAULT 30',
    'SELECT 1'
);
PREPARE hr_document_warning_stmt FROM @hr_document_warning_sql;
EXECUTE hr_document_warning_stmt;
DEALLOCATE PREPARE hr_document_warning_stmt;

CREATE TABLE IF NOT EXISTS public_holidays (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    holiday_date DATE NOT NULL,
    name VARCHAR(120) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_public_holidays_date (holiday_date),
    CONSTRAINT fk_public_holidays_user FOREIGN KEY (created_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_types (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    annual_entitlement DECIMAL(6,2) NOT NULL DEFAULT 0,
    is_paid TINYINT(1) NOT NULL DEFAULT 1,
    requires_document TINYINT(1) NOT NULL DEFAULT 0,
    accrual_method ENUM('ANNUAL','MONTHLY','NONE') NOT NULL DEFAULT 'ANNUAL',
    max_consecutive_days INT UNSIGNED NULL,
    carry_forward_days DECIMAL(6,2) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_leave_types_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_balances (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    leave_type_id INT UNSIGNED NOT NULL,
    balance_year SMALLINT UNSIGNED NOT NULL,
    entitled_days DECIMAL(6,2) NOT NULL DEFAULT 0,
    accrued_days DECIMAL(6,2) NOT NULL DEFAULT 0,
    previous_balance DECIMAL(6,2) NOT NULL DEFAULT 0,
    carried_forward DECIMAL(6,2) NOT NULL DEFAULT 0,
    days_taken DECIMAL(6,2) NOT NULL DEFAULT 0,
    remaining_days DECIMAL(6,2) NOT NULL DEFAULT 0,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_leave_balance_employee_type_year (employee_id, leave_type_id, balance_year),
    KEY idx_leave_balances_year (balance_year),
    CONSTRAINT fk_leave_balances_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_leave_balances_type FOREIGN KEY (leave_type_id)
        REFERENCES leave_types (id) ON DELETE RESTRICT,
    CONSTRAINT fk_leave_balances_user FOREIGN KEY (updated_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_records (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    leave_type_id INT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    days_requested DECIMAL(6,2) NOT NULL DEFAULT 0,
    reason TEXT NULL,
    supporting_document_path VARCHAR(255) NULL,
    application_date DATE NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','CANCELLED','ARCHIVED')
        NOT NULL DEFAULT 'PENDING',
    approved_by_user_id INT UNSIGNED NULL,
    approval_date DATE NULL,
    comments TEXT NULL,
    created_by_user_id INT UNSIGNED NOT NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_leave_records_employee_date (employee_id, start_date, end_date),
    KEY idx_leave_records_status (status),
    CONSTRAINT fk_leave_records_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_leave_records_type FOREIGN KEY (leave_type_id)
        REFERENCES leave_types (id) ON DELETE RESTRICT,
    CONSTRAINT fk_leave_records_approved_by FOREIGN KEY (approved_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_leave_records_created_by FOREIGN KEY (created_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_leave_records_updated_by FOREIGN KEY (updated_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_status_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    leave_record_id INT UNSIGNED NOT NULL,
    previous_status VARCHAR(30) NULL,
    new_status VARCHAR(30) NOT NULL,
    changed_by_user_id INT UNSIGNED NULL,
    comments TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_leave_status_history_record (leave_record_id, created_at),
    CONSTRAINT fk_leave_status_history_record FOREIGN KEY (leave_record_id)
        REFERENCES leave_records (id) ON DELETE CASCADE,
    CONSTRAINT fk_leave_status_history_user FOREIGN KEY (changed_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS disciplinary_categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_disciplinary_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS disciplinary_cases (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    case_reference VARCHAR(40) NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NULL,
    incident_date DATE NOT NULL,
    reported_date DATE NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    incident_description TEXT NOT NULL,
    reported_by VARCHAR(120) NULL,
    investigation_details TEXT NULL,
    employee_response TEXT NULL,
    hearing_date DATE NULL,
    hearing_outcome TEXT NULL,
    disciplinary_action TEXT NULL,
    resolution TEXT NULL,
    status ENUM('REPORTED','UNDER_INVESTIGATION','AWAITING_EMPLOYEE_RESPONSE',
        'HEARING_SCHEDULED','RESOLVED','CLOSED','ARCHIVED')
        NOT NULL DEFAULT 'REPORTED',
    created_by_user_id INT UNSIGNED NOT NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_disciplinary_cases_reference (case_reference),
    KEY idx_disciplinary_cases_employee (employee_id),
    KEY idx_disciplinary_cases_status (status),
    CONSTRAINT fk_disciplinary_cases_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_disciplinary_cases_department FOREIGN KEY (department_id)
        REFERENCES departments (id) ON DELETE SET NULL,
    CONSTRAINT fk_disciplinary_cases_category FOREIGN KEY (category_id)
        REFERENCES disciplinary_categories (id) ON DELETE RESTRICT,
    CONSTRAINT fk_disciplinary_cases_created_by FOREIGN KEY (created_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_disciplinary_cases_updated_by FOREIGN KEY (updated_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS disciplinary_case_status_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    case_id INT UNSIGNED NOT NULL,
    previous_status VARCHAR(40) NULL,
    new_status VARCHAR(40) NOT NULL,
    changed_by_user_id INT UNSIGNED NULL,
    comments TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_disciplinary_status_history_case (case_id, created_at),
    CONSTRAINT fk_disciplinary_status_history_case FOREIGN KEY (case_id)
        REFERENCES disciplinary_cases (id) ON DELETE CASCADE,
    CONSTRAINT fk_disciplinary_status_history_user FOREIGN KEY (changed_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS disciplinary_case_attachments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    case_id INT UNSIGNED NOT NULL,
    original_file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NULL,
    file_size INT UNSIGNED NOT NULL DEFAULT 0,
    uploaded_by_user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_disciplinary_attachments_case (case_id),
    CONSTRAINT fk_disciplinary_attachments_case FOREIGN KEY (case_id)
        REFERENCES disciplinary_cases (id) ON DELETE CASCADE,
    CONSTRAINT fk_disciplinary_attachments_user FOREIGN KEY (uploaded_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS training_programmes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    category VARCHAR(120) NULL,
    description TEXT NULL,
    provider VARCHAR(180) NULL,
    trainer VARCHAR(180) NULL,
    venue VARCHAR(180) NULL,
    start_date DATE NULL,
    end_date DATE NULL,
    duration_hours DECIMAL(8,2) NOT NULL DEFAULT 0,
    training_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
    objectives TEXT NULL,
    status ENUM('PLANNED','ONGOING','COMPLETED','CANCELLED','ARCHIVED')
        NOT NULL DEFAULT 'PLANNED',
    created_by_user_id INT UNSIGNED NOT NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_training_programmes_status_date (status, start_date),
    CONSTRAINT fk_training_programmes_created_by FOREIGN KEY (created_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_training_programmes_updated_by FOREIGN KEY (updated_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_training_assignments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    training_programme_id INT UNSIGNED NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    participation_status ENUM('REGISTERED','ATTENDED','COMPLETED','NOT_COMPLETED','ABSENT')
        NOT NULL DEFAULT 'REGISTERED',
    assessment_result VARCHAR(255) NULL,
    feedback TEXT NULL,
    certificate_path VARCHAR(255) NULL,
    assigned_by_user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_training_employee_programme (training_programme_id, employee_id),
    KEY idx_training_assignments_employee (employee_id),
    CONSTRAINT fk_training_assignments_programme FOREIGN KEY (training_programme_id)
        REFERENCES training_programmes (id) ON DELETE RESTRICT,
    CONSTRAINT fk_training_assignments_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_training_assignments_user FOREIGN KEY (assigned_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_document_categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_employee_document_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_documents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    file_path VARCHAR(255) NOT NULL,
    original_file_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NULL,
    file_size INT UNSIGNED NOT NULL DEFAULT 0,
    upload_date DATE NOT NULL,
    uploaded_by_user_id INT UNSIGNED NOT NULL,
    issue_date DATE NULL,
    expiry_date DATE NULL,
    status ENUM('ACTIVE','ARCHIVED') NOT NULL DEFAULT 'ACTIVE',
    remarks TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_employee_documents_employee (employee_id),
    KEY idx_employee_documents_expiry (expiry_date),
    CONSTRAINT fk_employee_documents_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_employee_documents_category FOREIGN KEY (category_id)
        REFERENCES employee_document_categories (id) ON DELETE RESTRICT,
    CONSTRAINT fk_employee_documents_user FOREIGN KEY (uploaded_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
