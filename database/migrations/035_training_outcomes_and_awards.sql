ALTER TABLE employee_training_assignments
    ADD COLUMN department_name_snapshot VARCHAR(120) NULL AFTER employee_id,
    ADD COLUMN position_title_snapshot VARCHAR(150) NULL AFTER department_name_snapshot,
    ADD COLUMN employment_status_snapshot VARCHAR(40) NULL AFTER position_title_snapshot,
    ADD COLUMN training_outcome ENUM(
        'SUCCESSFUL_COMPLETION',
        'DISTINCTION',
        'NEEDS_IMPROVEMENT',
        'UNSUCCESSFUL',
        'DID_NOT_COMPLETE'
    ) NULL AFTER assessment_result,
    ADD COLUMN performance_score DECIMAL(5,2) NULL AFTER training_outcome,
    ADD COLUMN management_remarks TEXT NULL AFTER feedback,
    ADD COLUMN strengths TEXT NULL AFTER management_remarks,
    ADD COLUMN improvement_areas TEXT NULL AFTER strengths,
    ADD COLUMN follow_up_action TEXT NULL AFTER improvement_areas,
    ADD COLUMN review_status ENUM('PENDING','APPROVED','REJECTED','RETURNED')
        NOT NULL DEFAULT 'PENDING' AFTER follow_up_action,
    ADD COLUMN reviewed_by_user_id INT UNSIGNED NULL AFTER review_status,
    ADD COLUMN reviewed_at DATETIME NULL AFTER reviewed_by_user_id,
    ADD KEY idx_training_assignments_review (review_status),
    ADD CONSTRAINT fk_training_assignments_reviewed_by
        FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id) ON DELETE SET NULL;

CREATE TABLE training_awards (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id INT UNSIGNED NOT NULL,
    award_type VARCHAR(120) NOT NULL,
    description TEXT NULL,
    reason TEXT NOT NULL,
    monetary_amount DECIMAL(14,2) NULL,
    award_date DATE NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','RETURNED') NOT NULL DEFAULT 'PENDING',
    requested_by_user_id INT UNSIGNED NOT NULL,
    reviewed_by_user_id INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_training_awards_assignment (assignment_id, status),
    CONSTRAINT fk_training_awards_assignment FOREIGN KEY (assignment_id)
        REFERENCES employee_training_assignments (id) ON DELETE RESTRICT,
    CONSTRAINT fk_training_awards_requested_by FOREIGN KEY (requested_by_user_id)
        REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_training_awards_reviewed_by FOREIGN KEY (reviewed_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE training_review_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id INT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    previous_status VARCHAR(30) NULL,
    new_status VARCHAR(30) NULL,
    details TEXT NULL,
    changed_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_training_review_history_assignment (assignment_id, created_at),
    CONSTRAINT fk_training_review_history_assignment FOREIGN KEY (assignment_id)
        REFERENCES employee_training_assignments (id) ON DELETE RESTRICT,
    CONSTRAINT fk_training_review_history_user FOREIGN KEY (changed_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
