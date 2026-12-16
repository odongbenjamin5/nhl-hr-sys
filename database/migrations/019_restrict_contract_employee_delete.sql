ALTER TABLE contracts
    DROP FOREIGN KEY fk_contracts_emp,
    ADD CONSTRAINT fk_contracts_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
