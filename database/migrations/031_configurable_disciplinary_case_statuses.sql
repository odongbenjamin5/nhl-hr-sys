CREATE TABLE IF NOT EXISTS disciplinary_case_statuses (
    status_code VARCHAR(40) NOT NULL,
    label VARCHAR(80) NOT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (status_code),
    UNIQUE KEY uq_disciplinary_case_status_label (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO disciplinary_case_statuses (status_code, label, sort_order) VALUES
    ('REPORTED', 'Reported', 10),
    ('UNDER_INVESTIGATION', 'Under Investigation', 20),
    ('AWAITING_EMPLOYEE_RESPONSE', 'Awaiting Employee Response', 30),
    ('HEARING_SCHEDULED', 'Hearing Scheduled', 40),
    ('RESOLVED', 'Resolved', 50),
    ('CLOSED', 'Closed', 60),
    ('ARCHIVED', 'Archived', 70)
ON DUPLICATE KEY UPDATE status_code = VALUES(status_code);

ALTER TABLE disciplinary_cases
    MODIFY COLUMN status VARCHAR(40) NOT NULL DEFAULT 'REPORTED';
