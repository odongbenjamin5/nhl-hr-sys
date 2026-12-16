ALTER TABLE promotions
    ADD CONSTRAINT fk_promotions_previous_position
        FOREIGN KEY (previous_position_id) REFERENCES positions (id) ON DELETE RESTRICT,
    ADD CONSTRAINT fk_promotions_new_position
        FOREIGN KEY (new_position_id) REFERENCES positions (id) ON DELETE RESTRICT,
    ADD CONSTRAINT fk_promotions_previous_department
        FOREIGN KEY (previous_department_id) REFERENCES departments (id) ON DELETE RESTRICT,
    ADD CONSTRAINT fk_promotions_new_department
        FOREIGN KEY (new_department_id) REFERENCES departments (id) ON DELETE RESTRICT;
