ALTER TABLE salary_payments
    ADD UNIQUE KEY uq_salary_payments_payroll_entry (payroll_entry_id);
