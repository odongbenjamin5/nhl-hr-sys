ALTER TABLE promotions
    DROP FOREIGN KEY fk_promotions_emp,
    ADD CONSTRAINT fk_promotions_emp_restrict
        FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT;
