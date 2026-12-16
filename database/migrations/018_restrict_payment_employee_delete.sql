ALTER TABLE salary_payments
    DROP FOREIGN KEY fk_payments_emp,
    ADD CONSTRAINT fk_payments_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
