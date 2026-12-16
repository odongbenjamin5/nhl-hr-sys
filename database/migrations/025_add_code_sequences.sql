CREATE TABLE IF NOT EXISTS code_sequences (
    entity_key VARCHAR(80) NOT NULL,
    `last_value` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO code_sequences (entity_key, `last_value`)
SELECT 'employee', COALESCE(MAX(CAST(SUBSTRING(employee_number, 5) AS UNSIGNED)), 0)
FROM employees
WHERE employee_number LIKE 'NHL-%'
ON DUPLICATE KEY UPDATE `last_value` = GREATEST(`last_value`, VALUES(`last_value`));

INSERT INTO code_sequences (entity_key, `last_value`)
SELECT CONCAT('position:', department_id),
       COALESCE(MAX(CAST(SUBSTRING(code, LOCATE('-', code) + 1) AS UNSIGNED)), 0)
FROM positions
GROUP BY department_id
ON DUPLICATE KEY UPDATE `last_value` = GREATEST(`last_value`, VALUES(`last_value`));
