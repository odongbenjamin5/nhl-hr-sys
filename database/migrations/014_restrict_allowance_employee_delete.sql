ALTER TABLE employee_allowances
    DROP FOREIGN KEY fk_emp_allowances_emp,
    ADD CONSTRAINT fk_emp_allowances_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
