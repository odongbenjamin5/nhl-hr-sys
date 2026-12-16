ALTER TABLE contracts
    ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE' AFTER end_date,
    ADD COLUMN parent_contract_id INT UNSIGNED NULL AFTER status,
    ADD COLUMN renewal_date DATE NULL AFTER parent_contract_id,
    ADD COLUMN termination_date DATE NULL AFTER renewal_date,
    ADD COLUMN termination_reason VARCHAR(255) NULL AFTER termination_date,
    ADD COLUMN termination_remarks TEXT NULL AFTER termination_reason,
    ADD COLUMN approved_by_user_id INT UNSIGNED NULL AFTER termination_remarks,
    ADD KEY idx_contracts_status (status),
    ADD KEY idx_contracts_parent (parent_contract_id);

SET @contract_parent_fk_exists = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'contracts' AND CONSTRAINT_NAME = 'fk_contracts_parent'
);
SET @contract_parent_fk_sql = IF(
    @contract_parent_fk_exists = 0,
    'ALTER TABLE contracts ADD CONSTRAINT fk_contracts_parent FOREIGN KEY (parent_contract_id) REFERENCES contracts(id) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE contract_parent_fk_stmt FROM @contract_parent_fk_sql;
EXECUTE contract_parent_fk_stmt;
DEALLOCATE PREPARE contract_parent_fk_stmt;

SET @contract_approver_fk_exists = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'contracts' AND CONSTRAINT_NAME = 'fk_contracts_approver'
);
SET @contract_approver_fk_sql = IF(
    @contract_approver_fk_exists = 0,
    'ALTER TABLE contracts ADD CONSTRAINT fk_contracts_approver FOREIGN KEY (approved_by_user_id) REFERENCES users(id) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE contract_approver_fk_stmt FROM @contract_approver_fk_sql;
EXECUTE contract_approver_fk_stmt;
DEALLOCATE PREPARE contract_approver_fk_stmt;
