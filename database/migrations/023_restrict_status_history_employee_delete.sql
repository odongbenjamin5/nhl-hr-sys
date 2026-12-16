ALTER TABLE employee_status_history
    DROP FOREIGN KEY fk_employee_status_history_employee,
    ADD CONSTRAINT fk_employee_status_history_employee_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
