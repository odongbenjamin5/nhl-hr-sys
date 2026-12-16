ALTER TABLE transfers
    DROP FOREIGN KEY fk_transfers_emp,
    ADD CONSTRAINT fk_transfers_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
