ALTER TABLE salary_advances
    MODIFY status ENUM(
        'ACTIVE',
        'PARTIALLY_PAID',
        'CLEARED',
        'CANCELLED',
        'FULLY_REPAID',
        'WRITTEN_OFF'
    ) NOT NULL DEFAULT 'ACTIVE';

ALTER TABLE salary_advances
    ADD COLUMN cancelled_at DATETIME NULL AFTER status,
    ADD COLUMN cancelled_by_user_id INT UNSIGNED NULL AFTER cancelled_at,
    ADD COLUMN cancellation_reason VARCHAR(255) NULL AFTER cancelled_by_user_id,
    ADD CONSTRAINT fk_salary_advances_cancelled_by
        FOREIGN KEY (cancelled_by_user_id) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE advance_repayments
    ADD COLUMN transaction_reference VARCHAR(80) NULL AFTER repayment_date,
    ADD COLUMN status ENUM('POSTED','REVERSED') NOT NULL DEFAULT 'POSTED' AFTER transaction_reference,
    ADD COLUMN reversed_at DATETIME NULL AFTER status,
    ADD COLUMN reversed_by_user_id INT UNSIGNED NULL AFTER reversed_at,
    ADD COLUMN reversal_reason VARCHAR(255) NULL AFTER reversed_by_user_id;

UPDATE advance_repayments
SET transaction_reference = CONCAT('ADV-', LPAD(id, 12, '0'))
WHERE transaction_reference IS NULL;

ALTER TABLE advance_repayments
    MODIFY transaction_reference VARCHAR(80) NOT NULL,
    ADD UNIQUE KEY uq_advance_repayments_reference (transaction_reference),
    ADD KEY idx_advance_repayments_status (salary_advance_id, status),
    ADD CONSTRAINT fk_advance_repayments_reversed_by
        FOREIGN KEY (reversed_by_user_id) REFERENCES users (id) ON DELETE SET NULL;

UPDATE salary_advances sa
LEFT JOIN (
    SELECT salary_advance_id, SUM(amount) AS total_repaid
    FROM advance_repayments
    WHERE status = 'POSTED'
    GROUP BY salary_advance_id
) confirmed ON confirmed.salary_advance_id = sa.id
SET sa.total_repaid = COALESCE(confirmed.total_repaid, 0),
    sa.outstanding_balance = GREATEST(sa.amount - COALESCE(confirmed.total_repaid, 0), 0),
    sa.status = CASE
        WHEN sa.status IN ('WRITTEN_OFF', 'CANCELLED') THEN sa.status
        WHEN COALESCE(confirmed.total_repaid, 0) >= sa.amount THEN 'CLEARED'
        WHEN COALESCE(confirmed.total_repaid, 0) > 0 THEN 'PARTIALLY_PAID'
        ELSE 'ACTIVE'
    END;

ALTER TABLE payroll_periods
    MODIFY status ENUM('DRAFT','PREPARED','APPROVED','PAID','CLOSED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
    ADD COLUMN cancelled_at DATETIME NULL AFTER closed_at,
    ADD COLUMN cancelled_by_user_id INT UNSIGNED NULL AFTER cancelled_at,
    ADD COLUMN cancellation_reason VARCHAR(255) NULL AFTER cancelled_by_user_id,
    ADD CONSTRAINT fk_payroll_cancelled_by
        FOREIGN KEY (cancelled_by_user_id) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE payroll_entries
    MODIFY status ENUM('PENDING','APPROVED','PAID','CANCELLED') NOT NULL DEFAULT 'PENDING';

ALTER TABLE salary_payments
    ADD COLUMN status ENUM('POSTED','VOIDED') NOT NULL DEFAULT 'POSTED' AFTER reference,
    ADD COLUMN voided_at DATETIME NULL AFTER status,
    ADD COLUMN voided_by_user_id INT UNSIGNED NULL AFTER voided_at,
    ADD COLUMN void_reason VARCHAR(255) NULL AFTER voided_by_user_id,
    ADD CONSTRAINT fk_salary_payments_voided_by
        FOREIGN KEY (voided_by_user_id) REFERENCES users (id) ON DELETE SET NULL;
