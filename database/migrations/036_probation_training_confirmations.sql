ALTER TABLE employee_training_assignments
    ADD COLUMN training_category_snapshot VARCHAR(120) NULL AFTER employment_status_snapshot;

UPDATE employee_training_assignments eta
JOIN training_programmes tp ON tp.id = eta.training_programme_id
SET eta.training_category_snapshot = tp.category
WHERE eta.training_category_snapshot IS NULL AND tp.category IS NOT NULL;

CREATE TABLE probation_confirmations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id INT UNSIGNED NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','RETURNED') NOT NULL DEFAULT 'PENDING',
    effective_date DATE NOT NULL,
    request_remarks TEXT NULL,
    decision_remarks TEXT NULL,
    requested_by_user_id INT UNSIGNED NOT NULL,
    reviewed_by_user_id INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    applied_at DATETIME NULL,
    application_message VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_probation_confirmations_assignment (assignment_id),
    KEY idx_probation_confirmations_due (status, effective_date, applied_at),
    CONSTRAINT fk_probation_confirmations_assignment FOREIGN KEY (assignment_id)
        REFERENCES employee_training_assignments (id) ON DELETE RESTRICT,
    CONSTRAINT fk_probation_confirmations_requested_by FOREIGN KEY (requested_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_probation_confirmations_reviewed_by FOREIGN KEY (reviewed_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
