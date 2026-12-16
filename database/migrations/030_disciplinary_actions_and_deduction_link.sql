CREATE TABLE disciplinary_actions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    case_id INT UNSIGNED NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    action_type ENUM('TERMINATION','UNPAID_SUSPENSION','WARNING','MONETARY_DEDUCTION') NOT NULL,
    reason TEXT NOT NULL,
    action_date DATE NOT NULL,
    effective_date DATE NULL,
    start_date DATE NULL,
    end_date DATE NULL,
    suspension_days INT UNSIGNED NULL,
    warning_level VARCHAR(60) NULL,
    amount DECIMAL(14,2) NULL,
    payroll_month DATE NULL,
    status ENUM('PENDING','APPROVED','APPLIED','CANCELLED','REVERSED') NOT NULL DEFAULT 'PENDING',
    approved_by_user_id INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_by_user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_disciplinary_actions_employee (employee_id, action_date),
    KEY idx_disciplinary_actions_payroll (action_type, status, payroll_month, start_date, end_date),
    CONSTRAINT fk_disciplinary_actions_case FOREIGN KEY (case_id)
        REFERENCES disciplinary_cases (id) ON DELETE RESTRICT,
    CONSTRAINT fk_disciplinary_actions_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE RESTRICT,
    CONSTRAINT fk_disciplinary_actions_approver FOREIGN KEY (approved_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_disciplinary_actions_creator FOREIGN KEY (created_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE disciplinary_action_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    disciplinary_action_id INT UNSIGNED NOT NULL,
    previous_status ENUM('PENDING','APPROVED','APPLIED','CANCELLED','REVERSED') NULL,
    new_status ENUM('PENDING','APPROVED','APPLIED','CANCELLED','REVERSED') NOT NULL,
    changed_by_user_id INT UNSIGNED NOT NULL,
    comments TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_disciplinary_action_history_action (disciplinary_action_id, created_at),
    CONSTRAINT fk_disciplinary_action_history_action FOREIGN KEY (disciplinary_action_id)
        REFERENCES disciplinary_actions (id) ON DELETE RESTRICT,
    CONSTRAINT fk_disciplinary_action_history_user FOREIGN KEY (changed_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE employee_deductions
    ADD COLUMN source_disciplinary_action_id INT UNSIGNED NULL AFTER created_by_user_id,
    ADD UNIQUE KEY uq_employee_deductions_disciplinary_source (source_disciplinary_action_id),
    ADD CONSTRAINT fk_employee_deductions_disciplinary_source
        FOREIGN KEY (source_disciplinary_action_id)
        REFERENCES disciplinary_actions (id) ON DELETE RESTRICT;

INSERT INTO deduction_types
    (name, code, description, is_statutory, calculation_method, default_amount,
     default_percentage, is_active, category, calculation_base, effective_date, is_mandatory)
VALUES
    ('Disciplinary Deduction', 'DISCIPLINARY',
     'One-time employee deduction linked to an approved disciplinary action.',
     0, 'FIXED', 0, 0, 1, 'OTHER', 'BASIC_PAY', '2020-01-01', 0);
