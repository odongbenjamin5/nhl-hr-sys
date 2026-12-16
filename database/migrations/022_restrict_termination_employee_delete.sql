ALTER TABLE terminations
    DROP FOREIGN KEY fk_terminations_emp,
    ADD CONSTRAINT fk_terminations_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
