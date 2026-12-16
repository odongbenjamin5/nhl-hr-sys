CREATE TABLE employee_status_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    previous_status ENUM('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED','RESIGNED','TERMINATED','RETIRED') NULL,
    new_status ENUM('ACTIVE','PROBATION','ON_LEAVE','SUSPENDED','RESIGNED','TERMINATED','RETIRED') NOT NULL,
    effective_date DATE NOT NULL,
    changed_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_employee_status_history_date (employee_id, effective_date, id),
    CONSTRAINT fk_employee_status_history_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_employee_status_history_user FOREIGN KEY (changed_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
