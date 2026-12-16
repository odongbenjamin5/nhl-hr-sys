CREATE TABLE employee_grade_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    previous_grade_id INT UNSIGNED NULL,
    new_grade_id INT UNSIGNED NOT NULL,
    effective_date DATE NOT NULL,
    reason VARCHAR(255) NOT NULL,
    changed_by_user_id INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_employee_grade_history_employee (employee_id, effective_date),
    KEY idx_employee_grade_history_new_grade (new_grade_id),
    CONSTRAINT fk_employee_grade_history_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
    CONSTRAINT fk_employee_grade_history_previous FOREIGN KEY (previous_grade_id) REFERENCES job_grades(id) ON DELETE SET NULL,
    CONSTRAINT fk_employee_grade_history_new FOREIGN KEY (new_grade_id) REFERENCES job_grades(id) ON DELETE RESTRICT,
    CONSTRAINT fk_employee_grade_history_user FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
