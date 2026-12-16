ALTER TABLE deduction_types
    ADD COLUMN category VARCHAR(60) NOT NULL DEFAULT 'OTHER' AFTER description,
    ADD COLUMN calculation_base ENUM('BASIC_PAY','GROSS_EARNINGS','TAXABLE_EARNINGS','GROSS_TAXABLE_EARNINGS','OTHER_TAXABLE_EARNINGS')
        NOT NULL DEFAULT 'GROSS_EARNINGS' AFTER default_percentage,
    ADD COLUMN effective_date DATE NOT NULL DEFAULT '2020-01-01' AFTER calculation_base,
    ADD COLUMN expiry_date DATE NULL AFTER effective_date,
    ADD COLUMN is_mandatory TINYINT(1) NOT NULL DEFAULT 0 AFTER expiry_date;

CREATE TABLE salary_tax_rules (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    tax_type VARCHAR(30) NOT NULL,
    tax_level INT UNSIGNED NOT NULL DEFAULT 1,
    minimum_taxable_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    maximum_taxable_amount DECIMAL(14,2) NULL,
    tax_rate DECIMAL(7,4) NOT NULL DEFAULT 0,
    fixed_tax_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    calculation_base ENUM('BASIC_PAY','GROSS_EARNINGS','TAXABLE_EARNINGS','GROSS_TAXABLE_EARNINGS','OTHER_TAXABLE_EARNINGS')
        NOT NULL DEFAULT 'GROSS_TAXABLE_EARNINGS',
    effective_date DATE NOT NULL,
    expiry_date DATE NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_salary_tax_rules_type_date (tax_type, is_active, effective_date, expiry_date),
    CONSTRAINT fk_salary_tax_rules_user FOREIGN KEY (created_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_payroll_settings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    paye_applicable TINYINT(1) NOT NULL DEFAULT 1,
    nssf_applicable TINYINT(1) NOT NULL DEFAULT 1,
    effective_date DATE NOT NULL,
    changed_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_employee_payroll_settings_employee_date (employee_id, effective_date, id),
    CONSTRAINT fk_employee_payroll_settings_employee FOREIGN KEY (employee_id)
        REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_employee_payroll_settings_user FOREIGN KEY (changed_by_user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO employee_payroll_settings
    (employee_id, paye_applicable, nssf_applicable, effective_date, changed_by_user_id)
SELECT id, 1, 1, '2020-01-01', NULL
FROM employees;

INSERT INTO salary_tax_rules
    (name, tax_type, tax_level, minimum_taxable_amount, maximum_taxable_amount,
     tax_rate, fixed_tax_amount, calculation_base, effective_date, expiry_date, is_active)
SELECT name, 'PAYE', 1, 0, NULL, default_percentage, 0,
       'GROSS_TAXABLE_EARNINGS', '2020-01-01', NULL, is_active
FROM deduction_types
WHERE code = 'PAYE' AND is_active = 1;

INSERT INTO salary_tax_rules
    (name, tax_type, tax_level, minimum_taxable_amount, maximum_taxable_amount,
     tax_rate, fixed_tax_amount, calculation_base, effective_date, expiry_date, is_active)
SELECT name, 'NSSF_EMPLOYEE', 1, 0, NULL, default_percentage, 0,
       'GROSS_EARNINGS', '2020-01-01', NULL, is_active
FROM deduction_types
WHERE code = 'NSSF-EMP' AND is_active = 1;

INSERT INTO salary_tax_rules
    (name, tax_type, tax_level, minimum_taxable_amount, maximum_taxable_amount,
     tax_rate, fixed_tax_amount, calculation_base, effective_date, expiry_date, is_active)
VALUES ('Employer NSSF', 'NSSF_EMPLOYER', 1, 0, NULL, 10.0000, 0,
        'GROSS_EARNINGS', '2020-01-01', NULL, 1);

ALTER TABLE payroll_entries
    ADD COLUMN taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER total_allowances,
    ADD COLUMN non_taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER taxable_allowances,
    ADD COLUMN taxable_earnings DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER non_taxable_allowances,
    ADD COLUMN paye DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER taxable_earnings,
    ADD COLUMN employee_nssf DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER paye,
    ADD COLUMN employer_nssf DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER employee_nssf,
    ADD COLUMN payroll_breakdown JSON NULL AFTER deduction_breakdown;
