ALTER TABLE payroll_entries
    ADD COLUMN employee_number_snapshot VARCHAR(30) NULL,
    ADD COLUMN employee_name_snapshot VARCHAR(280) NULL,
    ADD COLUMN department_name_snapshot VARCHAR(120) NULL,
    ADD COLUMN position_title_snapshot VARCHAR(150) NULL;
