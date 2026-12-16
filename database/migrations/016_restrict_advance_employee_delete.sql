ALTER TABLE salary_advances
    DROP FOREIGN KEY fk_advances_emp,
    ADD CONSTRAINT fk_advances_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
