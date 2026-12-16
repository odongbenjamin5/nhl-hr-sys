ALTER TABLE payroll_entries
    DROP FOREIGN KEY fk_payroll_entries_emp,
    ADD CONSTRAINT fk_payroll_entries_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
