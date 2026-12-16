ALTER TABLE advance_repayments
    ADD UNIQUE KEY uq_advance_repayments_payroll_entry (payroll_entry_id, salary_advance_id);
