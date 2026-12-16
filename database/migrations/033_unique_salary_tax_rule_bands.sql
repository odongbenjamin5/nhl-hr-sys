ALTER TABLE salary_tax_rules
    ADD UNIQUE KEY uq_salary_tax_rule_band
        (tax_type, tax_level, minimum_taxable_amount, effective_date);
