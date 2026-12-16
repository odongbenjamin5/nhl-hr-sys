ALTER TABLE salary_history
    DROP FOREIGN KEY fk_salary_history_emp,
    ADD CONSTRAINT fk_salary_history_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
