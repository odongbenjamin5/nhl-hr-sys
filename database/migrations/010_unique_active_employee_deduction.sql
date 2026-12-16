ALTER TABLE employee_deductions
    ADD COLUMN active_assignment_guard TINYINT
        GENERATED ALWAYS AS (IF(is_active = 1, 1, NULL)) STORED,
    ADD UNIQUE KEY uq_employee_deductions_active_type
        (employee_id, deduction_type_id, active_assignment_guard);
