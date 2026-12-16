ALTER TABLE employee_deductions
    DROP FOREIGN KEY fk_emp_deductions_emp,
    ADD CONSTRAINT fk_emp_deductions_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
