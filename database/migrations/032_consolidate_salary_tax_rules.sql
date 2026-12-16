ALTER TABLE salary_tax_rules
    MODIFY COLUMN tax_rate TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN description TEXT NULL AFTER name;

ALTER TABLE employee_payroll_settings
    ADD COLUMN tax_applicability JSON NULL AFTER nssf_applicable;
